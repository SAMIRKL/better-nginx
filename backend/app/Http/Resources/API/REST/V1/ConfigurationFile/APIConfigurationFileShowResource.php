<?php

namespace App\Http\Resources\API\REST\V1\ConfigurationFile;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class APIConfigurationFileShowResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $latest = $this->discoveries()->latest('id')->first();
        return [
            ...new APIConfigurationFileIndexResource($this->resource)->toArray($request),
            'content' => \App\Services\Security\SiteSecurity::redact($this->content, $this->path),
            'sha256' => $this->sha256,
            // what the editor may do with it
            'edit_blocked' => app(\App\Services\Config\ConfigEditor::class)->blockedReason($this->resource),
            'parse_errors' => $this->parse_errors ?? [],
            'disk_sha256' => $this->disk_sha256,
            'analysis' => $latest ? [
                'server_blocks' => $latest->server_blocks,
                'domains' => $latest->domains ?? [],
                'includes' => $latest->includes ?? [],
                'confidence' => $latest->confidence,
                'status' => $latest->status,
                'warnings' => $latest->warnings ?? [],
            ] : null,
            'websites' => $this->websites->map(fn ($w) => ['id' => $w->id, 'name' => $w->name, 'source' => $w->source]),
        ];
    }
}
