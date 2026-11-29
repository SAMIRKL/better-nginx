<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Upstream extends Model
{
    protected $fillable = ['name', 'source', 'method', 'hash_key', 'keepalive', 'settings', 'configuration_file_id'];

    protected $casts = ['settings' => 'array'];

    public function servers() { return $this->hasMany(UpstreamServer::class); }

    public function websites() { return $this->hasMany(Website::class); }

    public function file() { return $this->belongsTo(ConfigurationFile::class, 'configuration_file_id'); }
}
