<?php

namespace App\Http\Resources\API\REST\V1\Deployment;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class APIDeploymentIndexResource extends JsonResource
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
            'target' => $this->target,
            'trigger' => $this->trigger,
            'summary' => $this->summary,
            'test_only' => $this->test_only,
            'restore_status' => $this->restore_status,
            'files' => $this->operations->pluck('path'),
            'user' => $this->user ? ['id' => $this->user->id, 'name' => $this->user->name] : null,
            'operation_id' => $this->operation_id,
            'started_at' => $this->started_at,
            'finished_at' => $this->finished_at,
            'created_at' => $this->created_at,
        ];
    }
}
