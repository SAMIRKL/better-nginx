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
}
