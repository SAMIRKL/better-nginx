<?php

namespace App\Http\Controllers\API\REST\V1\Dashboard;

use App\Http\Controllers\Controller;
use App\Http\Requests\API\REST\V1\Dashboard\Backup\APIDashboardBackupRestoreRequest;
use App\Http\Requests\API\REST\V1\Dashboard\Backup\APIDashboardBackupSettingsUpdateRequest;
use App\Http\Requests\API\REST\V1\Dashboard\Backup\APIDashboardBackupStoreRequest;
use App\Http\Resources\API\REST\V1\Backup\APIBackupIndexResource;
use App\Http\Resources\API\REST\V1\Backup\APIBackupShowResource;
use App\Models\Backup;
use App\Models\Setting;
use App\Services\ActionRefused;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Audit\Audit;
use App\Services\Backups\BackupService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Negartarh\APIWrapper\Facades\APIResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class BackupController extends Controller
{
    public function __construct(protected BackupService $backups)
    {
    }

    /**
     * Display a listing of the resource. Synced with the archives on disk first.
     */
    public function index(Request $request): Response
    {
        $warning = null;
        try {
            $this->backups->sync();
        } catch (AgentException $e) {
            // still show what we know, with the reason the list may be stale
            $warning = $e->getMessage();
        }
        $rows = Backup::with('user')
            ->when($request->query('type'), fn ($q, $t) => $q->where('type', $t))
            ->orderByDesc('created_at')->orderByDesc('id')
            ->paginate(20);
        return APIResponse::ok([
            'backups' => $rows->through(fn (Backup $b) => (new APIBackupIndexResource($b))->resolve()),
            'warning' => $warning,
        ]);
    }

    public function show(Backup $backup): Response
    {
        return APIResponse::ok(new APIBackupShowResource($backup->load('user')));
    }

    public function store(APIDashboardBackupStoreRequest $request): Response
    {
        $r = $this->backups->start($request->input('components'), 'manual', $request->input('note'), $request->user()->id);
        return APIResponse::accepted(['backup' => new APIBackupIndexResource($r['backup']), 'operation_id' => $r['operation']->id]);
    }

    public function verify(Backup $backup): Response
    {
        return APIResponse::ok(new APIBackupIndexResource($this->backups->verify($backup)));
    }

    public function restore(APIDashboardBackupRestoreRequest $request, Backup $backup): Response
    {
        $dry = $request->boolean('dry_run');
        if (! $dry && $request->input('confirm') !== $backup->archive_id) {
            throw new ActionRefused("Type {$backup->archive_id} to confirm the restore.");
        }
        $op = $this->backups->startRestore($backup, $request->input('component'), $dry, $request->user()->id);
        return APIResponse::accepted(['operation_id' => $op->id]);
    }

    public function destroy(Backup $backup): Response
    {
        $this->backups->delete($backup);
        return APIResponse::ok(['deleted' => true]);
    }

    /**
     * The encrypted archive as it is on disk, streamed in chunks from the agent.
     * Without the server's backup key it's unreadable (docs/BACKUPS.md).
     */
    public function download(Backup $backup, AgentClient $agent): StreamedResponse|Response
    {
        if (! $backup->archive_id || ! in_array($backup->status, ['completed', 'restored'], true)) {
            return bn_error_response(422, [], 'This backup has no archive on the server.');
        }
        // fail before the headers go out if it's gone
        $first = $agent->call('backup.chunk', ['id' => $backup->archive_id, 'offset' => 0, 'length' => 4 << 20]);
        Audit::record('backup.downloaded', $backup, ['archive_id' => $backup->archive_id]);
        return response()->stream(function () use ($agent, $backup, $first) {
            $chunk = $first;
            while (true) {
                echo base64_decode($chunk['data'] ?? '');
                flush();
                if (($chunk['eof'] ?? true) || ($chunk['next'] ?? 0) <= ($chunk['offset'] ?? 0)) {
                    break;
                }
                $chunk = $agent->call('backup.chunk', ['id' => $backup->archive_id, 'offset' => $chunk['next'], 'length' => 4 << 20]);
            }
        }, 200, [
            'Content-Type' => 'application/octet-stream',
            'Content-Disposition' => 'attachment; filename="' . $backup->archive_id . '.bnbk"',
            'Content-Length' => (string) ($first['size'] ?? $backup->size),
            'Cache-Control' => 'no-store',
        ]);
    }

    public function settings(): Response
    {
        return APIResponse::ok($this->settingsPayload());
    }

    public function updateSettings(APIDashboardBackupSettingsUpdateRequest $request): Response
    {
        foreach (['schedule', 'schedule_hour', 'components', 'retention_count', 'before_deploy'] as $key) {
            Setting::put('backups.' . $key, $request->input($key));
        }
        Audit::record('backup.settings', null, $request->only(['schedule', 'schedule_hour', 'components', 'retention_count', 'before_deploy']));
        return APIResponse::ok($this->settingsPayload());
    }

    protected function settingsPayload(): array
    {
        return [
            'schedule' => Setting::get('backups.schedule'),
            'schedule_hour' => (int) Setting::get('backups.schedule_hour'),
            'components' => Setting::get('backups.components'),
            'retention_count' => (int) Setting::get('backups.retention_count'),
            'before_deploy' => (bool) Setting::get('backups.before_deploy'),
            'available_components' => BackupService::COMPONENTS,
            'restorable' => BackupService::RESTORABLE,
            // so the page can say why "panel" won't work instead of failing later
            'panel_export_ready' => is_dir((string) config('betternginx.panel_export_dir')) && is_writable((string) config('betternginx.panel_export_dir')),
        ];
    }
}
