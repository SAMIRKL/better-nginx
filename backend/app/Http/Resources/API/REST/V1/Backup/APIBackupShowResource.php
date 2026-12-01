<?php

namespace App\Http\Resources\API\REST\V1\Backup;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class APIBackupShowResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            ...new APIBackupIndexResource($this->resource)->toArray($request),
            // paths and hashes only, file contents never leave the agent
            'files' => $this->manifest['files'] ?? [],
            'hostname' => $this->manifest['hostname'] ?? null,
        ];
    }
}
