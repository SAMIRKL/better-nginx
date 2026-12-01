<?php

namespace App\Http\Resources\API\REST\V1\Website;

use App\Http\Resources\API\REST\V1\Deployment\APIDeploymentIndexResource;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class APIWebsiteShowResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            ...new APIWebsiteIndexResource($this->resource)->toArray($request),
            'http2' => $this->http2,
            'php_pool' => $this->phpPool ? ['id' => $this->phpPool->id, 'name' => $this->phpPool->name, 'listen' => $this->phpPool->listen, 'listener_ok' => $this->phpPool->listener_ok] : null,
            'php_pool_id' => $this->php_pool_id,
            'upstream_id' => $this->upstream_id,
            'certificate_id' => $this->certificate_id,
            'settings' => [
                'proxy_target' => $this->setting('proxy_target'),
                'websocket' => $this->setting('websocket'),
                'client_max_body_size' => $this->setting('client_max_body_size'),
                'ipv6' => (bool) $this->setting('ipv6', false),
                'proxy_connect_timeout' => $this->setting('proxy_connect_timeout'),
                'proxy_read_timeout' => $this->setting('proxy_read_timeout'),
                'proxy_send_timeout' => $this->setting('proxy_send_timeout'),
                'proxy_buffering' => $this->setting('proxy_buffering'),
                'proxy_cache' => (bool) $this->setting('proxy_cache', false),
                'proxy_cache_valid' => $this->setting('proxy_cache_valid'),
                'proxy_headers' => $this->setting('proxy_headers') ?? [],
            ],
            'routes' => $this->proxyLocations->map(fn ($r) => [
                'path' => $r->path,
                'match' => $r->match,
                'target' => $r->target,
                'upstream_id' => $r->upstream_id,
                'upstream' => $r->upstream?->name,
                'websocket' => $r->websocket,
                'strip_prefix' => $r->strip_prefix,
            ]),
            'custom_directives' => $this->custom_directives,
            'custom_config' => $this->custom_config,
            'access_log' => $this->access_log ?: ($this->source === 'managed' ? "/var/log/nginx/{$this->slug}.access.log" : null),
            'error_log' => $this->error_log ?: ($this->source === 'managed' ? "/var/log/nginx/{$this->slug}.error.log" : null),
            'file' => $this->file ? [
                'id' => $this->file->id,
                'path' => $this->file->path,
                'ownership' => $this->file->ownership,
                'is_enabled' => $this->file->is_enabled,
            ] : null,
            'virtual_hosts' => $this->virtualHosts->map(fn ($v) => [
                'file' => $v->file?->path,
                'line' => $v->line,
                'server_names' => $v->server_names ?? [],
                'listen' => $v->listen ?? [],
                'ssl' => $v->ssl,
                'root' => $v->root,
            ]),
            'deployments' => APIDeploymentIndexResource::collection($this->deployments()->with(['operations', 'user'])->limit(10)->get()),
        ];
    }
}
