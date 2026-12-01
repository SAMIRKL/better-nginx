<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PanelNotification extends Model
{
    protected $table = 'notifications';

    protected $fillable = ['level', 'title', 'message', 'category', 'context', 'read_at'];

    protected $casts = ['context' => 'array', 'read_at' => 'datetime'];

    public static function raise(string $level, string $title, ?string $message = null, ?string $category = null, array $context = []): self
    {
        return static::create(compact('level', 'title', 'message', 'category', 'context'));
    }

    /**
     * For conditions checked every minute (nginx down, disk full): one notification
     * while it lasts, not one per check. A new one comes once the last is read and
     * $hours have passed, or after clear() saw the condition go away.
     */
    public static function raiseOnce(string $key, string $level, string $title, ?string $message = null, ?string $category = null, array $context = [], int $hours = 24): ?self
    {
        $recent = static::where('context->dedupe', $key)
            ->where(fn ($q) => $q->whereNull('read_at')->orWhere('created_at', '>=', now()->subHours($hours)))
            ->exists();
        if ($recent) {
            return null;
        }
        return static::raise($level, $title, $message, $category, $context + ['dedupe' => $key]);
    }

    /**
     * The condition is over: the next time it happens is news again.
     */
    public static function clear(string $key): void
    {
        static::where('context->dedupe', $key)->get()->each(function (self $n) {
            $ctx = $n->context;
            $ctx['dedupe_cleared'] = $ctx['dedupe'];
            unset($ctx['dedupe']);
            $n->update(['context' => $ctx]);
        });
    }
}
