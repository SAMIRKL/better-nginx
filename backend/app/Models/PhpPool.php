<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PhpPool extends Model
{
    protected $fillable = [
        'php_version_id', 'configuration_file_id', 'name', 'ownership', 'config_file', 'user', 'group', 'listen', 'listen_type',
        'listen_owner', 'listen_group', 'listen_mode', 'listener_ok', 'socket_stat', 'pm', 'pm_max_children', 'pm_start_servers',
        'pm_min_spare_servers', 'pm_max_spare_servers', 'pm_max_requests', 'pm_process_idle_timeout', 'php_settings', 'raw',
    ];

    protected $casts = ['listener_ok' => 'boolean', 'socket_stat' => 'array', 'php_settings' => 'array', 'raw' => 'array'];

    public function phpVersion() { return $this->belongsTo(PhpVersion::class); }

    public function file() { return $this->belongsTo(ConfigurationFile::class, 'configuration_file_id'); }

    public function websites() { return $this->hasMany(Website::class); }

    /**
     * What goes after fastcgi_pass.
     */
    public function getFastcgiPassAttribute(): ?string
    {
        if (! $this->listen) {
            return null;
        }
        if ($this->listen_type === 'unix') {
            return 'unix:' . $this->listen;
        }
        // listen = 9000 means 127.0.0.1:9000 for fpm
        return ctype_digit($this->listen) ? '127.0.0.1:' . $this->listen : $this->listen;
    }
}
