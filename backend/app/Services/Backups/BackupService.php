<?php

namespace App\Services\Backups;

use App\Jobs\CreateBackupJob;
use App\Jobs\RestoreBackupJob;
use App\Models\Backup;
use App\Models\Operation;
use App\Models\PhpVersion;
use App\Models\Setting;
use App\Services\ActionRefused;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Audit\Audit;
use App\Services\Config\DriftDetector;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Backups are encrypted archives the agent writes to its own data dir (root only).
 * The panel keeps a row per archive and never holds the key: download gives the
 * encrypted file, restore goes back through the agent's deploy pipeline.
 */
class BackupService
{
    // nginx_managed = only <conf>/better-nginx, nginx = the whole nginx config dir
    const COMPONENTS = ['nginx_managed', 'nginx', 'php', 'certs', 'panel'];

    // certs and the panel database are restored by hand (see docs/BACKUPS.md)
    const RESTORABLE = ['nginx_managed', 'nginx', 'php'];

    public function __construct(protected AgentClient $agent)
    {
    }

    /**
     * Queue a backup and hand back the operation to follow.
     */
    public function start(array $components, string $type = 'manual', ?string $note = null, ?int $userId = null): array
    {
        $backup = $this->record($components, $type, $note, $userId);
        $op = Operation::start('backup', $backup);
        CreateBackupJob::dispatch($op->id, $backup->id);
        return ['backup' => $backup->refresh(), 'operation' => $op->refresh()];
    }

    /**
     * Same, right now (scheduler and the pre-deployment backup).
     */
    public function createNow(array $components, string $type, ?string $note = null): Backup
    {
        return $this->run($this->record($components, $type, $note, null));
    }

    public function run(Backup $backup, ?Operation $op = null): Backup
    {
        $op?->running();
        $snapshot = null;
        try {
            $components = $backup->includes ?? [];
            if (in_array('panel', $components, true)) {
                $op?->line('Taking a snapshot of the panel database', 10);
                $snapshot = $this->exportPanel($backup);
            }
            $op?->line('Archiving and encrypting ' . implode(', ', $components), 30);
            $info = $this->agent->call('backup.create', [
                'components' => $components,
                'note' => $backup->note ?? $backup->name,
                'panel_snapshot' => $snapshot ? basename($snapshot) : '',
            ], 900);

            $manifest = $info['manifest'] ?? [];
            $backup->update([
                'status' => 'completed',
                'archive_id' => $info['id'],
                'path' => $info['path'] ?? null,
                'size' => $info['size'] ?? null,
                'sha256' => $info['sha256'] ?? null,
                // the components that actually existed on this server
                'includes' => $manifest['components'] ?? $components,
                'manifest' => [
                    'hostname' => $manifest['hostname'] ?? null,
                    'files' => array_map(fn ($f) => [
                        'component' => $f['component'], 'path' => $f['path'], 'size' => $f['size'], 'sha256' => $f['sha256'],
                    ], $manifest['files'] ?? []),
                ],
                'error' => null,
            ]);
            Audit::record('backup.created', $backup, ['archive_id' => $info['id'], 'type' => $backup->type, 'components' => $backup->includes]);
            $op?->line('Archive ' . $info['id'] . ' written (' . count($manifest['files'] ?? []) . ' files)', 90);
            $pruned = $this->prune();
            $op?->succeed(['backup_id' => $backup->id, 'archive_id' => $info['id'], 'pruned' => $pruned]);
        } catch (Throwable $e) {
            $message = $e instanceof AgentException || $e instanceof ActionRefused ? $e->getMessage() : 'Backup failed: ' . $e->getMessage();
            $backup->update(['status' => 'failed', 'error' => $message]);
            Audit::record('backup.created', $backup, ['type' => $backup->type, 'error' => $message], 'failed');
            $op?->fail($message);
        } finally {
            // the agent removes it after archiving; this covers the failure paths
            if ($snapshot && is_file($snapshot)) {
                @unlink($snapshot);
            }
        }
        return $backup->refresh();
    }

    /**
     * Decrypt the whole archive in the agent: every chunk is authenticated (GCM)
     * and every file is checked against the manifest's sha256.
     */
    public function verify(Backup $backup): Backup
    {
        $this->assertArchive($backup);
        try {
            $manifest = $this->agent->call('backup.inspect', ['id' => $backup->archive_id], 120);
            $ok = ($manifest['id'] ?? null) === $backup->archive_id;
            $backup->update(['integrity' => $ok ? 'passed' : 'failed', 'verified_at' => now(), 'error' => $ok ? null : 'The manifest belongs to another archive']);
            if ($ok && ! $backup->manifest) {
                // archives found on disk: now we know what's in them
                $backup->update([
                    'includes' => $manifest['components'] ?? [],
                    'note' => $manifest['note'] ?? $backup->note,
                    'manifest' => ['hostname' => $manifest['hostname'] ?? null, 'files' => array_map(fn ($f) => [
                        'component' => $f['component'], 'path' => $f['path'], 'size' => $f['size'], 'sha256' => $f['sha256'],
                    ], $manifest['files'] ?? [])],
                ]);
            }
        } catch (AgentException $e) {
            if ($e->errorCode === 'not_found') {
                $backup->update(['status' => 'missing', 'error' => 'The archive is no longer on the server']);
            } else {
                $backup->update(['integrity' => 'failed', 'verified_at' => now(), 'error' => $e->getMessage()]);
            }
        }
        Audit::record('backup.verified', $backup, ['integrity' => $backup->integrity]);
        return $backup->refresh();
    }

    public function startRestore(Backup $backup, string $component, bool $dryRun, ?int $userId): Operation
    {
        $this->assertArchive($backup);
        if (! in_array($component, self::RESTORABLE, true)) {
            throw new ActionRefused('Only nginx and PHP configuration can be restored from the panel.');
        }
        if (! in_array($component, $backup->includes ?? [], true)) {
            throw new ActionRefused("This backup doesn't contain {$component}.");
        }
        $op = Operation::start('backup_restore', $backup);
        if ($userId) {
            $op->update(['user_id' => $userId]);
        }
        RestoreBackupJob::dispatch($op->id, $backup->id, $component, $dryRun);
        return $op->refresh();
    }

    /**
     * The agent writes the files through its deployer: test, reload, and the old
     * files back if nginx / php-fpm refuse them. It also makes a backup of the
     * current state first, which we record so the restore can be undone.
     */
    public function restore(Backup $backup, string $component, bool $dryRun, Operation $op): void
    {
        $op->running();
        $op->line($dryRun ? "Testing the {$component} files of {$backup->archive_id}" : "Restoring {$component} from {$backup->archive_id}", 20);
        $params = ['id' => $backup->archive_id, 'component' => $component, 'dry_run' => $dryRun];
        if ($component === 'php') {
            // the agent tests pool files with one php-fpm binary; restore is per installed version
            $version = PhpVersion::where('present', true)->where('fpm_available', true)->orderByDesc('branch')->first();
            if (! $version) {
                $op->fail('No PHP-FPM installation to test the restored files with');
                return;
            }
            $params['php_binary'] = $version->fpm_binary;
            $params['php_unit'] = $version->fpm_service ? $version->fpm_service . '.service' : '';
        }
        try {
            $res = $this->agent->call('backup.restore', $params, 900);
        } catch (AgentException $e) {
            Audit::record('backup.restore', $backup, ['component' => $component, 'dry_run' => $dryRun, 'error' => $e->getMessage()], 'failed');
            $op->fail($e->getMessage());
            return;
        }

        if (($res['status'] ?? null) === 'nothing_to_do') {
            $op->line('Every file already matches the backup', 100);
            $op->succeed(['changed' => 0, 'unchanged' => $res['unchanged'] ?? 0]);
            return;
        }
        $deploy = $res['deploy'] ?? [];
        $ok = in_array($deploy['status'] ?? '', ['tested', 'succeeded'], true);
        if (! empty($res['safety_backup']['id'])) {
            $this->adopt($res['safety_backup'], 'pre_restore', "Before restoring {$component} from {$backup->archive_id}", [$component]);
        }
        $result = ['changed' => $res['changed'] ?? 0, 'unchanged' => $res['unchanged'] ?? 0, 'status' => $deploy['status'] ?? null];
        Audit::record('backup.restore', $backup, ['component' => $component, 'dry_run' => $dryRun] + $result, $ok ? 'success' : 'failed');
        if (! $ok) {
            $output = trim(($deploy['test']['output'] ?? '') . "\n" . ($deploy['reload']['output'] ?? ''));
            $op->fail(($deploy['status'] ?? 'failed') . ': ' . ($output ?: 'the restored files were refused, the previous ones are back'), $result);
            return;
        }
        if (! $dryRun) {
            $backup->update(['status' => 'restored']);
            // restored files no longer match what the panel recorded; the drift check shows which
            $op->line('Comparing the restored files with the panel records', 90);
            try {
                $drift = app(DriftDetector::class)->run();
                $result['drift'] = count($drift['changed'] ?? []) + count($drift['missing'] ?? []);
            } catch (Throwable) {
                $result['drift'] = null;
            }
        }
        $op->succeed($result);
    }

    public function delete(Backup $backup): void
    {
        if ($backup->archive_id && $backup->status !== 'missing') {
            $this->agent->call('backup.delete', ['id' => $backup->archive_id]);
        }
        Audit::record('backup.deleted', $backup, ['archive_id' => $backup->archive_id, 'name' => $backup->name]);
        $backup->delete();
    }

    /**
     * Rows for archives that showed up without one (the agent's own safety
     * backups, archives from before a panel reinstall), and rows whose archive is gone.
     */
    public function sync(): void
    {
        $onDisk = collect($this->agent->call('backup.list'))->keyBy('id');
        $known = Backup::whereNotNull('archive_id')->get()->keyBy('archive_id');
        foreach ($onDisk as $id => $info) {
            if (! $known->has($id)) {
                $this->adopt($info, 'imported', 'Found on the server', null);
            }
        }
        foreach ($known as $id => $row) {
            if (! $onDisk->has($id) && $row->status !== 'missing') {
                $row->update(['status' => 'missing', 'error' => 'The archive is no longer on the server']);
            } elseif ($onDisk->has($id) && $row->status === 'missing') {
                $row->update(['status' => 'completed', 'error' => null]);
            }
        }
    }

    /**
     * Keep the newest N automatic backups. Manual ones are only deleted by a person.
     */
    public function prune(): int
    {
        $keep = max(1, (int) Setting::get('backups.retention_count'));
        $old = Backup::where('type', '!=', 'manual')->whereIn('status', ['completed', 'restored', 'missing'])
            ->orderByDesc('created_at')->orderByDesc('id')->get()->slice($keep);
        $n = 0;
        foreach ($old as $backup) {
            try {
                $this->delete($backup);
                $n++;
            } catch (Throwable) {
                // try again next time
            }
        }
        return $n;
    }

    /**
     * Is a scheduled backup due? Daily / weekly (monday) at the configured hour.
     */
    public function scheduledDue(?\DateTimeInterface $now = null): bool
    {
        $now = $now ? \Illuminate\Support\Carbon::instance($now) : now();
        $schedule = Setting::get('backups.schedule');
        if (! in_array($schedule, ['daily', 'weekly'], true) || $now->hour < (int) Setting::get('backups.schedule_hour')) {
            return false;
        }
        if ($schedule === 'weekly' && ! $now->isMonday()) {
            return false;
        }
        $from = $now->copy()->startOfDay();
        return ! Backup::where('type', 'scheduled')->where('created_at', '>=', $from)->exists();
    }

    protected function record(array $components, string $type, ?string $note, ?int $userId): Backup
    {
        $components = array_values(array_intersect(self::COMPONENTS, $components));
        if (! $components) {
            throw new ActionRefused('Pick at least one thing to back up.');
        }
        if (in_array('nginx', $components, true)) {
            // the full dir already holds the managed one
            $components = array_values(array_diff($components, ['nginx_managed']));
        }
        $names = ['manual' => 'Manual backup', 'scheduled' => 'Scheduled backup', 'pre_deploy' => 'Before deployment', 'pre_restore' => 'Before restore', 'pre_update' => 'Before update'];
        return Backup::create([
            'uuid' => (string) Str::uuid(),
            'name' => ($names[$type] ?? 'Backup') . ' ' . now()->format('Y-m-d H:i'),
            'type' => $type,
            'status' => 'pending',
            'includes' => $components,
            'note' => $note,
            'user_id' => $userId,
        ]);
    }

    protected function adopt(array $info, string $type, string $note, ?array $components): Backup
    {
        $existing = Backup::where('archive_id', $info['id'])->first();
        if ($existing) {
            return $existing;
        }
        $backup = new Backup([
            'archive_id' => $info['id'],
            'uuid' => (string) Str::uuid(),
            'name' => ($type === 'pre_restore' ? 'Before restore ' : 'Backup ') . \Illuminate\Support\Carbon::parse($info['created_at'] ?? now())->format('Y-m-d H:i'),
            'type' => $type,
            'status' => 'completed',
            'path' => $info['path'] ?? null,
            'size' => $info['size'] ?? null,
            'sha256' => $info['sha256'] ?? null,
            // unknown until it's verified (inspect reads the manifest)
            'includes' => $components,
            'note' => $note,
        ]);
        // list it where it belongs in time, not as "new"
        $backup->created_at = \Illuminate\Support\Carbon::parse($info['created_at'] ?? now());
        $backup->save();
        return $backup;
    }

    /**
     * VACUUM INTO gives a consistent copy of a live sqlite database.
     */
    protected function exportPanel(Backup $backup): string
    {
        if (DB::connection()->getDriverName() !== 'sqlite') {
            throw new ActionRefused('Only an SQLite panel database can be included in a backup.');
        }
        $dir = rtrim((string) config('betternginx.panel_export_dir'), '/');
        if (! is_dir($dir) || ! is_writable($dir)) {
            throw new ActionRefused("The panel can't write its database snapshot to {$dir}.");
        }
        $path = $dir . '/panel-' . $backup->uuid . '.sqlite';
        DB::statement('VACUUM INTO ?', [$path]);
        // sessions and password hashes are in there
        @chmod($path, 0640);
        return $path;
    }

    protected function assertArchive(Backup $backup): void
    {
        if (! $backup->archive_id || ! in_array($backup->status, ['completed', 'restored'], true)) {
            throw new ActionRefused('This backup has no archive on the server.');
        }
    }
}
