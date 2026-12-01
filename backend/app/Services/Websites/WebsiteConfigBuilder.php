<?php

namespace App\Services\Websites;

use App\Models\Setting;
use App\Models\Website;
use App\Services\Config\TemplateException;
use App\Services\Config\TemplateRenderer;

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
        $website->loadMissing(['domains', 'phpPool', 'certificate', 'upstream']);

        if ($website->type === 'custom') {
            return $this->banner($website, 'custom') . rtrim((string) $website->custom_config) . "\n";
        }

        $template = $this->templates->get($website->template ?? '', $website->template_version);
        if (! $template) {
            throw new TemplateException("Template {$website->template}@{$website->template_version} does not exist");
        }

        $vars = $this->vars($website, $template->content);
        $body = $this->renderer->render(TemplateRenderer::body($template->content), $vars);
        $ssl = $vars['ssl'];
        $names = implode(' ', array_map(fn ($d) => TemplateRenderer::token($d, 'domain'), $vars['domains']));

        $out = $this->banner($website, "{$template->name}@{$template->version}");

        // plain http block: either the whole site, or just the redirect + acme
        if (! $ssl || $website->https_redirect) {
            $out .= "server {\n";
            $out .= $this->listen(false, $website);
            $out .= "    server_name {$names};\n";
            $out .= $this->acme();
            if ($ssl) {
                $out .= "\n    location / {\n        return 301 https://\$host\$request_uri;\n    }\n";
                $out .= "}\n\n";
            } else {
                $out .= $this->common($website, $vars);
                $out .= $this->indent($body);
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
            $out .= $this->acme();
        }
        $out .= $this->common($website, $vars);
        $out .= $this->indent($body);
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

        return [
            'domains' => $domains,
            'primary_domain' => $website->primary_domain,
            'root' => $website->document_root,
            'php_pass' => $phpPass,
            'proxy_pass' => $proxyPass,
            'websocket' => (bool) $website->setting('websocket', ($meta['websocket'] ?? 'off') === 'on'),
            'ssl' => $website->certificate_id !== null && $website->certificate?->cert_path && $website->certificate?->key_path ? true : false,
            'cert_path' => $website->certificate?->cert_path,
            'key_path' => $website->certificate?->key_path,
        ];
    }

    /**
     * Shared http level bits every managed site may rely on (see WebsiteManager::commonPath).
     */
    public static function commonContent(): string
    {
        return "# Managed by Better Nginx. Shared definitions for the managed websites.\n"
            . "# own name, so it never clashes with a \$connection_upgrade map you already have\n"
            . "map \$http_upgrade \$connection_upgrade_bn {\n"
            . "    default upgrade;\n"
            . "    ''      close;\n"
            . "}\n";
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
        return "\n    ssl_certificate " . TemplateRenderer::token($vars['cert_path'], 'certificate path') . ";\n"
            . '    ssl_certificate_key ' . TemplateRenderer::token($vars['key_path'], 'key path') . ";\n"
            . "    ssl_protocols TLSv1.2 TLSv1.3;\n"
            . "    ssl_session_cache shared:bn_ssl:10m;\n"
            . "    ssl_session_timeout 1d;\n";
    }

    protected function acme(): string
    {
        // http-01 challenges are answered from the agent's webroot, even before
        // the site has a certificate. "^~" so no regex location of the site wins.
        $webroot = Setting::get('agent.info')['acme_webroot'] ?? null;
        if (! $webroot) {
            return '';
        }
        $webroot = TemplateRenderer::token($webroot, 'acme webroot');
        return "\n    location ^~ /.well-known/acme-challenge/ {\n        root {$webroot};\n        default_type text/plain;\n    }\n";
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
