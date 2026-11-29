<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SystemService extends Model
{
    protected $fillable = ['unit', 'kind', 'label', 'active_state', 'sub_state', 'unit_file_state', 'main_pid', 'exec_start', 'fragment_path', 'last_checked_at'];

    protected $casts = ['last_checked_at' => 'datetime'];
}
