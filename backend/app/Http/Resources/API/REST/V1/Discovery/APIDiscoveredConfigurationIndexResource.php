<?php

namespace App\Http\Resources\API\REST\V1\Discovery;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class APIDiscoveredConfigurationIndexResource extends JsonResource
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
            'configuration_file_id' => $this->configuration_file_id,
            'path' => $this->path,
            'role' => $this->file?->role,
            'ownership' => $this->file?->ownership,
            'is_enabled' => $this->file?->is_enabled,
            'is_symlink' => $this->file?->is_symlink,
            'real_path' => $this->file?->real_path,
            'sha256' => $this->sha256,
            'mtime' => $this->mtime,
            'server_blocks' => $this->server_blocks,
            'domains' => $this->domains ?? [],
            'listen' => $this->listen ?? [],
            'roots' => $this->roots ?? [],
            'ssl' => $this->ssl ?? [],
            'upstream_refs' => $this->upstream_refs ?? [],
            'php_fpm_refs' => $this->php_fpm_refs ?? [],
            'includes' => $this->includes ?? [],
            'log_paths' => $this->log_paths ?? [],
            'confidence' => $this->confidence,
            'status' => $this->status,
            'warnings' => $this->warnings ?? [],
        ];
    }
}
