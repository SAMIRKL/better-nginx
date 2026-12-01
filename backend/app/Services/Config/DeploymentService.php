<?php

namespace App\Services\Config;

use App\Jobs\DeployConfigJob;
use App\Models\ConfigOperation;
use App\Models\ConfigSnapshot;
use App\Models\ConfigurationFile;
use App\Models\Deployment;
use App\Models\Operation;
use App\Models\PanelNotification;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Audit\Audit;
use App\Services\Nginx\Parser\Parser;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The one way config gets written. See docs/CONFIGURATION_ENGINE.md.
 *
 * prepare()  = Prepare + Validate + Backup, panel side only, nothing on the server changes
 * execute()  = Stage .. Verify in the agent (it restores on its own if anything fails) + Audit
 */
class DeploymentService
{
    const MAX_FILE_SIZE = 1024 * 1024;

    public function __construct(protected AgentClient $agent, protected ManagedLayout $layout)
    {
    }

    public function deploy(ChangeSet $changes, string $trigger, string $summary, ?Model $subject = null, bool $testOnly = false, bool $reload = true, ?Operation $op = null): Deployment
    {
        $deployment = $this->prepare($changes, $trigger, $summary, $subject, $testOnly, $reload);
        if ($deployment->status !== 'pending') {
            return $deployment;
        }
        return $this->execute($deployment, $op);
    }

    /**
     * $mustMatch: path => sha256 the file must have right now ('' = must not exist).
     * Used by rollback so it doesn't undo later deployments by accident.
     */
    public function prepare(ChangeSet $changes, string $trigger, string $summary, ?Model $subject = null, bool $testOnly = false, bool $reload = true, ?int $userId = null, array $mustMatch = [], array $meta = []): Deployment
    {
        $deployment = Deployment::create([
            'status' => 'pending',
            'target' => $changes->target,
            'php_binary' => $changes->phpBinary,
            'php_unit' => $changes->phpUnit,
            'trigger' => $trigger,
            'summary' => $summary,
            'subject_type' => $subject?->getMorphClass(),
            'subject_id' => $subject?->getKey(),
            'test_only' => $testOnly,
            'reload' => $reload,
            'user_id' => $userId ?? auth()->id(),
            // what the caller wants to happen once it's live (e.g. website intent)
            'diagnostics' => $meta ? ['meta' => $meta] : null,
        ]);

        if ($changes->isEmpty()) {
            return $this->reject($deployment, 'failed_validation', ['errors' => ['Nothing to deploy.']]);
        }

        // ---- validate (no agent calls yet)
        $errors = [];
        $rows = ConfigurationFile::whereIn('path', $changes->paths())->get()->keyBy('path');
        foreach ($changes->changes as $c) {
            $errors = array_merge($errors, $this->validateChange($c, $rows, $changes->target));
        }
        if ($errors) {
            return $this->reject($deployment, 'failed_validation', ['errors' => $errors]);
        }

        // ---- read what's on disk now
        try {
            $disk = $this->readDisk($changes->paths());
        } catch (AgentException $e) {
            return $this->reject($deployment, 'failed', ['errors' => [$e->getMessage()], 'code' => $e->errorCode]);
        }

        // a managed file whose hash moved is an external edit, never write over it silently
        $conflicts = [];
        foreach ($changes->paths() as $path) {
            $row = $rows[$path] ?? null;
            if ($row && $row->isManaged() && $row->sha256 && $disk[$path]['exists'] && $disk[$path]['sha256'] !== $row->sha256) {
                DriftDetector::markExternal($row, $disk[$path]['sha256']);
                $conflicts[] = "{$path} was changed outside Better Nginx since the last deployment. Review it in Configuration first.";
            }
        }
        foreach ($mustMatch as $path => $sha) {
            $now = $disk[$path] ?? null;
            $current = $now && $now['exists'] ? $now['sha256'] : '';
            if ($now && $current !== $sha) {
                $conflicts[] = "{$path} is no longer what this snapshot left behind (changed by a later deployment or by hand).";
            }
        }
        if ($conflicts) {
            return $this->reject($deployment, 'conflict', ['errors' => array_values(array_unique($conflicts))]);
        }

        // ---- backup: the snapshot holds before + after of every file we touch
        DB::transaction(function () use ($deployment, $changes, $disk) {
            $snapshot = ConfigSnapshot::create([
                'deployment_id' => $deployment->id,
                'reason' => $deployment->trigger === 'rollback' ? 'rollback' : 'deploy',
                'label' => $deployment->summary,
                'user_id' => $deployment->user_id,
            ]);

            $expected = [];
            foreach ($changes->changes as $c) {
                $path = $c['path'];
                $now = $disk[$path];
                $expected[$path] = $now['exists'] ? $now['sha256'] : '';

                $after = match ($c['action']) {
                    'write' => $c['content'],
                    default => null,
                };
                $snapshot->files()->create([
                    'path' => $path,
                    'existed_before' => $now['exists'],
                    'before_content' => $now['content'],
                    'before_sha256' => $now['sha256'],
                    'exists_after' => $c['action'] === 'write',
                    'after_content' => $after,
                    'after_sha256' => $after !== null ? hash('sha256', $after) : null,
                ]);
                if ($c['action'] === 'rename') {
                    $target = $disk[$c['rename_to']];
                    $snapshot->files()->create([
                        'path' => $c['rename_to'],
                        'existed_before' => $target['exists'],
                        'before_content' => $target['content'],
                        'before_sha256' => $target['sha256'],
                        'exists_after' => true,
                        'after_content' => $now['content'],
                        'after_sha256' => $now['sha256'],
                    ]);
                }

                ConfigOperation::create([
                    'deployment_id' => $deployment->id,
                    'path' => $path,
                    'action' => $c['action'],
                    'rename_to' => $c['rename_to'],
                    'before_sha256' => $now['sha256'],
                    'after_sha256' => $after !== null ? hash('sha256', $after) : ($c['action'] === 'rename' ? $now['sha256'] : null),
                    'status' => 'pending',
                ]);
            }

            $deployment->update(['diagnostics' => [
                ...($deployment->diagnostics ?? []),
                'expected' => $expected,
                'hooks' => collect($changes->changes)->where('hook', true)->pluck('path')->values()->all(),
            ]]);
        });

        return $deployment->refresh();
    }

    /**
     * Queue a prepared deployment. Returns the operation the SPA polls.
     */
    public function dispatch(Deployment $deployment): Operation
    {
        $op = Operation::start('deployment', $deployment);
        $deployment->update(['operation_id' => $op->id]);
        DeployConfigJob::dispatch($op->id, $deployment->id);
        return $op->refresh();
    }

    /**
     * Optional full archive before a deployment (Settings → backups.before_deploy).
     * Rollback doesn't depend on it, the snapshot of the changed files does that,
     * so a failed backup is logged and the deployment goes on.
     */
    protected function backupBefore(Deployment $deployment, ?Operation $op): void
    {
        if ($deployment->test_only || ! \App\Models\Setting::get('backups.before_deploy')) {
            return;
        }
        $component = $deployment->target === 'php' ? 'php' : 'nginx_managed';
        $op?->line('Backing up the current configuration first', 15);
        $backup = app(\App\Services\Backups\BackupService::class)->createNow([$component], 'pre_deploy', "Before deployment #{$deployment->id}");
        if ($backup->status !== 'completed') {
            $op?->line('The backup before this deployment failed (' . $backup->error . '), continuing', 20);
        }
    }

    public function execute(Deployment $deployment, ?Operation $op = null): Deployment
    {
        if ($deployment->status !== 'pending') {
            return $deployment;
        }

        // two queued deploys must not interleave their bookkeeping. the agent has its own
        // flock for the files, this one is for our rows.
        return Cache::lock('bn-deploy', 300)->block(120, function () use ($deployment, $op) {
            $deployment->update(['status' => 'running', 'started_at' => now()]);
            $this->backupBefore($deployment, $op);
            $op?->line($deployment->test_only ? 'Testing the new configuration' : 'Writing files, testing and reloading', 30);

            $snapshot = $deployment->snapshot()->with('files')->first();
            $expected = $deployment->diagnostics['expected'] ?? [];
            $changes = [];
            foreach ($deployment->operations as $operation) {
                $file = $snapshot?->files->firstWhere('path', $operation->path);
                $change = [
                    'path' => $operation->path,
                    'action' => $operation->action,
                    'expected_sha256' => $expected[$operation->path] ?? null,
                ];
                if ($operation->action === 'write') {
                    $change['content'] = $file?->after_content ?? '';
                }
                if ($operation->action === 'rename') {
                    $change['rename_to'] = $operation->rename_to;
                }
                $changes[] = $change;
            }

            $params = [
                // the agent calls it php-fpm, the deployments table says php
                'target' => $deployment->target === 'php' ? 'php-fpm' : $deployment->target,
                'changes' => $changes,
                'test_only' => $deployment->test_only,
                'reload' => $deployment->reload,
            ];
            if ($deployment->target === 'php') {
                $params['php_binary'] = $deployment->php_binary;
                $params['php_unit'] = $deployment->php_unit;
            }

            try {
                $result = $this->agent->call('config.deploy', $params, (int) config('betternginx.agent.long_timeout'));
            } catch (AgentException $e) {
                // the agent refused before writing (path policy, bad params) or is down.
                // either way nothing changed on disk.
                $deployment->update([
                    'status' => 'failed',
                    'restore_status' => 'not_needed',
                    'diagnostics' => [...($deployment->diagnostics ?? []), 'errors' => [$e->getMessage()], 'code' => $e->errorCode, 'details' => $e->details],
                    'finished_at' => now(),
                ]);
                $deployment->operations()->update(['status' => 'not_applied']);
                $this->finish($deployment, $op);
                return $deployment;
            }

            $status = $result['status'] ?? 'failed';
            $deployment->update([
                'status' => $status,
                'test_output' => $result['test']['output'] ?? null,
                'reload_output' => $result['reload']['output'] ?? null,
                'restore_status' => $result['restore_status'] ?? null,
                'diagnostics' => [
                    ...($deployment->diagnostics ?? []),
                    'conflicts' => $result['conflicts'] ?? [],
                    'warnings' => $result['warnings'] ?? [],
                    'restore_test' => $result['restore_test'] ?? null,
                    'files' => $result['files'] ?? [],
                ],
                'finished_at' => now(),
            ]);

            $applied = $status === 'succeeded';
            $deployment->operations()->update(['status' => $applied ? 'applied' : ($status === 'tested' ? 'tested' : 'not_applied')]);
            if ($applied) {
                $this->recordFiles($deployment, $snapshot);
            }
            if ($status === 'conflict') {
                // somebody edited a file between prepare and now
                foreach ($result['conflicts'] ?? [] as $path) {
                    if ($row = ConfigurationFile::where('path', $path)->first()) {
                        DriftDetector::markExternal($row, null);
                    }
                }
            }

            $this->finish($deployment, $op);
            return $deployment->refresh();
        });
    }

    /**
     * Rollback = a new deployment that puts every file of the snapshot back to its
     * *before* state, expecting the *after* hashes. If someone touched them since,
     * the agent reports a conflict instead of clobbering.
     */
    public function rollback(ConfigSnapshot $snapshot, ?int $userId = null): Deployment
    {
        $mustMatch = [];
        foreach ($snapshot->files as $file) {
            $mustMatch[$file->path] = $file->exists_after ? (string) $file->after_sha256 : '';
        }
        return $this->prepare(
            $this->rollbackChanges($snapshot),
            'rollback',
            'Rollback of deployment #' . $snapshot->deployment_id . ($snapshot->label ? ' (' . $snapshot->label . ')' : ''),
            $snapshot->deployment,
            userId: $userId,
            mustMatch: $mustMatch,
        );
    }

    public function rollbackChanges(ConfigSnapshot $snapshot): ChangeSet
    {
        $changes = new ChangeSet($snapshot->deployment?->target ?? 'nginx', $snapshot->deployment?->php_binary, $snapshot->deployment?->php_unit);
        foreach ($snapshot->files as $file) {
            if ($file->existed_before) {
                $changes->write($file->path, (string) $file->before_content);
            } elseif ($file->exists_after) {
                $changes->delete($file->path);
            }
        }
        // rollback writes go back to files we wrote before, so they're ours
        foreach ($changes->changes as &$c) {
            $c['hook'] = in_array($c['path'], $snapshot->deployment?->diagnostics['hooks'] ?? []);
        }
        unset($c);
        return $changes;
    }

    protected function validateChange(array $c, $rows, string $target): array
    {
        $path = $c['path'];
        $errors = [];

        if (! str_starts_with($path, '/') || str_contains($path, '/../') || str_contains($path, "\0")) {
            return ["{$path}: not a clean absolute path"];
        }

        $row = $rows[$path] ?? null;
        $overwrite = $c['overwrite'] && $row && $row->ownership === 'external';
        // pool files live outside the nginx tree; ours are bn-*.conf in a known pool dir
        $managedPath = $target === 'php' ? self::isPoolPath($path) : $this->layout->isManagedPath($path);
        $allowed = $overwrite || $c['hook'] || $managedPath || ($row && $row->isManaged());
        if (! $allowed) {
            if ($row && $row->ownership === 'external') {
                $errors[] = "{$path} was changed outside Better Nginx. Review and accept or overwrite it first.";
            } else {
                $errors[] = "{$path} is not managed by Better Nginx. Adopt it first.";
            }
            return $errors;
        }
        if ($row && $row->ownership === 'external' && ! $overwrite) {
            $errors[] = "{$path} was changed outside Better Nginx. Review and accept or overwrite it first.";
        }

        if ($c['action'] === 'rename') {
            $inside = $target === 'php' ? self::isPoolPath($c['rename_to'] ?? '') : $this->layout->isManagedPath($c['rename_to'] ?? '');
            if (! $c['rename_to'] || ! $inside) {
                $errors[] = "{$path}: can only be renamed inside the managed directory";
            }
        }

        if ($c['action'] === 'write') {
            $content = (string) $c['content'];
            if (strlen($content) > self::MAX_FILE_SIZE) {
                $errors[] = "{$path}: file is larger than 1 MB";
            } elseif (str_contains($content, "\0")) {
                $errors[] = "{$path}: contains a NUL byte";
            } elseif ($target === 'nginx' && ! \App\Services\Security\SiteSecurity::isAuthPath($path)) {
                // our own parser first, so a typo never even reaches nginx -t
                $doc = (new Parser())->parse($content, $path);
                foreach ($doc->errors as $e) {
                    $errors[] = "{$path}:{$e['line']}:{$e['column']}: {$e['message']}";
                }
            }
        }
        return $errors;
    }

    /**
     * A Better Nginx pool file: bn-<name>.conf(.disabled) directly inside a
     * pool directory that PHP detection reported.
     */
    public static function isPoolPath(string $path): bool
    {
        if (str_contains($path, '/../') || ! preg_match('#^(/.+)/bn-[a-z0-9][a-z0-9_-]{0,62}\.conf(\.disabled)?$#', $path, $m)) {
            return false;
        }
        return \App\Models\PhpVersion::where('present', true)->get()->contains(fn ($v) => in_array($m[1], $v->pool_dirs ?? [], true));
    }

    /**
     * @return array<string, array{exists: bool, sha256: ?string, content: ?string}>
     */
    protected function readDisk(array $paths): array
    {
        $out = [];
        $stat = collect($this->agent->call('file.stat', ['paths' => $paths]))->keyBy('path');
        foreach ($paths as $path) {
            $s = $stat[$path] ?? [];
            if (($s['error'] ?? '') === 'denied') {
                throw new AgentException("{$path}: the agent policy does not allow this path", 'path_denied');
            }
            $exists = (bool) ($s['exists'] ?? false);
            $content = null;
            if ($exists) {
                $content = $this->agent->call('file.read', ['path' => $path])['content'] ?? '';
            }
            $out[$path] = ['exists' => $exists, 'sha256' => $exists ? ($s['sha256'] ?? null) : null, 'content' => $content];
        }
        return $out;
    }

    /**
     * After a successful deploy our view of the files must match the disk again,
     * otherwise the next drift check would flag our own write as external.
     */
    protected function recordFiles(Deployment $deployment, ?ConfigSnapshot $snapshot): void
    {
        $hooks = $deployment->diagnostics['hooks'] ?? [];
        foreach ($deployment->operations as $operation) {
            $path = $operation->path;
            if ($operation->action === 'delete') {
                ConfigurationFile::where('path', $path)->delete();
                continue;
            }
            if ($operation->action === 'rename') {
                ConfigurationFile::where('path', $operation->rename_to)->delete();
                $row = ConfigurationFile::where('path', $path)->first();
                $row?->update(['path' => $operation->rename_to, 'is_enabled' => $this->loadedByGlob($operation->rename_to), 'last_seen_at' => now()]);
                continue;
            }

            $file = $snapshot?->files->firstWhere('path', $path);
            $row = ConfigurationFile::firstOrNew(['path' => $path]);
            $row->fill([
                'ownership' => 'managed',
                'role' => $row->exists && $row->role ? $row->role : $this->roleFor($path, in_array($path, $hooks)),
                'sha256' => $operation->after_sha256,
                'disk_sha256' => $operation->after_sha256,
                'size' => strlen((string) $file?->after_content),
                'content' => $file?->after_content,
                'parse_status' => 'full',
                'parse_errors' => [],
                'is_enabled' => $row->exists ? ($row->is_enabled ?? true) : $this->loadedByGlob($path),
                'exists_on_disk' => true,
                'external_detected_at' => null,
                'last_seen_at' => now(),
                'mtime' => now(),
            ]);
            if (! $row->adopted_at && ! $this->layout->isManagedPath($path) && ! self::isPoolPath($path) && ! in_array($path, $hooks)) {
                $row->adopted_at = now();
            }
            $row->save();
        }
    }

    protected function roleFor(string $path, bool $hook): string
    {
        if ($hook) return 'hook';
        if (self::isPoolPath($path)) return 'php_pool';
        $managed = $this->layout->managedDir();
        return match (true) {
            str_starts_with($path, $managed . '/sites/00-better-nginx-') => 'other',
            str_starts_with($path, $managed . '/sites/') => 'site',
            str_starts_with($path, $managed . '/upstreams/') => 'upstream',
            str_starts_with($path, $managed . '/snippets/') => 'snippet',
            str_starts_with($path, $managed . '/auth/') => 'auth',
            default => 'other',
        };
    }

    protected function loadedByGlob(string $path): bool
    {
        if (self::isPoolPath($path)) {
            return str_ends_with($path, '.conf');
        }
        // sites/*.conf is what the hook includes, "x.conf.disabled" is how we turn a site off
        if ($this->layout->isManagedPath($path)) {
            return str_ends_with($path, '.conf') && ! str_starts_with($path, $this->layout->managedDir() . '/snippets/');
        }
        return true;
    }

    protected function reject(Deployment $deployment, string $status, array $diagnostics): Deployment
    {
        $deployment->update([
            'status' => $status,
            'restore_status' => 'not_needed',
            'diagnostics' => [...($deployment->diagnostics ?? []), ...$diagnostics],
            'finished_at' => now(),
        ]);
        Audit::record('config.deploy', $deployment, ['status' => $status, 'trigger' => $deployment->trigger, 'errors' => $diagnostics['errors'] ?? []], 'failure', $deployment->user_id);
        return $deployment;
    }

    protected function finish(Deployment $deployment, ?Operation $op): void
    {
        $ok = $deployment->succeeded();
        Audit::record('config.deploy', $deployment, [
            'status' => $deployment->status,
            'trigger' => $deployment->trigger,
            'test_only' => $deployment->test_only,
            'restore_status' => $deployment->restore_status,
            'paths' => $deployment->operations->pluck('path')->all(),
        ], $ok ? 'success' : 'failure', $deployment->user_id);

        if (! $ok && ! $deployment->test_only) {
            $badRestore = in_array($deployment->restore_status, ['restored_but_invalid', 'restore_failed']);
            PanelNotification::raise(
                $badRestore ? 'critical' : 'error',
                'Configuration deployment failed: ' . $deployment->summary,
                match (true) {
                    $deployment->restore_status === 'restore_failed' => 'The previous files could not be restored. Check the server now.',
                    $deployment->restore_status === 'restored_but_invalid' => 'The previous files were restored, but nginx -t fails on them too (it was already broken before this change).',
                    $deployment->restore_status === 'restored' => 'The previous configuration was restored and is live again.',
                    default => 'Nothing was changed on the server.',
                },
                'deployment',
                ['deployment_id' => $deployment->id, 'status' => $deployment->status],
            );
        }
        $op?->line($ok ? 'Done' : 'Failed: ' . $deployment->status, 100);
    }
}
