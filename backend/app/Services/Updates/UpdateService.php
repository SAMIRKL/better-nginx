<?php

namespace App\Services\Updates;

use App\Models\Backup;
use App\Models\PanelNotification;
use App\Services\ActionRefused;
use App\Services\Agent\AgentClient;
use App\Services\Audit\Audit;
use App\Services\Backups\BackupService;
use Illuminate\Http\UploadedFile;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

/**
 * Better Nginx updates. The panel only drops packages into the agent's inbox and
 * asks; checking the signature, unpacking, migrations and rollback all happen in
 * the agent (agent/internal/update), because the panel gets stopped halfway.
 */
class UpdateService
{
    const NAME = '/^better-nginx-([0-9]+\.[0-9]+\.[0-9]+(?:-[0-9A-Za-z.]{1,20})?)-linux-(amd64|arm64)\.tar\.gz$/';

    // what an update backs up first; the panel database is copied by the agent anyway
    const BACKUP_COMPONENTS = ['nginx_managed', 'php', 'certs', 'panel'];

    public function __construct(protected AgentClient $agent, protected BackupService $backups)
    {
    }

    public function incoming(): string
    {
        return rtrim(config('betternginx.data_dir'), '/') . '/updates/incoming';
    }

    public static function arch(): string
    {
        return match (php_uname('m')) {
            'x86_64', 'amd64' => 'amd64',
            'aarch64', 'arm64' => 'arm64',
            default => php_uname('m'),
        };
    }

    public function status(): array
    {
        $status = $this->agent->call('update.status');
        return [
            ...$status,
            'panel_version' => config('betternginx.version'),
            'feed_configured' => (bool) config('betternginx.update.feed_url'),
            'history' => $this->agent->call('update.history'),
        ];
    }

    public function inspect(string $name): array
    {
        $this->assertName($name);
        return $this->agent->call('update.inspect', ['name' => $name], (int) config('betternginx.agent.long_timeout'));
    }

    /**
     * The update feed is latest.json from scripts/build-release.sh. It only says
     * what exists; whatever it points to still has to pass the agent's check.
     */
    public function check(): array
    {
        $url = (string) config('betternginx.update.feed_url');
        if ($url === '') {
            return ['configured' => false];
        }
        if (! str_starts_with($url, 'https://')) {
            throw new ActionRefused('BN_UPDATE_FEED_URL must be an https URL.');
        }
        try {
            $feed = $this->http(15)->accept('application/json')->get($url)->throw()->json();
        } catch (\Throwable $e) {
            throw new ActionRefused('Could not read the update feed: ' . $e->getMessage());
        }
        $version = $feed['version'] ?? null;
        $pkg = $feed['packages'][self::arch()] ?? null;
        if (! is_string($version) || ! is_array($pkg) || ! preg_match(self::NAME, (string) ($pkg['file'] ?? ''), $m) || $m[1] !== $version) {
            throw new ActionRefused('The update feed has no valid package for ' . self::arch() . '.');
        }
        $current = config('betternginx.version');
        return [
            'configured' => true,
            'version' => $version,
            'current' => $current,
            'newer' => version_compare($version, $current, '>'),
            'released_at' => $feed['released_at'] ?? null,
            'changelog' => is_string($feed['changelog'] ?? null) ? $feed['changelog'] : '',
            'file' => $pkg['file'],
            'sha256' => is_string($pkg['sha256'] ?? null) ? strtolower($pkg['sha256']) : null,
        ];
    }

    /**
     * For the daily check: one notification per new version, never repeated.
     * Returns the version it told about, or null.
     */
    public function notifyIfNewer(): ?string
    {
        $latest = $this->check();
        if (! $latest['configured'] || ! $latest['newer']) {
            return null;
        }
        $told = PanelNotification::where('category', 'updates')->where('context->version', $latest['version'])->exists();
        if ($told) {
            return null;
        }
        PanelNotification::raise('info', "Better Nginx {$latest['version']} is available",
            "Running {$latest['current']}. Install it from the Updates page; a backup is taken first.", 'updates', ['version' => $latest['version']]);
        return $latest['version'];
    }

    /**
     * Downloads the package the feed names (and its .sig) into the inbox.
     */
    public function download(): array
    {
        $latest = $this->check();
        if (! $latest['configured']) {
            throw new ActionRefused('No update feed is configured.');
        }
        $base = preg_replace('#/[^/]*$#', '/', (string) config('betternginx.update.feed_url'));
        $dir = $this->incoming();
        foreach ([$latest['file'] . '.sig', $latest['file']] as $file) {
            $tmp = $dir . '/.' . $file . '.part';
            try {
                $this->http(600)->withOptions(['sink' => $tmp])->get($base . rawurlencode($file))->throw();
            } catch (\Throwable $e) {
                @unlink($tmp);
                throw new ActionRefused("Download of {$file} failed: " . $e->getMessage());
            }
            if ($file === $latest['file'] && $latest['sha256'] && hash_file('sha256', $tmp) !== $latest['sha256']) {
                @unlink($tmp);
                throw new ActionRefused("{$file} does not match the checksum in the feed.");
            }
            chmod($tmp, 0640);
            rename($tmp, $dir . '/' . $file);
        }
        Audit::record('update.downloaded', null, ['file' => $latest['file']]);
        return $this->inspect($latest['file']);
    }

    /**
     * Connections to GitHub fail now and then (and more often on some networks), so a
     * failed connection is tried 3 times. An HTTP error answer is not retried.
     */
    protected function http(int $timeout): PendingRequest
    {
        return Http::timeout($timeout)->connectTimeout(10)
            ->retry(3, 2000, fn ($e) => $e instanceof ConnectionException, throw: false);
    }

    public function upload(UploadedFile $package, UploadedFile $signature): array
    {
        $name = basename($package->getClientOriginalName());
        $this->assertName($name);
        $package->move($this->incoming(), $name);
        $signature->move($this->incoming(), $name . '.sig');
        foreach ([$name, $name . '.sig'] as $f) {
            @chmod($this->incoming() . '/' . $f, 0640);
        }
        Audit::record('update.uploaded', null, ['file' => $name]);
        return $this->inspect($name);
    }

    public function discard(string $name): void
    {
        $this->assertName($name);
        foreach ([$name, $name . '.sig'] as $f) {
            $path = $this->incoming() . '/' . $f;
            if (is_file($path) && ! is_link($path)) {
                unlink($path);
            }
        }
    }

    /**
     * @return array{state: array, backup: ?Backup}
     */
    public function apply(string $name, bool $allowDowngrade, bool $backup, ?int $userId): array
    {
        $info = $this->inspect($name);
        $made = null;
        if ($backup) {
            $made = $this->backups->createNow(self::BACKUP_COMPONENTS, 'pre_update', "Before the update to {$info['version']}");
            if ($made->status !== 'completed') {
                throw new ActionRefused('The backup before the update failed, so nothing was changed: ' . ($made->error ?? $made->status));
            }
        }
        $state = $this->agent->call('update.apply', ['name' => $name, 'allow_downgrade' => $allowDowngrade], (int) config('betternginx.agent.long_timeout'));
        Audit::record('update.started', $made, ['from' => $info['current'], 'to' => $info['version'], 'backup_id' => $made?->id], 'success', $userId);
        return ['state' => $state, 'backup' => $made];
    }

    public function rollback(?int $userId): array
    {
        $state = $this->agent->call('update.rollback');
        Audit::record('update.rollback', null, ['from' => $state['from'] ?? null, 'to' => $state['to'] ?? null], 'success', $userId);
        return $state;
    }

    protected function assertName(string $name): void
    {
        if (! preg_match(self::NAME, $name)) {
            throw new ActionRefused('The package must be named like better-nginx-1.2.3-linux-amd64.tar.gz.');
        }
    }
}
