<?php

namespace App\Services\Websites;

use App\Models\Setting;
use App\Models\Website;
use App\Services\Config\TemplateException;
use App\Services\Config\TemplateRenderer;
use App\Services\Security\SiteSecurity;

/**
 * Website row -> the full content of <managed>/sites/<slug>.conf
 *
 * Templates only hold the site specific part (root, locations). Listen, names,
 * TLS, logs, the acme challenge location and custom directives are the same for
 * every site and are added here, so a template can't get them wrong.
 */
class WebsiteConfigBuilder
{
    public function __construct(protected TemplateRepository $templates, protected TemplateRenderer $renderer)
    {
    }

    public function build(Website $website): string
    {
        $website->loadMissing(['domains', 'phpPool', 'certificate', 'upstream', 'proxyLocations.upstream']);

        if ($website->type === 'custom') {
            return $this->banner($website, 'custom') . rtrim((string) $website->custom_config) . "\n";
        }

        $template = $this->templates->get($website->template ?? '', $website->template_version);
        if (! $template) {
            throw new TemplateException("Template {$website->template}@{$website->template_version} does not exist");
        }

        $vars = $this->vars($website, $template->content);
        $body = $this->renderer->render(TemplateRenderer::body($template->content), $vars);
        $vars['template_body'] = $body;
        $ssl = $vars['ssl'];
        $names = implode(' ', array_map(fn ($d) => TemplateRenderer::token($d, 'domain'), $vars['domains']));

        $out = $this->banner($website, "{$template->name}@{$template->version}");

        // plain http block: either the whole site, or just the redirect + acme
        if (! $ssl || $website->https_redirect) {
            $out .= "server {\n";
            $out .= $this->listen(false, $website);
            $out .= "    server_name {$names};\n";
            $out .= $this->acme($website);
            if ($ssl) {
                $out .= "\n    location / {\n        return 301 https://\$host\$request_uri;\n    }\n";
                $out .= "}\n\n";
            } else {
                $out .= $this->common($website, $vars);
                $out .= $this->indent($body);
                $out .= $this->routes($website);
                $out .= $this->custom($website);
                $out .= "}\n";
                return $out;
            }
        }

        $out .= "server {\n";
        if (! $website->https_redirect) {
            $out .= $this->listen(false, $website);
        }
        $out .= $this->listen(true, $website);
        $out .= "    server_name {$names};\n";
        $out .= $this->tls($website, $vars);
        if (! $website->https_redirect) {
            $out .= $this->acme($website);
        }
        $out .= $this->common($website, $vars);
        $out .= $this->indent($body);
        $out .= $this->routes($website);
        $out .= $this->custom($website);
        $out .= "}\n";
        return $out;
    }

    public function vars(Website $website, string $templateContent = ''): array
    {
        $meta = TemplateRenderer::meta($templateContent);
        $domains = $website->domains->pluck('name')->all();
        if (! $domains) {
            throw new TemplateException('A website needs at least one domain');
        }

        $phpPass = null;
        if ($pool = $website->phpPool) {
            $listen = (string) $pool->listen;
            $phpPass = $pool->listen_type === 'unix' || str_starts_with($listen, '/') ? 'unix:' . $listen : $listen;
        }

        $proxyPass = null;
        if ($website->upstream) {
            $proxyPass = 'http://' . $website->upstream->name;
        } elseif ($target = $website->setting('proxy_target')) {
            $proxyPass = $target;
        }

        $websocket = (bool) $website->setting('websocket', ($meta['websocket'] ?? 'off') === 'on');

        return [
            'domains' => $domains,
            'primary_domain' => $website->primary_domain,
            'root' => $website->document_root,
            'php_pass' => $phpPass,
            'proxy_pass' => $proxyPass,
            'websocket' => $websocket,
            'proxy_options' => $this->proxyOptions($website, $meta, $websocket),
            'ssl' => $website->certificate_id !== null && $website->certificate?->cert_path && $website->certificate?->key_path ? true : false,
            'cert_path' => $website->certificate?->cert_path,
            'key_path' => $website->certificate?->key_path,
        ];
    }

    /**
     * Shared http level bits every managed site may rely on (see WebsiteManager::commonPath).
     * The cache zone is only added once a website uses the proxy cache.
     */
    public static function commonContent(bool $cache = false, string $security = ''): string
    {
        $out = "# Managed by Better Nginx. Shared definitions for the managed websites.\n"
            . "# own name, so it never clashes with a \$connection_upgrade map you already have\n"
            . "map \$http_upgrade \$connection_upgrade_bn {\n"
            . "    default upgrade;\n"
            . "    ''      close;\n"
            . "}\n";
        if ($cache) {
            $dir = TemplateRenderer::token(self::cacheDir(), 'cache path');
            $out .= "\n# proxy cache for websites that turn it on\n"
                . "proxy_cache_path {$dir} levels=1:2 keys_zone=bn_cache:10m max_size=1g inactive=60m use_temp_path=off;\n";
        }
        return $out . $security;
    }

    /**
     * nginx creates only the last directory of a cache path, so it goes next to
     * nginx's own temp dirs (/var/lib/nginx/proxy on Debian/Ubuntu), which exist.
     */
    public static function cacheDir(): string
    {
        $args = Setting::get('nginx.install')['build']['configure_args'] ?? [];
        foreach ($args as $arg) {
            if (str_starts_with($arg, '--http-proxy-temp-path=')) {
                return dirname(substr($arg, strlen('--http-proxy-temp-path='))) . '/better-nginx-cache';
            }
        }
        return '/var/lib/nginx/better-nginx-cache';
    }

    /**
     * Lines added inside the main proxy location. Template meta gives the defaults
     * (a websocket service wants long timeouts), the website's settings win.
     */
    protected function proxyOptions(Website $website, array $meta, bool $websocket): string
    {
        $lines = [];
        foreach ($website->setting('proxy_headers') ?? [] as $header) {
            $lines[] = 'proxy_set_header ' . TemplateRenderer::token($header['name'] ?? '', 'header name') . ' ' . $this->quoted($header['value'] ?? '') . ';';
        }
        $defaults = [
            'connect' => null,
            'read' => $meta['proxy_read_timeout'] ?? ($websocket ? '1h' : null),
            'send' => $meta['proxy_send_timeout'] ?? null,
        ];
        foreach ($defaults as $kind => $default) {
            if ($value = $website->setting("proxy_{$kind}_timeout") ?: $default) {
                $lines[] = "proxy_{$kind}_timeout " . TemplateRenderer::token($value, "{$kind} timeout") . ';';
            }
        }
        $buffering = $website->setting('proxy_buffering') ?? (($meta['proxy_buffering'] ?? 'on') === 'on');
        if (! $buffering) {
            $lines[] = 'proxy_buffering off;';
        }
        if ($website->setting('proxy_cache')) {
            $valid = TemplateRenderer::token($website->setting('proxy_cache_valid') ?: '10m', 'cache time');
            $lines[] = 'proxy_cache bn_cache;';
            $lines[] = "proxy_cache_valid 200 301 302 {$valid};";
            $lines[] = 'proxy_cache_use_stale error timeout updating http_500 http_502 http_503 http_504;';
            $lines[] = 'add_header X-Cache-Status $upstream_cache_status;';
        }
        return $lines ? '    ' . implode("\n    ", $lines) : '';
    }

    /**
     * Extra locations sending a path to another backend (/api -> node, rest -> php).
     */
    protected function routes(Website $website): string
    {
        $out = '';
        foreach ($website->proxyLocations as $route) {
            $path = TemplateRenderer::token($route->path, 'route path');
            $target = $route->upstream ? 'http://' . $route->upstream->name : (string) $route->target;
            $target = TemplateRenderer::token($target, 'route target');
            $exact = $route->match === 'exact';
            if ($route->strip_prefix && ! $exact) {
                // "location /api/ { proxy_pass http://x/; }" is what drops the prefix
                $path = rtrim($path, '/') . '/';
                $target = rtrim($target, '/') . '/';
            }
            $out .= "\n    location " . ($exact ? '= ' : '') . "{$path} {\n"
                . "        proxy_pass {$target};\n"
                . "        proxy_http_version 1.1;\n"
                . "        proxy_set_header Host \$host;\n"
                . "        proxy_set_header X-Real-IP \$remote_addr;\n"
                . "        proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;\n"
                . "        proxy_set_header X-Forwarded-Proto \$scheme;\n"
                . ($route->websocket
                    ? "        proxy_set_header Upgrade \$http_upgrade;\n        proxy_set_header Connection \$connection_upgrade_bn;\n        proxy_read_timeout 1h;\n"
                    : "        proxy_set_header Connection \"\";\n")
                . "    }\n";
        }
        return $out;
    }

    protected function quoted(string $value): string
    {
        if (preg_match('/["\\\\\r\n]/', $value)) {
            throw new TemplateException('A header value cannot contain quotes, backslashes or line breaks');
        }
        return '"' . $value . '"';
    }

    protected function banner(Website $website, string $template): string
    {
        // no timestamp on purpose: an unchanged site must render byte for byte the same
        return "# Managed by Better Nginx. Changes made here are detected as outside edits.\n"
            . "# website: {$website->id} ({$website->slug}) template: {$template}\n\n";
    }

    protected function listen(bool $ssl, Website $website): string
    {
        $caps = Setting::get('nginx.capabilities') ?? [];
        $ipv6 = (bool) $website->setting('ipv6', false);
        if (! $ssl) {
            return "    listen 80;\n" . ($ipv6 ? "    listen [::]:80;\n" : '');
        }
        // "http2 on;" exists since 1.25.1, older versions only know the listen flag
        $h2 = $website->http2 && ($caps['http2'] ?? 'unknown') === 'available';
        $flag = $h2 && ($caps['http2_directive'] ?? '') !== 'available' ? ' http2' : '';
        $out = "    listen 443 ssl{$flag};\n" . ($ipv6 ? "    listen [::]:443 ssl{$flag};\n" : '');
        if ($h2 && ! $flag) {
            $out .= "    http2 on;\n";
        }
        return $out;
    }

    protected function tls(Website $website, array $vars): string
    {
        // "modern" = TLS 1.3 only (Mozilla's modern profile); old clients can't connect
        $protocols = SiteSecurity::of($website)['tls_profile'] === 'modern' ? 'TLSv1.3' : 'TLSv1.2 TLSv1.3';
        return "\n    ssl_certificate " . TemplateRenderer::token($vars['cert_path'], 'certificate path') . ";\n"
            . '    ssl_certificate_key ' . TemplateRenderer::token($vars['key_path'], 'key path') . ";\n"
            . "    ssl_protocols {$protocols};\n"
            . "    ssl_session_cache shared:bn_ssl:10m;\n"
            . "    ssl_session_timeout 1d;\n";
    }

    protected function acme(Website $website): string
    {
        // http-01 challenges are answered from the agent's webroot, even before
        // the site has a certificate. "^~" so no regex location of the site wins.
        $webroot = Setting::get('agent.info')['acme_webroot'] ?? null;
        if (! $webroot) {
            return '';
        }
        $webroot = TemplateRenderer::token($webroot, 'acme webroot');
        // ip rules and basic auth of the site must not lock out the CA
        $open = SiteSecurity::restricts($website) ? "        allow all;\n        auth_basic off;\n" : '';
        return "\n    location ^~ /.well-known/acme-challenge/ {\n        root {$webroot};\n        default_type text/plain;\n{$open}    }\n";
    }

    protected function common(Website $website, array $vars): string
    {
        $slug = TemplateRenderer::token($website->slug, 'slug');
        $access = TemplateRenderer::token($website->access_log ?: "/var/log/nginx/{$slug}.access.log", 'access log');
        $error = TemplateRenderer::token($website->error_log ?: "/var/log/nginx/{$slug}.error.log", 'error log');
        $out = "\n    access_log {$access};\n    error_log {$error};\n";
        if ($size = $website->setting('client_max_body_size')) {
            $out .= '    client_max_body_size ' . TemplateRenderer::token($size, 'client_max_body_size') . ";\n";
        }
        $out .= SiteSecurity::serverDirectives($website, $vars['ssl'], $vars['template_body'] ?? '');
        return $out . "\n";
    }

    protected function custom(Website $website): string
    {
        $custom = trim((string) $website->custom_directives);
        if ($custom === '') {
            return '';
        }
        return "\n    # custom directives\n" . $this->indent($custom . "\n");
    }

    protected function indent(string $text): string
    {
        $lines = explode("\n", rtrim($text, "\n"));
        return implode("\n", array_map(fn ($l) => $l === '' ? '' : '    ' . $l, $lines)) . "\n";
    }
}
