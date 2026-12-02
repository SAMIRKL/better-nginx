<?php

return [

    // release builds write backend/VERSION; a git checkout has none
    'version' => trim((string) @file_get_contents(base_path('VERSION'))) ?: env('APP_VERSION', '1.0.0-dev'),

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
        // the agent restarts itself right after an update; jobs (not web requests)
        // wait this many seconds for it to come back instead of failing
        'restart_grace' => (int) env('BN_AGENT_RESTART_GRACE', 10),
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
        // latest.json written by scripts/build-release.sh. Empty = the official GitHub
        // releases, "off" = no feed (packages are uploaded by hand), or your own https
        // URL. The panel never trusts the feed: the agent checks every package against
        // the release key.
        'feed_url' => match ($feed = trim((string) env('BN_UPDATE_FEED_URL', ''))) {
            '' => 'https://github.com/SAMIRKL/better-nginx/releases/latest/download/latest.json',
            'off' => null,
            default => $feed,
        },
    ],

    // Setting::get() falls back to these
    'defaults' => [
        'monitoring.retention_days' => 7,
        'monitoring.interval_seconds' => 60,
        // automatic backups (scheduled, before deployments, before restores) kept; manual ones stay until deleted
        'backups.retention_count' => 14,
        'backups.schedule' => 'daily', // off | daily | weekly
        'backups.schedule_hour' => 3,
        'backups.components' => ['nginx_managed', 'php', 'certs', 'panel'],
        'backups.before_deploy' => false,
        // a key of acme_directories below
        'acme.directory' => env('BN_ACME_DIRECTORY', 'letsencrypt'),
        'acme.email' => null,
        'nginx.stub_status_port' => 8089,
        'drift.interval_minutes' => 5,
        'ui.experience_mode' => 'standard',
    ],

    'acme_directories' => array_filter([
        'letsencrypt' => 'https://acme-v02.api.letsencrypt.org/directory',
        'letsencrypt_staging' => 'https://acme-staging-v02.api.letsencrypt.org/directory',
        // another ACME CA, or pebble in development (https://pebble:14000/dir)
        'custom' => env('BN_ACME_CUSTOM_DIRECTORY'),
    ]),

    // where the panel writes its sqlite snapshot for the agent to pick up (agent.json panel_export_dir)
    'panel_export_dir' => env('BN_PANEL_EXPORT_DIR', '/var/lib/better-nginx/panel-export'),

    // renew acme certificates this many days before they expire
    'acme_renew_days' => (int) env('BN_ACME_RENEW_DAYS', 30),
];
