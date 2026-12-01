<?php

namespace App\Http\Resources\API\REST\V1\Website;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class APIWebsiteIndexResource extends JsonResource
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
            'slug' => $this->slug,
            'type' => $this->type,
            'template' => $this->template,
            'template_version' => $this->template_version,
            'source' => $this->source,
            'status' => $this->status,
            'managed' => $this->isManaged(),
            'primary_domain' => $this->primary_domain,
            'domains' => $this->domains->pluck('name'),
            'ssl' => $this->certificate_id !== null,
            'certificate' => $this->certificate ? [
                'id' => $this->certificate->id,
                'name' => $this->certificate->name,
                'status' => $this->certificate->status,
                'not_after' => $this->certificate->not_after,
            ] : null,
            'https_redirect' => $this->https_redirect,
            'document_root' => $this->document_root,
            'php' => $this->phpVersion?->branch,
            'proxy_target' => $this->upstream ? 'upstream ' . $this->upstream->name : $this->setting('proxy_target'),
            'last_error' => $this->setting('last_error'),
            'last_deployed_at' => $this->last_deployed_at,
            'created_at' => $this->created_at,
        ];
    }
}
