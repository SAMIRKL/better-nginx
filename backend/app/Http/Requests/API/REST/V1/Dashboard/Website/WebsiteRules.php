<?php

namespace App\Http\Requests\API\REST\V1\Dashboard\Website;

use App\Services\Websites\TemplateRepository;
use Illuminate\Validation\Validator;

/**
 * Field formats shared by the website requests. Values end up inside nginx
 * tokens, so the formats are strict on purpose (TemplateRenderer checks again).
 */
trait WebsiteRules
{
    // example.com, sub.example.com, *.example.com, xn--...; no ports, no paths
    const DOMAIN = '/^(\*\.)?([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)*[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$/';
    const PATH = '/^\/[A-Za-z0-9._\/@+-]*$/';
    const PROXY_TARGET = '/^https?:\/\/[A-Za-z0-9.-]+(:\d{1,5})?(\/[A-Za-z0-9._~\/-]*)?$/';
    const BODY_SIZE = '/^\d{1,5}[kKmMgG]?$/';
    const TIMEOUT = '/^\d{1,5}(ms|s|m|h|d)?$/';
    // the templates set these themselves, a second one would confuse the backend
    const RESERVED_HEADERS = ['host', 'connection', 'upgrade', 'x-real-ip', 'x-forwarded-for', 'x-forwarded-proto'];

    protected function fieldRules(bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';
        return [
            'name' => [$req, 'string', 'max:100'],
            'template' => [$req, 'string', 'max:50'],
            'domains' => [$req, 'array', 'min:1', 'max:50'],
            'domains.*' => ['required', 'string', 'max:253', 'distinct', 'regex:' . self::DOMAIN],
            'document_root' => ['nullable', 'string', 'max:500', 'regex:' . self::PATH, 'not_regex:/\/\.\.?(\/|$)/'],
            'php_pool_id' => ['nullable', 'integer', 'exists:php_pools,id'],
            'upstream_id' => ['nullable', 'integer', 'exists:upstreams,id'],
            'proxy_target' => ['nullable', 'string', 'max:300', 'regex:' . self::PROXY_TARGET],
            'certificate_id' => ['nullable', 'integer', 'exists:certificates,id'],
            'https_redirect' => ['sometimes', 'boolean'],
            'http2' => ['sometimes', 'boolean'],
            'ipv6' => ['sometimes', 'boolean'],
            'websocket' => ['sometimes', 'nullable', 'boolean'],
            'client_max_body_size' => ['nullable', 'string', 'regex:' . self::BODY_SIZE],
            'custom_directives' => ['nullable', 'string', 'max:20000'],
            'custom_config' => ['nullable', 'string', 'max:100000'],

            // reverse proxy options, only used by proxy templates
            'proxy_connect_timeout' => ['nullable', 'string', 'regex:' . self::TIMEOUT],
            'proxy_read_timeout' => ['nullable', 'string', 'regex:' . self::TIMEOUT],
            'proxy_send_timeout' => ['nullable', 'string', 'regex:' . self::TIMEOUT],
            'proxy_buffering' => ['sometimes', 'nullable', 'boolean'],
            'proxy_cache' => ['sometimes', 'boolean'],
            'proxy_cache_valid' => ['nullable', 'string', 'regex:/^\d{1,5}[smhd]?$/'],
            'proxy_headers' => ['sometimes', 'array', 'max:30'],
            'proxy_headers.*.name' => ['required', 'string', 'regex:/^[A-Za-z0-9-]{1,64}$/', 'not_regex:/^(' . implode('|', self::RESERVED_HEADERS) . ')$/i'],
            // quoted in the config, so only quotes, backslashes and line breaks are out
            'proxy_headers.*.value' => ['present', 'nullable', 'string', 'max:512', 'regex:/^[^"\\\\\r\n]*$/'],

            // path routing: /api -> another backend
            'routes' => ['sometimes', 'array', 'max:30'],
            'routes.*.path' => ['required', 'string', 'max:200', 'distinct', 'regex:/^\/[A-Za-z0-9._~\/@+-]*$/', 'not_in:/'],
            'routes.*.match' => ['sometimes', 'in:prefix,exact'],
            'routes.*.target' => ['nullable', 'string', 'max:300', 'regex:' . self::PROXY_TARGET],
            'routes.*.upstream_id' => ['nullable', 'integer', 'exists:upstreams,id'],
            'routes.*.websocket' => ['sometimes', 'boolean'],
            'routes.*.strip_prefix' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * What a template needs depends on the template, so this runs after the field rules.
     */
    protected function templateRules(Validator $validator, ?array $current = null): void
    {
        $data = array_merge($current ?? [], $this->all());
        $name = $data['template'] ?? null;
        if (! $name) {
            return;
        }
        if ($name === 'custom') {
            if (blank($data['custom_config'] ?? null)) {
                $validator->errors()->add('custom_config', 'A custom website needs its server block.');
            }
            return;
        }
        $template = app(TemplateRepository::class)->latest($name);
        if (! $template) {
            $validator->errors()->add('template', 'Unknown template.');
            return;
        }
        $fields = app(TemplateRepository::class)->describe($template)['fields'];
        if (in_array('root', $fields) && blank($data['document_root'] ?? null)) {
            $validator->errors()->add('document_root', 'The document root is required for this template.');
        }
        if (in_array('php', $fields) && blank($data['php_pool_id'] ?? null)) {
            $validator->errors()->add('php_pool_id', 'Pick the PHP-FPM pool that runs this site.');
        }
        if (in_array('proxy', $fields) && blank($data['proxy_target'] ?? null) && blank($data['upstream_id'] ?? null)) {
            $validator->errors()->add('proxy_target', 'Where should requests go? Enter an address like http://127.0.0.1:3000.');
        }
        if (! in_array('proxy', $fields)) {
            foreach (['proxy_cache', 'proxy_buffering'] as $key) {
                if (! empty($data[$key])) {
                    $validator->errors()->add($key, 'Only reverse proxy websites have this option.');
                }
            }
        }
        foreach ($data['routes'] ?? [] as $i => $route) {
            if (blank($route['target'] ?? null) && blank($route['upstream_id'] ?? null)) {
                $validator->errors()->add("routes.{$i}.target", 'Where should this path go?');
            }
            if (! empty($route['strip_prefix'])) {
                if (($route['match'] ?? 'prefix') !== 'prefix') {
                    $validator->errors()->add("routes.{$i}.strip_prefix", 'Only a prefix match can drop the prefix.');
                } elseif (preg_match('#^https?://[^/]+/.+#', (string) ($route['target'] ?? ''))) {
                    $validator->errors()->add("routes.{$i}.target", 'To drop the prefix, the address must not have a path of its own.');
                }
            }
        }
        if (! empty($data['https_redirect']) && blank($data['certificate_id'] ?? null)) {
            $validator->errors()->add('https_redirect', 'Redirecting to HTTPS needs a certificate.');
        }
    }
}
