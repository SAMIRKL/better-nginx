<?php

namespace App\Http\Resources\API\REST\V1\Discovery;

use App\Models\Setting;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class APIDiscoveryRunShowResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            ...new APIDiscoveryRunIndexResource($this->resource)->toArray($request),
            'nginx' => $this->nginx,
            'dump_exit_code' => $this->dump_exit_code,
            // stderr of nginx -T only has file:line diagnostics, no config content
            'dump_stderr' => $this->dump_stderr,
            'warnings' => $this->warnings ?? [],
            'capabilities' => Setting::get('nginx.capabilities', []),
            'configurations' => APIDiscoveredConfigurationIndexResource::collection($this->configurations),
            'services' => $this->services->map(fn ($s) => [
                'unit' => $s->unit,
                'kind' => $s->kind,
                'active_state' => $s->active_state,
                'sub_state' => $s->sub_state,
                'unit_file_state' => $s->unit_file_state,
                'main_pid' => $s->main_pid,
            ]),
        ];
    }
}
