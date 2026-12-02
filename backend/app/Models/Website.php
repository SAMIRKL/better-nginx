<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class Website extends Model
{
    /** @use HasFactory<\Database\Factories\WebsiteFactory> */
    use HasFactory;

    protected $fillable = [
        'name', 'slug', 'type', 'source', 'status', 'template', 'template_version', 'document_root', 'php_version_id',
        'php_pool_id', 'certificate_id', 'upstream_id', 'configuration_file_id', 'https_redirect', 'http2', 'access_log',
        'error_log', 'settings', 'custom_directives', 'custom_config', 'last_deployed_at',
    ];

    protected $casts = [
        'https_redirect' => 'boolean',
        'http2' => 'boolean',
        'settings' => 'array',
        'last_deployed_at' => 'datetime',
    ];

    public function domains() { return $this->hasMany(Domain::class)->orderByDesc('is_primary')->orderBy('id'); }

    public function phpVersion() { return $this->belongsTo(PhpVersion::class); }

    public function phpPool() { return $this->belongsTo(PhpPool::class); }

    public function certificate() { return $this->belongsTo(Certificate::class); }

    public function upstream() { return $this->belongsTo(Upstream::class); }

    public function file() { return $this->belongsTo(ConfigurationFile::class, 'configuration_file_id'); }

    public function virtualHosts() { return $this->hasMany(VirtualHost::class); }

    public function proxyLocations() { return $this->hasMany(ProxyLocation::class)->orderBy('sort'); }

    public function securityRules() { return $this->hasMany(SecurityRule::class); }

    public function deployments() { return $this->morphMany(Deployment::class, 'subject')->latest('id'); }

    public function setSlugAttribute(string $value)
    {
        // slugs end up as file names under the managed dir, keep them boring
        $this->attributes['slug'] = strtolower(trim(preg_replace('/[^A-Za-z0-9-]+/', '-', $value), '-'));
    }

    public function getPrimaryDomainAttribute(): ?string
    {
        return $this->domains->firstWhere('is_primary', true)?->name ?? $this->domains->first()?->name;
    }

    /**
     * The panel generates this website's config from its settings. An imported
     * website stays imported even after its file was adopted: it is edited in
     * place (ImportedSiteEditor), never re-rendered from a template.
     */
    public function isManaged(): bool
    {
        return $this->source === 'managed';
    }

    public function setting(string $key, mixed $default = null): mixed
    {
        return data_get($this->settings ?? [], $key, $default);
    }
}
