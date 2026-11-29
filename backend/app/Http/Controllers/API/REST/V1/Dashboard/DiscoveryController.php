<?php

namespace App\Http\Controllers\API\REST\V1\Dashboard;

use App\Jobs\RunDiscoveryJob;
use App\Models\DiscoveryRun;
use App\Models\Operation;
use App\Services\Audit\Audit;
use App\Services\Discovery\Importer;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Negartarh\APIWrapper\Facades\APIResponse;
use App\Http\Resources\API\REST\V1\Discovery\APIDiscoveryRunShowResource;
use App\Http\Resources\API\REST\V1\Discovery\APIDiscoveryRunIndexResource;
use App\Http\Requests\API\REST\V1\Dashboard\Discovery\APIDashboardDiscoveryImportRequest;

class DiscoveryController
{
    /**
     * Display a listing of the resource.
     */
    public function index(Request $request): Response
    {
        $runs = DiscoveryRun::latest('id')
            ->paginate($request->input('per_page', 12))
            ->withQueryString();
        $runs->getCollection()->transform(fn ($run) => new APIDiscoveryRunIndexResource($run));
        return APIResponse::ok($runs);
    }

    /**
     * Latest run with everything the overview page needs (or null before the first run).
     */
    public function latest(): Response
    {
        $run = DiscoveryRun::with(['configurations.file', 'services'])->latest('id')->first();
        return APIResponse::ok($run ? new APIDiscoveryRunShowResource($run) : null);
    }

    /**
     * Display the specified resource.
     */
    public function show(DiscoveryRun $discoveryRun): Response
    {
        $discoveryRun->load(['configurations.file', 'services']);
        return APIResponse::ok(new APIDiscoveryRunShowResource($discoveryRun));
    }

    /**
     * Start a discovery in the background. If one is already running we hand back
     * that one instead of starting a second scan.
     */
    public function run(): Response
    {
        $running = DiscoveryRun::where('status', 'running')->where('created_at', '>', now()->subMinutes(20))->latest('id')->first();
        if ($running && $running->operation_id) {
            return APIResponse::ok(['operation_id' => $running->operation_id, 'run_id' => $running->id, 'status' => 'running', 'already_running' => true]);
        }

        $run = DiscoveryRun::create(['status' => 'running']);
        $operation = Operation::start('discovery', $run);
        $run->update(['operation_id' => $operation->id]);

        Audit::record('discovery.started', $run);
        RunDiscoveryJob::dispatch($operation->id, $run->id);

        return APIResponse::accepted(['operation_id' => $operation->id, 'run_id' => $run->id, 'status' => $operation->refresh()->status]);
    }

    /**
     * Server blocks of the last run, for the import wizard.
     */
    public function servers(Importer $importer): Response
    {
        return APIResponse::ok($importer->candidates());
    }

    public function import(APIDashboardDiscoveryImportRequest $request, Importer $importer): Response
    {
        $keys = $request->boolean('all') ? null : $request->input('servers');
        $result = $importer->import($keys);
        Audit::record('discovery.imported', null, ['imported' => count($result['imported']), 'skipped' => count($result['skipped'])]);
        return APIResponse::ok($result);
    }
}
