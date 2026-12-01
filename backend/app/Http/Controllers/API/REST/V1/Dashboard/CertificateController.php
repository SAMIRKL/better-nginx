<?php

namespace App\Http\Controllers\API\REST\V1\Dashboard;

use App\Models\Certificate;
use App\Models\DnsProvider;
use App\Models\Setting;
use App\Models\Website;
use App\Services\Agent\AgentException;
use App\Services\Certificates\CertificateException;
use App\Services\Certificates\CertificateManager;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Negartarh\APIWrapper\Facades\APIResponse;
use App\Http\Resources\API\REST\V1\Certificate\APICertificateShowResource;
use App\Http\Resources\API\REST\V1\Certificate\APICertificateIndexResource;
use App\Http\Requests\API\REST\V1\Dashboard\Certificate\APIDashboardCertificateIssueRequest;
use App\Http\Requests\API\REST\V1\Dashboard\Certificate\APIDashboardCertificateImportRequest;
use App\Http\Requests\API\REST\V1\Dashboard\Certificate\APIDashboardCertificateUpdateRequest;

class CertificateController
{
    public function __construct(protected CertificateManager $manager)
    {
    }

    /**
     * Display a listing of the resource.
     */
    public function index(Request $request): Response
    {
        $certificates = Certificate::withCount('websites')
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->input('status')))
            ->when($request->filled('source'), fn ($q) => $q->where('source', $request->input('source')))
            ->when($request->filled('search'), fn ($q) => $q->where(fn ($w) => $w->where('name', 'like', '%' . $request->input('search') . '%')
                ->orWhere('domains', 'like', '%' . $request->input('search') . '%')))
            // what needs attention first
            ->orderByRaw("case status when 'expired' then 0 when 'failed' then 1 when 'expiring' then 2 when 'pending' then 3 else 4 end")
            ->orderBy('not_after')
            ->paginate($request->input('per_page', 12))
            ->withQueryString();
        $certificates->getCollection()->transform(fn ($c) => new APICertificateIndexResource($c));
        return APIResponse::ok($certificates);
    }

    /**
     * Display the specified resource.
     */
    public function show(Certificate $certificate): Response
    {
        return APIResponse::ok(new APICertificateShowResource($certificate->load(['websites.domains', 'dnsProvider'])));
    }

    /**
     * What the issue / import forms can offer.
     */
    public function options(): Response
    {
        $directories = $this->manager->directories();
        return APIResponse::ok([
            'directories' => collect($directories)->map(fn ($url, $key) => ['key' => $key, 'url' => $url])->values(),
            'default_directory' => array_key_exists(Setting::get('acme.directory'), $directories) ? Setting::get('acme.directory') : array_key_first($directories),
            'email' => Setting::get('acme.email'),
            'dns_providers' => DnsProvider::orderBy('name')->get(['id', 'name', 'driver']),
            'key_types' => ['ecdsa', 'rsa2048', 'rsa4096'],
            'renew_days' => config('betternginx.acme_renew_days'),
            'ssl' => (Setting::get('nginx.capabilities') ?? [])['ssl'] ?? 'unknown',
            'acme_webroot' => (Setting::get('agent.info') ?? [])['acme_webroot'] ?? null,
            'websites' => Website::where('source', 'managed')->whereIn('status', ['enabled', 'disabled'])->with(['domains', 'certificate'])->orderBy('name')->get()->map(fn ($w) => [
                'id' => $w->id,
                'name' => $w->name,
                'primary_domain' => $w->primary_domain,
                'domains' => $w->domains->pluck('name'),
                'certificate' => $w->certificate?->name,
            ]),
        ]);
    }

    /**
     * Resolves each domain and fetches a test token through it, so a doomed
     * order is never sent to the CA (rate limits).
     */
    public function precheck(Request $request): Response
    {
        $request->validate(['domains' => 'required|array|min:1|max:100', 'domains.*' => 'string|max:253']);
        try {
            return APIResponse::ok($this->manager->precheck(array_filter($request->input('domains'), fn ($d) => ! str_starts_with($d, '*.'))));
        } catch (AgentException $e) {
            return bn_error_response(422, ['code' => $e->errorCode], $e->getMessage());
        }
    }

    public function issue(APIDashboardCertificateIssueRequest $request): Response
    {
        try {
            $result = $this->manager->request($request->validated());
        } catch (CertificateException $e) {
            return bn_error_response(422, [], $e->getMessage());
        }
        return APIResponse::accepted([
            'certificate' => new APICertificateIndexResource($result['certificate']->refresh()),
            'operation_id' => $result['operation']->id,
        ]);
    }

    public function import(APIDashboardCertificateImportRequest $request): Response
    {
        try {
            $certificate = $this->manager->import($request->validated());
        } catch (AgentException $e) {
            // invalid_certificate / invalid_key / key_mismatch come back with a readable message
            return bn_error_response(422, ['code' => $e->errorCode], $e->getMessage());
        }
        return APIResponse::created(new APICertificateIndexResource($certificate));
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(APIDashboardCertificateUpdateRequest $request, Certificate $certificate): Response
    {
        if ($request->has('auto_renew') && $request->boolean('auto_renew') && ! $certificate->canRenew()) {
            return bn_error_response(422, [], 'Only certificates issued through the panel can renew automatically.');
        }
        $certificate->update($request->validated());
        return APIResponse::ok(new APICertificateIndexResource($certificate));
    }

    public function renew(Certificate $certificate): Response
    {
        try {
            $op = $this->manager->renew($certificate);
        } catch (CertificateException $e) {
            return bn_error_response(422, [], $e->getMessage());
        }
        return APIResponse::accepted(['operation_id' => $op->id]);
    }

    public function recheck(Certificate $certificate): Response
    {
        try {
            return APIResponse::ok(new APICertificateIndexResource($this->manager->recheck($certificate)));
        } catch (CertificateException|AgentException $e) {
            return bn_error_response(422, [], $e->getMessage());
        }
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Certificate $certificate): Response
    {
        try {
            $this->manager->delete($certificate);
        } catch (CertificateException|AgentException $e) {
            return bn_error_response(422, [], $e->getMessage());
        }
        return APIResponse::ok(['deleted' => true]);
    }
}
