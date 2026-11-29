<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ConfigSnapshot extends Model
{
    protected $fillable = ['deployment_id', 'reason', 'label', 'user_id'];

    public function files() { return $this->hasMany(ConfigSnapshotFile::class); }

    public function deployment() { return $this->belongsTo(Deployment::class); }

    public function user() { return $this->belongsTo(User::class); }
}
