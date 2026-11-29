<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AuditLog extends Model
{
    const UPDATED_AT = null;

    protected $fillable = ['user_id', 'action', 'status', 'subject_type', 'subject_id', 'ip', 'user_agent', 'context'];

    protected $casts = ['context' => 'array'];

    public function user() { return $this->belongsTo(User::class); }

    public function subject() { return $this->morphTo(); }
}
