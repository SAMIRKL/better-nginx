<?php

namespace App\Http\Controllers\API\REST\V1\Dashboard;

use App\Models\Operation;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Negartarh\APIWrapper\Facades\APIResponse;
use App\Http\Resources\API\REST\V1\Operation\APIOperationShowResource;

class OperationController
{
    /**
     * Display a listing of the resource.
     */
    public function index(Request $request): Response
    {
        $operations = Operation::query()
            ->when($request->filled('type'), fn ($q) => $q->where('type', $request->input('type')))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->input('status')))
            ->latest()
            ->paginate($request->input('per_page', 12))
            ->withQueryString();
        $operations->getCollection()->transform(fn ($op) => new APIOperationShowResource($op));
        return APIResponse::ok($operations);
    }

    /**
     * Display the specified resource.
     */
    public function show(Operation $operation): Response
    {
        return APIResponse::ok(new APIOperationShowResource($operation));
    }
}
