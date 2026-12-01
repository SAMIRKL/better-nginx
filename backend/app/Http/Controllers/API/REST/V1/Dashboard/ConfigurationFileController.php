<?php

namespace App\Http\Controllers\API\REST\V1\Dashboard;

use App\Http\Requests\API\REST\V1\Dashboard\ConfigurationFile\APIDashboardConfigurationFileRestoreRequest;
use App\Http\Requests\API\REST\V1\Dashboard\ConfigurationFile\APIDashboardConfigurationFileUpdateRequest;
use App\Http\Requests\API\REST\V1\Dashboard\ConfigurationFile\APIDashboardConfigurationFileValidateRequest;
use App\Http\Requests\API\REST\V1\Dashboard\ConfigurationFile\APIDashboardConfigurationSnippetStoreRequest;
use App\Models\Deployment;
use App\Services\Config\ConfigEditor;
use App\Services\Security\SiteSecurity;
use App\Models\ConfigurationFile;
use App\Services\Agent\AgentClient;
use App\Services\Config\ConfigAdopter;
use App\Services\Config\DeploymentService;
use App\Services\Config\DriftDetector;
use App\Services\Config\LineDiff;
use App\Services\Config\ManagedLayout;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Negartarh\APIWrapper\Facades\APIResponse;
use App\Http\Resources\API\REST\V1\ConfigurationFile\APIConfigurationFileShowResource;
use App\Http\Resources\API\REST\V1\ConfigurationFile\APIConfigurationFileIndexResource;
use App\Http\Requests\API\REST\V1\Dashboard\ConfigurationFile\APIDashboardConfigurationFileOverwriteRequest;

class ConfigurationFileController
{
    /**
     * Display a listing of the resource.
     */
    public function index(Request $request): Response
    {
        $files = ConfigurationFile::query()
            ->when($request->filled('role'), fn ($q) => $q->where('role', $request->input('role')))
            ->when($request->filled('ownership'), fn ($q) => $q->where('ownership', $request->input('ownership')))
            ->when($request->filled('search'), fn ($q) => $q->where('path', 'like', '%' . $request->input('search') . '%'))
            ->when($request->has('enabled'), fn ($q) => $q->where('is_enabled', $request->boolean('enabled')))
            ->orderBy('path')
            ->paginate($request->input('per_page', 50))
            ->withQueryString();
        $files->getCollection()->transform(fn ($file) => new APIConfigurationFileIndexResource($file));
        return APIResponse::ok($files);
    }

    /**
     * Display the specified resource.
     */
    public function show(ConfigurationFile $configurationFile): Response
    {
        $configurationFile->load('websites');
        return APIResponse::ok(new APIConfigurationFileShowResource($configurationFile));
    }

    /**
     * Managed version vs what is on disk right now (for external files).
     */
    public function diff(ConfigurationFile $configurationFile, AgentClient $agent): Response
    {
        $disk = $agent->call('file.read', ['path' => $configurationFile->path]);
        $diskContent = ($disk['exists'] ?? false) ? ($disk['content'] ?? '') : null;
        $ours = $configurationFile->content;
        return APIResponse::ok([
            'path' => $configurationFile->path,
            'ownership' => $configurationFile->ownership,
            'managed_sha256' => $configurationFile->sha256,
            'disk_sha256' => $disk['sha256'] ?? null,
            'exists_on_disk' => (bool) ($disk['exists'] ?? false),
            'identical' => $diskContent !== null && $ours !== null && hash('sha256', $diskContent) === hash('sha256', $ours),
            'stats' => LineDiff::stats($ours, $diskContent),
            'hunks' => LineDiff::hunks(SiteSecurity::redact($ours, $configurationFile->path), SiteSecurity::redact($diskContent, $configurationFile->path)),
        ]);
    }

    /**
     * discovered -> managed. Only takes a snapshot, the file is not touched.
     */
    public function adopt(ConfigurationFile $configurationFile, ConfigAdopter $adopter): Response
    {
        try {
            $file = $adopter->adopt($configurationFile);
        } catch (\DomainException $e) {
            return bn_error_response(422, [], $e->getMessage());
        }
        return APIResponse::ok(new APIConfigurationFileShowResource($file->load('websites')));
    }

    /**
     * external -> managed, keeping the version on disk.
     */
    public function accept(ConfigurationFile $configurationFile, ConfigAdopter $adopter): Response
    {
        try {
            $file = $adopter->accept($configurationFile);
        } catch (\DomainException $e) {
            return bn_error_response(422, [], $e->getMessage());
        }
        return APIResponse::ok(new APIConfigurationFileShowResource($file->load('websites')));
    }

    /**
     * external -> put our managed version back (through the deployment pipeline).
     */
    public function overwrite(APIDashboardConfigurationFileOverwriteRequest $request, ConfigurationFile $configurationFile, ConfigAdopter $adopter, DeploymentService $service): Response
    {
        try {
            $deployment = $adopter->overwrite($configurationFile);
        } catch (\DomainException $e) {
            return bn_error_response(422, [], $e->getMessage());
        }
        if ($deployment->status !== 'pending') {
            return bn_error_response(422, [
                'deployment_id' => $deployment->id,
                'status' => $deployment->status,
                'errors' => $deployment->diagnostics['errors'] ?? [],
            ], $deployment->diagnostics['errors'][0] ?? 'Overwrite is not possible');
        }
        $op = $service->dispatch($deployment);
        return APIResponse::accepted(['operation_id' => $op->id, 'deployment_id' => $deployment->id, 'status' => $op->status]);
    }

    /**
     * Parser errors only, cheap enough to run while typing.
     */
    public function checkEdit(APIDashboardConfigurationFileValidateRequest $request, ConfigurationFile $configurationFile, ConfigEditor $editor): Response
    {
        return APIResponse::ok($editor->validate($configurationFile, (string) $request->input('content'), false));
    }

    /**
     * Parser errors, and with test=1 a real nginx -t / php-fpm -t of the edit.
     */
    public function validateEdit(APIDashboardConfigurationFileValidateRequest $request, ConfigurationFile $configurationFile, ConfigEditor $editor): Response
    {
        return APIResponse::ok($editor->validate($configurationFile, (string) $request->input('content'), $request->boolean('test')));
    }

    /**
     * Save an edit from the editor (deployed like everything else).
     */
    public function update(APIDashboardConfigurationFileUpdateRequest $request, ConfigurationFile $configurationFile, ConfigEditor $editor, DeploymentService $service): Response
    {
        $deployment = $editor->save($configurationFile, (string) $request->input('content'), $request->input('base_sha256'), $request->input('summary'));
        return $this->dispatched($deployment, $service);
    }

    public function history(ConfigurationFile $configurationFile, ConfigEditor $editor): Response
    {
        return APIResponse::ok($editor->history($configurationFile));
    }

    public function version(ConfigurationFile $configurationFile, int $version, ConfigEditor $editor): Response
    {
        $v = $editor->version($configurationFile, $version);
        return APIResponse::ok([
            'id' => $v->id,
            'content' => SiteSecurity::redact($v->after_content, $configurationFile->path),
            'stats' => LineDiff::stats($configurationFile->content, $v->after_content),
            'hunks' => LineDiff::hunks(SiteSecurity::redact($configurationFile->content, $configurationFile->path), SiteSecurity::redact($v->after_content, $configurationFile->path)),
        ]);
    }

    /**
     * Put an older version back. It's a new deployment, so it can be undone too.
     */
    public function restore(APIDashboardConfigurationFileRestoreRequest $request, ConfigurationFile $configurationFile, ConfigEditor $editor, DeploymentService $service): Response
    {
        $v = $editor->version($configurationFile, (int) $request->input('version_id'));
        $deployment = $editor->save($configurationFile, $v->after_content, $request->input('base_sha256'), 'Restore ' . basename($configurationFile->path) . " to the version of deployment #{$v->snapshot->deployment_id}");
        return $this->dispatched($deployment, $service);
    }

    public function storeSnippet(APIDashboardConfigurationSnippetStoreRequest $request, ConfigEditor $editor, DeploymentService $service): Response
    {
        return $this->dispatched($editor->createSnippet($request->input('name'), (string) $request->input('content')), $service, 201);
    }

    public function destroy(ConfigurationFile $configurationFile, ConfigEditor $editor, DeploymentService $service): Response
    {
        return $this->dispatched($editor->deleteSnippet($configurationFile), $service);
    }

    protected function dispatched(Deployment $deployment, DeploymentService $service, int $okStatus = 202): Response
    {
        if ($deployment->status !== 'pending') {
            return bn_error_response(422, [
                'deployment_id' => $deployment->id,
                'status' => $deployment->status,
                'errors' => $deployment->diagnostics['errors'] ?? [],
            ], $deployment->diagnostics['errors'][0] ?? 'The change was rejected');
        }
        $op = $service->dispatch($deployment);
        $payload = ['operation_id' => $op->id, 'deployment_id' => $deployment->id];
        return $okStatus === 201 ? APIResponse::created($payload) : APIResponse::accepted($payload);
    }

    /**
     * Run the drift check now instead of waiting for the scheduler.
     */
    public function drift(DriftDetector $detector): Response
    {
        return APIResponse::ok($detector->run());
    }

    /**
     * Where managed config lives and whether nginx already loads it.
     */
    public function integration(ManagedLayout $layout): Response
    {
        return APIResponse::ok([
            'managed_dir' => $layout->managedDir(),
            'conf_path' => $layout->confPath(),
            ...$layout->integration(),
        ]);
    }
}
