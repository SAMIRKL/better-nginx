<?php

namespace App\Http\Controllers\API\REST\V1\Dashboard;

use App\Http\Controllers\Controller;
use App\Http\Requests\API\REST\V1\Dashboard\Security\APIDashboardWebsiteSecurityUpdateRequest;
use App\Http\Resources\API\REST\V1\Website\APIWebsiteIndexResource;
use App\Models\Setting;
use App\Models\Website;
use App\Services\Audit\Audit;
use App\Services\Config\ChangeSet;
use App\Services\Config\DeploymentService;
use App\Services\Config\ManagedLayout;
use App\Services\Config\TemplateException;
use App\Services\Security\SecurityAudit;
use App\Services\Security\SiteSecurity;
use App\Services\Websites\WebsiteException;
use App\Services\Websites\WebsiteManager;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Negartarh\APIWrapper\Facades\APIResponse;

class SecurityController extends Controller
{
    public function __construct(protected WebsiteManager $manager)
    {
    }

    /**
     * The security tab of a website. Password hashes never leave the server.
     */
    public function show(Website $website): Response
    {
        $caps = Setting::get('nginx.capabilities') ?? [];
        return APIResponse::ok([
            'settings' => SiteSecurity::publicView($website),
            'editable' => $website->isManaged() && $website->type !== 'custom',
            'ssl' => $website->certificate_id !== null,
            'auth_file' => SiteSecurity::authFilePath($website),
            'capabilities' => collect(['auth_basic', 'limit_req', 'limit_conn', 'access', 'geo', 'map'])
                ->mapWithKeys(fn ($c) => [$c => $caps[$c] ?? 'unknown']),
        ]);
    }

    public function update(APIDashboardWebsiteSecurityUpdateRequest $request, Website $website): Response
    {
        try {
            $result = $this->manager->updateSecurity($website, SiteSecurity::fromInput($website, $request->validated()));
        } catch (WebsiteException|TemplateException $e) {
            return bn_error_response(422, [], $e->getMessage());
        }
        $deployment = $result['deployment'];
        if (! $result['operation']) {
            return bn_error_response(422, ['status' => $deployment->status, 'errors' => $deployment->diagnostics['errors'] ?? []], $deployment->diagnostics['errors'][0] ?? 'The change was rejected');
        }
        return APIResponse::accepted([
            'website' => new APIWebsiteIndexResource($result['website']->load(['domains', 'certificate', 'phpVersion', 'upstream', 'file'])),
            'deployment_id' => $deployment->id,
            'operation_id' => $result['operation']->id,
        ]);
    }

    public function audit(SecurityAudit $audit): Response
    {
        return APIResponse::ok($audit->run());
    }

    public function settings(SecurityAudit $audit): Response
    {
        $tokens = $audit->serverTokens();
        return APIResponse::ok([
            'server_tokens_off' => (bool) Setting::get('security.server_tokens_off'),
            'server_tokens_set_in' => $tokens['set_in'],
        ]);
    }

    /**
     * Server wide switches that live in the common file. Deployed right away (it's
     * one small file), and the setting goes back if nginx refuses it.
     */
    public function updateSettings(Request $request, DeploymentService $deployments, ManagedLayout $layout): Response
    {
        $data = $request->validate(['server_tokens_off' => ['required', 'boolean']]);
        $before = (bool) Setting::get('security.server_tokens_off');
        if ($before === (bool) $data['server_tokens_off']) {
            return APIResponse::ok(['server_tokens_off' => $before, 'deployment_id' => null]);
        }

        Setting::put('security.server_tokens_off', (bool) $data['server_tokens_off']);
        try {
            $changes = new ChangeSet();
            $this->manager->rebuildCommon($changes);
            $integration = $layout->integration();
            if (! $layout->ensureHook($changes, $integration)) {
                throw new WebsiteException($integration['reason'] ?? 'Nginx has no include where managed config can be plugged in.');
            }
            $deployment = $deployments->deploy($changes, 'security', $data['server_tokens_off'] ? 'Hide the nginx version' : 'Show the nginx version again');
        } catch (\Throwable $e) {
            Setting::put('security.server_tokens_off', $before);
            return bn_error_response(422, [], $e->getMessage());
        }
        if ($deployment->status !== 'succeeded') {
            Setting::put('security.server_tokens_off', $before);
            return bn_error_response(422, ['deployment_id' => $deployment->id, 'status' => $deployment->status, 'errors' => $deployment->diagnostics['errors'] ?? []],
                $deployment->test_output ?: ($deployment->diagnostics['errors'][0] ?? 'Nginx refused the change'));
        }
        Audit::record('security.settings', null, ['server_tokens_off' => (bool) $data['server_tokens_off'], 'deployment_id' => $deployment->id]);
        return APIResponse::ok(['server_tokens_off' => (bool) $data['server_tokens_off'], 'deployment_id' => $deployment->id]);
    }
}
