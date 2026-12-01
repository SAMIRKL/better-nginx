<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProxyLocation extends Model
{
    protected $fillable = ['website_id', 'path', 'match', 'upstream_id', 'target', 'strip_prefix', 'websocket', 'cache', 'buffering', 'headers', 'timeouts', 'sort'];

    protected $casts = ['strip_prefix' => 'boolean', 'websocket' => 'boolean', 'cache' => 'boolean', 'buffering' => 'boolean', 'headers' => 'array', 'timeouts' => 'array'];

    public function website() { return $this->belongsTo(Website::class); }

    public function upstream() { return $this->belongsTo(Upstream::class); }
}
