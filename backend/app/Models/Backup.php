<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Backup extends Model
{
    protected $fillable = ['uuid', 'name', 'type', 'status', 'path', 'size', 'sha256', 'includes', 'manifest', 'error', 'verified_at', 'user_id',
        'archive_id', 'note', 'integrity'];

    protected $casts = ['includes' => 'array', 'manifest' => 'array', 'verified_at' => 'datetime'];

    public function user() { return $this->belongsTo(User::class); }

    /**
     * Made by a person (kept until deleted) or by the panel itself (retention applies).
     */
    public function isAutomatic(): bool
    {
        return $this->type !== 'manual';
    }
}
