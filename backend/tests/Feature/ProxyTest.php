<?php

namespace Tests\Feature;

use App\Models\ConfigurationFile;
use App\Models\Setting;
use App\Models\Upstream;
use App\Models\User;
use App\Models\Website;
use App\Services\Agent\AgentClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeAgentClient;
use Tests\Support\FakeDisk;
use Tests\TestCase;

class ProxyTest extends TestCase
{
    use RefreshDatabase;

    const MAIN = "events {}\nhttp {\n    include /etc/nginx/conf.d/*.conf;\n}\n";
    const UP = '/etc/nginx/better-nginx/upstreams/';
    const SITES = '/etc/nginx/better-nginx/sites/';

    protected FakeAgentClient $agent;
    protected FakeDisk $disk;

    protected function setUp(): void
    {
        parent::setUp();
        $this->agent = new FakeAgentClient(null);
        $this->disk = new FakeDisk($this->agent);
        $this->disk->put('/etc/nginx/nginx.conf', self::MAIN);
        $this->app->instance(AgentClient::class, $this->agent);
        Setting::put('nginx.install', ['conf_dir' => '/etc/nginx', 'conf_path' => '/etc/nginx/nginx.conf', 'build' => ['configure_args' => ['--http-proxy-temp-path=/var/lib/nginx/proxy']]]);
        Setting::put('agent.info', ['managed_dir' => 'better-nginx', 'acme_webroot' => '/var/lib/better-nginx-acme']);
        Setting::put('nginx.capabilities', ['ssl' => 'available', 'upstream_least_conn' => 'available', 'upstream_hash' => 'unavailable', 'upstream_keepalive' => 'available']);
        $this->actingAs(User::factory()->create());
    }

    protected function api()
    {
        return $this->withHeaders(['Referer' => 'http://localhost:5173', 'Accept' => 'application/json']);
    }

    protected function upstream(array $overrides = [])
    {
        return $this->api()->postJson('/api/v1/proxy/upstreams', [
            'name' => 'app',
            'method' => 'least_conn',
            'keepalive' => 16,
            'servers' => [
                ['address' => '127.0.0.1:3001', 'weight' => 3, 'max_fails' => 3, 'fail_timeout' => '30s'],
                ['address' => '127.0.0.1:3002'],
                ['address' => 'unix:/run/app/backup.sock', 'backup' => true],
            ],
            ...$overrides,
        ]);
    }

    public function test_upstream_file_and_its_use_by_a_website(): void
    {
        $id = $this->upstream()->assertStatus(201)->json('data.upstream.id');
        $this->assertSame(
            "# Managed by Better Nginx. Changes made here are detected as outside edits.\n# upstream: {$id} (app)\n\n"
            . "upstream app {\n    zone bn_upstream_app 64k;\n    least_conn;\n    server 127.0.0.1:3001 weight=3 max_fails=3 fail_timeout=30s;\n    server 127.0.0.1:3002;\n"
            . "    server unix:/run/app/backup.sock backup;\n    keepalive 16;\n}\n",
            $this->disk->files[self::UP . 'app.conf'],
        );
        $this->assertNotNull(Upstream::find($id)->configuration_file_id);
        // the hook loads upstreams/ as well
        $this->assertStringContainsString('include /etc/nginx/better-nginx/upstreams/*.conf;', $this->disk->files['/etc/nginx/conf.d/zz-better-nginx.conf']);

        $siteId = $this->api()->postJson('/api/v1/websites', ['name' => 'App', 'template' => 'proxy', 'domains' => ['app.example.com'], 'upstream_id' => $id])
            ->assertStatus(201)->json('data.website.id');
        $this->assertStringContainsString('proxy_pass http://app;', $this->disk->files[self::SITES . 'app-example-com.conf']);

        // in use -> can't delete
        $this->api()->deleteJson("/api/v1/proxy/upstreams/{$id}")->assertStatus(422)->assertJsonPath('message', 'app is still used by app.example.com. Point them somewhere else first.');
        Website::find($siteId)->update(['upstream_id' => null]);
        $this->api()->deleteJson("/api/v1/proxy/upstreams/{$id}")->assertStatus(202);
        $this->assertArrayNotHasKey(self::UP . 'app.conf', $this->disk->files);
        $this->assertNull(Upstream::find($id));
    }

    public function test_upstream_validation_follows_nginx_rules_and_the_build(): void
    {
        // backup isn't allowed with ip_hash
        $this->upstream(['method' => 'ip_hash'])->assertStatus(400)->assertJsonStructure(['errors' => ['servers.2.backup']]);
        // this build has no hash module
        $this->upstream(['method' => 'hash', 'hash_key' => '$request_uri', 'servers' => [['address' => '127.0.0.1:1']]])
            ->assertStatus(400)->assertJsonPath('errors.method.0', 'This nginx build has no upstream_hash module.');
        $this->upstream(['servers' => [['address' => '127.0.0.1:1; include /etc/shadow']]])->assertStatus(400);
        $this->upstream(['name' => 'Bad Name'])->assertStatus(400);
        $this->upstream(['servers' => [['address' => '127.0.0.1:1', 'down' => true]]])->assertStatus(400)->assertJsonStructure(['errors' => ['servers']]);
        $this->assertSame([], $this->disk->deploys);
    }

    public function test_failed_upstream_update_restores_the_servers(): void
    {
        $id = $this->upstream()->json('data.upstream.id');
        $live = $this->disk->files[self::UP . 'app.conf'];
        $this->disk->failTest = 'nginx: [emerg] host not found in upstream "nowhere.invalid:80"';
        $this->api()->putJson("/api/v1/proxy/upstreams/{$id}", ['servers' => [['address' => 'nowhere.invalid:80']]])->assertStatus(202);
        $this->assertSame(['127.0.0.1:3001', '127.0.0.1:3002', 'unix:/run/app/backup.sock'], Upstream::find($id)->servers()->pluck('address')->all());
        $this->assertSame($live, $this->disk->files[self::UP . 'app.conf']);

        // and a failed create leaves nothing behind
        $this->upstream(['name' => 'other'])->assertStatus(201);
        $this->assertNull(Upstream::where('name', 'other')->first());
    }

    public function test_upstreams_folder_must_be_loaded_when_wired_by_hand(): void
    {
        $this->disk->put('/etc/nginx/nginx.conf', "events {}\nhttp {\n    include /etc/nginx/better-nginx/sites/*.conf;\n}\n");
        $this->upstream()->assertStatus(422)->assertJsonPath('message', 'Nginx loads the managed websites but not the upstreams folder. Add "include /etc/nginx/better-nginx/upstreams/*.conf;" next to the include of the sites folder.');
        $this->disk->put('/etc/nginx/nginx.conf', "events {}\nhttp {\n    include /etc/nginx/better-nginx/upstreams/*.conf;\n    include /etc/nginx/better-nginx/sites/*.conf;\n}\n");
        $this->upstream()->assertStatus(201);
    }

    public function test_discovered_upstream_is_read_only(): void
    {
        $up = Upstream::create(['name' => 'legacy', 'source' => 'discovered']);
        $this->api()->putJson("/api/v1/proxy/upstreams/{$up->id}", ['servers' => [['address' => '127.0.0.1:1']]])->assertStatus(422);
        $this->api()->deleteJson("/api/v1/proxy/upstreams/{$up->id}")->assertStatus(422);
    }

    public function test_proxy_options_routes_and_cache(): void
    {
        $res = $this->api()->postJson('/api/v1/websites', [
            'name' => 'API', 'template' => 'websocket', 'domains' => ['ws.example.com'], 'proxy_target' => 'http://127.0.0.1:4000',
            'proxy_read_timeout' => '2h', 'proxy_connect_timeout' => '5s',
            'proxy_headers' => [['name' => 'X-Tenant', 'value' => 'acme $host']],
            'routes' => [
                ['path' => '/api/', 'target' => 'http://127.0.0.1:5000', 'strip_prefix' => true],
                ['path' => '/health', 'match' => 'exact', 'target' => 'http://127.0.0.1:5001/status'],
            ],
        ])->assertStatus(201);
        $conf = $this->disk->files[self::SITES . 'ws-example-com.conf'];
        // the user's read timeout replaces the template's 1d, the send timeout default stays
        $this->assertStringContainsString("        proxy_set_header X-Tenant \"acme \$host\";\n        proxy_connect_timeout 5s;\n        proxy_read_timeout 2h;\n        proxy_send_timeout 1d;\n        proxy_buffering off;\n    }", $conf);
        $this->assertSame(1, substr_count($conf, 'proxy_read_timeout 2h;'));
        $this->assertStringNotContainsString('proxy_read_timeout 1d', $conf);
        $this->assertStringContainsString("    location /api/ {\n        proxy_pass http://127.0.0.1:5000/;", $conf);
        $this->assertStringContainsString("    location = /health {\n        proxy_pass http://127.0.0.1:5001/status;", $conf);

        // cache: zone appears in the common file with the first site using it
        $common = self::SITES . '00-better-nginx-common.conf';
        $this->assertStringNotContainsString('proxy_cache_path', $this->disk->files[$common]);
        $id = $res->json('data.website.id');
        $this->api()->putJson("/api/v1/websites/{$id}", ['proxy_cache' => true, 'proxy_cache_valid' => '5m'])->assertStatus(202);
        $this->assertStringContainsString('proxy_cache_path /var/lib/nginx/better-nginx-cache levels=1:2 keys_zone=bn_cache:10m', $this->disk->files[$common]);
        $this->assertStringContainsString('proxy_cache_valid 200 301 302 5m;', $this->disk->files[self::SITES . 'ws-example-com.conf']);

        // routes come back in the detail and survive a failed update
        $this->api()->getJson("/api/v1/websites/{$id}")->assertJsonPath('data.routes.0.path', '/api/')->assertJsonPath('data.settings.proxy_cache', true);
        $this->disk->failTest = 'nginx: [emerg] duplicate location "/x"';
        $this->api()->putJson("/api/v1/websites/{$id}", ['routes' => [['path' => '/x', 'target' => 'http://127.0.0.1:1']]])->assertStatus(202);
        $this->assertSame(['/api/', '/health'], Website::find($id)->proxyLocations()->pluck('path')->all());
    }

    public function test_proxy_option_validation(): void
    {
        $base = ['name' => 'P', 'template' => 'proxy', 'domains' => ['p.example.com'], 'proxy_target' => 'http://127.0.0.1:4000'];
        $this->api()->postJson('/api/v1/websites', [...$base, 'proxy_headers' => [['name' => 'Host', 'value' => 'x']]])->assertStatus(400);
        $this->api()->postJson('/api/v1/websites', [...$base, 'proxy_headers' => [['name' => 'X-A', 'value' => "a\"; evil"]]])->assertStatus(400);
        $this->api()->postJson('/api/v1/websites', [...$base, 'proxy_read_timeout' => '10; return 200'])->assertStatus(400);
        $this->api()->postJson('/api/v1/websites', [...$base, 'routes' => [['path' => '/', 'target' => 'http://127.0.0.1:1']]])->assertStatus(400);
        $this->api()->postJson('/api/v1/websites', [...$base, 'routes' => [['path' => '/a/', 'target' => 'http://127.0.0.1:1/x', 'strip_prefix' => true]]])
            ->assertStatus(400)->assertJsonStructure(['errors' => ['routes.0.target']]);
        $this->api()->postJson('/api/v1/websites', [...$base, 'routes' => [['path' => '/a/']]])->assertStatus(400)->assertJsonStructure(['errors' => ['routes.0.target']]);
        // cache only on proxy sites
        $this->api()->postJson('/api/v1/websites', ['name' => 'S', 'template' => 'static', 'domains' => ['s.example.com'], 'document_root' => '/var/www/s', 'proxy_cache' => true])
            ->assertStatus(400)->assertJsonStructure(['errors' => ['proxy_cache']]);
        $this->assertSame(0, Website::count());
    }
}
