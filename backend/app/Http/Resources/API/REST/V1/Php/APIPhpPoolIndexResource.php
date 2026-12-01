<?php

namespace App\Http\Resources\API\REST\V1\Php;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class APIPhpPoolIndexResource extends JsonResource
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
            'php_version_id' => $this->php_version_id,
            'name' => $this->name,
            'ownership' => $this->ownership,
            'managed' => $this->ownership === 'managed',
            'config_file' => $this->config_file,
            'file_id' => $this->configuration_file_id,
            'user' => $this->user,
            'group' => $this->group,
            'listen' => $this->listen,
            'listen_type' => $this->listen_type,
            'listen_owner' => $this->listen_owner,
            'listen_group' => $this->listen_group,
            'listen_mode' => $this->listen_mode,
            // false = the socket / port isn't there: php-fpm is stopped or the pool failed
            'listener_ok' => $this->listener_ok,
            'pm' => $this->pm,
            'pm_max_children' => $this->pm_max_children,
            'pm_start_servers' => $this->pm_start_servers,
            'pm_min_spare_servers' => $this->pm_min_spare_servers,
            'pm_max_spare_servers' => $this->pm_max_spare_servers,
            'pm_max_requests' => $this->pm_max_requests,
            'pm_process_idle_timeout' => $this->pm_process_idle_timeout,
            'php_settings' => (object) ($this->php_settings ?? []),
            'websites' => $this->whenLoaded('websites', fn () => $this->websites->map(fn ($w) => ['id' => $w->id, 'name' => $w->name, 'primary_domain' => $w->primary_domain])),
            'updated_at' => $this->updated_at,
        ];
    }
}
