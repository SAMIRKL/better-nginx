<?php

namespace App\Services\Certificates;

use App\Jobs\IssueCertificateJob;
use App\Models\Certificate;
use App\Models\DnsProvider;
use App\Models\Operation;
use App\Models\PanelNotification;
use App\Models\Setting;
use App\Models\Website;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Audit\Audit;
use App\Services\Websites\WebsiteException;
use App\Services\Websites\WebsiteManager;
use Illuminate\Support\Str;

/**
 * Let's Encrypt (or any ACME CA) certificates, imported ones and the bits
 * around them. The agent does the ACME protocol and owns the key files;
 * the panel only ever sees paths and certificate details.
 */
class CertificateManager
{
    // acme.issue may wait on DNS propagation, give it the agent's full 10 minutes
    const ISSUE_TIMEOUT = 660;

    public function __construct(protected AgentClient $agent, protected WebsiteManager $websites)
    {
    }

    /**
     * @return array<string, string> key => directory url
     */
    public function directories(): array
    {
        return config('betternginx.acme_directories');
    }

    /**
     * Saves a pending certificate and queues the ACME order.
     *
     * $data: domains, challenge, dns_provider_id, directory, email, key_type, auto_renew,
     *        website_ids (use it there once issued), https_redirect
     */
    public function request(array $data): array
    {
        $domains = array_values(array_unique(array_map(fn ($d) => strtolower(trim($d)), $data['domains'])));
        $directory = $this->directories()[$data['directory'] ?? Setting::get('acme.directory')] ?? null;
        if (! $directory) {
            throw new CertificateException('Unknown ACME directory.');
        }
        $certificate = Certificate::create([
            'name' => $this->uniqueName($domains[0]),
            'source' => 'acme',
            'status' => 'pending',
            'domains' => $domains,
            'managed' => true,
            'auto_renew' => (bool) ($data['auto_renew'] ?? true),
            'acme_challenge' => $data['challenge'] ?? 'http-01',
            'acme_directory' => $directory,
            'acme_email' => $data['email'] ?? Setting::get('acme.email'),
            'acme_key_type' => $data['key_type'] ?? 'ecdsa',
            'dns_provider_id' => ($data['challenge'] ?? 'http-01') === 'dns-01' ? $data['dns_provider_id'] : null,
        ]);
        Audit::record('certificate.request', $certificate, ['domains' => $domains, 'challenge' => $certificate->acme_challenge]);
        $op = Operation::start('certificate.issue', $certificate);
        IssueCertificateJob::dispatch($op->id, $certificate->id, false, $data['website_ids'] ?? [], (bool) ($data['https_redirect'] ?? false));
        return ['certificate' => $certificate->refresh(), 'operation' => $op->refresh()];
    }

    public function renew(Certificate $certificate): Operation
    {
        if (! $certificate->canRenew()) {
            throw new CertificateException($certificate->isCertbot()
                ? 'This certificate is renewed by certbot on the server, not by the panel.'
                : 'Only certificates issued through the panel can be renewed here. Import the new one instead.');
        }
        $op = Operation::start('certificate.renew', $certificate);
        IssueCertificateJob::dispatch($op->id, $certificate->id, true);
        return $op->refresh();
    }

    /**
     * The ACME order itself, run by IssueCertificateJob (and the renewal command).
     */
    public function run(Certificate $certificate, Operation $op, bool $renew, array $assign = [], bool $redirect = false): void
    {
        $op->running();
        $certificate->update(['last_renew_attempt_at' => now()]);
        $action = $renew ? 'renew' : 'issue';
        $checks = [];
        try {
            if ($certificate->acme_challenge === 'http-01') {
                $op->line('Checking that every domain reaches this server over HTTP', 10);
                $checks = $this->precheck($certificate->domains);
                $bad = array_filter($checks, fn ($c) => ! $c['http_reached']);
                if ($bad) {
                    throw new CertificateException(
                        'Not issued: ' . implode('; ', array_map(fn ($c) => "{$c['domain']}: {$c['http_error']}", $bad))
                        . '. Each domain has to point to this server and be served by a website here.',
                        array_map(fn ($c) => "{$c['domain']}: " . ($c['http_reached'] ? 'reachable' : $c['http_error']), $checks),
                    );
                }
            }

            $op->line('Requesting the certificate from ' . parse_url($certificate->acme_directory, PHP_URL_HOST), 30);
            $result = $this->agent->call('acme.issue', $this->issueParams($certificate), self::ISSUE_TIMEOUT);
            $stored = $result['stored'];
            $previous = $certificate->only(['serial', 'not_after']);
            $certificate->fillFromInfo($stored['info']);
            $certificate->fill([
                'cert_path' => $stored['cert_path'],
                'key_path' => $stored['key_path'],
                'chain_path' => $stored['chain_path'],
                'last_renewed_at' => now(),
                'last_error' => null,
            ])->save();
            $op->line('Certificate issued, valid until ' . $certificate->not_after?->toDateString(), 70);

            if ($renew && $certificate->websites()->exists()) {
                // same file names, nginx only needs a reload to pick the new one up
                $this->reloadOrRollback($certificate, $op, $previous);
            }

            foreach (Website::whereIn('id', $assign)->get() as $website) {
                $op->line("Turning on HTTPS for {$website->primary_domain}", 85);
                try {
                    $this->websites->update($website, ['certificate_id' => $certificate->id, 'https_redirect' => $redirect]);
                } catch (WebsiteException $e) {
                    $op->line("{$website->primary_domain}: {$e->getMessage()}");
                }
            }

            $certificate->events()->create(['action' => $action, 'status' => 'success', 'message' => 'Valid until ' . $certificate->not_after?->toDateString(), 'log' => [...$this->checkLines($checks), ...($result['log'] ?? [])]]);
            Audit::record("certificate.{$action}", $certificate, ['status' => 'success']);
            $op->succeed(['certificate_id' => $certificate->id, 'not_after' => $certificate->not_after?->toIso8601String()]);
        } catch (CertificateException|AgentException $e) {
            $log = $e instanceof CertificateException ? $e->log : ($e->details['log'] ?? []);
            $message = $e->getMessage();
            $certificate->refresh();
            if (! $certificate->not_after) {
                $certificate->status = 'failed';
            }
            $certificate->last_error = $message;
            $certificate->save();
            $certificate->events()->create(['action' => $action, 'status' => 'failure', 'message' => $message, 'log' => [...$this->checkLines($checks), ...$log]]);
            Audit::record("certificate.{$action}", $certificate, ['status' => 'failure']);
            PanelNotification::raise('error', ($renew ? 'Renewal failed for ' : 'Certificate not issued for ') . implode(', ', $certificate->domains ?? []), $message, 'ssl', ['certificate_id' => $certificate->id]);
            $op->fail($message, ['certificate_id' => $certificate->id]);
        }
    }

    /**
     * @return array<int, array{domain: string, resolves: bool, addresses: string[], points_here: ?bool, http_reached: bool, http_error: ?string}>
     */
    public function precheck(array $domains): array
    {
        return array_map(fn ($c) => $c + ['http_error' => null], $this->agent->call('acme.precheck', ['domains' => array_values($domains)], 90));
    }

    public function import(array $data): Certificate
    {
        $name = $data['name'] ?? null ?: 'imported-' . now()->format('YmdHis');
        $name = $this->uniqueName($name);
        $stored = $this->agent->call('cert.import', [
            'name' => $name,
            'certificate' => $data['certificate'],
            'private_key' => $data['private_key'],
            'chain' => $data['chain'] ?? '',
        ]);
        $certificate = new Certificate(['name' => $name, 'source' => 'imported', 'managed' => true, 'auto_renew' => false]);
        $certificate->fillFromInfo($stored['info']);
        $certificate->fill(['cert_path' => $stored['cert_path'], 'key_path' => $stored['key_path'], 'chain_path' => $stored['chain_path']])->save();
        $certificate->events()->create(['action' => 'import', 'status' => 'success', 'message' => 'Imported, valid until ' . $certificate->not_after?->toDateString()]);
        Audit::record('certificate.import', $certificate, ['domains' => $certificate->domains]);
        return $certificate;
    }

    public function delete(Certificate $certificate): void
    {
        $sites = $certificate->websites()->with('domains')->get();
        if ($sites->isNotEmpty()) {
            throw new CertificateException('Still used by ' . $sites->map(fn ($w) => $w->primary_domain ?? $w->name)->join(', ') . '. Switch them to another certificate first.');
        }
        if ($certificate->managed && $certificate->cert_path) {
            // our own store only; certbot's and the admin's files are never deleted from here
            $this->agent->call('cert.delete', ['name' => $certificate->name]);
        }
        Audit::record('certificate.delete', $certificate, ['name' => $certificate->name, 'files_removed' => $certificate->managed]);
        $certificate->delete();
    }

    /**
     * Reads the certificate file again (after a manual certbot renew, for example).
     */
    public function recheck(Certificate $certificate): Certificate
    {
        if (! $certificate->cert_path) {
            throw new CertificateException('This certificate has no file yet.');
        }
        $info = $this->agent->call('cert.inspect', ['path' => $certificate->cert_path, 'key_path' => $certificate->key_path ?? '']);
        $certificate->fillFromInfo($info);
        $certificate->last_error = isset($info['key_matches']) && $info['key_matches'] === false ? 'The private key does not match this certificate' : null;
        $certificate->save();
        $certificate->events()->create(['action' => 'inspect', 'status' => 'success', 'message' => 'Valid until ' . $certificate->not_after?->toDateString()]);
        return $certificate;
    }

    /**
     * Daily: renew what is due, update statuses, warn about what will expire.
     *
     * @return array{renewed: int, failed: int, expiring: int}
     */
    public function renewDue(): array
    {
        $stats = ['renewed' => 0, 'failed' => 0, 'expiring' => 0];
        $limit = now()->addDays(config('betternginx.acme_renew_days'));
        $due = Certificate::where('source', 'acme')->where('managed', true)->where('auto_renew', true)
            ->whereNotNull('not_after')->where('not_after', '<=', $limit)
            // a failing renewal is retried twice a day, not on every run
            ->where(fn ($q) => $q->whereNull('last_renew_attempt_at')->orWhere('last_renew_attempt_at', '<=', now()->subHours(11)))
            ->get();
        foreach ($due as $certificate) {
            $op = Operation::start('certificate.renew', $certificate);
            $this->run($certificate, $op, true);
            $op->refresh()->status === 'succeeded' ? $stats['renewed']++ : $stats['failed']++;
        }

        foreach (Certificate::whereNotNull('not_after')->get() as $certificate) {
            $before = $certificate->status;
            $certificate->refreshStatus();
            if ($certificate->isDirty('status')) {
                $certificate->save();
                if (in_array($certificate->status, ['expiring', 'expired']) && $certificate->websites()->exists()) {
                    $stats['expiring']++;
                    PanelNotification::raise($certificate->status === 'expired' ? 'error' : 'warning',
                        "Certificate {$certificate->name} " . ($certificate->status === 'expired' ? 'has expired' : 'expires ' . $certificate->not_after->diffForHumans()),
                        $certificate->canRenew() ? 'Automatic renewal has not succeeded yet, see the renewal log.' : 'It is not renewed by the panel. Renew it where it came from and import it again.',
                        'ssl', ['certificate_id' => $certificate->id, 'from' => $before]);
                }
            }
        }
        return $stats;
    }

    protected function reloadOrRollback(Certificate $certificate, Operation $op, array $previous): void
    {
        $op->line('Reloading Nginx with the renewed certificate', 80);
        try {
            $this->agent->call('nginx.control', ['action' => 'reload']);
        } catch (AgentException $e) {
            // nginx refused the new files: go back to the ones that worked
            $back = $this->agent->call('cert.rollback', ['name' => $certificate->name]);
            $certificate->fillFromInfo($back['info'])->save();
            try {
                $this->agent->call('nginx.control', ['action' => 'reload']);
            } catch (AgentException) {
                // nginx keeps running on its old config anyway, the message below says what happened
            }
            throw new CertificateException('Nginx did not accept the renewed certificate, the previous one is back in place: ' . $e->getMessage());
        }
    }

    protected function issueParams(Certificate $certificate): array
    {
        $params = [
            'name' => $certificate->name,
            'domains' => $certificate->domains,
            'email' => (string) $certificate->acme_email,
            'directory_url' => $certificate->acme_directory,
            'challenge' => $certificate->acme_challenge,
            'key_type' => $certificate->acme_key_type ?? 'ecdsa',
        ];
        if ($certificate->acme_challenge === 'dns-01') {
            $provider = DnsProvider::find($certificate->dns_provider_id);
            if (! $provider) {
                throw new CertificateException('The DNS provider of this certificate was deleted. Pick another one.');
            }
            $params['dns'] = [
                'provider' => $provider->driver,
                'api_token' => $provider->credentials['api_token'] ?? '',
                'zone_id' => $provider->credentials['zone_id'] ?? '',
            ];
        }
        return $params;
    }

    protected function checkLines(array $checks): array
    {
        return array_map(fn ($c) => 'precheck ' . $c['domain'] . ': ' . ($c['http_reached'] ? 'ok' : $c['http_error']), $checks);
    }

    protected function uniqueName(string $base): string
    {
        $slug = Str::of($base)->lower()->replace('*.', 'wildcard.')->replaceMatches('/[^a-z0-9._-]+/', '-')->trim('.-_')->limit(80, '')->toString() ?: 'certificate';
        $name = $slug;
        for ($i = 2; Certificate::where('name', $name)->exists(); $i++) {
            $name = "{$slug}-{$i}";
        }
        return $name;
    }
}
