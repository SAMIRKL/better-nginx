<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class UpstreamServer extends Model
{
    protected $fillable = ['upstream_id', 'address', 'weight', 'max_fails', 'fail_timeout', 'backup', 'down'];

    protected $casts = ['backup' => 'boolean', 'down' => 'boolean'];

    public function upstream() { return $this->belongsTo(Upstream::class); }
}
