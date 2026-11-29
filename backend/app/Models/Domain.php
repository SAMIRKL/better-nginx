<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Domain extends Model
{
    protected $fillable = ['website_id', 'name', 'is_primary'];

    protected $casts = ['is_primary' => 'boolean'];

    public function website() { return $this->belongsTo(Website::class); }
}
