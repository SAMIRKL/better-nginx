<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ConfigOperation extends Model
{
    protected $fillable = ['deployment_id', 'path', 'action', 'rename_to', 'before_sha256', 'after_sha256', 'status'];

    public function deployment() { return $this->belongsTo(Deployment::class); }
}
