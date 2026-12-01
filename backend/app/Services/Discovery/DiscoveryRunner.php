<?php

namespace App\Services\Discovery;

use App\Models\Certificate;
use App\Models\ConfigurationFile;
use App\Models\DiscoveredConfiguration;
use App\Models\DiscoveredService;
use App\Models\DiscoveryRun;
use App\Models\Operation;
use App\Models\PanelNotification;
use App\Models\PhpPool;
use App\Models\PhpVersion;
use App\Models\Setting;
use App\Models\SystemService;
use App\Models\Upstream;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Nginx\CapabilityRegistry;
use App\Services\Nginx\ConfigAnalyzer;
use App\Services\Nginx\DumpSplitter;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Read-only scan of the server. Everything here only asks the agent questions,
 * nothing on the box is changed by a discovery run.
 */
class DiscoveryRunner
{
    // don't pull in huge files nginx doesn't even load
    const MAX_UNLOADED_FILES = 300;
    const MAX_UNLOADED_SIZE = 1048576;

    protected array $warnings = [];

    public function __construct(protected AgentClient $agent)
    {
    }

    public function run(DiscoveryRun $run, ?Operation $op = null): DiscoveryRun
    {
        $log = fn (string $msg, ?int $progress = null) => $op?->line($msg, $progress);
        $run->update(['status' => 'running', 'started_at' => now()]);

        try {
            $log('Asking the agent what is installed', 5);
            // nginx.detect re-runs detection and refreshes the agent's path policy
            $status = $this->agent->call('nginx.detect', [], 120);
            $install = $status['install'] ?? [];
            $agentInfo = $this->agent->call('agent.info');

            $result = [
                'install' => $install,
                'files' => [],
                'analysis' => null,
                'dump' => null,
            ];

            if ($install['found'] ?? false) {
                $log('Found nginx ' . ($install['build']['version'] ?? '?') . ' at ' . $install['binary'], 15);
                $result = $this->scanNginx($install, $result, $log);
            } else {
                $this->warn('nginx_not_found', 'nginx was not found on this server. Tried: ' . implode(', ', $install['tried'] ?? []));
                $log('nginx was not found', 40);
            }

            $log('Looking for PHP-FPM and PHP CLI', 55);
            $php = $this->agent->call('php.detect', [], 180);

            $log('Reading service states', 65);
            $services = $this->agent->call('service.list');

            $log('Inspecting certificates', 75);
            $certs = $this->scanCertificates($result['analysis'], $install);

            $log('Saving results', 90);
            $this->persist($run, $result, $php, $services, $certs, $agentInfo, $status);
        } catch (AgentException $e) {
            $run->update([
                'status' => 'failed',
                'error' => $e->getMessage(),
                'warnings' => $this->warnings,
                'finished_at' => now(),
            ]);
            throw $e;
        }

        return $run->refresh();
    }

    protected function scanNginx(array $install, array $result, callable $log): array
    {
        $log('Running nginx -T to read the effective configuration', 20);
        $dump = $this->agent->call('nginx.dump', [], 90);
        $result['dump'] = $dump;

        $loadedFiles = [];
        if (($dump['exit_code'] ?? 1) === 0) {
            $loadedFiles = DumpSplitter::split($dump['config'] ?? '');
            if ($dump['truncated'] ?? false) {
                $this->warn('dump_truncated', 'nginx -T output was larger than the agent limit, some files may be missing');
            }
        } else {
            // a failed dump is NOT a discovery. we still read files directly so the
            // admin can see what's broken, but the run is marked failed
            $this->warn('dump_failed', 'nginx -T failed: ' . trim((string) ($dump['stderr'] ?? '')));
        }
        foreach (DumpSplitter::diagnostics((string) ($dump['stderr'] ?? '')) as $diag) {
            if ($diag['level'] !== 'emerg' || ($dump['exit_code'] ?? 1) === 0) {
                $this->warn('nginx_' . $diag['level'], $diag['message'], $diag['file'], $diag['line']);
            }
        }

        $log('Listing ' . $install['conf_dir'] . ' for configs nginx does not load', 30);
        $tree = $this->agent->call('file.tree', ['dir' => $install['conf_dir'], 'max_depth' => 4, 'max_entries' => 3000]);
        $onDisk = collect($tree['entries'] ?? [])->keyBy('path');
        if ($tree['truncated'] ?? false) {
            $this->warn('tree_truncated', 'The nginx config directory has more files than we list, some unloaded files were skipped');
        }

        // sites-enabled/x -> sites-available/x: the target is the same file nginx already
        // loaded, reading it again would count every enabled site twice
        $loadedTargets = [];
        foreach ($onDisk as $path => $entry) {
            if (isset($loadedFiles[$path]) && ($entry['is_symlink'] ?? false)) {
                $loadedTargets[$this->resolveLink($path, $entry['link_target'] ?? null)] = $path;
            }
        }

        $sources = $loadedFiles;
        $unloaded = 0;
        foreach ($onDisk as $path => $entry) {
            if (isset($sources[$path]) || isset($loadedTargets[$path]) || ! $this->looksLikeConfig($path) || $entry['size'] > self::MAX_UNLOADED_SIZE) {
                continue;
            }
            // a symlink to something we already have (disabled copy of an enabled site etc)
            if (($entry['is_symlink'] ?? false) && isset($sources[$this->resolveLink($path, $entry['link_target'] ?? null)])) {
                continue;
            }
            if (++$unloaded > self::MAX_UNLOADED_FILES) {
                $this->warn('too_many_files', 'Stopped reading unloaded files after ' . self::MAX_UNLOADED_FILES);
                break;
            }
            try {
                $file = $this->agent->call('file.read', ['path' => $path]);
                $sources[$path] = $file['content'];
            } catch (AgentException $e) {
                // private keys inside the conf dir end up here, that's fine
                if ($e->errorCode !== 'private_key') {
                    $this->warn('read_failed', "Could not read {$path}: " . $e->getMessage(), $path);
                }
            }
        }

        $log('Parsing ' . count($sources) . ' files', 40);
        $analyzer = new ConfigAnalyzer($install['conf_path'], $install['conf_dir']);
        $analysis = $analyzer->analyze($sources, array_keys($loadedFiles));
        foreach ($analysis['warnings'] as $w) {
            $this->warn($w['type'], $w['message'], $w['file'] ?? null, $w['line'] ?? null);
        }

        // stat the loaded files too: symlink info, and whether the disk still matches the dump
        $stat = $this->agent->call('file.stat', ['paths' => array_keys($sources)]);
        $stats = collect($stat)->keyBy('path');
        foreach ($sources as $path => $content) {
            $st = $stats[$path] ?? $onDisk[$path] ?? [];
            $sha = bn_sha256($content);
            if (isset($loadedFiles[$path]) && ! empty($st['sha256']) && $st['sha256'] !== $sha) {
                $this->warn('changed_since_load', "{$path} was changed on disk after nginx loaded it (a reload is pending?)", $path);
            }
            $result['files'][$path] = [
                'content' => $content,
                'sha256' => $sha,
                'size' => strlen($content),
                'mtime' => isset($st['mtime']) ? Carbon::createFromTimestamp($st['mtime']) : null,
                'is_symlink' => (bool) ($st['is_symlink'] ?? false),
                'real_path' => ($st['is_symlink'] ?? false) ? $this->resolveLink($path, $st['link_target'] ?? null) : $path,
                'loaded' => isset($loadedFiles[$path]),
            ];
        }

        $result['analysis'] = $analysis;
        return $result;
    }

    protected function looksLikeConfig(string $path): bool
    {
        $base = basename($path);
        if (str_starts_with($base, '.') || preg_match('/\.(pem|key|crt|der|p12|pfx|so|bak|old|orig|dpkg-\w+|swp|gz)$|~$/i', $base)) {
            return false;
        }
        return str_ends_with($base, '.conf')
            || str_contains($path, '/sites-available/')
            || str_contains($path, '/sites-enabled/')
            || str_contains($path, '/conf.d/');
    }

    protected function resolveLink(string $path, ?string $target): ?string
    {
        if (! $target) {
            return null;
        }
        $full = str_starts_with($target, '/') ? $target : dirname($path) . '/' . $target;
        // collapse ../ from relative links like ../sites-available/x
        $parts = [];
        foreach (explode('/', $full) as $seg) {
            if ($seg === '..') {
                array_pop($parts);
            } elseif ($seg !== '' && $seg !== '.') {
                $parts[] = $seg;
            }
        }
        return '/' . implode('/', $parts);
    }

    /**
     * Every ssl_certificate referenced in the config, plus certbot/our own store.
     */
    protected function scanCertificates(?array $analysis, array $install): array
    {
        $found = [];
        try {
            foreach ($this->agent->call('cert.scan') as $c) {
                $found[$c['cert_path']] = $c + ['referenced' => false];
            }
        } catch (AgentException $e) {
            $this->warn('cert_scan_failed', $e->getMessage());
        }

        foreach ($analysis['servers'] ?? [] as $s) {
            foreach ($s['certificates'] as $i => $path) {
                if ($path === '' || str_contains($path, '$') || str_starts_with($path, 'data:')) {
                    continue;
                }
                $path = str_starts_with($path, '/') ? $path : rtrim($install['conf_dir'], '/') . '/' . $path;
                $key = $s['certificate_keys'][$i] ?? null;
                if ($key && ! str_starts_with($key, '/')) {
                    $key = rtrim($install['conf_dir'], '/') . '/' . $key;
                }
                if (isset($found[$path])) {
                    $found[$path]['referenced'] = true;
                    $found[$path]['servers'][] = ['file' => $s['file'], 'line' => $s['line'], 'names' => $s['server_names']];
                    continue;
                }
                $entry = ['name' => null, 'cert_path' => $path, 'key_path' => $key, 'source' => 'config', 'referenced' => true,
                    'servers' => [['file' => $s['file'], 'line' => $s['line'], 'names' => $s['server_names']]]];
                try {
                    $entry['info'] = $this->agent->call('cert.inspect', ['path' => $path, 'key_path' => $key ?? '']);
                } catch (AgentException $e) {
                    $entry['error'] = $e->getMessage();
                    $this->warn('certificate_unreadable', "Certificate {$path} used by " . implode(', ', $s['server_names']) . ': ' . $e->getMessage(), $s['file'], $s['line']);
                }
                $found[$path] = $entry;
            }
        }
        return array_values($found);
    }

    protected function persist(DiscoveryRun $run, array $result, array $php, array $services, array $certs, array $agentInfo, array $status): void
    {
        $install = $result['install'];
        $analysis = $result['analysis'];
        $dump = $result['dump'];
        $dumpOk = $dump !== null && ($dump['exit_code'] ?? 1) === 0;
        $managedDir = ($install['conf_dir'] ?? '/etc/nginx') . '/' . config('betternginx.managed_dir_name');

        DB::transaction(function () use ($run, $result, $php, $services, $certs, $agentInfo, $status, $install, $analysis, $dump, $dumpOk, $managedDir) {
            $now = now();

            // ---- files
            $seenPaths = [];
            foreach ($result['files'] as $path => $f) {
                $info = $analysis['files'][$path] ?? [];
                $seenPaths[] = $path;
                $file = ConfigurationFile::firstOrNew(['path' => $path]);
                if (! $file->exists) {
                    // anything we find is "discovered", even inside our own dir. Only files we
                    // wrote through a deployment are managed (see ConfigurationEngine)
                    $file->ownership = 'discovered';
                }
                // for files we own, sha256 + content are *our* version (what we last
                // deployed/adopted). discovery must not replace them with whatever is on
                // disk, otherwise an outside edit would quietly become the managed version.
                $ours = in_array($file->ownership, ['managed', 'external']);
                $file->fill([
                    'real_path' => $f['real_path'],
                    'is_symlink' => $f['is_symlink'],
                    'size' => $f['size'],
                    'mtime' => $f['mtime'],
                    'parse_status' => $info['confidence'] ?? 'failed',
                    'parse_errors' => $info['parse_errors'] ?? [],
                    'is_enabled' => $f['loaded'],
                    'exists_on_disk' => true,
                    'disk_sha256' => $f['sha256'],
                    'last_seen_at' => $now,
                ]);
                if (! $ours) {
                    $file->fill([
                        'role' => $this->roleFor($path, $info, $managedDir),
                        'sha256' => $f['sha256'],
                        'content' => $f['content'],
                    ]);
                }
                // a managed file changed behind our back -> external, the drift checker
                // does the same thing on its own schedule
                if ($file->ownership === 'managed' && $file->sha256 && $file->sha256 !== $f['sha256']) {
                    $file->ownership = 'external';
                    $file->external_detected_at = $now;
                }
                $file->save();

                $isManaged = $file->ownership === 'managed';
                $confStatus = match (true) {
                    ($info['confidence'] ?? 'failed') === 'failed' => 'invalid',
                    $isManaged => 'managed',
                    $file->ownership === 'external' => 'external',
                    $file->websites()->where('source', 'imported')->exists() => 'imported',
                    ! $f['loaded'] && ($info['server_blocks'] ?? 0) === 0 && ($info['role'] ?? 'other') === 'other' => 'unknown',
                    default => 'discovered',
                };

                DiscoveredConfiguration::create([
                    'discovery_run_id' => $run->id,
                    'configuration_file_id' => $file->id,
                    'path' => $path,
                    'sha256' => $f['sha256'],
                    'mtime' => $f['mtime'],
                    'server_blocks' => $info['server_blocks'] ?? 0,
                    'domains' => $info['domains'] ?? [],
                    'listen' => $info['listen'] ?? [],
                    'roots' => $info['roots'] ?? [],
                    'ssl' => $info['ssl'] ?? [],
                    'upstream_refs' => $info['upstream_refs'] ?? [],
                    'php_fpm_refs' => $info['php_fpm_refs'] ?? [],
                    'includes' => $info['includes'] ?? [],
                    'log_paths' => $info['log_paths'] ?? [],
                    'confidence' => $info['confidence'] ?? 'failed',
                    'status' => $confStatus,
                    'warnings' => array_values(array_unique([
                        ...($info['warnings'] ?? []),
                        ...array_map(fn ($e) => "line {$e['line']}:{$e['column']} {$e['message']}", $info['parse_errors'] ?? []),
                        ...(! $f['loaded'] ? ['not loaded by nginx'] : []),
                    ])),
                ]);
            }
            // files we knew about that are gone now
            if ($install['found'] ?? false) {
                // managed/external files are checked by the drift detector instead, discovery
                // doesn't necessarily walk e.g. a disabled site
                ConfigurationFile::whereNotIn('path', $seenPaths)->where('role', '!=', 'php_pool')
                    ->whereNotIn('ownership', ['managed', 'external'])
                    ->update(['exists_on_disk' => false]);
            }

            // ---- upstreams found in configs (managed ones are left alone)
            foreach ($analysis['upstreams'] ?? [] as $u) {
                if (! $u['name'] || Upstream::where('name', $u['name'])->where('source', 'managed')->exists()) {
                    continue;
                }
                $up = Upstream::updateOrCreate(['name' => $u['name']], [
                    'source' => 'discovered',
                    'method' => $u['method'],
                    'hash_key' => $u['hash_key'],
                    'keepalive' => $u['keepalive'],
                    'configuration_file_id' => ConfigurationFile::where('path', $u['file'])->value('id'),
                    'settings' => ['line' => $u['line'], 'context' => $u['context']],
                ]);
                $up->servers()->delete();
                foreach ($u['servers'] as $srv) {
                    $up->servers()->create($srv);
                }
            }

            // ---- services
            foreach ($services['units'] ?? [] as $u) {
                $row = Arr::only($u, ['active_state', 'sub_state', 'unit_file_state', 'main_pid', 'exec_start', 'fragment_path']);
                DiscoveredService::create(['discovery_run_id' => $run->id, 'unit' => $u['unit'], 'kind' => $u['kind']] + $row);
                SystemService::updateOrCreate(['unit' => $u['unit']], ['kind' => $u['kind'], 'last_checked_at' => $now] + $row);
            }

            // ---- php
            $phpCounts = $this->persistPhp($php, $now);

            // ---- certificates
            $certCount = $this->persistCertificates($certs);

            // ---- capabilities + install info for the rest of the panel
            $caps = ($install['found'] ?? false) ? CapabilityRegistry::detect($install['build'] ?? [], $analysis['load_modules'] ?? []) : [];
            Setting::put('nginx.install', Arr::except($install, ['build.raw']) + ['running' => $status['running'] ?? false, 'init' => $status['init'] ?? null]);
            Setting::put('nginx.capabilities', $caps);
            Setting::put('agent.info', Arr::only($agentInfo, ['version', 'init', 'systemd', 'managed_dir', 'acme_webroot', 'data_dir', 'roots', 'log_files', 'package_install', 'stub_status_url']));

            $servers = collect($analysis['servers'] ?? []);
            $files = collect($analysis['files'] ?? []);
            $summary = [
                'files' => $files->count(),
                'loaded_files' => $files->where('loaded', true)->count(),
                'server_blocks' => $servers->count(),
                'enabled_server_blocks' => $servers->where('loaded', true)->count(),
                'domains' => $servers->pluck('server_names')->flatten()->reject(fn ($n) => $n === '_' || $n === '')->unique()->count(),
                'upstreams' => count($analysis['upstreams'] ?? []),
                'certificates' => $certCount,
                'php_versions' => $phpCounts['versions'],
                'php_pools' => $phpCounts['pools'],
                'fpm_services' => collect($services['units'] ?? [])->where('kind', 'php-fpm')->count() ?: $phpCounts['fpm'],
                'invalid_files' => $files->where('confidence', 'failed')->count(),
                'partial_files' => $files->where('confidence', 'partial')->count(),
                'unknown_files' => $files->where('loaded', false)->where('server_blocks', 0)->count(),
                'warnings' => count($this->warnings),
            ];

            $runStatus = match (true) {
                ! ($install['found'] ?? false) => 'completed',
                ! $dumpOk => 'failed',
                $summary['invalid_files'] > 0 => 'partial',
                default => 'completed',
            };

            $run->update([
                'status' => $runStatus,
                'nginx_found' => (bool) ($install['found'] ?? false),
                'nginx' => ($install['found'] ?? false) ? [
                    'binary' => $install['binary'],
                    'version' => $install['build']['version'] ?? null,
                    'edition' => $install['build']['edition'] ?? null,
                    'conf_path' => $install['conf_path'],
                    'conf_dir' => $install['conf_dir'],
                    'prefix' => $install['prefix'],
                    'unit' => $install['unit'] ?? null,
                    'running' => $status['running'] ?? false,
                    'modules' => $install['build']['with'] ?? [],
                    'dynamic_modules' => $analysis['load_modules'] ?? [],
                    'built_with' => $install['build']['built_with'] ?? null,
                ] : null,
                'dump_exit_code' => $dump['exit_code'] ?? null,
                'dump_stderr' => $dump['stderr'] ?? null,
                'summary' => $summary,
                'warnings' => $this->warnings,
                'error' => $runStatus === 'failed' ? 'nginx -T failed, the configuration could not be loaded' : null,
                'finished_at' => now(),
            ]);

            // keep the server blocks of the latest run around for the import wizard
            Setting::put('discovery.servers', $servers->values()->all());
        });

        if ($run->status === 'failed') {
            PanelNotification::raise('error', 'Discovery found a broken nginx configuration', $run->dump_stderr, 'discovery', ['run_id' => $run->id]);
        }
    }

    protected function roleFor(string $path, array $info, string $managedDir): string
    {
        if (str_starts_with($path, $managedDir . '/')) {
            return 'site';
        }
        if (str_ends_with($path, '/' . config('betternginx.managed_dir_name') . '.conf')) {
            return 'hook';
        }
        return $info['role'] ?? 'other';
    }

    /**
     * Re-reads PHP from the agent after a pool change, without a full discovery run.
     */
    public function refreshPhp(): array
    {
        $php = $this->agent->call('php.detect', [], 180);
        return $this->persistPhp($php, now());
    }

    protected function persistPhp(array $php, $now): array
    {
        $seen = [];
        $pools = 0;
        $cli = collect($php['cli'] ?? []);

        foreach ($php['fpm'] ?? [] as $fpm) {
            // match the cli of the same branch, if any. they're separate installs and may differ
            $sameCli = $cli->firstWhere('branch', $fpm['branch']);
            $version = PhpVersion::updateOrCreate(['key' => $fpm['binary']], [
                'branch' => $fpm['branch'],
                'version' => $fpm['version'],
                'cli_version' => $sameCli['version'] ?? null,
                'fpm_binary' => $fpm['binary'],
                'cli_binary' => $sameCli['binary'] ?? null,
                'fpm_service' => $fpm['unit'] ?? null,
                'fpm_status' => $fpm['unit_state'] ?? ($this->fpmRunning($fpm) ? 'active' : 'unknown'),
                'fpm_config_file' => $fpm['config_file'] ?: null,
                'ini_path' => $fpm['ini_path'] ?: null,
                'cli_ini_path' => $sameCli['ini_path'] ?? null,
                'conf_dir' => $fpm['config_file'] ? dirname($fpm['config_file']) : null,
                'pool_dirs' => $fpm['pool_dirs'] ?? [],
                'extensions' => $fpm['extensions'] ?? [],
                'fpm_available' => true,
                'present' => true,
                'discovered_at' => $now,
            ]);
            $seen[] = $version->id;
            if ($sameCli) {
                $cli = $cli->reject(fn ($c) => $c['binary'] === $sameCli['binary']);
            }

            // pool files are config files too (role php_pool), so the editor can show them
            $fileIds = [];
            foreach ($fpm['pool_files'] ?? [] as $pf) {
                $cf = ConfigurationFile::firstOrNew(['path' => $pf['path']]);
                if (! $cf->exists) {
                    $cf->ownership = 'discovered';
                }
                $cf->fill([
                    'real_path' => $pf['path'], 'role' => 'php_pool', 'sha256' => $pf['sha256'], 'size' => strlen($pf['content']),
                    'content' => $pf['content'], 'parse_status' => 'full', 'is_enabled' => true, 'exists_on_disk' => true, 'last_seen_at' => $now,
                ])->save();
                $fileIds[$pf['path']] = $cf->id;
            }

            $poolNames = [];
            foreach ($fpm['pools'] ?? [] as $pool) {
                $v = $pool['values'] ?? [];
                $l = $pool['listener'] ?? [];
                $settings = collect($v)->filter(fn ($val, $k) => preg_match('/^(php_admin_value|php_value|php_flag|php_admin_flag|env)\[/', $k))->all();
                $existing = PhpPool::where('php_version_id', $version->id)->where('name', $pool['name'])->first();
                PhpPool::updateOrCreate(['php_version_id' => $version->id, 'name' => $pool['name']], [
                    'configuration_file_id' => $fileIds[$pool['file'] ?? ''] ?? null,
                    'ownership' => $existing?->ownership ?? 'discovered',
                    'config_file' => $pool['file'] ?? null,
                    'user' => $v['user'] ?? null,
                    'group' => $v['group'] ?? null,
                    'listen' => $v['listen'] ?? null,
                    'listen_type' => $l['type'] ?? null,
                    'listen_owner' => $l['owner'] ?? ($v['listen.owner'] ?? null),
                    'listen_group' => $l['group'] ?? ($v['listen.group'] ?? null),
                    'listen_mode' => $l['mode'] ?? ($v['listen.mode'] ?? null),
                    'listener_ok' => $l['exists'] ?? null,
                    'socket_stat' => $l,
                    'pm' => $v['pm'] ?? null,
                    'pm_max_children' => isset($v['pm.max_children']) ? (int) $v['pm.max_children'] : null,
                    'pm_start_servers' => isset($v['pm.start_servers']) ? (int) $v['pm.start_servers'] : null,
                    'pm_min_spare_servers' => isset($v['pm.min_spare_servers']) ? (int) $v['pm.min_spare_servers'] : null,
                    'pm_max_spare_servers' => isset($v['pm.max_spare_servers']) ? (int) $v['pm.max_spare_servers'] : null,
                    'pm_max_requests' => isset($v['pm.max_requests']) ? (int) $v['pm.max_requests'] : null,
                    'pm_process_idle_timeout' => $v['pm.process_idle_timeout'] ?? null,
                    'php_settings' => $settings,
                    'raw' => $v,
                ]);
                $poolNames[] = $pool['name'];
                $pools++;
            }
            // pools removed from the config since last time. managed ones stay so the
            // websites pointing at them show an error instead of silently losing the link
            PhpPool::where('php_version_id', $version->id)->whereNotIn('name', $poolNames)->where('ownership', '!=', 'managed')->delete();

            if (! ($fpm['test_ok'] ?? true)) {
                $this->warn('php_fpm_invalid', "php-fpm -t failed for {$fpm['binary']}: " . ($fpm['test_output'] ?? ''));
            }
        }

        // cli only installs (no fpm of that branch)
        foreach ($cli as $c) {
            $version = PhpVersion::updateOrCreate(['key' => $c['binary']], [
                'branch' => $c['branch'], 'version' => null, 'cli_version' => $c['version'], 'cli_binary' => $c['binary'],
                'cli_ini_path' => $c['ini_path'] ?: null, 'extensions' => $c['extensions'] ?? [], 'fpm_available' => false,
                'present' => true, 'discovered_at' => $now,
            ]);
            $seen[] = $version->id;
        }

        PhpVersion::whereNotIn('id', $seen)->update(['present' => false]);

        return ['versions' => count($seen), 'pools' => $pools, 'fpm' => count($php['fpm'] ?? [])];
    }

    protected function fpmRunning(array $fpm): bool
    {
        foreach ($fpm['pools'] ?? [] as $p) {
            if ($p['listener']['exists'] ?? false) {
                return true;
            }
        }
        return false;
    }

    protected function persistCertificates(array $certs): int
    {
        $count = 0;
        foreach ($certs as $c) {
            $info = $c['info'] ?? null;
            $cert = Certificate::where('cert_path', $c['cert_path'])->first();
            if ($cert && $cert->managed) {
                // our own certs: just refresh what the file says
                if ($info) {
                    $cert->fill($this->certAttributes($info));
                    $cert->refreshStatus();
                    $cert->save();
                }
                $count++;
                continue;
            }
            $name = $cert?->name ?? $this->certName($c);
            $cert ??= new Certificate(['name' => $name, 'source' => 'discovered']);
            $cert->fill([
                'cert_path' => $c['cert_path'],
                'key_path' => $c['key_path'] ?? null,
                'managed' => false,
            ]);
            if ($info) {
                $cert->fill($this->certAttributes($info));
                $cert->last_error = isset($info['key_matches']) && $info['key_matches'] === false ? 'The private key does not match this certificate' : null;
                $cert->refreshStatus();
            } else {
                $cert->status = 'unknown';
                $cert->last_error = $c['error'] ?? null;
            }
            $cert->save();
            $count++;
        }
        return $count;
    }

    protected function certAttributes(array $info): array
    {
        return [
            'domains' => $info['dns_names'] ?: array_filter([$info['common_name'] ?? null]),
            'subject' => $info['subject'] ?? null,
            'issuer' => $info['issuer'] ?? null,
            'serial' => $info['serial'] ?? null,
            'fingerprint_sha256' => $info['fingerprint_sha256'] ?? null,
            'key_type' => $info['key_type'] ?? null,
            'not_before' => isset($info['not_before']) ? Carbon::parse($info['not_before']) : null,
            'not_after' => isset($info['not_after']) ? Carbon::parse($info['not_after']) : null,
        ];
    }

    protected function certName(array $c): string
    {
        $base = $c['name'] ?? null;
        if (! $base) {
            // /etc/ssl/certs/example.com.pem -> example.com
            $base = preg_replace('/\.(pem|crt|cer)$/', '', basename($c['cert_path']));
            if (in_array($base, ['fullchain', 'cert', 'certificate'], true)) {
                $base = basename(dirname($c['cert_path']));
            }
        }
        $base = strtolower(preg_replace('/[^A-Za-z0-9._-]+/', '-', $base)) ?: 'certificate';
        $name = $base;
        $i = 2;
        while (Certificate::where('name', $name)->exists()) {
            $name = $base . '-' . $i++;
        }
        return $name;
    }

    protected function warn(string $type, string $message, ?string $file = null, ?int $line = null): void
    {
        $this->warnings[] = array_filter(['type' => $type, 'message' => $message, 'file' => $file, 'line' => $line], fn ($v) => $v !== null);
    }
}
