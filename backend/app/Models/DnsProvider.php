<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DnsProvider extends Model
{
    protected $fillable = ['name', 'driver', 'credentials'];

    protected $hidden = ['credentials'];

    protected $casts = ['credentials' => 'encrypted:array'];
}
