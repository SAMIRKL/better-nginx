<?php

namespace App\Http\Resources\API\REST\V1\User;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class APIUserShowResource extends JsonResource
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
            'username' => $this->username,
            'email' => $this->email,
            'role' => $this->role,
            'locale' => $this->locale,
            'last_login_at' => $this->last_login_at,
            'last_login_ip' => $this->last_login_ip,
            'password_changed_at' => $this->password_changed_at,
            'created_at' => $this->created_at,
        ];
    }
}
