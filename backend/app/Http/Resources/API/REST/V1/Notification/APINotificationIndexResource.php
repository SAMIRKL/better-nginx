<?php

namespace App\Http\Resources\API\REST\V1\Notification;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class APINotificationIndexResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $context = $this->context ?? [];
        // dedupe keys are bookkeeping, not something to show
        unset($context['dedupe'], $context['dedupe_cleared']);

        return [
            'id' => $this->id,
            'level' => $this->level,
            'title' => $this->title,
            'message' => $this->message,
            'category' => $this->category,
            'context' => (object) $context,
            'read' => $this->read_at !== null,
            'read_at' => $this->read_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
