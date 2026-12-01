<?php

namespace App\Services\Proxy;

use App\Models\ConfigurationFile;
use App\Models\Deployment;
use App\Models\ProxyLocation;
use App\Models\Setting;
use App\Models\Upstream;
use App\Models\Website;
use App\Services\Audit\Audit;
use App\Services\Config\ChangeSet;
use App\Services\Config\DeploymentService;
use App\Services\Config\LineDiff;
use App\Services\Config\ManagedLayout;
use App\Services\Config\TemplateRenderer;
use App\Services\Websites\WebsiteException;
use Illuminate\Support\Facades\DB;

/**
 * Upstream groups for load balancing, one file each in <managed>/upstreams/.
 * Same flow as websites: save the record, deploy, put the record back if
 * nginx refused the change.
 */
class UpstreamManager
{
    const METHODS = ['round_robin', 'least_conn', 'ip_hash', 'hash', 'random'];

    // the module each method needs (CapabilityRegistry names)
    const METHOD_CAPABILITY = ['least_conn' => 'upstream_least_conn', 'hash' => 'upstream_hash', 'random' => 'upstream_random'];

    public function __construct(protected DeploymentService $deployments, protected ManagedLayout $layout)
    {
    }

    public function path(Upstream $upstream): string
    {
        return $this->layout->dir('upstreams') . '/' . $upstream->name . '.conf';
    }

    public function build(Upstream $upstream): string
    {
        $upstream->loadMissing('servers');
        $name = TemplateRenderer::token($upstream->name, 'upstream name');
        $out = "# Managed by Better Nginx. Changes made here are detected as outside edits.\n"
            . "# upstream: {$upstream->id} ({$upstream->name})\n\n"
            . "upstream {$name} {\n"
            // shared state: without a zone every worker balances (and counts
            // max_fails) on its own, so round robin looks stuck on the first server
            . "    zone bn_upstream_{$name} 64k;\n";
        $out .= match ($upstream->method) {
            'least_conn' => "    least_conn;\n",
            'ip_hash' => "    ip_hash;\n",
            'hash' => '    hash ' . TemplateRenderer::token((string) $upstream->hash_key, 'hash key') . (($upstream->settings['consistent'] ?? false) ? ' consistent' : '') . ";\n",
            'random' => "    random;\n",
            default => '',
        };
        foreach ($upstream->servers as $server) {
            $line = '    server ' . TemplateRenderer::token($server->address, 'server address');
            if ($server->weight && $server->weight !== 1) {
                $line .= ' weight=' . (int) $server->weight;
            }
            // passive health checks: after max_fails errors the server is skipped for fail_timeout
            if ($server->max_fails !== null) {
                $line .= ' max_fails=' . (int) $server->max_fails;
            }
            if ($server->fail_timeout) {
                $line .= ' fail_timeout=' . TemplateRenderer::token($server->fail_timeout, 'fail_timeout');
            }
            if ($server->backup) {
                $line .= ' backup';
            }
            if ($server->down) {
                $line .= ' down';
            }
            $out .= $line . ";\n";
        }
        if ($upstream->keepalive) {
            $out .= '    keepalive ' . (int) $upstream->keepalive . ";\n";
        }
        return $out . "}\n";
    }

    /**
     * Problems this nginx build would have with the data, checked before saving.
     *
     * @return array<string, string>
     */
    public function capabilityProblems(array $data): array
    {
        $caps = Setting::get('nginx.capabilities') ?? [];
        $errors = [];
        $method = $data['method'] ?? 'round_robin';
        if (($cap = self::METHOD_CAPABILITY[$method] ?? null) && ($caps[$cap] ?? 'unknown') === 'unavailable') {
            $errors['method'] = "This nginx build has no {$cap} module.";
        }
        if (! empty($data['keepalive']) && ($caps['upstream_keepalive'] ?? 'unknown') === 'unavailable') {
            $errors['keepalive'] = 'This nginx build has no upstream_keepalive module.';
        }
        return $errors;
    }

    public function create(array $data): array
    {
        $upstream = DB::transaction(function () use ($data) {
            $upstream = Upstream::create(['name' => $data['name'], 'source' => 'managed']);
            $this->fill($upstream, $data);
            return $upstream->refresh();
        });
        try {
            $result = $this->deploy($upstream, 'create', 'Create upstream ' . $upstream->name);
        } catch (WebsiteException $e) {
            $upstream->delete();
            throw $e;
        }
        if ($result['operation'] === null) {
            $upstream->delete();
        }
        return $result;
    }

    public function update(Upstream $upstream, array $data): array
    {
        $this->assertManaged($upstream);
        $previous = $this->snapshot($upstream);
        DB::transaction(fn () => $this->fill($upstream, $data));
        try {
            return $this->deploy($upstream->refresh(), 'update', 'Update upstream ' . $upstream->name, $previous);
        } catch (WebsiteException $e) {
            $this->restore($upstream, $previous);
            throw $e;
        }
    }

    public function delete(Upstream $upstream): array
    {
        $this->assertManaged($upstream);
        if ($users = $this->usedBy($upstream)) {
            throw new WebsiteException("{$upstream->name} is still used by " . implode(', ', $users) . '. Point them somewhere else first.');
        }
        if (! $upstream->configuration_file_id) {
            // never made it to disk
            $upstream->delete();
            return ['upstream' => $upstream, 'deployment' => null, 'operation' => null];
        }
        return $this->dispatch($upstream, (new ChangeSet())->delete($this->path($upstream)), 'delete', 'Delete upstream ' . $upstream->name);
    }

    public function preview(array $data, ?Upstream $existing = null): array
    {
        $upstream = $existing ? $existing->replicate() : new Upstream(['source' => 'managed']);
        $upstream->id = $existing?->id ?? 0;
        $upstream->name = $existing?->name ?? ($data['name'] ?? 'new');
        $upstream->fill(array_intersect_key($data, array_flip(['method', 'hash_key', 'keepalive'])));
        if (array_key_exists('consistent', $data)) {
            $upstream->settings = [...($upstream->settings ?? []), 'consistent' => (bool) $data['consistent']];
        }
        $servers = isset($data['servers'])
            ? collect($data['servers'])->map(fn ($s) => new \App\Models\UpstreamServer($this->serverAttributes($s)))
            : ($existing?->servers ?? collect());
        $upstream->setRelation('servers', $servers);
        $content = $this->build($upstream);
        $path = $this->path($upstream);
        $current = $existing ? ConfigurationFile::where('path', $path)->value('content') : null;
        return ['path' => $path, 'content' => $content, 'stats' => LineDiff::stats($current, $content), 'hunks' => $existing ? LineDiff::hunks($current, $content) : []];
    }

    /**
     * Websites and routes pointing at this upstream, by name.
     *
     * @return string[]
     */
    public function usedBy(Upstream $upstream): array
    {
        $sites = Website::where('upstream_id', $upstream->id)->with('domains')->get()->map(fn ($w) => $w->primary_domain ?? $w->name);
        $routes = ProxyLocation::where('upstream_id', $upstream->id)->with('website.domains')->get()
            ->map(fn ($r) => ($r->website?->primary_domain ?? '?') . $r->path);
        return $sites->merge($routes)->unique()->values()->all();
    }

    /**
     * Called by DeployConfigJob once the agent is done.
     */
    public function deployed(Upstream $upstream, Deployment $deployment): void
    {
        $meta = $deployment->diagnostics['meta'] ?? [];
        $intent = $meta['intent'] ?? null;
        if (! $deployment->succeeded()) {
            if ($intent === 'create') {
                $upstream->delete();
            } elseif ($intent === 'update' && isset($meta['previous'])) {
                $this->restore($upstream, $meta['previous']);
            }
            return;
        }
        if ($intent === 'delete') {
            $upstream->delete();
            return;
        }
        $upstream->update(['configuration_file_id' => ConfigurationFile::where('path', $this->path($upstream))->value('id')]);
    }

    protected function deploy(Upstream $upstream, string $intent, string $summary, ?array $previous = null): array
    {
        $integration = $this->layout->integration();
        if ($line = $this->layout->upstreamsMissing($integration)) {
            throw new WebsiteException("Nginx loads the managed websites but not the upstreams folder. Add \"{$line}\" next to the include of the sites folder.");
        }
        $changes = (new ChangeSet())->write($this->path($upstream), $this->build($upstream));
        if (! $this->layout->ensureHook($changes, $integration)) {
            throw new WebsiteException($integration['reason'] ?? 'Nginx has no include where managed config can be plugged in.');
        }
        return $this->dispatch($upstream, $changes, $intent, $summary, $previous);
    }

    protected function dispatch(Upstream $upstream, ChangeSet $changes, string $intent, string $summary, ?array $previous = null): array
    {
        $meta = ['intent' => $intent] + ($previous ? ['previous' => $previous] : []);
        $deployment = $this->deployments->prepare($changes, 'proxy', $summary, $upstream, meta: $meta);
        Audit::record('upstream.' . $intent, $upstream, ['deployment_id' => $deployment->id, 'status' => $deployment->status]);
        if ($deployment->status !== 'pending') {
            $this->deployed($upstream, $deployment);
            return ['upstream' => $upstream, 'deployment' => $deployment, 'operation' => null];
        }
        $op = $this->deployments->dispatch($deployment);
        $fresh = Upstream::with('servers')->find($upstream->id);
        if ($fresh) {
            $upstream = $fresh;
        } else {
            $upstream->exists = false;
        }
        return ['upstream' => $upstream, 'deployment' => $deployment->refresh(), 'operation' => $op];
    }

    protected function fill(Upstream $upstream, array $data): void
    {
        $upstream->fill(array_intersect_key($data, array_flip(['method', 'hash_key', 'keepalive'])));
        if (($upstream->method ?? 'round_robin') !== 'hash') {
            $upstream->hash_key = null;
        }
        if (array_key_exists('consistent', $data)) {
            $upstream->settings = [...($upstream->settings ?? []), 'consistent' => (bool) $data['consistent']];
        }
        $upstream->save();
        if (isset($data['servers'])) {
            $upstream->servers()->delete();
            foreach ($data['servers'] as $server) {
                $upstream->servers()->create($this->serverAttributes($server));
            }
        }
        $upstream->unsetRelation('servers');
    }

    protected function serverAttributes(array $s): array
    {
        return [
            'address' => $s['address'],
            'weight' => $s['weight'] ?? 1,
            'max_fails' => $s['max_fails'] ?? null,
            'fail_timeout' => $s['fail_timeout'] ?? null,
            'backup' => (bool) ($s['backup'] ?? false),
            'down' => (bool) ($s['down'] ?? false),
        ];
    }

    protected function snapshot(Upstream $upstream): array
    {
        return [
            'attributes' => $upstream->only(['method', 'hash_key', 'keepalive']) + ['settings' => $upstream->settings],
            'servers' => $upstream->servers()->get()->map(fn ($s) => $this->serverAttributes($s->toArray()))->all(),
        ];
    }

    protected function restore(Upstream $upstream, array $previous): void
    {
        DB::transaction(function () use ($upstream, $previous) {
            $upstream->fill($previous['attributes'])->save();
            $upstream->servers()->delete();
            foreach ($previous['servers'] as $server) {
                $upstream->servers()->create($server);
            }
        });
    }

    protected function assertManaged(Upstream $upstream): void
    {
        if ($upstream->source !== 'managed') {
            throw new WebsiteException("{$upstream->name} comes from the existing configuration. Edit it in its own file, the panel does not rewrite it.");
        }
    }
}
