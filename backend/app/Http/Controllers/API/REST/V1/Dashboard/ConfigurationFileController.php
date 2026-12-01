<?php

namespace App\Http\Controllers\API\REST\V1\Dashboard;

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
            'hunks' => LineDiff::hunks($ours, $diskContent),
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
