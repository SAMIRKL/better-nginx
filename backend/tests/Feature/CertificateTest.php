<?php

namespace Tests\Feature;

use App\Models\Certificate;
use App\Models\DnsProvider;
use App\Models\PanelNotification;
use App\Models\PhpPool;
use App\Models\PhpVersion;
use App\Models\Setting;
use App\Models\User;
use App\Models\Website;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeAgentClient;
use Tests\Support\FakeDisk;
use Tests\TestCase;

class CertificateTest extends TestCase
{
    use RefreshDatabase;

    const MAIN = "events {}\nhttp {\n    include /etc/nginx/conf.d/*.conf;\n}\n";

    protected FakeAgentClient $agent;
    protected FakeDisk $disk;
    protected int $serial = 1;
    protected array $reachable = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['betternginx.acme_directories.custom' => 'https://pebble:14000/dir']);
        $this->agent = new FakeAgentClient(null);
        $this->disk = new FakeDisk($this->agent);
        $this->disk->put('/etc/nginx/nginx.conf', self::MAIN);
        $this->app->instance(AgentClient::class, $this->agent);
        Setting::put('nginx.install', ['conf_dir' => '/etc/nginx', 'conf_path' => '/etc/nginx/nginx.conf']);
        Setting::put('agent.info', ['managed_dir' => 'better-nginx', 'acme_webroot' => '/var/lib/better-nginx-acme']);
        Setting::put('nginx.capabilities', ['ssl' => 'available', 'http2' => 'available', 'http2_directive' => 'unavailable']);

        $this->agent->on('acme.precheck', fn ($p) => array_map(fn ($d) => [
            'domain' => $d, 'resolves' => true, 'addresses' => ['203.0.113.10'], 'points_here' => true,
            'http_reached' => in_array($d, $this->reachable), 'http_error' => in_array($d, $this->reachable) ? null : 'got HTTP 404 instead of the test token',
        ], $p['domains']));
        $this->agent->on('acme.issue', fn ($p) => ['stored' => $this->stored($p['name'], $p['domains']), 'log' => ['order created', "{$p['domains'][0]} validated"]]);
        $this->agent->on('nginx.control', ['ok' => true]);
        $this->actingAs(User::factory()->create());
    }

    protected function stored(string $name, array $domains, int $days = 90): array
    {
        $serial = sprintf('%02x', $this->serial++);
        return [
            'name' => $name,
            'cert_path' => "/var/lib/better-nginx/certs/{$name}/fullchain.pem",
            'key_path' => "/var/lib/better-nginx/certs/{$name}/privkey.pem",
            'chain_path' => "/var/lib/better-nginx/certs/{$name}/chain.pem",
            'info' => [
                'common_name' => $domains[0], 'dns_names' => $domains, 'issuer' => 'CN=Pebble Intermediate CA', 'serial' => $serial,
                'not_before' => now()->toIso8601String(), 'not_after' => now()->addDays($days)->toIso8601String(),
                'fingerprint_sha256' => 'AA:BB', 'key_type' => 'ECDSA P-256', 'subject' => 'CN=' . $domains[0],
            ],
        ];
    }

    protected function api()
    {
        return $this->withHeaders(['Referer' => 'http://localhost:5173', 'Accept' => 'application/json']);
    }

    protected function site(string $domain): Website
    {
        $version = PhpVersion::firstOrCreate(['key' => 'php8.3'], ['branch' => '8.3', 'fpm_available' => true, 'present' => true]);
        $pool = PhpPool::firstOrCreate(['php_version_id' => $version->id, 'name' => 'www'], ['listen' => '/run/php/php8.3-fpm.sock', 'listen_type' => 'unix', 'listener_ok' => true]);
        $id = $this->api()->postJson('/api/v1/websites', ['name' => $domain, 'template' => 'php', 'domains' => [$domain], 'document_root' => '/var/www/x', 'php_pool_id' => $pool->id])
            ->assertStatus(201)->json('data.website.id');
        return Website::find($id);
    }

    public function test_issue_checks_the_domains_then_turns_on_https(): void
    {
        $site = $this->site('shop.example.com');
        $this->reachable = ['shop.example.com'];

        $res = $this->api()->postJson('/api/v1/ssl/issue', [
            'domains' => ['shop.example.com'], 'challenge' => 'http-01', 'directory' => 'custom', 'email' => 'admin@example.com',
            'website_ids' => [$site->id], 'https_redirect' => true,
        ])->assertStatus(202);

        $cert = Certificate::find($res->json('data.certificate.id'));
        $this->assertSame('valid', $cert->status);
        $this->assertSame('shop.example.com', $cert->name);
        $this->assertSame('https://pebble:14000/dir', $cert->acme_directory);
        $this->assertTrue($cert->auto_renew);
        $this->assertSame(['shop.example.com'], $cert->domains);

        // precheck went first, and the agent got no key material from us
        $ops = array_column($this->agent->calls, 0);
        $this->assertLessThan(array_search('acme.issue', $ops), array_search('acme.precheck', $ops));
        $issue = collect($this->agent->calls)->firstWhere(0, 'acme.issue')[1];
        $this->assertSame(['name', 'domains', 'email', 'directory_url', 'challenge', 'key_type'], array_keys($issue));

        // the website now serves it, with the redirect
        $site->refresh();
        $this->assertSame($cert->id, $site->certificate_id);
        $this->assertTrue($site->https_redirect);
        $conf = $this->disk->files['/etc/nginx/better-nginx/sites/shop-example-com.conf'];
        $this->assertStringContainsString('ssl_certificate /var/lib/better-nginx/certs/shop.example.com/fullchain.pem;', $conf);
        $this->assertStringContainsString('return 301 https://$host$request_uri;', $conf);

        $this->assertSame('success', $cert->events()->first()->status);
        $detail = $this->api()->getJson("/api/v1/ssl/certificates/{$cert->id}")->assertOk();
        $this->assertStringNotContainsString('PRIVATE KEY', $detail->getContent());
        $detail->assertJsonPath('data.websites.0.id', $site->id);
    }

    public function test_unreachable_domain_is_not_sent_to_the_ca(): void
    {
        $this->reachable = ['a.example.com'];
        $id = $this->api()->postJson('/api/v1/ssl/issue', ['domains' => ['a.example.com', 'b.example.com'], 'challenge' => 'http-01', 'directory' => 'custom'])
            ->assertStatus(202)->json('data.certificate.id');

        $cert = Certificate::find($id);
        $this->assertSame('failed', $cert->status);
        $this->assertStringContainsString('b.example.com: got HTTP 404', $cert->last_error);
        $this->assertNotContains('acme.issue', array_column($this->agent->calls, 0));
        $this->assertSame('failure', $cert->events()->first()->status);
        $this->assertSame(1, PanelNotification::where('category', 'ssl')->count());
    }

    public function test_validation(): void
    {
        $this->api()->postJson('/api/v1/ssl/issue', ['domains' => ['*.example.com'], 'challenge' => 'http-01'])
            ->assertStatus(400)->assertJsonStructure(['errors' => ['domains.0']]);
        $this->api()->postJson('/api/v1/ssl/issue', ['domains' => ['x.example.com'], 'challenge' => 'dns-01'])
            ->assertStatus(400)->assertJsonStructure(['errors' => ['dns_provider_id']]);
        $this->api()->postJson('/api/v1/ssl/issue', ['domains' => ['bad domain'], 'challenge' => 'http-01'])->assertStatus(400);
        $this->api()->postJson('/api/v1/ssl/issue', ['domains' => ['x.example.com'], 'challenge' => 'http-01', 'directory' => 'nope'])->assertStatus(400);

        // a website answering for more names than the certificate covers
        $site = $this->site('www.example.com');
        $site->domains()->create(['name' => 'example.com', 'is_primary' => false]);
        $this->api()->postJson('/api/v1/ssl/issue', ['domains' => ['www.example.com'], 'challenge' => 'http-01', 'website_ids' => [$site->id]])
            ->assertStatus(400)->assertJsonPath('errors.website_ids.0', 'www.example.com also answers for example.com, which this certificate would not cover. Add them to the certificate.');
        $this->assertSame(0, Certificate::count());
    }

    public function test_dns01_uses_the_stored_token_which_is_never_returned(): void
    {
        $this->agent->on('dns.verify', ['ok' => true]);
        $this->api()->postJson('/api/v1/ssl/dns-providers', ['name' => 'CF', 'driver' => 'cloudflare', 'api_token' => 'tok_abcdefghijklmnopqrstuvwxyz'])->assertStatus(201);
        $provider = DnsProvider::first();
        $list = $this->api()->getJson('/api/v1/ssl/dns-providers')->assertOk();
        $this->assertStringNotContainsString('tok_abcdefghijklmnopqrstuvwxyz', $list->getContent());
        // encrypted at rest
        $this->assertStringNotContainsString('tok_abc', (string) \DB::table('dns_providers')->value('credentials'));

        $this->api()->postJson('/api/v1/ssl/issue', ['domains' => ['*.example.com', 'example.com'], 'challenge' => 'dns-01', 'dns_provider_id' => $provider->id, 'directory' => 'custom'])
            ->assertStatus(202);
        $issue = collect($this->agent->calls)->firstWhere(0, 'acme.issue')[1];
        $this->assertSame(['provider' => 'cloudflare', 'api_token' => 'tok_abcdefghijklmnopqrstuvwxyz', 'zone_id' => ''], $issue['dns']);
        // no http precheck for dns-01
        $this->assertNotContains('acme.precheck', array_column($this->agent->calls, 0));
        $this->assertSame('wildcard.example.com', Certificate::first()->name);

        // a provider with renewing certificates can't be removed
        $this->api()->deleteJson("/api/v1/ssl/dns-providers/{$provider->id}")->assertStatus(422);
    }

    public function test_bad_dns_token_is_not_saved(): void
    {
        $this->agent->on('dns.verify', new AgentException('cloudflare: Invalid API Token', 'dns_failed'));
        $this->api()->postJson('/api/v1/ssl/dns-providers', ['name' => 'CF', 'driver' => 'cloudflare', 'api_token' => 'tok_abcdefghijklmnopqrstuvwxyz'])
            ->assertStatus(422)->assertJsonPath('message', 'The provider did not accept these credentials: cloudflare: Invalid API Token');
        $this->assertSame(0, DnsProvider::count());
    }

    public function test_renewal_reloads_and_rolls_back_when_nginx_refuses(): void
    {
        $site = $this->site('shop.example.com');
        $this->reachable = ['shop.example.com'];
        $this->api()->postJson('/api/v1/ssl/issue', ['domains' => ['shop.example.com'], 'challenge' => 'http-01', 'directory' => 'custom', 'website_ids' => [$site->id]]);
        $cert = Certificate::first();
        $firstSerial = $cert->serial;

        // due for renewal: within 30 days of expiry
        $cert->update(['not_after' => now()->addDays(10), 'last_renew_attempt_at' => null]);
        $this->artisan('certificates:renew')->assertSuccessful();
        $cert->refresh();
        $this->assertNotSame($firstSerial, $cert->serial);
        $this->assertSame('valid', $cert->status);
        $this->assertContains('nginx.control', array_column($this->agent->calls, 0));
        $renewedSerial = $cert->serial;

        // second renewal: nginx refuses the files -> previous pair comes back
        $this->agent->on('nginx.control', fn () => throw new AgentException('nginx -t failed: SSL_CTX_use_PrivateKey failed', 'test_failed'));
        $this->agent->on('cert.rollback', fn ($p) => $this->stored($p['name'], ['shop.example.com']) + ['info' => ['serial' => $renewedSerial]]);
        $cert->update(['not_after' => now()->addDays(5), 'last_renew_attempt_at' => null]);
        $this->artisan('certificates:renew')->assertFailed();
        $cert->refresh();
        $this->assertContains('cert.rollback', array_column($this->agent->calls, 0));
        $this->assertStringContainsString('previous one is back in place', $cert->last_error);
        $this->assertSame('failure', $cert->events()->first()->status);

        // not retried on the next run the same morning
        $calls = count($this->agent->calls);
        $this->artisan('certificates:renew');
        $this->assertNotContains('acme.issue', array_column(array_slice($this->agent->calls, $calls), 0));
    }

    public function test_import_and_delete(): void
    {
        $this->agent->on('cert.import', fn ($p) => $this->stored($p['name'], ['legacy.example.com'], 300));
        $this->agent->on('cert.delete', ['deleted' => 'legacy']);
        $pem = "-----BEGIN CERTIFICATE-----\nMIIB\n-----END CERTIFICATE-----\n";
        $key = "-----BEGIN PRIVATE KEY-----\nMIIE\n-----END PRIVATE KEY-----\n";

        $res = $this->api()->postJson('/api/v1/ssl/import', ['name' => 'legacy', 'certificate' => $pem, 'private_key' => $key])->assertStatus(201);
        $this->assertStringNotContainsString('PRIVATE KEY', $res->getContent());
        $cert = Certificate::where('name', 'legacy')->first();
        $this->assertSame('imported', $cert->source);
        $this->assertFalse($cert->canRenew());
        $this->api()->postJson("/api/v1/ssl/certificates/{$cert->id}/renew")->assertStatus(422);
        $this->api()->putJson("/api/v1/ssl/certificates/{$cert->id}", ['auto_renew' => true])->assertStatus(422);

        // the agent's verdict on a broken pair is passed on
        $this->agent->on('cert.import', new AgentException('the private key does not belong to this certificate', 'key_mismatch'));
        $this->api()->postJson('/api/v1/ssl/import', ['certificate' => $pem, 'private_key' => $key])
            ->assertStatus(422)->assertJsonPath('errors.code', 'key_mismatch');

        // in use -> refused; free -> files removed through the agent
        $site = $this->site('legacy.example.com');
        $site->update(['certificate_id' => $cert->id]);
        $this->api()->deleteJson("/api/v1/ssl/certificates/{$cert->id}")->assertStatus(422);
        $site->update(['certificate_id' => null]);
        $this->api()->deleteJson("/api/v1/ssl/certificates/{$cert->id}")->assertOk();
        $this->assertContains(['cert.delete', ['name' => 'legacy']], $this->agent->calls);
    }

    public function test_discovered_certbot_certificate_is_shown_but_not_renewed_or_deleted_from_disk(): void
    {
        $cert = Certificate::create(['name' => 'old.example.com', 'source' => 'discovered', 'status' => 'valid', 'managed' => false,
            'cert_path' => '/etc/letsencrypt/live/old.example.com/fullchain.pem', 'key_path' => '/etc/letsencrypt/live/old.example.com/privkey.pem', 'not_after' => now()->addDays(50)]);
        $this->api()->getJson('/api/v1/ssl/certificates')->assertOk()->assertJsonPath('data.data.0.certbot', true)->assertJsonPath('data.data.0.can_renew', false);
        $this->api()->postJson("/api/v1/ssl/certificates/{$cert->id}/renew")->assertStatus(422)->assertJsonPath('message', 'This certificate is renewed by certbot on the server, not by the panel.');
        $this->api()->deleteJson("/api/v1/ssl/certificates/{$cert->id}")->assertOk();
        $this->assertNotContains('cert.delete', array_column($this->agent->calls, 0));
    }

    public function test_expiring_certificate_in_use_raises_a_notification_once(): void
    {
        $site = $this->site('x.example.com');
        $cert = Certificate::create(['name' => 'x', 'source' => 'imported', 'status' => 'valid', 'managed' => true, 'cert_path' => '/c', 'key_path' => '/k', 'not_after' => now()->addDays(10)]);
        $site->update(['certificate_id' => $cert->id]);
        $this->artisan('certificates:renew')->assertSuccessful();
        $this->artisan('certificates:renew')->assertSuccessful();
        $this->assertSame('expiring', $cert->refresh()->status);
        $this->assertSame(1, PanelNotification::where('category', 'ssl')->count());
    }
}
