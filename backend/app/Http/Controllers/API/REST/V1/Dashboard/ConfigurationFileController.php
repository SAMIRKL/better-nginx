<?php

namespace App\Http\Controllers\API\REST\V1\Dashboard;

use App\Models\ConfigurationFile;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Negartarh\APIWrapper\Facades\APIResponse;
use App\Http\Resources\API\REST\V1\ConfigurationFile\APIConfigurationFileShowResource;
use App\Http\Resources\API\REST\V1\ConfigurationFile\APIConfigurationFileIndexResource;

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
}
