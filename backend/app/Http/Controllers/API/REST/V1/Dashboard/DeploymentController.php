<?php

namespace App\Http\Controllers\API\REST\V1\Dashboard;

use App\Models\Deployment;
use App\Services\Audit\Audit;
use App\Services\Config\DeploymentService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Negartarh\APIWrapper\Facades\APIResponse;
use App\Http\Resources\API\REST\V1\Deployment\APIDeploymentShowResource;
use App\Http\Resources\API\REST\V1\Deployment\APIDeploymentIndexResource;

class DeploymentController
{
    /**
     * Display a listing of the resource.
     */
    public function index(Request $request): Response
    {
        $deployments = Deployment::with(['operations', 'user'])
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->input('status')))
            ->when($request->filled('trigger'), fn ($q) => $q->where('trigger', $request->input('trigger')))
            ->when($request->filled('path'), fn ($q) => $q->whereHas('operations', fn ($o) => $o->where('path', $request->input('path'))))
            ->when(! $request->boolean('include_tests'), fn ($q) => $q->where('test_only', false))
            ->latest('id')
            ->paginate($request->input('per_page', 12))
            ->withQueryString();
        $deployments->getCollection()->transform(fn ($d) => new APIDeploymentIndexResource($d));
        return APIResponse::ok($deployments);
    }

    /**
     * Display the specified resource.
     */
    public function show(Deployment $deployment): Response
    {
        $deployment->load(['operations', 'user', 'snapshot.files']);
        return APIResponse::ok(new APIDeploymentShowResource($deployment));
    }

    /**
     * Put the files of a deployment back to what they were before it.
     */
    public function rollback(Deployment $deployment, DeploymentService $service): Response
    {
        $snapshot = $deployment->snapshot()->with('files')->first();
        if ($deployment->status !== 'succeeded' || $deployment->test_only || ! $snapshot) {
            return bn_error_response(422, ['status' => $deployment->status], 'Only successful deployments can be rolled back');
        }

        $rollback = $service->rollback($snapshot);
        Audit::record('config.rollback_requested', $deployment, ['rollback_deployment_id' => $rollback->id, 'status' => $rollback->status]);
        if ($rollback->status !== 'pending') {
            // conflict / validation: nothing was written, say exactly why
            return bn_error_response(422, [
                'deployment_id' => $rollback->id,
                'status' => $rollback->status,
                'errors' => $rollback->diagnostics['errors'] ?? [],
            ], $rollback->diagnostics['errors'][0] ?? 'Rollback is not possible');
        }

        $op = $service->dispatch($rollback);
        return APIResponse::accepted(['operation_id' => $op->id, 'deployment_id' => $rollback->id, 'status' => $op->status]);
    }
}
