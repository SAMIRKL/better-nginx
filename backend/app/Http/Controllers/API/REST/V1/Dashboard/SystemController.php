<?php

namespace App\Http\Controllers\API\REST\V1\Dashboard;

use App\Models\DiscoveryRun;
use App\Models\PanelNotification;
use App\Models\Setting;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use Illuminate\Http\Response;
use Negartarh\APIWrapper\Facades\APIResponse;

class SystemController
{
    public function __construct(protected AgentClient $agent)
    {
    }

    /**
     * Small status for the shell (polled every 30s). Never fails because the agent is down,
     * that's exactly what it has to report.
     */
    public function health(): Response
    {
        $agent = ['available' => false, 'error' => null, 'version' => null];
        $nginx = ['installed' => false, 'version' => null, 'edition' => null, 'status' => null];

        try {
            $ping = $this->agent->call('ping', [], 3);
            $agent = ['available' => true, 'error' => null, 'version' => $ping['version'] ?? null];
            $status = $this->agent->call('nginx.status', [], 5);
            $install = $status['install'] ?? [];
            $nginx = [
                'installed' => (bool) ($install['found'] ?? false),
                'version' => $install['build']['version'] ?? null,
                'edition' => $install['build']['edition'] ?? null,
                'status' => ($install['found'] ?? false) ? (($status['running'] ?? false) ? 'running' : 'stopped') : null,
            ];
        } catch (AgentException $e) {
            $agent['error'] = $e->getMessage();
            // show what we knew last time, flagged as not live
            $known = Setting::get('nginx.install');
            if ($known) {
                $nginx = ['installed' => (bool) ($known['found'] ?? false), 'version' => $known['build']['version'] ?? null, 'edition' => $known['build']['edition'] ?? null, 'status' => 'unknown'];
            }
        }

        $last = DiscoveryRun::latest('id')->first();

        return APIResponse::ok([
            'agent' => $agent,
            'nginx' => $nginx,
            'discovery' => ['last_run_at' => $last?->finished_at ?? $last?->started_at, 'status' => $last?->status],
            'version' => config('betternginx.version'),
            'unread_notifications' => PanelNotification::whereNull('read_at')->count(),
        ]);
    }

    /**
     * Host details + live counters.
     */
    public function info(): Response
    {
        return APIResponse::ok([
            'system' => $this->agent->call('system.info'),
            'metrics' => $this->agent->call('system.metrics'),
            'agent' => Setting::get('agent.info'),
            'nginx' => Setting::get('nginx.install'),
            'capabilities' => Setting::get('nginx.capabilities', []),
        ]);
    }

    public function ports(): Response
    {
        return APIResponse::ok($this->agent->call('system.ports'));
    }
}
