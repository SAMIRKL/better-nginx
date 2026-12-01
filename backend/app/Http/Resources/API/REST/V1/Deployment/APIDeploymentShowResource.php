<?php

namespace App\Http\Resources\API\REST\V1\Deployment;

use App\Services\Config\LineDiff;
use App\Services\Security\SiteSecurity;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class APIDeploymentShowResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $snapshot = $this->snapshot;
        $diagnostics = $this->diagnostics ?? [];

        return [
            ...new APIDeploymentIndexResource($this->resource)->toArray($request),
            'test_output' => $this->test_output,
            'reload_output' => $this->reload_output,
            'errors' => $diagnostics['errors'] ?? [],
            'warnings' => $diagnostics['warnings'] ?? [],
            'conflicts' => $diagnostics['conflicts'] ?? [],
            'restore_test' => $diagnostics['restore_test'] ?? null,
            'can_rollback' => $this->status === 'succeeded' && ! $this->test_only && $snapshot !== null,
            'snapshot_id' => $snapshot?->id,
            'operations' => $this->operations->map(fn ($o) => [
                'path' => $o->path,
                'action' => $o->action,
                'rename_to' => $o->rename_to,
                'before_sha256' => $o->before_sha256,
                'after_sha256' => $o->after_sha256,
                'status' => $o->status,
            ]),
            // before/after diff per file. contents come from the snapshot, never from disk
            'changes' => $snapshot ? $snapshot->files->map(fn ($f) => [
                'path' => $f->path,
                'existed_before' => $f->existed_before,
                'exists_after' => $f->exists_after,
                'stats' => LineDiff::stats($f->before_content, $f->exists_after ? $f->after_content : null),
                // htpasswd hashes are shown as "(hash hidden)"
                'hunks' => LineDiff::hunks(SiteSecurity::redact($f->before_content, $f->path), $f->exists_after ? SiteSecurity::redact($f->after_content, $f->path) : null),
            ]) : [],
        ];
    }
}
