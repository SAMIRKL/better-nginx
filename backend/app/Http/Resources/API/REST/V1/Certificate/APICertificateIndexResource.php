<?php

namespace App\Http\Resources\API\REST\V1\Certificate;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Paths and details only. The key itself never leaves the agent.
 */
class APICertificateIndexResource extends JsonResource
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
            'status' => $this->status,
            'domains' => $this->domains ?? [],
            'issuer' => $this->issuer,
            'not_before' => $this->not_before,
            'not_after' => $this->not_after,
            'days_left' => $this->days_left,
            'key_type' => $this->key_type,
            'managed' => $this->managed,
            'certbot' => $this->isCertbot(),
            'auto_renew' => $this->auto_renew,
            'can_renew' => $this->canRenew(),
            'challenge' => $this->acme_challenge,
            'last_renewed_at' => $this->last_renewed_at,
            'last_error' => $this->last_error,
            'websites_count' => $this->websites_count ?? $this->websites()->count(),
            'created_at' => $this->created_at,
        ];
    }
}
