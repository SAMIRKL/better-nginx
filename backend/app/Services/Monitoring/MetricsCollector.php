<?php

namespace App\Services\Monitoring;

use App\Models\MonitoringMetric;
use App\Models\PanelNotification;
use App\Models\Setting;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use Illuminate\Support\Carbon;

/**
 * One sample per run (the scheduler runs it every minute). Everything stored here
 * was read from the server: when a source isn't there, nothing is written for it
 * and the reason is kept in monitoring.availability for the UI.
 *
 * Counters (network bytes, nginx requests, error log offsets) are turned into
 * rates against the previous run, kept in monitoring.state.
 */
class MetricsCollector
{
    // what we store; anything else is refused by the api
    const METRICS = [
        'cpu.usage', 'cpu.load1', 'mem.used_percent', 'mem.used', 'swap.used', 'disk.used_percent',
        'net.rx_rate', 'net.tx_rate', 'nginx.active', 'nginx.reading', 'nginx.writing', 'nginx.waiting', 'nginx.rps',
        'php.workers', 'php.memory', 'nginx.error_lines',
    ];

    const DISK_WARN_PERCENT = 90;

    // pseudo / container filesystems say nothing about free space for the sites
    const SKIP_FS = ['tmpfs', 'devtmpfs', 'overlay', 'squashfs', 'proc', 'sysfs', 'cgroup', 'cgroup2', 'nsfs'];

    public function __construct(protected AgentClient $agent)
    {
    }

    public function collect(?Carbon $at = null): array
    {
        $at ??= now();
        $state = Setting::get('monitoring.state') ?? [];
        $dt = isset($state['time']) ? max(1, $at->getTimestamp() - $state['time']) : null;
        $rows = [];
        $availability = [];
        $put = function (string $metric, float|int $value, ?string $label = null) use (&$rows, $at) {
            $rows[] = ['metric' => $metric, 'label' => $label, 'value' => $value, 'recorded_at' => $at];
        };

        // ---- system
        try {
            $m = $this->agent->call('system.metrics');
            PanelNotification::clear('agent-down');
            $availability['system'] = ['available' => true];
            if (isset($m['cpu']['usage_percent'])) {
                $put('cpu.usage', $m['cpu']['usage_percent']);
            }
            $put('cpu.load1', $m['cpu']['load1'] ?? 0);
            if (($m['memory']['total'] ?? 0) > 0) {
                $put('mem.used', $m['memory']['used']);
                $put('mem.used_percent', round($m['memory']['used'] / $m['memory']['total'] * 100, 2));
                $put('swap.used', $m['memory']['swap_used'] ?? 0);
            }
            $seen = [];
            // a device mounted several times (bind mounts) counts once, under its shortest mount
            $disks = $m['disks'] ?? [];
            usort($disks, fn ($a, $b) => strlen($a['mount']) <=> strlen($b['mount']));
            foreach ($disks as $d) {
                if (($d['total'] ?? 0) <= 0 || in_array($d['fs_type'] ?? '', self::SKIP_FS, true) || isset($seen[$d['device']])) {
                    continue;
                }
                $seen[$d['device']] = true;
                $pct = round($d['used'] / $d['total'] * 100, 2);
                $put('disk.used_percent', $pct, $d['mount']);
                if ($pct >= self::DISK_WARN_PERCENT) {
                    PanelNotification::raiseOnce('disk-' . $d['mount'], 'warning', "Disk {$d['mount']} is {$pct}% full",
                        'Logs, backups and uploads stop being written when it is full.', 'monitoring', ['mount' => $d['mount']]);
                } elseif ($pct < self::DISK_WARN_PERCENT - 5) {
                    PanelNotification::clear('disk-' . $d['mount']);
                }
            }
            $net = [];
            foreach ($m['network'] ?? [] as $if) {
                if ($if['name'] === 'lo') {
                    continue;
                }
                $net[$if['name']] = [$if['rx_bytes'], $if['tx_bytes']];
                $prev = $state['net'][$if['name']] ?? null;
                // a counter that went down = interface reset, no rate this time
                if ($dt && $prev && $if['rx_bytes'] >= $prev[0] && $if['tx_bytes'] >= $prev[1]) {
                    $put('net.rx_rate', round(($if['rx_bytes'] - $prev[0]) / $dt, 2), $if['name']);
                    $put('net.tx_rate', round(($if['tx_bytes'] - $prev[1]) / $dt, 2), $if['name']);
                }
            }
            $state['net'] = $net;
        } catch (AgentException $e) {
            $availability['system'] = ['available' => false, 'reason' => $e->getMessage()];
            PanelNotification::raiseOnce('agent-down', 'error', 'The Better Nginx agent is not answering', $e->getMessage(), 'monitoring', [], 6);
            // nothing else can be read either
            $this->finish($rows, $state, $availability, $at);
            return ['rows' => 0, 'availability' => $availability];
        }

        // ---- nginx
        try {
            $status = $this->agent->call('nginx.status', [], 5);
            if (($status['install']['found'] ?? false) && ! ($status['running'] ?? false)) {
                PanelNotification::raiseOnce('nginx-down', 'critical', 'Nginx is not running', 'No website on this server is being served.', 'monitoring', [], 1);
            } elseif ($status['running'] ?? false) {
                PanelNotification::clear('nginx-down');
            }
            $stub = $this->agent->call('nginx.stub_status', [], 5);
            if ($stub['available'] ?? false) {
                $availability['stub_status'] = ['available' => true];
                foreach (['active', 'reading', 'writing', 'waiting'] as $k) {
                    $put("nginx.{$k}", $stub[$k]);
                }
                $prev = $state['requests'] ?? null;
                // a restart resets the counter
                if ($dt && $prev !== null && $stub['requests'] >= $prev) {
                    $put('nginx.rps', round(($stub['requests'] - $prev) / $dt, 3));
                }
                $state['requests'] = $stub['requests'];
            } else {
                $availability['stub_status'] = ['available' => false, 'reason' => $stub['reason'] ?? 'stub_status is not answering'];
                unset($state['requests']);
            }
        } catch (AgentException $e) {
            $availability['stub_status'] = ['available' => false, 'reason' => $e->getMessage()];
        }

        // ---- php-fpm (process counts from /proc; active/idle would need pm.status_path)
        try {
            $masters = $this->agent->call('php.processes');
            $pools = [];
            foreach ($masters as $master) {
                foreach ($master['pools'] ?? [] as $pool => $n) {
                    $pools[$pool] = ($pools[$pool] ?? 0) + $n;
                }
                $put('php.memory', $master['rss_bytes'] ?? 0, basename(dirname((string) ($master['config'] ?? ''), 2)) ?: (string) $master['pid']);
            }
            foreach ($pools as $pool => $n) {
                $put('php.workers', $n, $pool);
            }
            $availability['php'] = $masters ? ['available' => true] : ['available' => false, 'reason' => 'No PHP-FPM master process is running'];
        } catch (AgentException $e) {
            $availability['php'] = ['available' => false, 'reason' => $e->getMessage()];
        }

        // ---- new lines at error level or worse in the nginx error logs
        try {
            $state['logs'] = $this->errorLines($state['logs'] ?? [], $put);
            $availability['error_logs'] = ['available' => true];
        } catch (AgentException $e) {
            $availability['error_logs'] = ['available' => false, 'reason' => $e->getMessage()];
        }

        $this->finish($rows, $state, $availability, $at);
        return ['rows' => count($rows), 'availability' => $availability];
    }

    public function prune(): int
    {
        $days = max(1, (int) Setting::get('monitoring.retention_days'));
        return MonitoringMetric::where('recorded_at', '<', now()->subDays($days))->delete();
    }

    /**
     * Follows every live *error.log from the offset of the last run. The first run
     * only remembers where the files end, it doesn't count their history.
     */
    protected function errorLines(array $offsets, \Closure $put): array
    {
        $list = $this->agent->call('log.list');
        $next = [];
        $count = 0;
        foreach ($list['files'] ?? [] as $f) {
            if (! str_ends_with($f['name'], 'error.log') || $f['compressed'] || $f['rotated']) {
                continue;
            }
            $path = $f['path'];
            if (! isset($offsets[$path])) {
                $next[$path] = $f['size'];
                continue;
            }
            if ($f['size'] === $offsets[$path]) {
                $next[$path] = $offsets[$path];
                continue;
            }
            $read = $this->agent->call('log.read', ['path' => $path, 'mode' => 'follow', 'after' => $offsets[$path], 'lines' => 5000]);
            foreach ($read['lines'] ?? [] as $line) {
                if (preg_match('/\[(error|crit|alert|emerg)\]/', $line['text'])) {
                    $count++;
                }
            }
            $next[$path] = $read['end_offset'] ?? $f['size'];
        }
        $put('nginx.error_lines', $count);
        return $next;
    }

    protected function finish(array $rows, array $state, array $availability, Carbon $at): void
    {
        if ($rows) {
            MonitoringMetric::insert($rows);
        }
        $state['time'] = $at->getTimestamp();
        Setting::put('monitoring.state', $state);
        Setting::put('monitoring.availability', $availability + ['checked_at' => $at->toIso8601String()]);
    }
}
