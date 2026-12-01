<?php

namespace App\Http\Resources\API\REST\V1\Certificate;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class APICertificateShowResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            ...new APICertificateIndexResource($this->resource)->toArray($request),
            'subject' => $this->subject,
            'serial' => $this->serial,
            'fingerprint_sha256' => $this->fingerprint_sha256,
            'cert_path' => $this->cert_path,
            'key_path' => $this->key_path,
            'chain_path' => $this->chain_path,
            'acme_directory' => $this->acme_directory,
            'acme_email' => $this->acme_email,
            'acme_key_type' => $this->acme_key_type,
            'dns_provider' => $this->dnsProvider ? ['id' => $this->dnsProvider->id, 'name' => $this->dnsProvider->name, 'driver' => $this->dnsProvider->driver] : null,
            'last_renew_attempt_at' => $this->last_renew_attempt_at,
            'websites' => $this->websites->map(fn ($w) => ['id' => $w->id, 'name' => $w->name, 'primary_domain' => $w->primary_domain, 'status' => $w->status, 'https_redirect' => $w->https_redirect]),
            'events' => $this->events()->limit(30)->get()->map(fn ($e) => [
                'id' => $e->id,
                'action' => $e->action,
                'status' => $e->status,
                'message' => $e->message,
                'log' => $e->log ?? [],
                'created_at' => $e->created_at,
            ]),
        ];
    }
}
