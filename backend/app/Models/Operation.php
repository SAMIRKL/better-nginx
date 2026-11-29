<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Tracks a background job so the SPA can poll it.
 */
class Operation extends Model
{
    use HasUuids;

    protected $fillable = ['type', 'status', 'progress', 'log', 'result', 'error', 'subject_type', 'subject_id', 'user_id', 'started_at', 'finished_at'];

    protected $casts = [
        'log' => 'array',
        'result' => 'array',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
    ];

    public function subject() { return $this->morphTo(); }

    public function user() { return $this->belongsTo(User::class); }

    public static function start(string $type, ?Model $subject = null): self
    {
        return static::create([
            'type' => $type,
            'status' => 'queued',
            'progress' => 0,
            'log' => [],
            'subject_type' => $subject?->getMorphClass(),
            'subject_id' => $subject?->getKey(),
            'user_id' => auth()->id(),
        ]);
    }

    public function running(): self
    {
        $this->update(['status' => 'running', 'started_at' => now()]);
        return $this;
    }

    public function line(string $message, ?int $progress = null): self
    {
        $log = $this->log ?? [];
        $log[] = ['at' => now()->toIso8601String(), 'message' => $message];
        // don't let a chatty job blow the row up
        $this->log = array_slice($log, -200);
        if ($progress !== null) {
            $this->progress = max(0, min(100, $progress));
        }
        $this->save();
        return $this;
    }

    public function succeed(array $result = []): self
    {
        $this->update(['status' => 'succeeded', 'progress' => 100, 'result' => $result, 'finished_at' => now()]);
        return $this;
    }

    public function fail(string $error, array $result = []): self
    {
        $this->update(['status' => 'failed', 'error' => $error, 'result' => $result, 'finished_at' => now()]);
        return $this;
    }
}
