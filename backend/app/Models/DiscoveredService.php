<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DiscoveredService extends Model
{
    protected $fillable = ['discovery_run_id', 'unit', 'kind', 'active_state', 'sub_state', 'unit_file_state', 'main_pid', 'exec_start', 'fragment_path'];

    public function run() { return $this->belongsTo(DiscoveryRun::class, 'discovery_run_id'); }
}
