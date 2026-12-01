<?php

namespace Tests\Feature;

use App\Models\Certificate;
use App\Models\ConfigurationFile;
use App\Models\PhpPool;
use App\Models\PhpVersion;
use App\Models\Setting;
use App\Models\User;
use App\Models\Website;
use App\Services\Agent\AgentClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeAgentClient;
use Tests\Support\FakeDisk;
use Tests\TestCase;

class WebsiteTest extends TestCase
{
    use RefreshDatabase;

    const MAIN = "events {}\nhttp {\n    include /etc/nginx/conf.d/*.conf;\n    include /etc/nginx/sites-enabled/*;\n}\n";
    const SITES = '/etc/nginx/better-nginx/sites/';

    protected FakeAgentClient $agent;
    protected FakeDisk $disk;
    protected PhpPool $pool;

    protected function setUp(): void
    {
        parent::setUp();
        $this->agent = new FakeAgentClient(null);
        $this->disk = new FakeDisk($this->agent);
        $this->disk->put('/etc/nginx/nginx.conf', self::MAIN);
        $this->app->instance(AgentClient::class, $this->agent);
        Setting::put('nginx.install', ['conf_dir' => '/etc/nginx', 'conf_path' => '/etc/nginx/nginx.conf']);
        Setting::put('agent.info', ['managed_dir' => 'better-nginx', 'acme_webroot' => '/var/lib/better-nginx-acme']);
        Setting::put('nginx.capabilities', ['ssl' => 'available', 'http2' => 'available', 'http2_directive' => 'unavailable']);
        $version = PhpVersion::create(['key' => '/usr/sbin/php-fpm8.3', 'branch' => '8.3', 'version' => '8.3.6', 'fpm_available' => true, 'present' => true]);
        $this->pool = PhpPool::create(['php_version_id' => $version->id, 'name' => 'www', 'listen' => '/run/php/php8.3-fpm.sock', 'listen_type' => 'unix', 'listener_ok' => true]);
        $this->actingAs(User::factory()->create());
    }

    protected function api()
    {
        return $this->withHeaders(['Referer' => 'http://localhost:5173', 'Accept' => 'application/json']);
    }

    protected function createSite(array $overrides = [])
    {
        return $this->api()->postJson('/api/v1/websites', [
            'name' => 'Blog',
            'template' => 'laravel',
            'domains' => ['blog.example.com', 'www.blog.example.com'],
            'document_root' => '/var/www/blog/public',
            'php_pool_id' => $this->pool->id,
            ...$overrides,
        ]);
    }

    public function test_templates_are_listed_with_their_fields(): void
    {
        $templates = collect($this->api()->getJson('/api/v1/websites/templates')->assertOk()->json('data'))->keyBy('name');
        $this->assertSame(['root', 'php'], $templates['laravel']['fields']);
        $this->assertSame(['proxy'], $templates['node']['fields']);
        $this->assertTrue($templates['node']['websocket']);
        $this->assertSame(1, $templates['static']['version']);
    }

    public function test_create_php_site_end_to_end(): void
    {
        $res = $this->createSite()->assertStatus(201);
        $website = Website::find($res->json('data.website.id'));

        $this->assertSame('enabled', $website->status);
        $this->assertSame('laravel', $website->template);
        $this->assertSame(1, $website->template_version);
        $this->assertSame('blog-example-com', $website->slug);

        $conf = $this->disk->files[self::SITES . 'blog-example-com.conf'];
        $this->assertStringContainsString('server_name blog.example.com www.blog.example.com;', $conf);
        $this->assertStringContainsString('root /var/www/blog/public;', $conf);
        $this->assertStringContainsString('fastcgi_pass unix:/run/php/php8.3-fpm.sock;', $conf);
        $this->assertStringContainsString('location ^~ /.well-known/acme-challenge/', $conf);
        $this->assertStringContainsString('access_log /var/log/nginx/blog-example-com.access.log;', $conf);
        // hook + shared map came with the first site
        $this->assertArrayHasKey('/etc/nginx/conf.d/zz-better-nginx.conf', $this->disk->files);
        $this->assertStringContainsString('$connection_upgrade_bn', $this->disk->files['/etc/nginx/better-nginx/sites/00-better-nginx-common.conf']);
        $this->assertSame($website->configuration_file_id, ConfigurationFile::where('path', self::SITES . 'blog-example-com.conf')->value('id'));

        // the second site doesn't rewrite hook or common file
        $this->createSite(['name' => 'Shop', 'domains' => ['shop.example.com']])->assertStatus(201);
        $this->assertCount(1, $this->disk->deploys[1]['changes']);
    }

    public function test_rendering_is_stable(): void
    {
        $id = $this->createSite()->json('data.website.id');
        $preview = $this->api()->postJson("/api/v1/websites/{$id}/preview", [])->assertOk();
        $this->assertSame(['added' => 0, 'removed' => 0], $preview->json('data.stats'));
    }

    public function test_validation_depends_on_the_template(): void
    {
        $this->createSite(['php_pool_id' => null])->assertStatus(400)->assertJsonStructure(['errors' => ['php_pool_id']]);
        $this->createSite(['template' => 'node', 'php_pool_id' => null])->assertStatus(400)->assertJsonStructure(['errors' => ['proxy_target']]);
        $this->createSite(['domains' => ['bad domain.com']])->assertStatus(400);
        $this->createSite(['document_root' => '/var/www/x; include /etc/shadow'])->assertStatus(400);
        $this->createSite(['document_root' => '/var/www/../../etc'])->assertStatus(400);
        $this->createSite(['template' => 'node', 'proxy_target' => 'http://127.0.0.1:3000;evil'])->assertStatus(400);
        $this->createSite(['https_redirect' => true])->assertStatus(400)->assertJsonStructure(['errors' => ['https_redirect']]);
        $this->createSite(['template' => 'nope'])->assertStatus(400);
        $this->assertSame([], $this->disk->deploys);
        $this->assertSame(0, Website::count());
    }

    public function test_domain_used_elsewhere_is_refused(): void
    {
        $this->createSite()->assertStatus(201);
        $this->createSite(['name' => 'Again', 'domains' => ['www.blog.example.com']])
            ->assertStatus(422)
            ->assertJsonPath('errors.code', 'domain_conflict');

        // a loaded server block nobody imported blocks too, an unloaded one doesn't
        Setting::put('discovery.servers', [
            ['file' => '/etc/nginx/sites-enabled/legacy', 'line' => 1, 'server_names' => ['legacy.test'], 'loaded' => true],
            ['file' => '/etc/nginx/sites-available/old', 'line' => 1, 'server_names' => ['old.test'], 'loaded' => false],
        ]);
        $this->createSite(['name' => 'L', 'domains' => ['legacy.test']])->assertStatus(422)->assertJsonPath('errors.conflicts.0.file', '/etc/nginx/sites-enabled/legacy:1');
        $this->createSite(['name' => 'O', 'domains' => ['old.test']])->assertStatus(201);
    }

    public function test_proxy_site_with_tls_and_redirect(): void
    {
        $cert = Certificate::create(['name' => 'app.example.com', 'status' => 'valid', 'cert_path' => '/etc/ssl/app.crt', 'key_path' => '/etc/ssl/app.key', 'domains' => ['app.example.com']]);
        $this->createSite([
            'name' => 'App', 'template' => 'node', 'domains' => ['app.example.com'], 'php_pool_id' => null, 'document_root' => null,
            'proxy_target' => 'http://127.0.0.1:3000', 'certificate_id' => $cert->id, 'https_redirect' => true,
        ])->assertStatus(201);

        $conf = $this->disk->files[self::SITES . 'app-example-com.conf'];
        $this->assertStringContainsString("listen 80;\n    server_name app.example.com;", $conf);
        $this->assertStringContainsString('return 301 https://$host$request_uri;', $conf);
        // nginx 1.24 in the capabilities -> listen flag, not "http2 on;"
        $this->assertStringContainsString('listen 443 ssl http2;', $conf);
        $this->assertStringNotContainsString('http2 on;', $conf);
        $this->assertStringContainsString('ssl_certificate /etc/ssl/app.crt;', $conf);
        $this->assertStringContainsString('proxy_pass http://127.0.0.1:3000;', $conf);
        $this->assertStringContainsString('proxy_set_header Connection $connection_upgrade_bn;', $conf);
        // the redirect block still answers acme challenges
        $this->assertSame(1, substr_count($conf, 'acme-challenge'));
    }

    public function test_disable_enable_and_delete(): void
    {
        $id = $this->createSite()->json('data.website.id');
        $path = self::SITES . 'blog-example-com.conf';

        $this->api()->postJson("/api/v1/websites/{$id}/disable")->assertStatus(202);
        $this->assertArrayNotHasKey($path, $this->disk->files);
        $this->assertArrayHasKey($path . '.disabled', $this->disk->files);
        $this->assertSame('disabled', Website::find($id)->status);

        $this->api()->postJson("/api/v1/websites/{$id}/enable")->assertStatus(202);
        $this->assertArrayHasKey($path, $this->disk->files);
        $this->assertSame('enabled', Website::find($id)->status);

        $this->api()->deleteJson("/api/v1/websites/{$id}")->assertStatus(202);
        $this->assertArrayNotHasKey($path, $this->disk->files);
        $this->assertNull(Website::find($id));
        $this->assertNull(ConfigurationFile::where('path', $path)->first());
    }

    public function test_failed_update_keeps_the_record_matching_what_is_live(): void
    {
        $id = $this->createSite()->json('data.website.id');
        $live = $this->disk->files[self::SITES . 'blog-example-com.conf'];
        $this->disk->failTest = 'nginx: [emerg] something';

        $this->api()->putJson("/api/v1/websites/{$id}", ['document_root' => '/srv/other', 'domains' => ['blog.example.com']])->assertStatus(202);

        $website = Website::with('domains')->find($id);
        $this->assertSame('/var/www/blog/public', $website->document_root);
        $this->assertSame(['blog.example.com', 'www.blog.example.com'], $website->domains->pluck('name')->all());
        $this->assertSame('enabled', $website->status);
        $this->assertSame('failed_test', $website->setting('last_error.status'));
        $this->assertSame($live, $this->disk->files[self::SITES . 'blog-example-com.conf']);
    }

    public function test_failed_create_is_shown_as_error_not_as_a_site(): void
    {
        $this->disk->failTest = 'nginx: [emerg] open() "/etc/nginx/fastcgi_params" failed';
        $id = $this->createSite()->assertStatus(201)->json('data.website.id');
        $website = Website::find($id);
        $this->assertSame('error', $website->status);
        $this->assertArrayNotHasKey(self::SITES . 'blog-example-com.conf', $this->disk->files);

        $this->api()->getJson("/api/v1/websites/{$id}")->assertOk()->assertJsonPath('data.last_error.status', 'failed_test');

        // never reached the disk, so deleting it doesn't need a deployment
        $deploys = count($this->disk->deploys);
        $this->api()->deleteJson("/api/v1/websites/{$id}")->assertStatus(202)->assertJsonPath('data.operation_id', null);
        $this->assertNull(Website::find($id));
        $this->assertCount($deploys, $this->disk->deploys);
    }

    public function test_clone_copies_settings_but_not_tls(): void
    {
        $cert = Certificate::create(['name' => 'blog', 'status' => 'valid', 'cert_path' => '/etc/ssl/b.crt', 'key_path' => '/etc/ssl/b.key']);
        $id = $this->createSite(['certificate_id' => $cert->id, 'https_redirect' => true, 'client_max_body_size' => '64m'])->json('data.website.id');

        $newId = $this->api()->postJson("/api/v1/websites/{$id}/clone", ['name' => 'Staging', 'domains' => ['staging.example.com']])
            ->assertStatus(201)->json('data.website.id');
        $copy = Website::find($newId);
        $this->assertNull($copy->certificate_id);
        $this->assertFalse($copy->https_redirect);
        $this->assertSame('64m', $copy->setting('client_max_body_size'));
        $this->assertStringContainsString('client_max_body_size 64m;', $this->disk->files[self::SITES . 'staging-example-com.conf']);
    }

    public function test_imported_sites_are_read_only(): void
    {
        $website = Website::create(['name' => 'old', 'slug' => 'old', 'type' => 'php', 'source' => 'imported', 'status' => 'enabled']);
        $this->api()->putJson("/api/v1/websites/{$website->id}", ['name' => 'x'])->assertStatus(422);
        $this->api()->postJson("/api/v1/websites/{$website->id}/disable")->assertStatus(422);
        // deleting only forgets our record, the file isn't ours
        $this->api()->deleteJson("/api/v1/websites/{$website->id}")->assertStatus(202);
        $this->assertNull(Website::find($website->id));
        $this->assertSame([], $this->disk->deploys);
    }

    public function test_custom_site_needs_a_valid_server_block(): void
    {
        // our parser catches it before the agent is asked, and no half website is left behind
        $this->createSite(['template' => 'custom', 'php_pool_id' => null, 'document_root' => null, 'domains' => ['c.test'], 'custom_config' => "server {\n    listen 80\n"])
            ->assertStatus(422)
            ->assertJsonPath('errors.status', 'failed_validation')
            ->assertJsonPath('errors.website', null);
        $this->assertSame(0, Website::count());
        $this->assertSame([], $this->disk->deploys);

        $this->createSite(['name' => 'C2', 'template' => 'custom', 'php_pool_id' => null, 'document_root' => null, 'domains' => ['c2.test'], 'custom_config' => "server {\n    listen 80;\n    server_name c2.test;\n    return 200;\n}\n"])
            ->assertStatus(201);
        $this->assertSame('enabled', Website::where('name', 'C2')->value('status'));
    }
}
