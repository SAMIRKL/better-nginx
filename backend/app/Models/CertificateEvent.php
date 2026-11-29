<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CertificateEvent extends Model
{
    protected $fillable = ['certificate_id', 'action', 'status', 'message', 'log'];

    protected $casts = ['log' => 'array'];

    public function certificate() { return $this->belongsTo(Certificate::class); }
}
