<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DiscoveredConfiguration extends Model
{
    protected $fillable = [
        'discovery_run_id', 'configuration_file_id', 'path', 'sha256', 'mtime', 'server_blocks', 'domains', 'listen',
        'roots', 'ssl', 'upstream_refs', 'php_fpm_refs', 'includes', 'log_paths', 'confidence', 'status', 'warnings',
    ];

    protected $casts = [
        'mtime' => 'datetime',
        'domains' => 'array',
        'listen' => 'array',
        'roots' => 'array',
        'ssl' => 'array',
        'upstream_refs' => 'array',
        'php_fpm_refs' => 'array',
        'includes' => 'array',
        'log_paths' => 'array',
        'warnings' => 'array',
    ];

    public function run() { return $this->belongsTo(DiscoveryRun::class, 'discovery_run_id'); }

    public function file() { return $this->belongsTo(ConfigurationFile::class, 'configuration_file_id'); }
}
