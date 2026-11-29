<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SiteTemplate extends Model
{
    protected $fillable = ['name', 'version', 'type', 'label', 'description', 'content', 'is_builtin'];

    protected $casts = ['is_builtin' => 'boolean'];

    public static function latestOf(string $name): ?self
    {
        return static::where('name', $name)->orderByDesc('version')->first();
    }
}
