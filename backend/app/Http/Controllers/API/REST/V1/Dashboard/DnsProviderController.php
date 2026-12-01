<?php

namespace App\Http\Controllers\API\REST\V1\Dashboard;

use App\Models\Certificate;
use App\Models\DnsProvider;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Audit\Audit;
use Illuminate\Http\Response;
use Negartarh\APIWrapper\Facades\APIResponse;
use App\Http\Requests\API\REST\V1\Dashboard\DnsProvider\APIDashboardDnsProviderStoreRequest;

class DnsProviderController
{
    /**
     * Display a listing of the resource. Credentials are never returned.
     */
    public function index(): Response
    {
        return APIResponse::ok(DnsProvider::orderBy('name')->get()->map(fn ($p) => [
            'id' => $p->id,
            'name' => $p->name,
            'driver' => $p->driver,
            'zone_id' => $p->credentials['zone_id'] ?? null,
            'certificates' => Certificate::where('dns_provider_id', $p->id)->count(),
            'created_at' => $p->created_at,
        ]));
    }

    /**
     * Store a newly created resource in storage, after the agent checked the token works.
     */
    public function store(APIDashboardDnsProviderStoreRequest $request, AgentClient $agent): Response
    {
        $credentials = ['api_token' => $request->input('api_token'), 'zone_id' => $request->input('zone_id')];
        try {
            $agent->call('dns.verify', [
                'dns' => ['provider' => $request->input('driver'), 'api_token' => $credentials['api_token'], 'zone_id' => (string) $credentials['zone_id']],
                'domains' => array_filter([$request->input('test_domain')]),
            ], 60);
        } catch (AgentException $e) {
            return bn_error_response(422, ['code' => $e->errorCode], 'The provider did not accept these credentials: ' . $e->getMessage());
        }
        $provider = DnsProvider::create(['name' => $request->input('name'), 'driver' => $request->input('driver'), 'credentials' => $credentials]);
        Audit::record('dns_provider.create', $provider, ['name' => $provider->name, 'driver' => $provider->driver]);
        return APIResponse::created(['id' => $provider->id, 'name' => $provider->name, 'driver' => $provider->driver]);
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(DnsProvider $dnsProvider): Response
    {
        $used = Certificate::where('dns_provider_id', $dnsProvider->id)->where('auto_renew', true)->pluck('name');
        if ($used->isNotEmpty()) {
            return bn_error_response(422, [], 'Certificates renew through this provider: ' . $used->join(', ') . '. Switch off their auto renewal or delete them first.');
        }
        Audit::record('dns_provider.delete', $dnsProvider, ['name' => $dnsProvider->name]);
        $dnsProvider->delete();
        return APIResponse::ok(['deleted' => true]);
    }
}
