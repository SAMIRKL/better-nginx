<?php

namespace App\Http\Controllers\API\REST\V1\Dashboard;

use App\Models\Certificate;
use App\Models\MonitoringMetric;
use App\Models\PanelNotification;
use App\Models\PhpVersion;
use App\Models\Setting;
use App\Models\Website;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Monitoring\MetricsCollector;
use App\Services\System\ServiceManager;
use Illuminate\Http\Response;
use Negartarh\APIWrapper\Facades\APIResponse;

/**
 * One call for the dashboard. Every block is read live (or from the last stored
 * sample for rates) and fails on its own: a block that can't be read comes back
 * as {available: false, reason}, never with made-up numbers.
 */
class DashboardController
{
    public function __construct(protected AgentClient $agent)
    {
    }

    public function index(ServiceManager $services): Response
    {
        return APIResponse::ok([
            'nginx' => $this->block(fn () => $this->nginx()),
            'system' => $this->block(fn () => $this->system()),
            'websites' => $this->websites(),
            'certificates' => $this->certificates(),
            'php' => $this->block(fn () => $this->php()),
            'services' => $this->block(fn () => $this->services($services)),
            'errors' => $this->block(fn () => $this->recentErrors()),
            'notifications' => [
                'unread' => PanelNotification::whereNull('read_at')->count(),
                'recent' => PanelNotification::whereNull('read_at')->latest('id')->limit(5)->get(['id', 'level', 'title', 'category', 'created_at']),
            ],
            'monitoring' => Setting::get('monitoring.availability'),
            'at' => now()->toIso8601String(),
        ]);
    }

    protected function block(\Closure $fn): array
    {
        try {
            return ['available' => true] + $fn();
        } catch (AgentException $e) {
            return ['available' => false, 'reason' => $e->getMessage()];
        }
    }

    protected function nginx(): array
    {
        $status = $this->agent->call('nginx.status', [], 5);
        $install = $status['install'] ?? [];
        $stub = $this->agent->call('nginx.stub_status', [], 5);
        $rps = $this->latest('nginx.rps');

        return [
            'installed' => (bool) ($install['found'] ?? false),
            'running' => (bool) ($status['running'] ?? false),
            'version' => $install['build']['version'] ?? null,
            'edition' => $install['build']['edition'] ?? null,
            'stub_status' => ($stub['available'] ?? false)
                ? ['available' => true, 'active' => $stub['active'], 'reading' => $stub['reading'], 'writing' => $stub['writing'], 'waiting' => $stub['waiting'], 'requests' => $stub['requests'], 'accepts' => $stub['accepts'], 'handled' => $stub['handled']]
                : ['available' => false, 'reason' => $stub['reason'] ?? null],
            // rates need two samples, they come from the collector
            'rps' => $rps ? ['value' => $rps->value, 'at' => $rps->recorded_at->toIso8601String()] : null,
        ];
    }

    protected function system(): array
    {
        $m = $this->agent->call('system.metrics');
        $rx = $this->latestByLabel('net.rx_rate');
        $tx = $this->latestByLabel('net.tx_rate');
        return [
            'cpu' => $m['cpu'],
            'memory' => $m['memory'],
            'uptime_seconds' => $m['uptime_seconds'] ?? null,
            'disks' => collect($m['disks'] ?? [])
                ->reject(fn ($d) => ($d['total'] ?? 0) <= 0 || in_array($d['fs_type'] ?? '', MetricsCollector::SKIP_FS, true))
                ->sortBy(fn ($d) => strlen($d['mount']))->unique('device')->values()->all(),
            'network' => $rx ? [
                'rx_rate' => array_sum($rx), 'tx_rate' => array_sum($tx),
                'interfaces' => array_keys($rx),
            ] : null,
        ];
    }

    protected function websites(): array
    {
        $byStatus = Website::selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status');
        return [
            'total' => (int) $byStatus->sum(),
            'enabled' => (int) ($byStatus['enabled'] ?? 0),
            'disabled' => (int) ($byStatus['disabled'] ?? 0),
            'error' => (int) ($byStatus['error'] ?? 0),
            'managed' => Website::where('source', 'managed')->count(),
        ];
    }

    protected function certificates(): array
    {
        $soon = Certificate::whereNotNull('not_after')->where('not_after', '<=', now()->addDays(30))->orderBy('not_after')
            ->limit(8)->get(['id', 'name', 'domains', 'not_after', 'status', 'auto_renew']);
        return [
            'total' => Certificate::count(),
            'expired' => Certificate::whereNotNull('not_after')->where('not_after', '<', now())->count(),
            'expiring_soon' => $soon->map(fn ($c) => [
                'id' => $c->id, 'name' => $c->name, 'domains' => $c->domains, 'days_left' => $c->days_left,
                'not_after' => $c->not_after->toIso8601String(), 'auto_renew' => (bool) $c->auto_renew,
            ])->all(),
        ];
    }

    protected function php(): array
    {
        $masters = $this->agent->call('php.processes');
        $workers = [];
        foreach ($masters as $m) {
            $workers[$m['config'] ?? ''] = array_sum($m['pools'] ?? []);
        }
        return ['versions' => PhpVersion::where('present', true)->orderByDesc('branch')->get()->map(fn ($v) => [
            'id' => $v->id, 'branch' => $v->branch, 'version' => $v->version, 'fpm_service' => $v->fpm_service,
            'fpm_status' => $v->fpm_status,
            'running' => isset($workers[$v->fpm_config_file]),
            'workers' => $workers[$v->fpm_config_file] ?? 0,
            'pools' => $v->pools()->count(),
        ])->all()];
    }

    protected function services(ServiceManager $services): array
    {
        $list = $services->list();
        if (! $list['available']) {
            return ['init' => $list['init'], 'systemd' => false, 'units' => []];
        }
        return ['init' => $list['init'], 'systemd' => true, 'units' => collect($list['units'])
            ->map(fn ($u) => ['unit' => $u['unit'], 'kind' => $u['kind'], 'active_state' => $u['active_state'], 'sub_state' => $u['sub_state']])
            ->all()];
    }

    /**
     * Last lines at [error] or worse from the live nginx error logs.
     */
    protected function recentErrors(): array
    {
        $files = collect($this->agent->call('log.list')['files'] ?? [])
            ->filter(fn ($f) => str_ends_with($f['name'], 'error.log') && ! $f['rotated'] && ! $f['compressed'] && $f['size'] > 0)
            ->sortByDesc('mtime')->take(10);
        $lines = [];
        foreach ($files as $f) {
            $read = $this->agent->call('log.read', ['path' => $f['path'], 'mode' => 'tail', 'lines' => 30]);
            foreach ($read['lines'] ?? [] as $l) {
                if (preg_match('/^(\d{4}\/\d{2}\/\d{2} \d{2}:\d{2}:\d{2}) \[(error|crit|alert|emerg)\]/', $l['text'], $m)) {
                    $lines[] = ['path' => $f['path'], 'time' => $m[1], 'level' => $m[2], 'text' => mb_strimwidth($l['text'], 0, 400, '…')];
                }
            }
        }
        usort($lines, fn ($a, $b) => strcmp($b['time'], $a['time']));
        return ['lines' => array_slice($lines, 0, 10), 'files_checked' => $files->count()];
    }

    protected function latest(string $metric): ?MonitoringMetric
    {
        // older than 5 minutes = the collector isn't running, don't present it as current
        return MonitoringMetric::where('metric', $metric)->where('recorded_at', '>=', now()->subMinutes(5))->latest('recorded_at')->first();
    }

    protected function latestByLabel(string $metric): array
    {
        $last = $this->latest($metric);
        if (! $last) {
            return [];
        }
        return MonitoringMetric::where('metric', $metric)->where('recorded_at', $last->recorded_at)->pluck('value', 'label')->all();
    }
}
