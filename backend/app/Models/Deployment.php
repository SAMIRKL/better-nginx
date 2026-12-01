<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Deployment extends Model
{
    protected $table = 'deployment_history';

    protected $fillable = [
        'status', 'target', 'php_binary', 'php_unit', 'trigger', 'summary', 'subject_type', 'subject_id', 'test_only', 'reload', 'test_output', 'reload_output',
        'restore_status', 'diagnostics', 'user_id', 'operation_id', 'started_at', 'finished_at',
    ];

    protected $casts = [
        'test_only' => 'boolean',
        'reload' => 'boolean',
        'diagnostics' => 'array',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
    ];

    public function operations() { return $this->hasMany(ConfigOperation::class); }

    public function snapshot() { return $this->hasOne(ConfigSnapshot::class); }

    public function user() { return $this->belongsTo(User::class); }

    public function subject() { return $this->morphTo(); }

    public function isFinished(): bool
    {
        return ! in_array($this->status, ['pending', 'running']);
    }

    public function succeeded(): bool
    {
        return in_array($this->status, ['succeeded', 'tested']);
    }
}
