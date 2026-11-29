<?php

namespace App\Http\Resources\API\REST\V1\ConfigurationFile;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class APIConfigurationFileIndexResource extends JsonResource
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
            'path' => $this->path,
            'real_path' => $this->real_path,
            'is_symlink' => $this->is_symlink,
            'ownership' => $this->ownership,
            'role' => $this->role,
            'sha256' => $this->sha256,
            'size' => $this->size,
            'mtime' => $this->mtime,
            'parse_status' => $this->parse_status,
            'is_enabled' => $this->is_enabled,
            'exists_on_disk' => $this->exists_on_disk,
            'writable' => $this->isWritable(),
            'adopted_at' => $this->adopted_at,
            'external_detected_at' => $this->external_detected_at,
            'last_seen_at' => $this->last_seen_at,
        ];
    }
}
