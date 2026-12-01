<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Certificate extends Model
{
    protected $fillable = [
        'name', 'source', 'status', 'domains', 'subject', 'issuer', 'serial', 'fingerprint_sha256', 'key_type', 'not_before',
        'not_after', 'cert_path', 'key_path', 'chain_path', 'managed', 'auto_renew', 'acme_challenge', 'acme_directory',
        'acme_email', 'acme_key_type', 'dns_provider_id', 'last_renewed_at', 'last_renew_attempt_at', 'last_error',
    ];

    protected $casts = [
        'domains' => 'array',
        'not_before' => 'datetime',
        'not_after' => 'datetime',
        'managed' => 'boolean',
        'auto_renew' => 'boolean',
        'last_renewed_at' => 'datetime',
        'last_renew_attempt_at' => 'datetime',
    ];

    public function events() { return $this->hasMany(CertificateEvent::class)->latest('id'); }

    public function websites() { return $this->hasMany(Website::class); }

    public function dnsProvider() { return $this->belongsTo(DnsProvider::class); }

    public function getDaysLeftAttribute(): ?int
    {
        return $this->not_after ? (int) floor(now()->diffInDays($this->not_after, false)) : null;
    }

    /**
     * Fields from the agent's certificate info (cert.inspect / acme.issue / cert.import).
     */
    public function fillFromInfo(array $info): self
    {
        $this->fill([
            'domains' => ($info['dns_names'] ?? []) ?: array_values(array_filter([$info['common_name'] ?? null])),
            'subject' => $info['subject'] ?? null,
            'issuer' => $info['issuer'] ?? null,
            'serial' => $info['serial'] ?? null,
            'fingerprint_sha256' => $info['fingerprint_sha256'] ?? null,
            'key_type' => $info['key_type'] ?? null,
            'not_before' => isset($info['not_before']) ? \Illuminate\Support\Carbon::parse($info['not_before']) : null,
            'not_after' => isset($info['not_after']) ? \Illuminate\Support\Carbon::parse($info['not_after']) : null,
        ]);
        $this->refreshStatus();
        return $this;
    }

    /**
     * certbot renews its own certificates, we only show them.
     */
    public function isCertbot(): bool
    {
        return str_starts_with((string) $this->cert_path, '/etc/letsencrypt/');
    }

    public function canRenew(): bool
    {
        return $this->source === 'acme' && $this->managed;
    }

    /**
     * Recompute status from the validity dates. pending/failed stay as they are until there's a cert.
     */
    public function refreshStatus(): void
    {
        if (! $this->not_after) {
            return;
        }
        $days = $this->days_left;
        $this->status = $days < 0 ? 'expired' : ($days <= 21 ? 'expiring' : 'valid');
    }
}
