<?php

namespace App\Services\Nginx;

/**
 * What this nginx build can do, from `nginx -V` (parsed by the agent) and the
 * load_module lines of the running config.
 *
 * Each capability is available / unavailable / unknown. The UI hides or disables
 * features that are not available instead of generating config nginx will reject.
 */
class CapabilityRegistry
{
    const AVAILABLE = 'available';
    const UNAVAILABLE = 'unavailable';
    const UNKNOWN = 'unknown';

    // modules that are built in unless --without-<name> was passed
    const DEFAULT_ON = [
        'gzip' => 'http_gzip_module',
        'rewrite' => 'http_rewrite_module',
        'proxy' => 'http_proxy_module',
        'fastcgi' => 'http_fastcgi_module',
        'uwsgi' => 'http_uwsgi_module',
        'limit_req' => 'http_limit_req_module',
        'limit_conn' => 'http_limit_conn_module',
        'auth_basic' => 'http_auth_basic_module',
        'access' => 'http_access_module',
        'map' => 'http_map_module',
        'geo' => 'http_geo_module',
        'upstream_hash' => 'http_upstream_hash_module',
        'upstream_least_conn' => 'http_upstream_least_conn_module',
        'upstream_keepalive' => 'http_upstream_keepalive_module',
        'upstream_random' => 'http_upstream_random_module',
        'grpc' => 'http_grpc_module',
    ];

    // modules that need --with-<name> (or a dynamic module)
    const OPT_IN = [
        'ssl' => 'http_ssl_module',
        'http2' => 'http_v2_module',
        'http3' => 'http_v3_module',
        'stub_status' => 'http_stub_status_module',
        'realip' => 'http_realip_module',
        'gzip_static' => 'http_gzip_static_module',
        'gunzip' => 'http_gunzip_module',
        'sub_filter' => 'http_sub_module',
        'auth_request' => 'http_auth_request_module',
        'secure_link' => 'http_secure_link_module',
        'slice' => 'http_slice_module',
        'dav' => 'http_dav_module',
        'stream' => 'stream',
        'stream_ssl' => 'stream_ssl_module',
    ];

    // third party, recognised from --add-module / --add-dynamic-module / load_module
    const THIRD_PARTY = [
        'brotli' => 'brotli',
        'headers_more' => 'headers-more',
        'geoip2' => 'geoip2',
        'lua' => 'lua',
        'modsecurity' => 'modsecurity',
        'vts' => 'vts',
        'cache_purge' => 'cache_purge',
    ];

    /**
     * @param array $build BuildInfo from the agent (version, edition, with, without, add_modules...)
     * @param string[] $loadModules load_module paths from the config
     */
    public static function detect(array $build, array $loadModules = []): array
    {
        $with = $build['with'] ?? [];
        $without = $build['without'] ?? [];
        $haveArgs = ! empty($build['configure_args']);
        $version = $build['version'] ?? null;
        $edition = $build['edition'] ?? 'oss';

        $caps = [];
        foreach (self::DEFAULT_ON as $cap => $module) {
            $caps[$cap] = ! $haveArgs ? self::UNKNOWN : (in_array($module, $without, true) ? self::UNAVAILABLE : self::AVAILABLE);
        }
        foreach (self::OPT_IN as $cap => $module) {
            $static = in_array($module, $with, true);
            // --with-stream=dynamic shows as "stream=dynamic", not in $with
            $dynamic = in_array($module . '=dynamic', $build['configure_args'] ?? [], true)
                || in_array('--with-' . $module . '=dynamic', $build['configure_args'] ?? [], true);
            if ($static) {
                $caps[$cap] = self::AVAILABLE;
            } elseif ($dynamic) {
                $caps[$cap] = self::moduleLoaded($loadModules, $module) ? self::AVAILABLE : self::UNAVAILABLE;
            } else {
                $caps[$cap] = $haveArgs ? self::UNAVAILABLE : self::UNKNOWN;
            }
        }
        foreach (self::THIRD_PARTY as $cap => $needle) {
            // static --add-module is always there, a dynamic one only once load_module'd
            $static = (bool) array_filter($build['add_modules'] ?? [], fn ($p) => str_contains(strtolower($p), $needle));
            $caps[$cap] = $static || self::moduleLoaded($loadModules, $needle) ? self::AVAILABLE : self::UNAVAILABLE;
        }
        if ($edition === 'openresty') {
            $caps['lua'] = self::AVAILABLE;
        }

        // things that depend on the version, not on modules
        $caps['http2_directive'] = $version && version_compare($version, '1.25.1', '>=') && $caps['http2'] === self::AVAILABLE ? self::AVAILABLE : self::UNAVAILABLE;
        $caps['ssl_reject_handshake'] = $version && version_compare($version, '1.19.4', '>=') ? self::AVAILABLE : self::UNAVAILABLE;
        $caps['plus_api'] = $edition === 'plus' ? self::AVAILABLE : self::UNAVAILABLE;
        $caps['active_health_checks'] = $edition === 'plus' ? self::AVAILABLE : self::UNAVAILABLE;
        if ($caps['http3'] === self::AVAILABLE && $version && version_compare($version, '1.25.0', '<')) {
            // the old quic branch builds are too different to generate config for
            $caps['http3'] = self::UNKNOWN;
        }

        return $caps;
    }

    protected static function moduleLoaded(array $loadModules, string $needle): bool
    {
        $needle = str_replace('http_', '', $needle);
        foreach ($loadModules as $path) {
            if (str_contains(strtolower(basename((string) $path)), $needle)) {
                return true;
            }
        }
        return false;
    }
}
