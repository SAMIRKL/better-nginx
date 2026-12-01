<?php

namespace App\Services\Config;

use App\Models\ConfigSnapshot;
use App\Models\ConfigurationFile;
use App\Models\Deployment;
use App\Services\Agent\AgentClient;
use App\Services\Audit\Audit;
use App\Services\Nginx\Parser\Parser;
use Illuminate\Support\Facades\DB;

/**
 * Ownership changes. None of these write to the server, except overwrite(),
 * which goes through the normal deployment pipeline.
 */
class ConfigAdopter
{
    public function __construct(protected AgentClient $agent, protected DeploymentService $deployments)
    {
    }

    /**
     * discovered -> managed. Takes a snapshot of the current content as the
     * recovery point, the file itself is not touched.
     */
    public function adopt(ConfigurationFile $file): ConfigurationFile
    {
        if ($file->ownership === 'managed') {
            return $file;
        }
        if ($file->ownership === 'external') {
            throw new \DomainException('This file changed outside Better Nginx. Accept or overwrite it instead.');
        }
        return $this->takeDiskVersion($file, 'adopt', 'config.adopt');
    }

    /**
     * external -> managed with the content that is on disk now (the admin reviewed
     * the outside change and wants to keep it).
     */
    public function accept(ConfigurationFile $file): ConfigurationFile
    {
        if ($file->ownership !== 'external') {
            throw new \DomainException('Only externally changed files can be accepted.');
        }
        if (! $file->exists_on_disk) {
            throw new \DomainException('The file no longer exists on disk. Overwrite it to put the managed version back.');
        }
        return $this->takeDiskVersion($file, 'accept_external', 'config.accept_external');
    }

    /**
     * external -> our last known version goes back on disk. Snapshot of the outside
     * version is taken by the deployment itself (before content).
     */
    public function overwrite(ConfigurationFile $file): Deployment
    {
        if ($file->ownership !== 'external') {
            throw new \DomainException('Only externally changed files can be overwritten.');
        }
        if ($file->content === null) {
            throw new \DomainException('There is no managed version of this file to restore.');
        }

        // the admin reviewed the outside version; if it changes again before the
        // deploy runs, that's a conflict and nothing is written
        $changes = (new ChangeSet())->overwriteExternal($file->path, $file->content);
        $deployment = $this->deployments->prepare(
            $changes,
            'overwrite_external',
            'Overwrite outside change of ' . basename($file->path),
            $file,
            mustMatch: [$file->path => $file->exists_on_disk ? (string) $file->disk_sha256 : ''],
        );
        return $deployment;
    }

    protected function takeDiskVersion(ConfigurationFile $file, string $reason, string $auditAction): ConfigurationFile
    {
        $disk = $this->agent->call('file.read', ['path' => $file->path]);
        if (! ($disk['exists'] ?? false)) {
            throw new \DomainException($file->path . ' does not exist on disk.');
        }
        $content = $disk['content'] ?? '';
        $doc = (new Parser())->parse($content, $file->path);

        DB::transaction(function () use ($file, $disk, $content, $doc, $reason) {
            $snapshot = ConfigSnapshot::create(['reason' => $reason, 'label' => basename($file->path), 'user_id' => auth()->id()]);
            $snapshot->files()->create([
                'path' => $file->path,
                'existed_before' => true,
                'before_content' => $content,
                'before_sha256' => $disk['sha256'],
                'exists_after' => true,
                'after_content' => $content,
                'after_sha256' => $disk['sha256'],
            ]);
            $file->update([
                'ownership' => 'managed',
                'sha256' => $disk['sha256'],
                'disk_sha256' => $disk['sha256'],
                'content' => $content,
                'size' => strlen($content),
                'parse_status' => $doc->ok() ? 'full' : 'failed',
                'parse_errors' => $doc->errors,
                'exists_on_disk' => true,
                'adopted_at' => $file->adopted_at ?? now(),
                'external_detected_at' => null,
                'last_seen_at' => now(),
            ]);
        });

        Audit::record($auditAction, $file, ['path' => $file->path, 'sha256' => $disk['sha256']]);
        return $file->refresh();
    }
}
