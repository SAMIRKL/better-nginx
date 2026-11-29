<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MonitoringMetric extends Model
{
    public $timestamps = false;

    protected $fillable = ['metric', 'label', 'value', 'recorded_at'];

    protected $casts = ['value' => 'float', 'recorded_at' => 'datetime'];
}
