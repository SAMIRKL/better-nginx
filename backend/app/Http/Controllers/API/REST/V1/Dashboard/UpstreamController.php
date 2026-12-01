<?php

namespace App\Http\Controllers\API\REST\V1\Dashboard;

use App\Models\Setting;
use App\Models\Upstream;
use App\Services\Config\TemplateException;
use App\Services\Proxy\UpstreamManager;
use App\Services\Websites\WebsiteException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Negartarh\APIWrapper\Facades\APIResponse;
use App\Http\Resources\API\REST\V1\Upstream\APIUpstreamIndexResource;
use App\Http\Requests\API\REST\V1\Dashboard\Upstream\APIDashboardUpstreamStoreRequest;
use App\Http\Requests\API\REST\V1\Dashboard\Upstream\APIDashboardUpstreamUpdateRequest;
use App\Http\Requests\API\REST\V1\Dashboard\Upstream\APIDashboardUpstreamPreviewRequest;

class UpstreamController
{
    public function __construct(protected UpstreamManager $manager)
    {
    }

    /**
     * Display a listing of the resource.
     */
    public function index(Request $request): Response
    {
        $upstreams = Upstream::with(['servers', 'file'])
            ->when($request->filled('source'), fn ($q) => $q->where('source', $request->input('source')))
            ->orderBy('name')
            ->get()
            ->map(fn ($u) => new APIUpstreamIndexResource($u));
        $caps = Setting::get('nginx.capabilities') ?? [];
        return APIResponse::ok([
            'upstreams' => $upstreams,
            // what the form may offer on this nginx build
            'methods' => collect(UpstreamManager::METHODS)->map(fn ($m) => [
                'name' => $m,
                'available' => ($caps[UpstreamManager::METHOD_CAPABILITY[$m] ?? ''] ?? 'available') !== 'unavailable',
            ]),
            'keepalive' => ($caps['upstream_keepalive'] ?? 'unknown') !== 'unavailable',
            // open source nginx only has passive checks (max_fails / fail_timeout)
            'active_health_checks' => ($caps['active_health_checks'] ?? 'unavailable') === 'available',
        ]);
    }

    /**
     * Display the specified resource.
     */
    public function show(Upstream $upstream): Response
    {
        return APIResponse::ok(new APIUpstreamIndexResource($upstream->load(['servers', 'file'])));
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(APIDashboardUpstreamStoreRequest $request): Response
    {
        return $this->run(fn () => $this->manager->create($request->validated()), 201);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(APIDashboardUpstreamUpdateRequest $request, Upstream $upstream): Response
    {
        return $this->run(fn () => $this->manager->update($upstream, $request->validated()));
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Upstream $upstream): Response
    {
        return $this->run(fn () => $this->manager->delete($upstream));
    }

    public function preview(APIDashboardUpstreamPreviewRequest $request): Response
    {
        try {
            $upstream = $request->filled('id') ? Upstream::find($request->input('id')) : null;
            return APIResponse::ok($this->manager->preview($request->validated(), $upstream));
        } catch (TemplateException $e) {
            return bn_error_response(422, [], $e->getMessage());
        }
    }

    protected function run(\Closure $action, int $okStatus = 202): Response
    {
        try {
            $result = $action();
        } catch (WebsiteException|TemplateException $e) {
            return bn_error_response(422, [], $e->getMessage());
        }
        $deployment = $result['deployment'];
        $payload = [
            'upstream' => $result['upstream']->exists ? new APIUpstreamIndexResource($result['upstream']->load(['servers', 'file'])) : null,
            'deployment_id' => $deployment?->id,
            'operation_id' => $result['operation']?->id,
        ];
        if ($deployment && ! $result['operation']) {
            return bn_error_response(422, [...$payload, 'status' => $deployment->status, 'errors' => $deployment->diagnostics['errors'] ?? []], $deployment->diagnostics['errors'][0] ?? 'The change was rejected');
        }
        return $okStatus === 201 ? APIResponse::created($payload) : APIResponse::accepted($payload);
    }
}
