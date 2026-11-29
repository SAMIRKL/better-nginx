<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ConfigSnapshotFile extends Model
{
    protected $fillable = ['config_snapshot_id', 'path', 'existed_before', 'before_content', 'before_sha256', 'exists_after', 'after_content', 'after_sha256'];

    protected $casts = ['existed_before' => 'boolean', 'exists_after' => 'boolean'];

    public function snapshot() { return $this->belongsTo(ConfigSnapshot::class, 'config_snapshot_id'); }
}
