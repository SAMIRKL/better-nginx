<?php

namespace Tests\Unit\Nginx;

use App\Services\Nginx\ConfigAnalyzer;
use PHPUnit\Framework\TestCase;

class ConfigAnalyzerTest extends TestCase
{
    protected function analyze(array $files, ?array $loaded = null): array
    {
        return (new ConfigAnalyzer('/etc/nginx/nginx.conf', '/etc/nginx'))->analyze($files, $loaded ?? array_keys($files));
    }

    public function test_includes_relative_glob_and_contexts(): void
    {
        $a = $this->analyze([
            '/etc/nginx/nginx.conf' => "events {}\nhttp {\n include conf.d/*.conf;\n include /etc/nginx/sites-enabled/*;\n}",
            '/etc/nginx/conf.d/b.conf' => 'upstream app { server 127.0.0.1:3000; }',
            '/etc/nginx/conf.d/a.conf' => 'map $x $y { default 1; }',
            '/etc/nginx/sites-enabled/site' => 'server { server_name s.test; location / { include snippets/p.conf; proxy_pass http://app; } }',
            '/etc/nginx/snippets/p.conf' => 'proxy_set_header Host $host;',
        ]);
        // glob results are sorted like nginx does
        $edges = array_map(fn ($e) => $e['to'], array_filter($a['include_graph'], fn ($e) => $e['from'] === '/etc/nginx/nginx.conf'));
        $this->assertSame(['/etc/nginx/conf.d/a.conf', '/etc/nginx/conf.d/b.conf', '/etc/nginx/sites-enabled/site'], array_values($edges));
        $this->assertSame('main', $a['files']['/etc/nginx/nginx.conf']['role']);
        $this->assertSame('upstream', $a['files']['/etc/nginx/conf.d/b.conf']['role']);
        $this->assertSame('site', $a['files']['/etc/nginx/sites-enabled/site']['role']);
        $this->assertSame('snippet', $a['files']['/etc/nginx/snippets/p.conf']['role']);
        $this->assertSame(['location'], $a['files']['/etc/nginx/snippets/p.conf']['contexts']);
        $this->assertSame('proxy', $a['servers'][0]['type']);
        $this->assertCount(1, $a['upstreams'][0]['referenced_by']);
    }

    public function test_star_does_not_cross_directories(): void
    {
        $a = $this->analyze([
            '/etc/nginx/nginx.conf' => 'http { include conf.d/*.conf; }',
            '/etc/nginx/conf.d/a.conf' => 'server { server_name a; }',
            '/etc/nginx/conf.d/sub/b.conf' => 'server { server_name b; }',
        ]);
        $this->assertSame(['a'], array_merge(...array_column($a['servers'], 'server_names')));
    }

    public function test_include_loop_is_reported_not_followed_forever(): void
    {
        $a = $this->analyze([
            '/etc/nginx/nginx.conf' => 'http { include a.conf; }',
            '/etc/nginx/a.conf' => 'include b.conf;',
            '/etc/nginx/b.conf' => 'include a.conf;',
        ]);
        $this->assertStringContainsString('include loop', implode(' ', $a['files']['/etc/nginx/b.conf']['warnings']));
    }

    public function test_server_details_and_listen_parsing(): void
    {
        $a = $this->analyze([
            '/etc/nginx/nginx.conf' => <<<'CONF'
            http {
                server {
                    listen 80;
                    server_name x.test;
                    return 301 https://$host$request_uri;
                }
                server {
                    listen [::]:443 ssl http2 default_server;
                    listen 10.0.0.1:443 ssl;
                    server_name x.test www.x.test;
                    root /var/www/x;
                    ssl_certificate /etc/ssl/x.crt;
                    ssl_certificate_key /etc/ssl/x.key;
                    access_log off;
                    error_log /var/log/nginx/x.err;
                    location ~ \.php$ { fastcgi_pass unix:/run/php/php8.3-fpm.sock; }
                    location /ws { proxy_pass http://127.0.0.1:3000; proxy_set_header Upgrade $http_upgrade; }
                }
            }
            CONF,
        ]);
        [$redirect, $site] = $a['servers'];
        $this->assertSame('redirect', $redirect['type']);
        $this->assertSame('php', $site['type']);
        $this->assertTrue($site['ssl']);
        $this->assertTrue($site['http2']);
        $l = $site['listen'][0];
        $this->assertSame(['::', 443, true, true], [$l['address'], $l['port'], $l['ipv6'], $l['default_server']]);
        $this->assertSame(['10.0.0.1', 443], [$site['listen'][1]['address'], $site['listen'][1]['port']]);
        $this->assertSame(['/etc/ssl/x.crt'], $site['certificates']);
        $this->assertSame([], $site['access_log']);
        $this->assertSame(['unix:/run/php/php8.3-fpm.sock'], $site['php_fpm_refs']);
        $ws = collect($site['locations'])->firstWhere('path', '/ws');
        $this->assertTrue($ws['websocket']);
    }

    public function test_server_without_listen_gets_implicit_80(): void
    {
        $a = $this->analyze(['/etc/nginx/nginx.conf' => 'http { server { server_name a; } }']);
        $this->assertSame(80, $a['servers'][0]['listen'][0]['port']);
        $this->assertTrue($a['servers'][0]['listen'][0]['implicit']);
    }

    public function test_conflicting_server_names_are_warned(): void
    {
        $a = $this->analyze([
            '/etc/nginx/nginx.conf' => 'http { server { listen 80; server_name dup.test; } server { listen 80; server_name dup.test; } server { listen 8080; server_name dup.test; } }',
        ]);
        $this->assertCount(1, $a['warnings']);
        $this->assertSame('server_name_conflict', $a['warnings'][0]['type']);
    }

    public function test_unloaded_files_are_analyzed_but_marked(): void
    {
        $a = $this->analyze([
            '/etc/nginx/nginx.conf' => 'http { include sites-enabled/*; }',
            '/etc/nginx/sites-enabled/on' => 'server { server_name on.test; }',
            '/etc/nginx/sites-available/off' => 'server { server_name off.test; }',
        ], ['/etc/nginx/nginx.conf', '/etc/nginx/sites-enabled/on']);
        $byName = collect($a['servers'])->keyBy(fn ($s) => $s['server_names'][0]);
        $this->assertTrue($byName['on.test']['loaded']);
        $this->assertFalse($byName['off.test']['loaded']);
        $this->assertFalse($a['files']['/etc/nginx/sites-available/off']['loaded']);
    }

    public function test_confidence(): void
    {
        $a = $this->analyze([
            '/etc/nginx/nginx.conf' => 'http { include a.conf; include b.conf; include c.conf; }',
            '/etc/nginx/a.conf' => 'server { location / { content_by_lua_block { ngx.say(1) } } }',
            '/etc/nginx/b.conf' => 'server { listen 80',
            '/etc/nginx/c.conf' => 'server { listen 80; }',
        ]);
        $this->assertSame('partial', $a['files']['/etc/nginx/a.conf']['confidence']);
        $this->assertSame('failed', $a['files']['/etc/nginx/b.conf']['confidence']);
        $this->assertSame('full', $a['files']['/etc/nginx/c.conf']['confidence']);
    }
}
