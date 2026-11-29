<?php

namespace App\Http\Resources\API\REST\V1\Discovery;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class APIDiscoveryRunIndexResource extends JsonResource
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
            'status' => $this->status,
            'nginx_found' => $this->nginx_found,
            'nginx_version' => $this->nginx['version'] ?? null,
            'summary' => $this->summary,
            'warnings_count' => count($this->warnings ?? []),
            'error' => $this->error,
            'operation_id' => $this->operation_id,
            'started_at' => $this->started_at,
            'finished_at' => $this->finished_at,
        ];
    }
}
