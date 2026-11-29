<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Backup extends Model
{
    protected $fillable = ['uuid', 'name', 'type', 'status', 'path', 'size', 'sha256', 'includes', 'manifest', 'error', 'verified_at', 'user_id'];

    protected $casts = ['includes' => 'array', 'manifest' => 'array', 'verified_at' => 'datetime'];

    public function user() { return $this->belongsTo(User::class); }
}
