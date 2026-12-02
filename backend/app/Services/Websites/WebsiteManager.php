<?php

namespace App\Services\Websites;

use App\Models\ConfigurationFile;
use App\Models\Deployment;
use App\Models\Domain;
use App\Models\Operation;
use App\Models\Setting;
use App\Models\ProxyLocation;
use App\Models\Website;
use App\Services\Audit\Audit;
use App\Services\Config\ChangeSet;
use App\Services\Config\DeploymentService;
use App\Services\Config\LineDiff;
use App\Services\Config\ManagedLayout;
use App\Services\Config\TemplateException;
use App\Services\Security\SiteSecurity;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Every website action is a deployment. The website row only changes state
 * (enabled, disabled, gone) once that deployment really succeeded, see deployed().
 */
class WebsiteManager
{
    // reverse proxy settings kept in websites.settings
    const PROXY_SETTINGS = ['proxy_connect_timeout', 'proxy_read_timeout', 'proxy_send_timeout', 'proxy_buffering',
        'proxy_cache', 'proxy_cache_valid', 'proxy_headers'];

    public function __construct(
        protected DeploymentService $deployments,
        protected ManagedLayout $layout,
        protected WebsiteConfigBuilder $builder,
        protected TemplateRepository $templates,
    ) {
    }

    public function sitePath(Website $website, ?bool $enabled = null): string
    {
        $dir = $this->layout->dir('sites');
        if (! $dir) {
            throw new WebsiteException('The nginx configuration location is unknown. Run discovery first.');
        }
        $enabled ??= $website->status !== 'disabled';
        return $dir . '/' . $website->slug . '.conf' . ($enabled ? '' : '.disabled');
    }

    /**
     * Shared http level definitions. They sit in sites/ because the sites glob is
     * the one include every integration mode has (hook, nginx.conf, another file).
     * "00-" sorts it first, though nginx resolves variables after reading everything.
     */
    public function commonPath(): string
    {
        return $this->layout->dir('sites') . '/00-better-nginx-common.conf';
    }

    /**
     * @return array{website: Website, deployment: Deployment, operation: ?Operation}
     */
    public function create(array $data): array
    {
        $website = DB::transaction(function () use ($data) {
            $website = new Website(['source' => 'managed', 'status' => 'pending']);
            $this->fill($website, $data);
            // file name follows the main domain, that's what people look for in sites/
            $website->slug = $this->uniqueSlug($data['slug'] ?? $this->normalizeDomains($data['domains'])[0]);
            $website->save();
            $this->syncDomains($website, $data['domains']);
            if (isset($data['routes'])) {
                $this->syncRoutes($website, $data['routes']);
            }
            return $website->refresh();
        });
        try {
            $result = $this->deploy($website, 'create', 'Create website ' . $website->primary_domain);
        } catch (WebsiteException $e) {
            $website->delete();
            throw $e;
        }
        if ($result['operation'] === null) {
            // refused before anything was written: there is no website to keep around
            $website->delete();
        }
        return $result;
    }

    public function update(Website $website, array $data): array
    {
        $this->assertManaged($website);
        $previous = [
            'attributes' => $website->getAttributes(),
            'domains' => $website->domains->pluck('name')->all(),
            'routes' => $this->routesOf($website),
        ];
        DB::transaction(function () use ($website, $data) {
            $this->fill($website, $data);
            $website->save();
            if (isset($data['domains'])) {
                $this->syncDomains($website, $data['domains']);
            }
            if (isset($data['routes'])) {
                $this->syncRoutes($website, $data['routes']);
            }
        });
        $website->refresh();
        try {
            return $this->deploy($website, 'update', 'Update website ' . $website->primary_domain, $previous);
        } catch (WebsiteException $e) {
            $this->restorePrevious($website, $previous);
            throw $e;
        }
    }

    /**
     * Security tab. Stored in settings.security and deployed like any other update,
     * so a rejected config puts the old settings back.
     */
    public function updateSecurity(Website $website, array $security): array
    {
        $this->assertManaged($website);
        if ($website->type === 'custom') {
            throw new WebsiteException('A custom website is written by hand. Put its security directives in its server block.');
        }
        $previous = [
            'attributes' => $website->getAttributes(),
            'domains' => $website->domains->pluck('name')->all(),
            'routes' => $this->routesOf($website),
        ];
        $settings = $website->settings ?? [];
        $settings['security'] = $security;
        $website->settings = $settings;
        $website->save();
        try {
            return $this->deploy($website, 'update', 'Security settings of ' . $website->primary_domain, $previous);
        } catch (WebsiteException $e) {
            $this->restorePrevious($website, $previous);
            throw $e;
        }
    }

    public function setEnabled(Website $website, bool $enabled): array
    {
        $this->assertManaged($website);
        $from = $this->sitePath($website, ! $enabled);
        $to = $this->sitePath($website, $enabled);
        $changes = (new ChangeSet())->rename($from, $to);
        return $this->dispatch($website, $changes, $enabled ? 'enable' : 'disable', ($enabled ? 'Enable ' : 'Disable ') . $website->primary_domain);
    }

    /**
     * Removes the nginx config only. The document root, logs and certificates stay.
     */
    public function delete(Website $website): array
    {
        if ($website->source === 'imported') {
            // imported = only our record goes. The file may hold other sites too, and
            // even after it was adopted for editing we never delete it from here
            Audit::record('website.forget', $website, ['name' => $website->name]);
            $website->delete();
            return ['website' => $website, 'deployment' => null, 'operation' => null];
        }
        $this->assertManaged($website);
        if ($website->status === 'error' && ! $website->configuration_file_id) {
            // the first deploy never made it to disk, nothing to remove there
            Audit::record('website.delete', $website, ['name' => $website->name, 'deployed' => false]);
            $website->delete();
            return ['website' => $website, 'deployment' => null, 'operation' => null];
        }
        $changes = (new ChangeSet())->delete($this->sitePath($website));
        // its htpasswd and its zones in the common file go with it
        $auth = ConfigurationFile::where('path', SiteSecurity::authFilePath($website))->first();
        if ($auth && $auth->exists_on_disk && $auth->isManaged()) {
            $changes->delete($auth->path);
        }
        $this->ensureCommon($changes, null, $website->id);
        return $this->dispatch($website, $changes, 'delete', 'Delete website ' . $website->primary_domain);
    }

    public function clone(Website $source, string $name, array $domains): array
    {
        $this->assertManaged($source);
        $data = [
            'name' => $name,
            'domains' => $domains,
            'template' => $source->template,
            'document_root' => $source->document_root,
            'php_pool_id' => $source->php_pool_id,
            'upstream_id' => $source->upstream_id,
            'proxy_target' => $source->setting('proxy_target'),
            'websocket' => $source->setting('websocket'),
            'client_max_body_size' => $source->setting('client_max_body_size'),
            'ipv6' => $source->setting('ipv6'),
            'http2' => $source->http2,
            'custom_directives' => $source->custom_directives,
            'custom_config' => $source->custom_config,
            'routes' => $this->routesOf($source),
            // the certificate is for the old domains, so no tls on the copy
        ];
        foreach (self::PROXY_SETTINGS as $key) {
            $data[$key] = $source->setting($key);
        }
        $result = $this->create($data);
        Audit::record('website.clone', $result['website'], ['from' => $source->id]);
        return $result;
    }

    /**
     * Render without saving anything. $data is the same as create/update.
     */
    public function preview(array $data, ?Website $existing = null): array
    {
        $website = $existing ? $existing->replicate() : new Website(['source' => 'managed', 'status' => 'pending']);
        if ($existing) {
            $website->id = $existing->id;
            $website->slug = $existing->slug;
            $website->status = $existing->status;
            $website->setRelation('domains', $existing->domains);
        } else {
            $website->id = 0;
            $website->slug = $this->uniqueSlug($data['slug'] ?? $this->normalizeDomains($data['domains'] ?? [])[0] ?? 'site');
        }
        $this->fill($website, $data);
        if (isset($data['domains'])) {
            $website->setRelation('domains', collect($this->normalizeDomains($data['domains']))->map(fn ($d, $i) => new Domain(['name' => $d, 'is_primary' => $i === 0])));
        }
        if (isset($data['routes'])) {
            $website->setRelation('proxyLocations', collect($data['routes'])->map(fn ($r) => new ProxyLocation([
                'path' => $r['path'], 'match' => $r['match'] ?? 'prefix', 'target' => $r['target'] ?? null,
                'upstream_id' => $r['upstream_id'] ?? null, 'websocket' => (bool) ($r['websocket'] ?? false),
                'strip_prefix' => (bool) ($r['strip_prefix'] ?? false),
            ])));
        } elseif ($existing) {
            $website->setRelation('proxyLocations', $existing->proxyLocations);
        }
        foreach (['phpPool', 'certificate', 'upstream'] as $relation) {
            $website->unsetRelation($relation);
        }

        $content = $this->builder->build($website);
        $path = $this->sitePath($website);
        $current = $existing ? ConfigurationFile::where('path', $path)->value('content') : null;
        return [
            'path' => $path,
            'content' => $content,
            'stats' => LineDiff::stats($current, $content),
            'hunks' => $existing ? LineDiff::hunks($current, $content) : [],
            'conflicts' => $this->domainConflicts($website->domains->pluck('name')->all(), $existing?->id),
        ];
    }

    /**
     * Domains another website or an existing server block already answers for.
     * nginx only warns about duplicate names and serves the first block, so a
     * "blocking" conflict means our site would silently never be reached.
     *
     * @return array<int, array{domain: string, blocking: bool, website_id: ?int, website: ?string, file: ?string}>
     */
    public function domainConflicts(array $domains, ?int $ignoreWebsite = null): array
    {
        $domains = $this->normalizeDomains($domains);
        $conflicts = [];
        $taken = Domain::whereIn('name', $domains)
            ->when($ignoreWebsite, fn ($q) => $q->where('website_id', '!=', $ignoreWebsite))
            ->with('website')->get();
        foreach ($taken as $d) {
            $conflicts[$d->name] = ['domain' => $d->name, 'blocking' => in_array($d->website?->status, ['enabled', 'pending']), 'website_id' => $d->website_id, 'website' => $d->website?->name, 'file' => null];
        }

        // server blocks from the last discovery that no website record covers
        foreach (Setting::get('discovery.servers', []) as $server) {
            if ($this->layout->isManagedPath($server['file'] ?? '')) {
                continue; // ours, covered by the domains table above
            }
            foreach (array_intersect($domains, $server['server_names'] ?? []) as $name) {
                $conflicts[$name] ??= [
                    'domain' => $name,
                    'blocking' => (bool) ($server['loaded'] ?? false),
                    'website_id' => null,
                    'website' => null,
                    'file' => $server['file'] . ':' . ($server['line'] ?? 0),
                ];
            }
        }
        return array_values($conflicts);
    }

    /**
     * Called by DeployConfigJob once the deployment finished.
     */
    public function deployed(Website $website, Deployment $deployment): void
    {
        $intent = $deployment->diagnostics['meta']['intent'] ?? 'update';
        if ($intent === 'edit_config') {
            // an imported website's own file, edited in place
            app(ImportedSiteEditor::class)->deployed($website, $deployment);
            return;
        }
        $ok = $deployment->status === 'succeeded';

        if (! $ok) {
            // the old config is what's live, so the record goes back to describing it
            if ($intent === 'update' && ($previous = $deployment->diagnostics['meta']['previous'] ?? null)) {
                $this->restorePrevious($website, $previous);
            }
            $settings = $website->settings ?? [];
            $settings['last_error'] = ['deployment_id' => $deployment->id, 'status' => $deployment->status, 'at' => now()->toIso8601String()];
            $website->settings = $settings;
            if ($intent === 'create') {
                // nothing of it ever went live
                $website->status = 'error';
            }
            $website->save();
            return;
        }

        if ($intent === 'delete') {
            Audit::record('website.deleted', $website, ['name' => $website->name, 'deployment_id' => $deployment->id]);
            $website->delete();
            return;
        }

        $status = match ($intent) {
            'disable' => 'disabled',
            'enable', 'create' => 'enabled',
            default => $website->status === 'disabled' ? 'disabled' : 'enabled',
        };
        $settings = $website->settings ?? [];
        unset($settings['last_error']);
        $website->update([
            'status' => $status,
            'settings' => $settings,
            'last_deployed_at' => now(),
            'configuration_file_id' => ConfigurationFile::where('path', $this->sitePath($website, $status !== 'disabled'))->value('id'),
        ]);
    }

    protected function deploy(Website $website, string $intent, string $summary, ?array $previous = null): array
    {
        try {
            $changes = (new ChangeSet())->write($this->sitePath($website), $this->builder->build($website->refresh()));
        } catch (TemplateException $e) {
            throw new WebsiteException($e->getMessage(), 0, $e);
        }
        $this->ensureCommon($changes, $website);
        $this->ensureAuthFile($changes, $website);
        $integration = $this->layout->integration();
        if (! $this->layout->ensureHook($changes, $integration)) {
            throw new WebsiteException($integration['reason'] ?? 'Nginx has no include where managed websites can be plugged in.');
        }
        return $this->dispatch($website, $changes, $intent, $summary, $previous);
    }

    protected function dispatch(Website $website, ChangeSet $changes, string $intent, string $summary, ?array $previous = null): array
    {
        $meta = ['intent' => $intent];
        if ($previous) {
            $meta['previous'] = $previous;
        }
        $deployment = $this->deployments->prepare($changes, 'website', $summary, $website, meta: $meta);
        Audit::record('website.' . $intent, $website, ['deployment_id' => $deployment->id, 'status' => $deployment->status]);
        if ($deployment->status !== 'pending') {
            $this->deployed($website, $deployment);
            return ['website' => $website, 'deployment' => $deployment, 'operation' => null];
        }
        $op = $this->deployments->dispatch($deployment);
        // with a sync queue the job already ran, and a delete may have removed the row
        $fresh = Website::find($website->id);
        if ($fresh) {
            $website = $fresh;
        } else {
            $website->exists = false;
        }
        return ['website' => $website, 'deployment' => $deployment->refresh(), 'operation' => $op];
    }

    /**
     * The common file depends on every managed website (cache zone, security
     * zones and maps), so it's rebuilt from all of them. $website is the one being
     * deployed, with its new settings; $without the one being deleted.
     */
    protected function ensureCommon(ChangeSet $changes, ?Website $website = null, ?int $without = null): void
    {
        $sites = Website::where('source', 'managed')->whereNotIn('status', ['error'])->get()
            ->reject(fn (Website $w) => $w->id === $without || ($website && $w->id === $website->id));
        if ($website) {
            $sites->push($website);
        }
        // the cache zone stays while any managed website uses it
        $cache = $sites->contains(fn (Website $w) => (bool) $w->setting('proxy_cache'));
        try {
            $security = SiteSecurity::httpDirectives($sites->filter(fn (Website $w) => $w->type !== 'custom'));
        } catch (TemplateException $e) {
            throw new WebsiteException($e->getMessage(), 0, $e);
        }
        $content = WebsiteConfigBuilder::commonContent($cache, $security);
        $row = ConfigurationFile::where('path', $this->commonPath())->first();
        if (! $row || $row->sha256 !== hash('sha256', $content) || $row->ownership !== 'managed') {
            $changes->write($this->commonPath(), $content);
        }
    }

    /**
     * For server wide switches (security settings) that only change the common file.
     */
    public function rebuildCommon(ChangeSet $changes): void
    {
        $this->ensureCommon($changes);
    }

    /**
     * <managed>/auth/<slug>.htpasswd while basic auth is on, gone when it's off.
     */
    protected function ensureAuthFile(ChangeSet $changes, Website $website): void
    {
        $path = SiteSecurity::authFilePath($website);
        $content = $website->type === 'custom' ? null : SiteSecurity::htpasswd($website);
        $row = ConfigurationFile::where('path', $path)->first();
        if ($content !== null) {
            if (! $row || ! $row->exists_on_disk || $row->sha256 !== hash('sha256', $content) || $row->ownership !== 'managed') {
                $changes->write($path, $content);
            }
        } elseif ($row && $row->exists_on_disk && $row->isManaged()) {
            $changes->delete($path);
        }
    }

    protected function fill(Website $website, array $data): void
    {
        $template = isset($data['template']) ? $this->templates->latest($data['template']) : null;
        if (isset($data['name'])) {
            $website->name = $data['name'];
        }
        if ($template) {
            // switching template moves to its latest version; keeping it keeps the version
            if ($website->template !== $template->name || ! $website->template_version) {
                $website->template = $template->name;
                $website->template_version = $template->version;
            }
            $website->type = $template->type;
        } elseif (($data['template'] ?? null) === 'custom') {
            $website->template = 'custom';
            $website->template_version = null;
            $website->type = 'custom';
        }
        foreach (['document_root', 'php_pool_id', 'upstream_id', 'certificate_id', 'custom_directives', 'custom_config'] as $key) {
            if (array_key_exists($key, $data)) {
                $website->{$key} = $data[$key] === '' ? null : $data[$key];
            }
        }
        foreach (['https_redirect', 'http2'] as $key) {
            if (array_key_exists($key, $data)) {
                $website->{$key} = (bool) $data[$key];
            }
        }
        if ($website->php_pool_id) {
            $website->php_version_id = \App\Models\PhpPool::whereKey($website->php_pool_id)->value('php_version_id');
        }
        if (! $website->certificate_id) {
            $website->https_redirect = false;
        }
        $settings = $website->settings ?? [];
        foreach (['proxy_target', 'websocket', 'client_max_body_size', 'ipv6', ...self::PROXY_SETTINGS] as $key) {
            if (array_key_exists($key, $data)) {
                $settings[$key] = $data[$key];
            }
        }
        $website->settings = $settings;
    }

    protected function syncDomains(Website $website, array $domains): void
    {
        $domains = $this->normalizeDomains($domains);
        $website->domains()->whereNotIn('name', $domains)->delete();
        foreach ($domains as $i => $name) {
            Domain::updateOrCreate(['website_id' => $website->id, 'name' => $name], ['is_primary' => $i === 0]);
        }
    }

    protected function normalizeDomains(array $domains): array
    {
        return array_values(array_unique(array_filter(array_map(fn ($d) => strtolower(trim((string) $d)), $domains))));
    }

    protected function uniqueSlug(string $base): string
    {
        $slug = Str::slug(str_replace(['*', '.'], ['wildcard', '-'], $base)) ?: 'site';
        $candidate = $slug;
        $n = 2;
        while (Website::where('slug', $candidate)->exists()) {
            $candidate = $slug . '-' . $n++;
        }
        return $candidate;
    }

    protected function assertManaged(Website $website): void
    {
        if ($website->source !== 'managed') {
            throw new WebsiteException('This website was imported from an existing config file. Adopt the file in Configuration to manage it.');
        }
    }

    protected function restorePrevious(Website $website, array $previous): void
    {
        DB::transaction(function () use ($website, $previous) {
            $attributes = $previous['attributes'];
            // json columns come back as raw strings from getAttributes()
            $website->setRawAttributes($attributes);
            $website->save();
            $this->syncDomains($website, $previous['domains']);
            $this->syncRoutes($website, $previous['routes'] ?? []);
        });
        $website->refresh();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function routesOf(Website $website): array
    {
        return $website->proxyLocations()->get()->map(fn ($r) => [
            'path' => $r->path,
            'match' => $r->match,
            'target' => $r->target,
            'upstream_id' => $r->upstream_id,
            'websocket' => $r->websocket,
            'strip_prefix' => $r->strip_prefix,
        ])->all();
    }

    protected function syncRoutes(Website $website, array $routes): void
    {
        $website->proxyLocations()->delete();
        foreach (array_values($routes) as $i => $route) {
            $website->proxyLocations()->create([
                'path' => $route['path'],
                'match' => $route['match'] ?? 'prefix',
                'target' => blank($route['upstream_id'] ?? null) ? ($route['target'] ?? null) : null,
                'upstream_id' => $route['upstream_id'] ?? null,
                'websocket' => (bool) ($route['websocket'] ?? false),
                'strip_prefix' => (bool) ($route['strip_prefix'] ?? false),
                'sort' => $i,
            ]);
        }
        $website->unsetRelation('proxyLocations');
    }
}
