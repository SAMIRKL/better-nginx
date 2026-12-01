<?php

namespace App\Http\Controllers\API\REST\V1\Dashboard;

use App\Http\Requests\API\REST\V1\Dashboard\Monitoring\APIDashboardMonitoringSeriesRequest;
use App\Http\Requests\API\REST\V1\Dashboard\Monitoring\APIDashboardMonitoringSettingsUpdateRequest;
use App\Services\Audit\Audit;
use App\Models\Setting;
use App\Services\Monitoring\MetricSeries;
use App\Services\Monitoring\StatusEndpoint;
use Illuminate\Http\Response;
use Negartarh\APIWrapper\Facades\APIResponse;

class MonitoringController
{
    /**
     * Several series at once: ?metrics[]=cpu.usage&metrics[]=mem.used_percent&range=24h
     */
    public function series(APIDashboardMonitoringSeriesRequest $request, MetricSeries $series): Response
    {
        $data = $request->validated();
        $out = [];
        foreach ($data['metrics'] as $metric) {
            $out[$metric] = $series->get($metric, $data['range']);
        }
        return APIResponse::ok([
            'series' => $out,
            'range' => $data['range'],
            'availability' => Setting::get('monitoring.availability'),
            'retention_days' => (int) Setting::get('monitoring.retention_days'),
        ]);
    }

    public function status(StatusEndpoint $endpoint): Response
    {
        return APIResponse::ok([
            'availability' => Setting::get('monitoring.availability'),
            'retention_days' => (int) Setting::get('monitoring.retention_days'),
            'status_endpoint' => $endpoint->describe(),
            // honest list of what nginx open source doesn't give us
            'not_available' => [
                'response_time' => 'Nginx doesn\'t measure response times by itself. It needs $request_time / $upstream_response_time in the access log format, which Better Nginx doesn\'t parse yet.',
                'php_active_idle' => 'Worker counts come from the process list. Active and idle workers need pm.status_path on each pool.',
            ],
        ]);
    }

    public function updateSettings(APIDashboardMonitoringSettingsUpdateRequest $request): Response
    {
        $data = $request->validated();
        Setting::put('monitoring.retention_days', $data['retention_days']);
        Audit::record('monitoring.settings', null, $data);
        return APIResponse::ok(['retention_days' => $data['retention_days']]);
    }

    /**
     * Write the local stub_status server block when nginx has none at the agent's URL.
     */
    public function enableStatusEndpoint(StatusEndpoint $endpoint): Response
    {
        $deployment = $endpoint->enable();
        if ($deployment->status !== 'succeeded') {
            return bn_error_response(422, ['deployment_id' => $deployment->id, 'status' => $deployment->status],
                $deployment->test_output ?: ($deployment->diagnostics['errors'][0] ?? 'Nginx refused the change'));
        }
        return APIResponse::ok(['deployment_id' => $deployment->id, 'status_endpoint' => $endpoint->describe()]);
    }
}
