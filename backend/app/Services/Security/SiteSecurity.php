<?php

namespace App\Services\Security;

use App\Models\Setting;
use App\Models\Website;
use App\Services\Config\ManagedLayout;
use App\Services\Config\TemplateException;
use App\Services\Config\TemplateRenderer;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Per website security settings (settings.security on the website row) and what
 * they turn into in nginx config.
 *
 * Server level directives go into the site's server block before the template's
 * locations. Zones and maps have to live in the http block, so they go into the
 * common file. Values are validated by the request already; everything that ends
 * up in the config goes through token()/quoting again here anyway.
 */
class SiteSecurity
{
    const REFERRER_POLICIES = ['no-referrer', 'no-referrer-when-downgrade', 'origin', 'origin-when-cross-origin', 'same-origin',
        'strict-origin', 'strict-origin-when-cross-origin', 'unsafe-url'];

    // files that are never meant to be downloaded but often end up in a document root
    const SENSITIVE = '(?:\.(?:env|sql|sqlite|bak|old|orig|save|swp|swo|log)|/(?:composer\.(?:json|lock)|package(?:-lock)?\.json|yarn\.lock|Dockerfile|docker-compose\.ya?ml))$';

    public static function defaults(): array
    {
        return [
            'ip_rules' => [],
            'ip_default' => 'allow',
            'basic_auth' => ['enabled' => false, 'realm' => 'Restricted', 'users' => []],
            'rate_limit' => ['enabled' => false, 'rate' => '10r/s', 'burst' => 20, 'nodelay' => true],
            'conn_limit' => ['enabled' => false, 'per_ip' => 20],
            'headers' => [
                'frame_options' => null,
                'nosniff' => false,
                'referrer_policy' => null,
                'permissions_policy' => null,
                'csp' => null,
                'hsts' => ['enabled' => false, 'max_age' => 31536000, 'include_subdomains' => false, 'preload' => false],
            ],
            'tls_profile' => 'intermediate',
            'block_hidden' => false,
            'block_sensitive' => false,
            'path_rules' => [],
        ];
    }

    /**
     * Saved settings merged over the defaults, so older rows without some keys still work.
     */
    public static function of(Website $website): array
    {
        return array_replace_recursive(self::defaults(), $website->setting('security') ?? []);
    }

    /**
     * What the browser gets: everything except the password hashes.
     */
    public static function publicView(Website $website): array
    {
        $s = self::of($website);
        $s['basic_auth']['users'] = array_map(fn ($u) => ['username' => $u['username']], $s['basic_auth']['users']);
        return $s;
    }

    /**
     * Request data -> what we store. Users without a new password keep their old hash.
     */
    public static function fromInput(Website $website, array $input): array
    {
        $current = self::of($website);
        $s = array_replace_recursive(self::defaults(), $input);
        // lists replace, they don't merge by index
        foreach (['ip_rules', 'path_rules'] as $key) {
            $s[$key] = array_values($input[$key] ?? []);
        }

        $old = collect($current['basic_auth']['users'])->keyBy('username');
        $users = [];
        foreach ($input['basic_auth']['users'] ?? [] as $u) {
            $name = $u['username'];
            if (! empty($u['password'])) {
                $users[] = ['username' => $name, 'hash' => self::hash($u['password'])];
            } elseif ($old->has($name)) {
                $users[] = ['username' => $name, 'hash' => $old[$name]['hash']];
            } else {
                throw new \App\Services\ActionRefused("{$name} needs a password.");
            }
        }
        $s['basic_auth']['users'] = $users;
        if ($s['basic_auth']['enabled'] && ! $users) {
            throw new \App\Services\ActionRefused('Basic authentication needs at least one user.');
        }

        // normalise the CIDRs so "10.0.0.1/8" style typos don't change meaning silently
        $s['ip_rules'] = array_map(fn ($r) => ['action' => $r['action'], 'source' => strtolower(trim($r['source']))], $s['ip_rules']);
        $s['path_rules'] = array_map(fn ($r) => [
            'path' => $r['path'],
            'action' => $r['action'],
            'ips' => $r['action'] === 'allow_ips' ? array_values(array_map('strtolower', $r['ips'] ?? [])) : [],
        ], $s['path_rules']);
        return $s;
    }

    /**
     * SHA-512 crypt. nginx checks it with the system crypt(), which supports $6$
     * on glibc, libxcrypt and musl. The default 5000 rounds on purpose: nginx
     * hashes on every request, there is no cache.
     */
    public static function hash(string $password): string
    {
        $salt = Str::random(16);
        return crypt($password, '$6$' . $salt . '$');
    }

    public static function authFilePath(Website $website): string
    {
        $managed = app(ManagedLayout::class)->managedDir();
        return $managed . '/auth/' . $website->slug . '.htpasswd';
    }

    public static function isAuthPath(string $path): bool
    {
        $managed = app(ManagedLayout::class)->managedDir();
        return $managed && preg_match('#^' . preg_quote($managed, '#') . '/auth/[a-z0-9][a-z0-9_-]*\.htpasswd$#', $path) === 1;
    }

    /**
     * htpasswd content for display: names stay, hashes go. Anything else passes through.
     */
    public static function redact(?string $content, string $path): ?string
    {
        if ($content === null || ! self::isAuthPath($path)) {
            return $content;
        }
        return preg_replace('/^([^:\n]*):.*$/m', '$1:(hash hidden)', $content);
    }

    public static function htpasswd(Website $website): ?string
    {
        $s = self::of($website);
        if (! $s['basic_auth']['enabled']) {
            return null;
        }
        $out = '';
        foreach ($s['basic_auth']['users'] as $u) {
            $out .= $u['username'] . ':' . $u['hash'] . "\n";
        }
        return $out;
    }

    /**
     * Does anything restrict who may come in? Then the acme challenge location
     * needs an explicit way through, or certificates stop renewing.
     */
    public static function restricts(Website $website): bool
    {
        $s = self::of($website);
        return $s['basic_auth']['enabled'] || $s['ip_rules'] || $s['ip_default'] === 'deny';
    }

    /**
     * Lines for inside the server block, already indented by four spaces.
     *
     * @param  string  $templateBody  so headers the template already sets aren't sent twice
     */
    public static function serverDirectives(Website $website, bool $ssl, string $templateBody = ''): string
    {
        $s = self::of($website);
        $id = (int) $website->id;
        $lines = [];

        foreach ($s['ip_rules'] as $r) {
            $lines[] = ($r['action'] === 'deny' ? 'deny ' : 'allow ') . TemplateRenderer::token($r['source'], 'ip rule') . ';';
        }
        if ($s['ip_default'] === 'deny') {
            $lines[] = 'deny all;';
        }

        if ($s['basic_auth']['enabled']) {
            $lines[] = 'auth_basic ' . self::quote($s['basic_auth']['realm'] ?: 'Restricted', '"') . ';';
            $lines[] = 'auth_basic_user_file ' . TemplateRenderer::token(self::authFilePath($website), 'auth file') . ';';
        }

        if ($s['rate_limit']['enabled']) {
            $burst = (int) $s['rate_limit']['burst'];
            $lines[] = "limit_req zone=bn_req_{$id}" . ($burst > 0 ? " burst={$burst}" : '') . ($s['rate_limit']['nodelay'] ? ' nodelay' : '') . ';';
            $lines[] = 'limit_req_status 429;';
        }
        if ($s['conn_limit']['enabled']) {
            $lines[] = "limit_conn bn_conn_{$id} " . (int) $s['conn_limit']['per_ip'] . ';';
            $lines[] = 'limit_conn_status 429;';
        }

        foreach (self::headers($s, $ssl) as $name => $value) {
            // laravel@1 sets a couple at server level itself; two of the same header confuses browsers
            if (preg_match('/^add_header\s+' . preg_quote($name, '/') . '\s/mi', $templateBody)) {
                continue;
            }
            $lines[] = "add_header {$name} {$value} always;";
        }

        foreach ($s['path_rules'] as $i => $r) {
            // the map in the common file has already combined the path and the client address
            $lines[] = "if (\$bn_block_{$id}_{$i}) {\n        return 403;\n    }";
        }

        $out = $lines ? "\n    # security settings\n    " . implode("\n    ", $lines) . "\n" : '';

        // before the template's locations: regex locations are tried in order, and
        // the template's \.php$ one would otherwise answer /.git/x.php first
        if ($s['block_hidden']) {
            $out .= "\n    # dotfiles (.git, .env) are never served, .well-known is\n    location ~ /\\.(?!well-known/) {\n        deny all;\n    }\n";
        }
        if ($s['block_sensitive']) {
            $out .= "\n    # backups, dumps, logs and package manifests\n    location ~* " . self::SENSITIVE . " {\n        deny all;\n    }\n";
        }
        return $out;
    }

    /**
     * @return array<string, string> header name => quoted value
     */
    public static function headers(array $s, bool $ssl): array
    {
        $h = $s['headers'];
        $out = [];
        if ($h['frame_options']) {
            $out['X-Frame-Options'] = self::quote($h['frame_options'], '"');
        }
        if ($h['nosniff']) {
            $out['X-Content-Type-Options'] = '"nosniff"';
        }
        if ($h['referrer_policy']) {
            $out['Referrer-Policy'] = self::quote($h['referrer_policy'], '"');
        }
        if ($h['permissions_policy']) {
            // the policy itself uses double quotes for origins
            $out['Permissions-Policy'] = self::quote($h['permissions_policy'], "'");
        }
        if ($h['csp']) {
            // and CSP uses single quotes ('self')
            $out['Content-Security-Policy'] = self::quote($h['csp'], '"');
        }
        if ($ssl && $h['hsts']['enabled']) {
            $v = 'max-age=' . (int) $h['hsts']['max_age'];
            if ($h['hsts']['include_subdomains']) {
                $v .= '; includeSubDomains';
            }
            if ($h['hsts']['preload']) {
                $v .= '; preload';
            }
            $out['Strict-Transport-Security'] = '"' . $v . '"';
        }
        return $out;
    }

    /**
     * http level bits for the common file: one zone per website that uses a limit,
     * and the geo + map pairs behind the path rules.
     *
     * @param  Collection<int, Website>  $websites
     */
    public static function httpDirectives(Collection $websites): string
    {
        $out = '';
        foreach ($websites->sortBy('id') as $website) {
            $s = self::of($website);
            $id = (int) $website->id;
            $block = '';
            if ($s['rate_limit']['enabled']) {
                $rate = TemplateRenderer::token($s['rate_limit']['rate'], 'rate');
                $block .= "limit_req_zone \$binary_remote_addr zone=bn_req_{$id}:10m rate={$rate};\n";
            }
            if ($s['conn_limit']['enabled']) {
                $block .= "limit_conn_zone \$binary_remote_addr zone=bn_conn_{$id}:10m;\n";
            }
            foreach ($s['path_rules'] as $i => $r) {
                $regex = self::pathRegex($r['path']);
                if ($r['action'] === 'deny') {
                    $block .= "map \$uri \$bn_block_{$id}_{$i} {\n    default 0;\n    \"~^{$regex}\" 1;\n}\n";
                    continue;
                }
                // allow_ips: blocked when the path matches and the address isn't listed
                $block .= "geo \$bn_acl_{$id}_{$i} {\n    default 0;\n";
                foreach ($r['ips'] as $ip) {
                    $block .= '    ' . TemplateRenderer::token($ip, 'ip') . " 1;\n";
                }
                $block .= "}\n";
                $block .= "map \"\$bn_acl_{$id}_{$i}:\$uri\" \$bn_block_{$id}_{$i} {\n    default 0;\n    \"~^0:{$regex}\" 1;\n}\n";
            }
            if ($block !== '') {
                $out .= "\n# security settings of website {$id} ({$website->slug})\n" . $block;
            }
        }
        if (Setting::get('security.server_tokens_off')) {
            $out .= "\n# don't print the nginx version on error pages and in the Server header\nserver_tokens off;\n";
        }
        return $out;
    }

    /**
     * /admin/ -> /admin/ with regex characters escaped. The request validated the
     * charset; anything else here is a bug, so it throws.
     */
    protected static function pathRegex(string $path): string
    {
        if (! preg_match('#^/[A-Za-z0-9._~/@+-]*$#', $path)) {
            throw new TemplateException('Invalid path in an access rule: ' . json_encode($path));
        }
        return str_replace(['.', '+'], ['\\.', '\\+'], $path);
    }

    protected static function quote(string $value, string $q): string
    {
        // $ would be read as a variable, the rest would break out of the string
        if (preg_match('/[\\\\\r\n$' . preg_quote($q, '/') . ']/', $value)) {
            throw new TemplateException('A security header value contains characters nginx can\'t take here: ' . json_encode($value));
        }
        return $q . $value . $q;
    }
}
