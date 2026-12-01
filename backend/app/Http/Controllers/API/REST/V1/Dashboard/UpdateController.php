<?php

namespace App\Http\Controllers\API\REST\V1\Dashboard;

use App\Http\Controllers\Controller;
use App\Http\Requests\API\REST\V1\Dashboard\Update\APIDashboardUpdateApplyRequest;
use App\Http\Requests\API\REST\V1\Dashboard\Update\APIDashboardUpdateRollbackRequest;
use App\Http\Requests\API\REST\V1\Dashboard\Update\APIDashboardUpdateUploadRequest;
use App\Services\Updates\UpdateService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Negartarh\APIWrapper\Facades\APIResponse;

class UpdateController extends Controller
{
    public function __construct(protected UpdateService $updates)
    {
    }

    /**
     * Installed version, the running / last update, packages waiting and history.
     */
    public function index(): Response
    {
        return APIResponse::ok($this->updates->status());
    }

    public function check(): Response
    {
        return APIResponse::ok($this->updates->check());
    }

    public function download(): Response
    {
        return APIResponse::ok($this->updates->download());
    }

    public function upload(APIDashboardUpdateUploadRequest $request): Response
    {
        return APIResponse::ok($this->updates->upload($request->file('package'), $request->file('signature')));
    }

    public function inspect(Request $request): Response
    {
        return APIResponse::ok($this->updates->inspect((string) $request->input('name')));
    }

    public function discard(string $name): Response
    {
        $this->updates->discard($name);
        return APIResponse::ok(['deleted' => true]);
    }

    /**
     * Starts the update. The agent stops this panel shortly after answering; the
     * page follows it through GET /updates.
     */
    public function apply(APIDashboardUpdateApplyRequest $request): Response
    {
        $r = $this->updates->apply($request->input('name'), $request->boolean('allow_downgrade'), $request->boolean('backup', true), $request->user()->id);
        return APIResponse::accepted(['state' => $r['state'], 'backup_id' => $r['backup']?->id]);
    }

    public function rollback(APIDashboardUpdateRollbackRequest $request): Response
    {
        return APIResponse::accepted(['state' => $this->updates->rollback($request->user()->id)]);
    }
}
