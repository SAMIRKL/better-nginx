<?php

namespace App\Services\Security;

use App\Models\ConfigurationFile;
use App\Models\Setting;
use App\Models\Website;
use App\Services\Websites\WebsiteConfigBuilder;
use Throwable;

/**
 * Looks at the config we generate (managed websites) and the config we only know
 * from discovery (everything else) and lists what's weak.
 *
 * It reads config text, it doesn't probe the sites. Findings come as codes with
 * params, the frontend words them. This is a configuration check, not a WAF and
 * not a vulnerability scanner; the result says so.
 */
class SecurityAudit
{
    const SEVERITY_ORDER = ['high' => 0, 'medium' => 1, 'low' => 2, 'info' => 3];

    public function __construct(protected WebsiteConfigBuilder $builder)
    {
    }

    public function run(): array
    {
        $findings = [];
        $checked = 0;

        $websites = Website::where('source', 'managed')->whereNotIn('status', ['error'])->with('domains')->orderBy('name')->get();
        foreach ($websites as $website) {
            try {
                $config = $website->type === 'custom' ? (string) $website->custom_config : $this->builder->build($website);
            } catch (Throwable) {
                // a site that doesn't render has bigger problems, the websites page shows them
                continue;
            }
            $checked++;
            foreach ($this->website($website, $config) as $f) {
                $findings[] = $f + ['website' => ['id' => $website->id, 'name' => $website->name, 'domain' => $website->primary_domain]];
            }
        }

        $findings = array_merge($findings, $this->global());

        usort($findings, fn ($a, $b) => self::SEVERITY_ORDER[$a['severity']] <=> self::SEVERITY_ORDER[$b['severity']]);
        return [
            'checked_websites' => $checked,
            'findings' => $findings,
            'counts' => array_count_values(array_column($findings, 'severity')) + ['high' => 0, 'medium' => 0, 'low' => 0, 'info' => 0],
            'at' => now()->toIso8601String(),
        ];
    }

    protected function website(Website $website, string $config): array
    {
        $out = [];
        $custom = $website->type === 'custom';
        $s = SiteSecurity::of($website);
        $ssl = (bool) preg_match('/^\s*listen\s+[^;]*\bssl\b/m', $config);
        $f = fn (string $code, string $severity, array $params = []) => ['code' => $code, 'severity' => $severity, 'params' => $params, 'fixable' => ! $custom];

        if (! $ssl) {
            $out[] = $f('plain_http', 'medium');
            if ($s['basic_auth']['enabled'] || preg_match('/^\s*auth_basic\s+(?!off)/m', $config)) {
                $out[] = $f('auth_over_http', 'high');
            }
        } else {
            if (! $custom && ! $website->https_redirect) {
                $out[] = $f('no_https_redirect', 'low');
            }
            if (! str_contains($config, 'Strict-Transport-Security')) {
                $out[] = $f('no_hsts', 'low');
            }
        }
        if (! preg_match('/location\s+~\*?\s+\S*\/\\\\\.\S*\s*\{[^}]*deny\s+all/s', $config)) {
            $out[] = $f('hidden_files', 'medium');
        } elseif (! $custom && ! $s['block_hidden']) {
            // the template has a rule, but after its own php location
            $out[] = $f('hidden_files_late', 'low');
        }
        if (! $custom && ! $s['block_sensitive']) {
            $out[] = $f('sensitive_files', 'low');
        }
        if (preg_match('/^\s*autoindex\s+on\s*;/m', $config)) {
            $out[] = $f('autoindex', 'medium');
        }
        if (! str_contains($config, 'X-Content-Type-Options')) {
            $out[] = $f('no_nosniff', 'low');
        }
        if (! str_contains($config, 'X-Frame-Options') && ! str_contains($config, 'frame-ancestors')) {
            $out[] = $f('no_frame_protection', 'low');
        }
        if (! preg_match('/^\s*limit_req\s/m', $config)) {
            $out[] = $f('no_rate_limit', 'info');
        }
        return $out;
    }

    protected function global(): array
    {
        $out = [];
        $g = fn (string $code, string $severity, array $params = [], bool $fixable = false) => ['code' => $code, 'severity' => $severity, 'params' => $params, 'fixable' => $fixable, 'website' => null];

        $files = ConfigurationFile::where('exists_on_disk', true)->whereNotIn('role', ['php_pool', 'auth'])->get(['id', 'path', 'role', 'ownership', 'content']);

        // version in the Server header and on error pages
        $tokens = $this->serverTokens($files);
        if (! $tokens['off'] && ! Setting::get('security.server_tokens_off')) {
            $out[] = $g('server_tokens', 'low', ['path' => $tokens['set_in']], true);
        }

        foreach ($files as $file) {
            $content = (string) $file->content;
            if (preg_match_all('/^\s*ssl_protocols\s+([^;]*);/m', $content, $m)) {
                $weak = [];
                foreach ($m[1] as $list) {
                    foreach (preg_split('/\s+/', trim($list)) as $p) {
                        if (in_array($p, ['SSLv2', 'SSLv3', 'TLSv1', 'TLSv1.1'], true)) {
                            $weak[$p] = true;
                        }
                    }
                }
                if ($weak) {
                    $out[] = $g('weak_tls', 'high', ['path' => $file->path, 'file_id' => $file->id, 'protocols' => implode(', ', array_keys($weak))]);
                }
            }
            if ($file->ownership !== 'managed' && preg_match('/^\s*autoindex\s+on\s*;/m', $content)) {
                $out[] = $g('autoindex_file', 'medium', ['path' => $file->path, 'file_id' => $file->id]);
            }
        }

        $unmanaged = $files->where('role', 'site')->where('ownership', '!=', 'managed')->count();
        if ($unmanaged) {
            $out[] = $g('unmanaged_sites', 'info', ['count' => $unmanaged]);
        }

        // be plain about what this is not
        $caps = Setting::get('nginx.capabilities') ?? [];
        $out[] = $g(($caps['modsecurity'] ?? '') === 'available' ? 'waf_module_unconfigured' : 'no_waf', 'info');
        return $out;
    }

    /**
     * Is server_tokens already off somewhere, or set (to something else) in a
     * file we don't write? Then the toggle would duplicate it.
     *
     * @return array{off: bool, set_in: ?string}
     */
    public function serverTokens($files = null): array
    {
        $files ??= ConfigurationFile::where('exists_on_disk', true)->whereNotIn('role', ['php_pool', 'auth'])->get(['path', 'content', 'ownership']);
        $common = app(\App\Services\Websites\WebsiteManager::class)->commonPath();
        $off = false;
        $setIn = null;
        foreach ($files as $file) {
            if ($file->path === $common) {
                continue;
            }
            if (preg_match('/^\s*server_tokens\s+(\S+?)\s*;/m', (string) $file->content, $m)) {
                $setIn ??= $file->path;
                if ($m[1] === 'off') {
                    $off = true;
                }
            }
        }
        return ['off' => $off, 'set_in' => $setIn];
    }
}
