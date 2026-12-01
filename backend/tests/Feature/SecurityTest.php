<?php

namespace Tests\Feature;

use App\Models\ConfigurationFile;
use App\Models\Setting;
use App\Models\User;
use App\Models\Website;
use App\Services\Agent\AgentClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeAgentClient;
use Tests\Support\FakeDisk;
use Tests\TestCase;

class SecurityTest extends TestCase
{
    use RefreshDatabase;

    const MAIN = "events {}\nhttp {\n    include /etc/nginx/conf.d/*.conf;\n}\n";
    const SITE = '/etc/nginx/better-nginx/sites/shop-test.conf';
    const COMMON = '/etc/nginx/better-nginx/sites/00-better-nginx-common.conf';
    const AUTH = '/etc/nginx/better-nginx/auth/shop-test.htpasswd';

    protected FakeAgentClient $agent;
    protected FakeDisk $disk;

    protected function setUp(): void
    {
        parent::setUp();
        $this->agent = new FakeAgentClient(null);
        $this->disk = new FakeDisk($this->agent);
        $this->disk->put('/etc/nginx/nginx.conf', self::MAIN);
        $this->app->instance(AgentClient::class, $this->agent);
        Setting::put('nginx.install', ['conf_dir' => '/etc/nginx', 'conf_path' => '/etc/nginx/nginx.conf']);
        Setting::put('agent.info', ['managed_dir' => 'better-nginx', 'acme_webroot' => '/var/lib/better-nginx-acme']);
        Setting::put('nginx.capabilities', ['ssl' => 'available', 'auth_basic' => 'available', 'limit_req' => 'available', 'limit_conn' => 'unavailable']);
        $this->actingAs(User::factory()->create());
    }

    protected function api()
    {
        return $this->withHeaders(['Referer' => 'http://localhost:5173', 'Accept' => 'application/json']);
    }

    protected function site(): int
    {
        return $this->api()->postJson('/api/v1/websites', ['name' => 'Shop', 'template' => 'static', 'domains' => ['shop.test'], 'document_root' => '/var/www/shop'])
            ->assertStatus(201)->json('data.website.id');
    }

    protected function input(array $over = []): array
    {
        $base = $this->api()->getJson('/api/v1/websites/' . ($over['_id'] ?? 1) . '/security')->json('data.settings');
        unset($over['_id']);
        return array_replace_recursive($base, $over);
    }

    public function test_security_settings_render_into_the_site_and_common_file(): void
    {
        $id = $this->site();
        $this->api()->putJson("/api/v1/websites/{$id}/security", $this->input([
            '_id' => $id,
            'ip_rules' => [['action' => 'allow', 'source' => '203.0.113.0/24'], ['action' => 'deny', 'source' => '2001:db8::1']],
            'ip_default' => 'deny',
            'basic_auth' => ['enabled' => true, 'realm' => 'Staff only', 'users' => [['username' => 'ana', 'password' => 'correct horse']]],
            'rate_limit' => ['enabled' => true, 'rate' => '5r/s', 'burst' => 10, 'nodelay' => true],
            'headers' => ['nosniff' => true, 'frame_options' => 'DENY', 'csp' => "default-src 'self'"],
            'block_hidden' => true,
            'block_sensitive' => true,
            'path_rules' => [['path' => '/admin/', 'action' => 'allow_ips', 'ips' => ['10.0.0.0/8']], ['path' => '/backup.zip', 'action' => 'deny', 'ips' => []]],
        ]))->assertStatus(202);

        $site = $this->disk->files[self::SITE];
        foreach ([
            "allow 203.0.113.0/24;\n    deny 2001:db8::1;\n    deny all;",
            'auth_basic "Staff only";',
            'auth_basic_user_file ' . self::AUTH . ';',
            "limit_req zone=bn_req_{$id} burst=10 nodelay;",
            'add_header X-Frame-Options "DENY" always;',
            'add_header Content-Security-Policy "default-src \'self\'" always;',
            "if (\$bn_block_{$id}_0) {\n        return 403;\n    }",
            "location ~ /\\.(?!well-known/) {",
            // the CA still gets through
            "default_type text/plain;\n        allow all;\n        auth_basic off;",
        ] as $needle) {
            $this->assertStringContainsString($needle, $site);
        }
        // the deny rules come before the template's locations
        $this->assertLessThan(strpos($site, 'location / {'), strpos($site, 'location ~* (?:\.(?:env'));

        $common = $this->disk->files[self::COMMON];
        $this->assertStringContainsString("limit_req_zone \$binary_remote_addr zone=bn_req_{$id}:10m rate=5r/s;", $common);
        $this->assertStringContainsString("geo \$bn_acl_{$id}_0 {\n    default 0;\n    10.0.0.0/8 1;\n}", $common);
        $this->assertStringContainsString("map \"\$bn_acl_{$id}_0:\$uri\" \$bn_block_{$id}_0 {\n    default 0;\n    \"~^0:/admin/\" 1;\n}", $common);
        $this->assertStringContainsString("\"~^/backup\\.zip\" 1;", $common);

        // a real crypt hash on disk, never in the api
        $this->assertMatchesRegularExpression('/^ana:\$6\$[^:\n]+\n$/', $this->disk->files[self::AUTH]);
        $this->assertTrue(hash_equals(explode(':', trim($this->disk->files[self::AUTH]))[1], crypt('correct horse', explode(':', trim($this->disk->files[self::AUTH]))[1])));
        $show = $this->api()->getJson("/api/v1/websites/{$id}/security")->assertOk();
        $this->assertSame([['username' => 'ana']], $show->json('data.settings.basic_auth.users'));
        $this->assertStringNotContainsString('$6$', $show->getContent());
        $file = ConfigurationFile::where('path', self::AUTH)->first();
        $this->assertSame('auth', $file->role);
        $this->api()->getJson("/api/v1/config/files/{$file->id}")
            ->assertJsonPath('data.content', "ana:(hash hidden)\n")
            ->assertJsonPath('data.edit_blocked', 'Basic authentication users are managed on the website\'s Security tab.');

        // saving again without a password keeps the hash; turning auth off removes the file
        $hash = $this->disk->files[self::AUTH];
        $this->api()->putJson("/api/v1/websites/{$id}/security", $this->input(['_id' => $id, 'basic_auth' => ['users' => [['username' => 'ana']]], 'headers' => ['nosniff' => false]]))->assertStatus(202);
        $this->assertSame($hash, $this->disk->files[self::AUTH]);
        $this->api()->putJson("/api/v1/websites/{$id}/security", $this->input(['_id' => $id, 'basic_auth' => ['enabled' => false]]))->assertStatus(202);
        $this->assertArrayNotHasKey(self::AUTH, $this->disk->files);
        // a new user without a password is refused
        $this->api()->putJson("/api/v1/websites/{$id}/security", $this->input(['_id' => $id, 'basic_auth' => ['enabled' => true, 'users' => [['username' => 'bob']]]]))
            ->assertStatus(422)->assertJsonPath('message', 'bob needs a password.');

        // deleting the site takes its zones out of the common file
        $this->api()->deleteJson("/api/v1/websites/{$id}")->assertStatus(202);
        $this->assertStringNotContainsString("bn_req_{$id}", $this->disk->files[self::COMMON]);
    }

    public function test_rejected_config_puts_the_old_settings_back(): void
    {
        $id = $this->site();
        $this->disk->failTest = 'nginx: [emerg] zero size shared memory zone';
        $this->api()->putJson("/api/v1/websites/{$id}/security", $this->input(['_id' => $id, 'rate_limit' => ['enabled' => true]]))->assertStatus(202);
        $this->assertFalse(Website::find($id)->setting('security.rate_limit.enabled', false));
        $this->assertStringNotContainsString('limit_req', $this->disk->files[self::SITE]);
    }

    public function test_validation_and_build_capabilities(): void
    {
        $id = $this->site();
        $put = fn (array $over) => $this->api()->putJson("/api/v1/websites/{$id}/security", $this->input(['_id' => $id] + $over));
        $put(['ip_rules' => [['action' => 'allow', 'source' => '10.0.0.0/33']]])->assertStatus(400)->assertJsonStructure(['errors' => ['ip_rules.0.source']]);
        $put(['ip_rules' => [['action' => 'allow', 'source' => 'all; include /etc/passwd']]])->assertStatus(400);
        $put(['headers' => ['csp' => 'default-src $host']])->assertStatus(400)->assertJsonStructure(['errors' => ['headers.csp']]);
        $put(['headers' => ['hsts' => ['enabled' => true, 'preload' => true]]])->assertStatus(400)->assertJsonStructure(['errors' => ['headers.hsts.preload']]);
        $put(['path_rules' => [['path' => '/.well-known/acme-challenge/', 'action' => 'deny', 'ips' => []]]])->assertStatus(400);
        $put(['path_rules' => [['path' => '/x', 'action' => 'allow_ips', 'ips' => []]]])->assertStatus(400)->assertJsonStructure(['errors' => ['path_rules.0.ips']]);
        $put(['basic_auth' => ['enabled' => true, 'users' => [['username' => 'a:b', 'password' => 'long enough']]]])->assertStatus(400);
        // this build has no limit_conn
        $put(['conn_limit' => ['enabled' => true]])->assertStatus(400)->assertJsonPath('message', 'This nginx was built without the limit_conn module.');
        $this->assertSame([], Website::find($id)->setting('security', []));
    }

    public function test_audit_and_server_tokens(): void
    {
        $this->site();
        ConfigurationFile::create(['path' => '/etc/nginx/conf.d/old.conf', 'ownership' => 'discovered', 'role' => 'site', 'exists_on_disk' => true,
            'content' => "server {\n    listen 443 ssl;\n    ssl_protocols TLSv1 TLSv1.1 TLSv1.2;\n    autoindex on;\n}\n"]);

        $audit = $this->api()->getJson('/api/v1/security/audit')->assertOk()->json('data');
        $codes = collect($audit['findings'])->pluck('code')->all();
        $this->assertSame(1, $audit['checked_websites']);
        foreach (['weak_tls', 'plain_http', 'hidden_files_late', 'sensitive_files', 'autoindex_file', 'server_tokens', 'unmanaged_sites', 'no_waf'] as $code) {
            $this->assertContains($code, $codes);
        }
        $weak = collect($audit['findings'])->firstWhere('code', 'weak_tls');
        $this->assertSame(['high', 'TLSv1, TLSv1.1'], [$weak['severity'], $weak['params']['protocols']]);
        $this->assertSame('high', $audit['findings'][0]['severity']);

        $this->api()->putJson('/api/v1/security/settings', ['server_tokens_off' => true])->assertOk();
        $this->assertStringContainsString("server_tokens off;", $this->disk->files[self::COMMON]);
        $this->assertNotContains('server_tokens', collect($this->api()->getJson('/api/v1/security/audit')->json('data.findings'))->pluck('code')->all());

        // nginx refusing it puts the setting back
        $this->disk->failTest = 'nginx: [emerg] "server_tokens" directive is duplicate';
        $this->api()->putJson('/api/v1/security/settings', ['server_tokens_off' => false])->assertStatus(422);
        $this->assertTrue((bool) Setting::get('security.server_tokens_off'));
    }
}
