<?php

namespace App\Http\Controllers\API\REST\V1\Dashboard;

use App\Models\Certificate;
use App\Models\PhpVersion;
use App\Models\Setting;
use App\Models\Upstream;
use App\Models\Website;
use App\Services\Config\ManagedLayout;
use App\Services\Config\TemplateException;
use App\Services\Websites\TemplateRepository;
use App\Services\Websites\WebsiteException;
use App\Services\Websites\WebsiteManager;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Negartarh\APIWrapper\Facades\APIResponse;
use App\Http\Resources\API\REST\V1\Website\APIWebsiteShowResource;
use App\Http\Resources\API\REST\V1\Website\APIWebsiteIndexResource;
use App\Http\Requests\API\REST\V1\Dashboard\Website\APIDashboardWebsiteStoreRequest;
use App\Http\Requests\API\REST\V1\Dashboard\Website\APIDashboardWebsiteCloneRequest;
use App\Http\Requests\API\REST\V1\Dashboard\Website\APIDashboardWebsiteUpdateRequest;
use App\Http\Requests\API\REST\V1\Dashboard\Website\APIDashboardWebsitePreviewRequest;

class WebsiteController
{
    public function __construct(protected WebsiteManager $manager)
    {
    }

    /**
     * Display a listing of the resource.
     */
    public function index(Request $request): Response
    {
        $websites = Website::with(['domains', 'certificate', 'phpVersion', 'upstream', 'file'])
            ->when($request->filled('search'), function ($q) use ($request) {
                $search = '%' . $request->input('search') . '%';
                $q->where(fn ($w) => $w->where('name', 'like', $search)->orWhereHas('domains', fn ($d) => $d->where('name', 'like', $search)));
            })
            ->when($request->filled('type'), fn ($q) => $q->where('type', $request->input('type')))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->input('status')))
            ->when($request->filled('source'), fn ($q) => $q->where('source', $request->input('source')))
            ->orderBy('name')
            ->paginate($request->input('per_page', 12))
            ->withQueryString();
        $websites->getCollection()->transform(fn ($website) => new APIWebsiteIndexResource($website));
        return APIResponse::ok($websites);
    }

    /**
     * Display the specified resource.
     */
    public function show(Website $website): Response
    {
        $website->load(['domains', 'certificate', 'phpVersion', 'phpPool', 'upstream', 'file', 'virtualHosts.file', 'proxyLocations.upstream']);
        return APIResponse::ok(new APIWebsiteShowResource($website));
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(APIDashboardWebsiteStoreRequest $request): Response
    {
        if ($blocking = $this->blockingConflicts($request->input('domains'))) {
            return $blocking;
        }
        return $this->run(fn () => $this->manager->create($request->validated()), 201);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(APIDashboardWebsiteUpdateRequest $request, Website $website): Response
    {
        if ($request->has('domains') && ($blocking = $this->blockingConflicts($request->input('domains'), $website->id))) {
            return $blocking;
        }
        return $this->run(fn () => $this->manager->update($website, $request->validated()));
    }

    /**
     * Remove the specified resource from storage. The document root is never touched.
     */
    public function destroy(Website $website): Response
    {
        return $this->run(fn () => $this->manager->delete($website));
    }

    public function enable(Website $website): Response
    {
        return $this->run(fn () => $this->manager->setEnabled($website, true));
    }

    public function disable(Website $website): Response
    {
        return $this->run(fn () => $this->manager->setEnabled($website, false));
    }

    public function clone(APIDashboardWebsiteCloneRequest $request, Website $website): Response
    {
        if ($blocking = $this->blockingConflicts($request->input('domains'))) {
            return $blocking;
        }
        return $this->run(fn () => $this->manager->clone($website, $request->input('name'), $request->input('domains')), 201);
    }

    /**
     * The config a new website would get, nothing is saved.
     */
    public function preview(APIDashboardWebsitePreviewRequest $request): Response
    {
        try {
            return APIResponse::ok($this->manager->preview($request->validated()));
        } catch (TemplateException|WebsiteException $e) {
            return bn_error_response(422, [], $e->getMessage());
        }
    }

    /**
     * The config an existing website would get with these changes, with the diff.
     */
    public function previewUpdate(APIDashboardWebsiteUpdateRequest $request, Website $website): Response
    {
        try {
            return APIResponse::ok($this->manager->preview($request->validated(), $website->load('domains')));
        } catch (TemplateException|WebsiteException $e) {
            return bn_error_response(422, [], $e->getMessage());
        }
    }

    public function templates(TemplateRepository $templates): Response
    {
        return APIResponse::ok($templates->all());
    }

    /**
     * Everything the wizard needs to offer real choices.
     */
    public function options(ManagedLayout $layout): Response
    {
        $caps = Setting::get('nginx.capabilities') ?? [];
        return APIResponse::ok([
            'php' => PhpVersion::where('present', true)->where('fpm_available', true)->with('pools')->orderByDesc('branch')->get()->map(fn ($v) => [
                'id' => $v->id,
                'branch' => $v->branch,
                'version' => $v->version,
                'pools' => $v->pools->map(fn ($p) => ['id' => $p->id, 'name' => $p->name, 'listen' => $p->listen, 'listener_ok' => $p->listener_ok, 'user' => $p->user]),
            ]),
            'certificates' => Certificate::whereIn('status', ['valid', 'expiring'])->whereNotNull('key_path')->orderBy('name')->get()->map(fn ($c) => [
                'id' => $c->id, 'name' => $c->name, 'domains' => $c->domains ?? [], 'status' => $c->status, 'not_after' => $c->not_after,
            ]),
            'upstreams' => Upstream::orderBy('name')->get(['id', 'name', 'source']),
            'web_root' => config('betternginx.web_root'),
            'capabilities' => [
                'ssl' => $caps['ssl'] ?? 'unknown',
                'http2' => $caps['http2'] ?? 'unknown',
                'fastcgi' => $caps['fastcgi'] ?? 'unknown',
                'proxy' => $caps['proxy'] ?? 'unknown',
            ],
            'integration' => $layout->integration(),
        ]);
    }

    public function conflicts(Request $request): Response
    {
        $request->validate(['domains' => 'required|array|max:50', 'domains.*' => 'string|max:253', 'ignore' => 'nullable|integer']);
        return APIResponse::ok($this->manager->domainConflicts($request->input('domains'), $request->input('ignore')));
    }

    protected function blockingConflicts(array $domains, ?int $ignore = null): ?Response
    {
        $blocking = array_values(array_filter($this->manager->domainConflicts($domains, $ignore), fn ($c) => $c['blocking']));
        if (! $blocking) {
            return null;
        }
        $first = $blocking[0];
        $where = $first['website'] ? 'website "' . $first['website'] . '"' : $first['file'];
        return bn_error_response(422, ['code' => 'domain_conflict', 'conflicts' => $blocking], "{$first['domain']} is already served by {$where}");
    }

    /**
     * Website actions answer the same way: 202 + operation while the deployment
     * runs, or 422 with the reason when it was refused before touching the server.
     */
    protected function run(\Closure $action, int $okStatus = 202): Response
    {
        try {
            $result = $action();
        } catch (WebsiteException|TemplateException $e) {
            return bn_error_response(422, [], $e->getMessage());
        }
        $deployment = $result['deployment'];
        $payload = [
            'website' => $result['website']->exists ? new APIWebsiteIndexResource($result['website']->load(['domains', 'certificate', 'phpVersion', 'upstream', 'file'])) : null,
            'deployment_id' => $deployment?->id,
            'operation_id' => $result['operation']?->id,
        ];
        if ($deployment && ! $result['operation']) {
            // refused before anything was written
            return bn_error_response(422, [...$payload, 'status' => $deployment->status, 'errors' => $deployment->diagnostics['errors'] ?? []], $deployment->diagnostics['errors'][0] ?? 'The change was rejected');
        }
        return $okStatus === 201 ? APIResponse::created($payload) : APIResponse::accepted($payload);
    }
}
