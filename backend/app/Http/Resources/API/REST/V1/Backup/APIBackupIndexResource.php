<?php

namespace App\Http\Resources\API\REST\V1\Backup;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class APIBackupIndexResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'type' => $this->type,
            'status' => $this->status,
            'archive_id' => $this->archive_id,
            'components' => $this->includes,
            'note' => $this->note,
            'size' => $this->size,
            'sha256' => $this->sha256,
            'file_count' => isset($this->manifest['files']) ? count($this->manifest['files']) : null,
            'integrity' => $this->integrity,
            'verified_at' => $this->verified_at,
            'error' => $this->error,
            'user' => $this->user?->username,
            'automatic' => $this->isAutomatic(),
            'created_at' => $this->created_at,
        ];
    }
}
