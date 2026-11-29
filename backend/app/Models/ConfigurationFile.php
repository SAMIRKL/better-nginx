<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ConfigurationFile extends Model
{
    protected $fillable = [
        'path', 'real_path', 'is_symlink', 'ownership', 'role', 'sha256', 'size', 'mtime', 'content', 'parse_status', 'parse_errors', 'is_enabled',
        'exists_on_disk', 'adopted_at', 'external_detected_at', 'disk_sha256', 'last_seen_at',
    ];

    protected $hidden = ['content'];

    protected $casts = [
        'mtime' => 'datetime',
        'parse_errors' => 'array',
        'is_enabled' => 'boolean',
        'is_symlink' => 'boolean',
        'exists_on_disk' => 'boolean',
        'adopted_at' => 'datetime',
        'external_detected_at' => 'datetime',
        'last_seen_at' => 'datetime',
    ];

    public function websites() { return $this->hasMany(Website::class); }

    public function virtualHosts() { return $this->hasMany(VirtualHost::class); }

    public function discoveries() { return $this->hasMany(DiscoveredConfiguration::class); }

    public function isManaged(): bool
    {
        return $this->ownership === 'managed';
    }

    public function isWritable(): bool
    {
        // discovered and external files are read only until someone adopts them
        return $this->ownership === 'managed';
    }

    public function scopeManaged($query)
    {
        return $query->where('ownership', 'managed');
    }
}
