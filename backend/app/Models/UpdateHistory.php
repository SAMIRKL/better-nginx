<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class UpdateHistory extends Model
{
    protected $table = 'update_history';

    protected $fillable = ['from_version', 'to_version', 'status', 'log', 'backup_id'];

    protected $casts = ['log' => 'array'];
}
