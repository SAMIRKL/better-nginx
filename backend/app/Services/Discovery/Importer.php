<?php

namespace App\Services\Discovery;

use App\Models\Certificate;
use App\Models\ConfigurationFile;
use App\Models\Domain;
use App\Models\PhpPool;
use App\Models\Setting;
use App\Models\Upstream;
use App\Models\VirtualHost;
use App\Models\Website;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Turns discovered server blocks into "imported" website records.
 *
 * Import only creates rows in our database pointing at the original file.
 * The file itself is not touched, and stays read-only until someone adopts it.
 */
class Importer
{
    /**
     * Server blocks from the last discovery, with an import state each.
     */
    public function candidates(): array
    {
        $servers = Setting::get('discovery.servers', []);
        $files = ConfigurationFile::whereIn('path', array_unique(array_column($servers, 'file')))->get()->keyBy('path');
        $hosts = VirtualHost::whereIn('configuration_file_id', $files->pluck('id'))->whereNotNull('website_id')->get();

        return array_map(function ($s) use ($files, $hosts, $servers) {
            $file = $files[$s['file']] ?? null;
            $host = $file ? $hosts->first(fn ($h) => $h->configuration_file_id === $file->id && $h->line === $s['line']) : null;
            $reason = $this->unsupportedReason($s, $file);
            $partner = $this->httpsPartner($s, $servers);
            if ($reason === null && $partner) {
                $reason = 'imported together with ' . $partner['file'] . ':' . $partner['line'];
            }
            return [
                'key' => $s['file'] . ':' . $s['line'],
                'file' => $s['file'],
                'line' => $s['line'],
                'server_names' => $s['server_names'],
                'listen' => array_column($s['listen'], 'raw'),
                'type' => $s['type'],
                'ssl' => $s['ssl'],
                'root' => $s['root'],
                'loaded' => $s['loaded'],
                'confidence' => $file?->parse_status,
                'ownership' => $file?->ownership,
                'imported_website_id' => $host?->website_id,
                'importable' => $reason === null && ! $host,
                'reason' => $host ? 'already imported' : $reason,
            ];
        }, $servers);
    }

    protected function unsupportedReason(array $s, ?ConfigurationFile $file): ?string
    {
        if (! $file) {
            return 'file not found in the database, run discovery again';
        }
        if ($file->parse_status === 'failed') {
            return 'the file has syntax errors';
        }
        if ($s['context'] !== 'http') {
            return 'stream (tcp/udp) servers are not websites';
        }
        if ($file->ownership === 'managed') {
            return 'already managed by Better Nginx';
        }
        $names = array_filter($s['server_names'], fn ($n) => $n !== '' && $n !== '_');
        $loopback = $s['listen'] !== [] && collect($s['listen'])->every(fn ($l) => in_array($l['address'], ['127.0.0.1', '::1', 'localhost'], true));
        if ($names === [] && $loopback) {
            return 'internal endpoint (no server_name, loopback only)';
        }
        return null;
    }

    /**
     * For `server { listen 80; return 301 https://... }` find the ssl server it sends
     * people to, in the same file. They are one website, not two.
     *
     * Same names, or (the common www case) the redirect covers more names than the
     * ssl block and points at one of the ssl block's names:
     *   listen 80; server_name example.com www.example.com; return 301 https://example.com$request_uri;
     */
    public function httpsPartner(array $s, array $servers): ?array
    {
        if ($s['type'] !== 'redirect' || $s['ssl'] || ! str_contains((string) $s['return'], 'https://')) {
            return null;
        }
        $names = array_map('strtolower', $s['server_names']);
        // https://$host... has no fixed target, only the same-names rule applies then
        $target = preg_match('#https://([A-Za-z0-9.-]+)#', (string) $s['return'], $m) ? strtolower($m[1]) : null;
        foreach ($servers as $other) {
            if ($other['file'] !== $s['file'] || ! $other['ssl'] || $other['line'] === $s['line']) {
                continue;
            }
            $otherNames = array_map('strtolower', $other['server_names']);
            $subset = array_values(array_diff($names, $otherNames)) === [];
            $pointsThere = $target !== null && in_array($target, $otherNames, true) && array_intersect($names, $otherNames) !== [];
            if ($subset || $pointsThere) {
                return $other;
            }
        }
        return null;
    }

    /**
     * @param string[]|null $keys "file:line" list, null = everything importable
     * @return array{imported: array, skipped: array}
     */
    public function import(?array $keys): array
    {
        $imported = [];
        $skipped = [];
        $servers = collect(Setting::get('discovery.servers', []))->keyBy(fn ($s) => $s['file'] . ':' . $s['line']);

        foreach ($this->candidates() as $c) {
            if ($keys !== null && ! in_array($c['key'], $keys, true)) {
                continue;
            }
            if (! $c['importable']) {
                if ($keys !== null) {
                    $skipped[] = ['key' => $c['key'], 'reason' => $c['reason']];
                }
                continue;
            }
            $website = DB::transaction(fn () => $this->create($servers[$c['key']]));
            $imported[] = ['key' => $c['key'], 'website_id' => $website->id, 'name' => $website->name];
        }
        if ($keys !== null) {
            foreach (array_diff($keys, $servers->keys()->all()) as $missing) {
                $skipped[] = ['key' => $missing, 'reason' => 'not found in the last discovery'];
            }
        }

        return ['imported' => $imported, 'skipped' => $skipped];
    }

    protected function create(array $s): Website
    {
        $file = ConfigurationFile::where('path', $s['file'])->firstOrFail();
        $names = array_values(array_filter($s['server_names'], fn ($n) => $n !== '' && $n !== '_'));
        $name = $names[0] ?? (basename($s['file']) . ($s['block_index'] > 0 ? ' #' . ($s['block_index'] + 1) : ''));

        $pool = null;
        foreach ($s['php_fpm_refs'] as $ref) {
            $pool = PhpPool::all()->first(fn ($p) => $p->fastcgi_pass === $ref || 'unix:' . $p->listen === $ref);
            if ($pool) {
                break;
            }
        }
        $upstream = null;
        foreach ($s['proxy_refs'] as $ref) {
            $host = explode('/', preg_replace('#^[a-z]+://#', '', $ref))[0];
            if ($upstream = Upstream::where('name', $host)->first()) {
                break;
            }
        }
        $cert = isset($s['certificates'][0]) ? Certificate::where('cert_path', $s['certificates'][0])->first() : null;

        $website = Website::create([
            'name' => $name,
            'slug' => $this->uniqueSlug($name),
            'type' => in_array($s['type'], ['static', 'php', 'proxy'], true) ? $s['type'] : 'custom',
            'source' => 'imported',
            'status' => $s['loaded'] ? 'enabled' : 'disabled',
            'document_root' => $s['root'],
            'php_version_id' => $pool?->php_version_id,
            'php_pool_id' => $pool?->id,
            'certificate_id' => $cert?->id,
            'upstream_id' => $upstream?->id,
            'configuration_file_id' => $file->id,
            'https_redirect' => $s['return'] !== null && str_contains($s['return'], 'https://'),
            'http2' => $s['http2'],
            'access_log' => $s['access_log'][0] ?? null,
            'error_log' => $s['error_log'][0] ?? null,
            'settings' => ['imported_from' => ['file' => $s['file'], 'line' => $s['line']], 'php_fpm_refs' => $s['php_fpm_refs'], 'proxy_refs' => $s['proxy_refs']],
        ]);

        foreach (array_values(array_unique($names)) as $i => $domain) {
            Domain::create(['website_id' => $website->id, 'name' => strtolower($domain), 'is_primary' => $i === 0]);
        }

        $blocks = [$s];
        // the http -> https redirect block(s) for this site belong to the same website
        foreach (Setting::get('discovery.servers', []) as $other) {
            $partner = $this->httpsPartner($other, [$s]);
            if ($partner && $partner['line'] === $s['line']) {
                $blocks[] = $other;
                $website->https_redirect = true;
            }
        }
        $website->save();

        foreach ($blocks as $b) {
            VirtualHost::create([
                'website_id' => $website->id,
                'configuration_file_id' => $file->id,
                'block_index' => $b['block_index'],
                'line' => $b['line'],
                'server_names' => $b['server_names'],
                'listen' => $b['listen'],
                'ssl' => $b['ssl'],
                'root' => $b['root'],
                'locations' => $b['locations'],
            ]);
        }

        return $website;
    }

    protected function uniqueSlug(string $name): string
    {
        $base = Str::slug(str_replace('.', '-', $name)) ?: 'site';
        $slug = $base;
        $i = 2;
        while (Website::where('slug', $slug)->exists()) {
            $slug = $base . '-' . $i++;
        }
        return $slug;
    }
}
