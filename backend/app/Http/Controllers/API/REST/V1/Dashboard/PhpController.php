<?php

namespace App\Http\Controllers\API\REST\V1\Dashboard;

use App\Http\Requests\API\REST\V1\Dashboard\PhpPool\APIDashboardPhpPoolPreviewRequest;
use App\Http\Requests\API\REST\V1\Dashboard\PhpPool\APIDashboardPhpPoolStoreRequest;
use App\Http\Requests\API\REST\V1\Dashboard\PhpPool\APIDashboardPhpPoolUpdateRequest;
use App\Http\Resources\API\REST\V1\Php\APIPhpPoolIndexResource;
use App\Http\Resources\API\REST\V1\Php\APIPhpVersionIndexResource;
use App\Models\Deployment;
use App\Models\PhpPool;
use App\Models\PhpVersion;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Audit\Audit;
use App\Services\Discovery\DiscoveryRunner;
use App\Services\Php\PoolManager;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Negartarh\APIWrapper\Facades\APIResponse;

class PhpController
{
    public function __construct(protected PoolManager $pools, protected AgentClient $agent)
    {
    }

    /**
     * Display a listing of the resource.
     */
    public function index(): Response
    {
        $versions = PhpVersion::where('present', true)
            ->with(['pools' => fn ($q) => $q->orderByRaw("ownership = 'managed' desc")->orderBy('name')->with('websites.domains')])
            ->withCount('websites')
            ->orderByDesc('branch')
            ->get();
        return APIResponse::ok(APIPhpVersionIndexResource::collection($versions));
    }

    /**
     * Display the specified resource.
     */
    public function showPool(PhpPool $phpPool): Response
    {
        $phpPool->load(['websites.domains', 'phpVersion', 'file']);
        $history = Deployment::where('subject_type', $phpPool->getMorphClass())->where('subject_id', $phpPool->id)
            ->latest('id')->limit(15)->get(['id', 'status', 'summary', 'created_at', 'finished_at']);
        return APIResponse::ok([
            ...(new APIPhpPoolIndexResource($phpPool))->resolve(),
            'version' => ['id' => $phpPool->phpVersion->id, 'branch' => $phpPool->phpVersion->branch],
            'content' => $phpPool->file?->content,
            'deployments' => $history,
        ]);
    }

    public function defaults(Request $request, PhpVersion $phpVersion): Response
    {
        $name = preg_match('/^[a-z][a-z0-9_-]{0,30}$/', (string) $request->query('name')) ? $request->query('name') : 'app';
        return APIResponse::ok($this->pools->defaults($phpVersion, $name) + ['pool_dir' => collect($phpVersion->pool_dirs)->first()]);
    }

    public function preview(APIDashboardPhpPoolPreviewRequest $request, PhpVersion $phpVersion): Response
    {
        return APIResponse::ok($this->pools->preview($phpVersion, $request->validated()));
    }

    public function previewUpdate(APIDashboardPhpPoolPreviewRequest $request, PhpPool $phpPool): Response
    {
        return APIResponse::ok($this->pools->preview($phpPool->phpVersion, $request->validated(), $phpPool));
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(APIDashboardPhpPoolStoreRequest $request, PhpVersion $phpVersion): Response
    {
        return $this->run($this->pools->create($phpVersion, $request->validated()), 201);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(APIDashboardPhpPoolUpdateRequest $request, PhpPool $phpPool): Response
    {
        return $this->run($this->pools->update($phpPool, $request->validated()));
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(PhpPool $phpPool): Response
    {
        return $this->run($this->pools->delete($phpPool));
    }

    /**
     * Graceful reload of one php-fpm (php-fpm -t first). Works without systemd
     * too: the agent signals the master directly.
     */
    public function reload(PhpVersion $phpVersion): Response
    {
        if (! $phpVersion->fpm_available || ! $phpVersion->fpm_binary) {
            return bn_error_response(422, [], "PHP {$phpVersion->branch} has no php-fpm.");
        }
        try {
            $res = $this->agent->call('php.reload', ['binary' => $phpVersion->fpm_binary, 'unit' => $phpVersion->fpm_service ?? ''], 90);
        } catch (AgentException $e) {
            Audit::record('php.reload', $phpVersion, ['code' => $e->errorCode], 'failure');
            throw $e;
        }
        Audit::record('php.reload', $phpVersion, ['ok' => $res['ok'] ?? false], ($res['ok'] ?? false) ? 'success' : 'failure');
        if (! ($res['ok'] ?? false)) {
            return bn_error_response(422, ['code' => 'reload_failed', 'details' => ['output' => $res['output'] ?? '']], $res['output'] ?: 'php-fpm did not come back after the reload');
        }
        return APIResponse::ok($res);
    }

    /**
     * Re-reads versions and pools from the server.
     */
    public function refresh(DiscoveryRunner $runner): Response
    {
        return APIResponse::ok($runner->refreshPhp());
    }

    protected function run(array $result, int $okStatus = 202): Response
    {
        $deployment = $result['deployment'];
        $payload = [
            'pool' => $result['pool']->exists ? new APIPhpPoolIndexResource($result['pool']) : null,
            'deployment_id' => $deployment?->id,
            'operation_id' => $result['operation']?->id,
        ];
        if ($deployment && ! $result['operation']) {
            return bn_error_response(422, [...$payload, 'status' => $deployment->status, 'errors' => $deployment->diagnostics['errors'] ?? []], $deployment->diagnostics['errors'][0] ?? 'The change was rejected');
        }
        return $okStatus === 201 ? APIResponse::created($payload) : APIResponse::accepted($payload);
    }
}
