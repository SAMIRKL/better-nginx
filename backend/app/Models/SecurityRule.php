<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SecurityRule extends Model
{
    protected $fillable = ['website_id', 'type', 'enabled', 'settings'];

    protected $casts = ['enabled' => 'boolean', 'settings' => 'array'];

    public function website() { return $this->belongsTo(Website::class); }
}
