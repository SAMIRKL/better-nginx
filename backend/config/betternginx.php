<?php

return [

    'version' => env('APP_VERSION', '1.0.0-dev'),

    /*
    | How the panel talks to better-nginx-agent. The key file is shared with the
    | agent (root:betternginx 0640). In dev the sandbox script prints both paths.
    */
    'agent' => [
        'socket' => env('BN_AGENT_SOCKET', '/run/better-nginx/agent.sock'),
        'key_file' => env('BN_AGENT_KEY_FILE', '/etc/better-nginx/agent.key'),
        'timeout' => (int) env('BN_AGENT_TIMEOUT', 30),
        // acme / backups can take a while
        'long_timeout' => (int) env('BN_AGENT_LONG_TIMEOUT', 300),
    ],

    // dir name created inside the nginx conf dir for our files, e.g. /etc/nginx/better-nginx
    'managed_dir_name' => env('BN_MANAGED_DIR_NAME', 'better-nginx'),

    // where built-in templates are read from (repo: ../templates, installed: /opt/better-nginx/templates)
    'templates_path' => env('BN_TEMPLATES_PATH', base_path('../templates')),

    'data_dir' => env('BN_DATA_DIR', '/var/lib/better-nginx'),

    // used by the websites wizard as the default document root parent
    'web_root' => env('BN_WEB_ROOT', '/var/www'),

    'panel' => [
        'port' => (int) env('BN_PANEL_PORT', 2087),
        // plain http listener on loopback, only for the "custom domain through nginx" mode
        'internal_port' => (int) env('BN_PANEL_INTERNAL_PORT', 2089),
    ],

    'update' => [
        'manifest_url' => env('BN_UPDATE_MANIFEST_URL', 'https://download.example.com/better-nginx/latest.json'),
        // ed25519 public key (base64) the release packages are signed with
        'public_key' => env('BN_UPDATE_PUBLIC_KEY'),
    ],

    // Setting::get() falls back to these
    'defaults' => [
        'monitoring.retention_days' => 7,
        'monitoring.interval_seconds' => 60,
        'backups.retention_count' => 14,
        'backups.schedule' => 'daily', // off | daily | weekly
        'acme.directory' => 'https://acme-staging-v02.api.letsencrypt.org/directory',
        'acme.email' => null,
        'nginx.stub_status_port' => 8089,
        'drift.interval_minutes' => 5,
        'ui.experience_mode' => 'standard',
    ],

    'acme_directories' => [
        'letsencrypt' => 'https://acme-v02.api.letsencrypt.org/directory',
        'letsencrypt_staging' => 'https://acme-staging-v02.api.letsencrypt.org/directory',
    ],
];
