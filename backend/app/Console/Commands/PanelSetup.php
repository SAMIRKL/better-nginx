<?php

namespace App\Console\Commands;

use App\Http\Requests\API\REST\V1\Dashboard\Website\APIDashboardWebsiteStoreRequest;
use App\Models\DiscoveryRun;
use App\Models\Operation;
use App\Models\Website;
use App\Services\Audit\Audit;
use App\Services\Discovery\DiscoveryRunner;
use App\Services\Websites\WebsiteException;
use App\Services\Websites\WebsiteManager;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;

/**
 * Steps the installer runs through artisan. Everything goes through the same
 * services the panel uses, so nothing here writes to nginx on its own.
 */
class PanelSetup extends Command
{
    protected $signature = 'bn:setup
        {step : discover | panel-domain}
        {domain? : the panel domain, for panel-domain}
        {--wait=120 : seconds to wait for the deployment of panel-domain}';

    protected $description = 'Installer steps: first discovery, panel domain through nginx';

    public function handle(DiscoveryRunner $runner, WebsiteManager $websites): int
    {
        return match ($this->argument('step')) {
            'discover' => $this->discover($runner),
            'panel-domain' => $this->panelDomain($websites),
            default => $this->fail('Unknown step. Use discover or panel-domain.'),
        };
    }

    protected function discover(DiscoveryRunner $runner): int
    {
        $run = DiscoveryRun::create(['status' => 'running']);
        $op = Operation::start('discovery', $run)->running();
        $run->update(['operation_id' => $op->id]);
        try {
            $run = $runner->run($run, $op);
        } catch (\Throwable $e) {
            $run->update(['status' => 'failed', 'error' => $e->getMessage(), 'finished_at' => now()]);
            $op->fail($e->getMessage());
            $this->error('Discovery failed: ' . $e->getMessage());
            return self::FAILURE;
        }
        $run->status === 'failed' ? $op->fail($run->error ?? 'Discovery failed') : $op->succeed(['run_id' => $run->id]);
        Audit::record('discovery.completed', $run, ['status' => $run->status, 'by' => 'installer'], $run->status === 'failed' ? 'failure' : 'success');

        $this->line(json_encode(['status' => $run->status, 'error' => $run->error, 'summary' => $run->summary], JSON_UNESCAPED_SLASHES));
        return $run->status === 'failed' ? self::FAILURE : self::SUCCESS;
    }

    /**
     * The panel domain is an ordinary proxy website to the loopback listener, so
     * a certificate for it is issued from the SSL page like for any other site.
     */
    protected function panelDomain(WebsiteManager $websites): int
    {
        $domain = strtolower((string) $this->argument('domain'));
        $port = (int) config('betternginx.panel.internal_port');
        $data = [
            'name' => 'Better Nginx panel',
            'template' => 'proxy',
            'domains' => [$domain],
            'proxy_target' => "http://127.0.0.1:{$port}",
            // package uploads go through here too
            'client_max_body_size' => '520m',
            'proxy_read_timeout' => '300s',
        ];
        $v = Validator::make($data, (new APIDashboardWebsiteStoreRequest())->rules());
        if ($v->fails()) {
            return $this->fail($v->errors()->first());
        }
        $last = DiscoveryRun::whereIn('status', ['completed', 'partial', 'failed'])->latest('id')->first();
        if (! $last || ! $last->nginx_found || $last->status === 'failed') {
            return $this->fail('nginx has to be found by a successful discovery (bn:setup discover) before a website is added.');
        }
        if (Website::whereHas('domains', fn ($q) => $q->where('name', $domain))->exists()) {
            $this->info("{$domain} is already a website in the panel, nothing to do.");
            return self::SUCCESS;
        }
        $blocking = array_filter($websites->domainConflicts([$domain]), fn ($c) => $c['blocking']);
        if ($blocking) {
            $c = reset($blocking);
            return $this->fail("{$domain} is already served by " . ($c['website'] ?? $c['file']) . '. Not touching it.');
        }

        try {
            $result = $websites->create($v->validated());
        } catch (WebsiteException $e) {
            return $this->fail($e->getMessage());
        }
        $op = $result['operation'];
        if (! $op) {
            return $this->fail($result['deployment']?->diagnostics['errors'][0] ?? 'The website was refused.');
        }
        // the deployment runs on the queue worker
        $until = time() + (int) $this->option('wait');
        while (in_array($op->refresh()->status, ['queued', 'running'], true) && time() < $until) {
            sleep(1);
        }
        if ($op->status !== 'succeeded') {
            return $this->fail("Deployment {$op->status}: " . ($op->error ?: 'still running, check the Operations page'));
        }
        $this->info("http://{$domain} now proxies to the panel. Issue a certificate for it on the SSL page.");
        return self::SUCCESS;
    }

    // Command::fail() throws; the installer wants a message and an exit code
    public function fail($exception = null): int
    {
        $this->error((string) $exception);
        return self::FAILURE;
    }
}
