<?php

namespace App\Http\Controllers\API\REST\V1\Dashboard;

use App\Models\Setting;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Audit\Audit;
use Illuminate\Http\Response;
use Negartarh\APIWrapper\Facades\APIResponse;

class NginxController
{
    public function __construct(protected AgentClient $agent)
    {
    }

    public function status(): Response
    {
        $status = $this->agent->call('nginx.status');
        // the raw -V text is long and the parsed fields are all there anyway
        unset($status['install']['build']['raw']);
        $status['capabilities'] = Setting::get('nginx.capabilities', []);
        return APIResponse::ok($status);
    }

    public function test(): Response
    {
        $result = $this->agent->call('nginx.test');
        Audit::record('nginx.test', null, [], $result['ok'] ? 'success' : 'failure');
        if (! $result['ok']) {
            return APIResponse::unprocessableEntity(['code' => 'config_test_failed', 'details' => ['output' => $result['output']]], 'nginx -t failed');
        }
        return APIResponse::ok($result);
    }

    /**
     * start / stop / reload / restart. The agent runs nginx -t first for everything
     * except stop and refuses on a broken config.
     */
    public function control(string $action): Response
    {
        if (! in_array($action, ['start', 'stop', 'reload', 'restart'], true)) {
            return APIResponse::notFound('Unknown action');
        }
        try {
            $result = $this->agent->call('nginx.control', ['action' => $action], 150);
        } catch (AgentException $e) {
            Audit::record('nginx.' . $action, null, ['code' => $e->errorCode, 'message' => $e->getMessage()], 'failure');
            throw $e;
        }
        Audit::record('nginx.' . $action, null, ['method' => $result['method'] ?? null, 'warnings' => $result['warnings'] ?? []]);
        return APIResponse::ok($result + ['status' => ($result['running'] ?? false) ? 'running' : 'stopped']);
    }
}
