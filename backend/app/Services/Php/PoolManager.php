<?php

namespace App\Services\Php;

use App\Models\ConfigurationFile;
use App\Models\Deployment;
use App\Models\PhpPool;
use App\Models\PhpVersion;
use App\Services\ActionRefused;
use App\Services\Agent\AgentClient;
use App\Services\Audit\Audit;
use App\Services\Config\ChangeSet;
use App\Services\Config\DeploymentService;
use App\Services\Config\LineDiff;
use App\Services\Discovery\DiscoveryRunner;
use Illuminate\Support\Facades\DB;

/**
 * PHP-FPM pools the panel owns: bn-<name>.conf in the version's pool dir.
 * Deployed like nginx config (snapshot, php-fpm -t, reload, rollback), so a
 * bad pool never takes the running PHP down. Pools found on the server are
 * never rewritten from here.
 */
class PoolManager
{
    const FIELDS = [
        'user', 'group', 'listen', 'listen_owner', 'listen_group', 'listen_mode', 'pm', 'pm_max_children', 'pm_start_servers',
        'pm_min_spare_servers', 'pm_max_spare_servers', 'pm_max_requests', 'pm_process_idle_timeout', 'php_settings',
    ];

    public function __construct(protected DeploymentService $deployments, protected AgentClient $agent)
    {
    }

    public function path(PhpPool $pool, ?PhpVersion $version = null): string
    {
        $version ??= $pool->phpVersion;
        $dir = $this->poolDir($version);
        return "{$dir}/bn-{$pool->name}.conf";
    }

    /**
     * Where new pools go: the first pool dir php-fpm includes (pool.d on Debian, php-fpm.d on RHEL).
     */
    public function poolDir(PhpVersion $version): string
    {
        $dir = collect($version->pool_dirs ?? [])->first();
        if (! $dir) {
            throw new ActionRefused("PHP {$version->branch} has no pool directory included from its php-fpm.conf, so a new pool would never load.");
        }
        return $dir;
    }

    /**
     * Defaults for a new pool, copied from the version's existing pools where it makes sense
     * (the socket dir and its owner have to match what nginx can reach).
     */
    public function defaults(PhpVersion $version, string $name = 'app'): array
    {
        $sample = $version->pools()->where('listen_type', 'unix')->orderByRaw("name = 'www' desc")->first();
        $runDir = $sample?->listen ? dirname($sample->listen) : '/run/php';
        return [
            'user' => $sample->user ?? 'www-data',
            'group' => $sample->group ?? 'www-data',
            'listen' => "{$runDir}/php{$version->branch}-fpm-{$name}.sock",
            'listen_owner' => $sample->listen_owner ?? 'www-data',
            'listen_group' => $sample->listen_group ?? 'www-data',
            'listen_mode' => '0660',
            'pm' => 'dynamic',
            'pm_max_children' => 5,
            'pm_start_servers' => 2,
            'pm_min_spare_servers' => 1,
            'pm_max_spare_servers' => 3,
            'pm_max_requests' => 500,
            'pm_process_idle_timeout' => '10s',
            'php_settings' => [],
        ];
    }

    public function build(PhpPool $pool): string
    {
        $lines = [
            '; Managed by Better Nginx. Changes made here are detected as outside edits.',
            "; pool: {$pool->id} ({$pool->name})",
            '',
            "[{$pool->name}]",
            "user = {$pool->user}",
            "group = {$pool->group}",
            "listen = {$pool->listen}",
        ];
        if ($pool->listen_type === 'unix') {
            foreach (['listen.owner' => $pool->listen_owner, 'listen.group' => $pool->listen_group, 'listen.mode' => $pool->listen_mode] as $k => $v) {
                if ($v) {
                    $lines[] = "{$k} = {$v}";
                }
            }
        }
        $lines[] = '';
        $lines[] = "pm = {$pool->pm}";
        $lines[] = "pm.max_children = {$pool->pm_max_children}";
        if ($pool->pm === 'dynamic') {
            $lines[] = "pm.start_servers = {$pool->pm_start_servers}";
            $lines[] = "pm.min_spare_servers = {$pool->pm_min_spare_servers}";
            $lines[] = "pm.max_spare_servers = {$pool->pm_max_spare_servers}";
        }
        if ($pool->pm === 'ondemand' && $pool->pm_process_idle_timeout) {
            $lines[] = "pm.process_idle_timeout = {$pool->pm_process_idle_timeout}";
        }
        if ($pool->pm_max_requests !== null) {
            $lines[] = "pm.max_requests = {$pool->pm_max_requests}";
        }
        $settings = $pool->php_settings ?? [];
        if ($settings) {
            $lines[] = '';
            ksort($settings);
            foreach ($settings as $key => $value) {
                $lines[] = "{$key} = {$value}";
            }
        }
        return implode("\n", $lines) . "\n";
    }

    public function create(PhpVersion $version, array $data): array
    {
        $this->assertFpm($version);
        if ($version->pools()->where('name', $data['name'])->exists()) {
            throw new ActionRefused("PHP {$version->branch} already has a pool named {$data['name']}.");
        }
        $pool = DB::transaction(function () use ($version, $data) {
            $pool = new PhpPool(['php_version_id' => $version->id, 'name' => $data['name'], 'ownership' => 'managed']);
            $this->fill($pool, [...$this->defaults($version, $data['name']), ...array_filter($data, fn ($v) => $v !== null)]);
            return $pool;
        });
        try {
            $path = $this->path($pool, $version);
            // never overwrite a pool file that is already there, ours or not. the DB only
            // knows what the last discovery saw, so ask the disk too
            $onDisk = collect($this->agent->call('file.stat', ['paths' => [$path]]))->firstWhere('path', $path)['exists'] ?? false;
            if ($onDisk || ConfigurationFile::where('path', $path)->exists()) {
                throw new ActionRefused("{$path} already exists. Pick another name.");
            }
            $this->assertListenFree($pool);
            $changes = (new ChangeSet('php', $version->fpm_binary, $this->unit($version)))->write($path, $this->build($pool));
            $result = $this->dispatch($pool, $changes, 'create', "Create PHP {$version->branch} pool {$pool->name}");
        } catch (\Throwable $e) {
            $pool->delete();
            throw $e;
        }
        if ($result['operation'] === null) {
            $pool->delete();
        }
        return $result;
    }

    public function update(PhpPool $pool, array $data): array
    {
        $this->assertManaged($pool);
        $previous = $pool->only(self::FIELDS);
        $this->fill($pool, $data);
        try {
            $this->assertListenFree($pool);
        } catch (ActionRefused $e) {
            $this->restore($pool, $previous);
            throw $e;
        }
        $version = $pool->phpVersion;
        $changes = (new ChangeSet('php', $version->fpm_binary, $this->unit($version)))->write($this->path($pool), $this->build($pool));
        return $this->dispatch($pool, $changes, 'update', "Update PHP {$version->branch} pool {$pool->name}", $previous);
    }

    public function delete(PhpPool $pool): array
    {
        $this->assertManaged($pool);
        $sites = $pool->websites()->with('domains')->get();
        if ($sites->isNotEmpty()) {
            throw new ActionRefused("{$pool->name} still runs " . $sites->map(fn ($w) => $w->primary_domain ?? $w->name)->implode(', ') . '. Move those websites to another pool first.');
        }
        if (! $pool->configuration_file_id) {
            $pool->delete();
            return ['pool' => $pool, 'deployment' => null, 'operation' => null];
        }
        $version = $pool->phpVersion;
        $changes = (new ChangeSet('php', $version->fpm_binary, $this->unit($version)))->delete($this->path($pool));
        return $this->dispatch($pool, $changes, 'delete', "Delete PHP {$version->branch} pool {$pool->name}");
    }

    public function preview(PhpVersion $version, array $data, ?PhpPool $existing = null): array
    {
        $pool = $existing ? $existing->replicate() : new PhpPool(['php_version_id' => $version->id, 'name' => $data['name'] ?? 'app', 'ownership' => 'managed']);
        $pool->id = $existing?->id ?? 0;
        $base = $existing ? [] : $this->defaults($version, $pool->name);
        $this->fill($pool, [...$base, ...array_filter($data, fn ($v) => $v !== null)], save: false);
        $content = $this->build($pool);
        $path = $this->path($pool, $version);
        $current = $existing ? ConfigurationFile::where('path', $path)->value('content') : null;
        return ['path' => $path, 'content' => $content, 'stats' => LineDiff::stats($current, $content), 'hunks' => $existing ? LineDiff::hunks($current, $content) : []];
    }

    /**
     * Called by DeployConfigJob once the agent is done.
     */
    public function deployed(PhpPool $pool, Deployment $deployment): void
    {
        $meta = $deployment->diagnostics['meta'] ?? [];
        $intent = $meta['intent'] ?? null;
        if (! $deployment->succeeded()) {
            if ($intent === 'create') {
                $pool->delete();
            } elseif ($intent === 'update' && isset($meta['previous'])) {
                $this->restore($pool, $meta['previous']);
            }
            return;
        }
        if ($intent === 'delete') {
            $pool->delete();
        } else {
            $pool->update(['configuration_file_id' => ConfigurationFile::where('path', $this->path($pool))->value('id')]);
        }
        // socket state, listener checks etc. come from the agent, not from what we think we wrote
        try {
            app(DiscoveryRunner::class)->refreshPhp();
        } catch (\Throwable $e) {
            report($e);
        }
    }

    protected function dispatch(PhpPool $pool, ChangeSet $changes, string $intent, string $summary, ?array $previous = null): array
    {
        $meta = ['intent' => $intent] + ($previous ? ['previous' => $previous] : []);
        $deployment = $this->deployments->prepare($changes, 'php', $summary, $pool, meta: $meta);
        Audit::record('php_pool.' . $intent, $pool, ['deployment_id' => $deployment->id, 'status' => $deployment->status]);
        if ($deployment->status !== 'pending') {
            $this->deployed($pool, $deployment);
            return ['pool' => $pool, 'deployment' => $deployment, 'operation' => null];
        }
        $op = $this->deployments->dispatch($deployment);
        $fresh = PhpPool::find($pool->id);
        if ($fresh) {
            $pool = $fresh;
        } else {
            $pool->exists = false;
        }
        return ['pool' => $pool, 'deployment' => $deployment->refresh(), 'operation' => $op];
    }

    protected function fill(PhpPool $pool, array $data, bool $save = true): void
    {
        $pool->fill(array_intersect_key($data, array_flip(self::FIELDS)));
        $pool->listen_type = str_starts_with((string) $pool->listen, '/') ? 'unix' : 'tcp';
        if ($pool->listen_type === 'tcp') {
            $pool->listen_owner = $pool->listen_group = $pool->listen_mode = null;
        }
        if ($save) {
            $pool->save();
        }
    }

    protected function restore(PhpPool $pool, array $previous): void
    {
        $pool->fill($previous)->save();
    }

    protected function unit(PhpVersion $version): ?string
    {
        if (! $version->fpm_service) {
            return null;
        }
        return str_ends_with($version->fpm_service, '.service') ? $version->fpm_service : $version->fpm_service . '.service';
    }

    protected function assertFpm(PhpVersion $version): void
    {
        if (! $version->present || ! $version->fpm_available || ! $version->fpm_binary) {
            throw new ActionRefused("PHP {$version->branch} has no php-fpm installed.");
        }
    }

    protected function assertManaged(PhpPool $pool): void
    {
        if ($pool->ownership !== 'managed') {
            throw new ActionRefused("{$pool->name} comes from the existing PHP configuration. The panel does not rewrite pools it did not create.");
        }
    }

    /**
     * Two pools on one socket or port: php-fpm -t passes, the second master fails to start.
     */
    protected function assertListenFree(PhpPool $pool): void
    {
        $normal = fn ($l) => ctype_digit((string) $l) ? "127.0.0.1:{$l}" : (string) $l;
        $clash = PhpPool::where('id', '!=', $pool->id ?? 0)->get()->first(fn ($p) => $p->listen && $normal($p->listen) === $normal($pool->listen));
        if ($clash) {
            throw new ActionRefused("{$pool->listen} is already used by pool {$clash->name}.");
        }
    }
}
