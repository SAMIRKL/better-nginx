<?php

namespace App\Http\Resources\API\REST\V1\Php;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class APIPhpVersionIndexResource extends JsonResource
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
            'branch' => $this->branch,
            'version' => $this->version,
            'cli_version' => $this->cli_version,
            'fpm_available' => $this->fpm_available,
            'fpm_binary' => $this->fpm_binary,
            'cli_binary' => $this->cli_binary,
            'fpm_service' => $this->fpm_service,
            'fpm_status' => $this->fpm_status,
            'fpm_config_file' => $this->fpm_config_file,
            'ini_path' => $this->ini_path,
            'pool_dirs' => $this->pool_dirs ?? [],
            'extensions' => $this->extensions ?? [],
            'websites_count' => $this->websites_count ?? 0,
            'pools' => APIPhpPoolIndexResource::collection($this->whenLoaded('pools')),
            'discovered_at' => $this->discovered_at,
        ];
    }
}
