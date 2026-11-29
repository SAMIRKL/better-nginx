<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DiscoveryRun extends Model
{
    protected $fillable = ['status', 'nginx_found', 'nginx', 'dump_exit_code', 'dump_stderr', 'summary', 'warnings', 'error', 'operation_id', 'started_at', 'finished_at'];

    protected $casts = [
        'nginx_found' => 'boolean',
        'nginx' => 'array',
        'summary' => 'array',
        'warnings' => 'array',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
    ];

    public function configurations() { return $this->hasMany(DiscoveredConfiguration::class); }

    public function services() { return $this->hasMany(DiscoveredService::class); }

    /**
     * Latest run that actually found nginx and dumped config ok.
     */
    public static function latestSuccessful(): ?self
    {
        return static::where('status', 'completed')->latest('id')->first();
    }
}
