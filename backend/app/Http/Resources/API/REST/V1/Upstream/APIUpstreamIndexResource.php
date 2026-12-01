<?php

namespace App\Http\Resources\API\REST\V1\Upstream;

use App\Services\Proxy\UpstreamManager;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class APIUpstreamIndexResource extends JsonResource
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
            'source' => $this->source,
            'method' => $this->method,
            'hash_key' => $this->hash_key,
            'consistent' => (bool) ($this->settings['consistent'] ?? false),
            'keepalive' => $this->keepalive,
            'servers' => $this->servers->map(fn ($s) => [
                'address' => $s->address,
                'weight' => $s->weight,
                'max_fails' => $s->max_fails,
                'fail_timeout' => $s->fail_timeout,
                'backup' => $s->backup,
                'down' => $s->down,
            ]),
            'used_by' => app(UpstreamManager::class)->usedBy($this->resource),
            'file' => $this->file ? ['id' => $this->file->id, 'path' => $this->file->path, 'ownership' => $this->file->ownership] : null,
            'updated_at' => $this->updated_at,
        ];
    }
}
