<?php

namespace App\Http\Controllers\API\REST\V1\Dashboard;

use App\Models\Website;
use App\Services\Websites\ImportedSiteEditor;
use Illuminate\Http\Response;
use Negartarh\APIWrapper\Facades\APIResponse;
use App\Http\Requests\API\REST\V1\Dashboard\Website\APIDashboardWebsiteConfigRequest;

/**
 * Configuration tab of an imported website: its server block(s), edited in place.
 */
class WebsiteConfigController
{
    public function __construct(protected ImportedSiteEditor $editor)
    {
    }

    public function show(Website $website): Response
    {
        return APIResponse::ok($this->editor->show($website));
    }

    public function preview(APIDashboardWebsiteConfigRequest $request, Website $website): Response
    {
        return APIResponse::ok($this->editor->preview($website, $request->validated()));
    }

    public function test(APIDashboardWebsiteConfigRequest $request, Website $website): Response
    {
        return APIResponse::ok($this->editor->test($website, $request->validated()));
    }

    public function update(APIDashboardWebsiteConfigRequest $request, Website $website): Response
    {
        $result = $this->editor->save($website, $request->validated());
        $deployment = $result['deployment'];
        $payload = ['deployment_id' => $deployment->id, 'operation_id' => $result['operation']?->id];
        if (! $result['operation']) {
            // refused before anything was written (conflict, validation)
            return bn_error_response(422, [...$payload, 'status' => $deployment->status, 'errors' => $deployment->diagnostics['errors'] ?? []], $deployment->diagnostics['errors'][0] ?? 'The change was rejected');
        }
        return APIResponse::accepted($payload);
    }
}
