<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class VirtualHost extends Model
{
    protected $fillable = ['website_id', 'configuration_file_id', 'block_index', 'line', 'server_names', 'listen', 'ssl', 'root', 'locations'];

    protected $casts = ['server_names' => 'array', 'listen' => 'array', 'ssl' => 'boolean', 'locations' => 'array'];

    public function website() { return $this->belongsTo(Website::class); }

    public function file() { return $this->belongsTo(ConfigurationFile::class, 'configuration_file_id'); }
}
