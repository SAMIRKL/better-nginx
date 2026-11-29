<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PhpVersion extends Model
{
    protected $fillable = [
        'key', 'branch', 'version', 'cli_version', 'fpm_binary', 'cli_binary', 'fpm_service', 'fpm_status', 'fpm_config_file',
        'ini_path', 'cli_ini_path', 'conf_dir', 'pool_dirs', 'extensions', 'fpm_available', 'present', 'discovered_at',
    ];

    protected $casts = ['pool_dirs' => 'array', 'extensions' => 'array', 'fpm_available' => 'boolean', 'present' => 'boolean', 'discovered_at' => 'datetime'];

    public function pools() { return $this->hasMany(PhpPool::class); }

    public function websites() { return $this->hasMany(Website::class); }
}
