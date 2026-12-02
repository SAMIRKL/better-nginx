<?php

namespace Tests\Feature;

use App\Models\Certificate;
use App\Models\ConfigurationFile;
use App\Models\Domain;
use App\Models\Setting;
use App\Models\User;
use App\Models\VirtualHost;
use App\Models\Website;
use App\Services\Agent\AgentClient;
use App\Services\Discovery\Importer;
use App\Services\Nginx\Parser\Parser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeAgentClient;
use Tests\Support\FakeDisk;
use Tests\TestCase;

/**
 * Editing websites imported from an existing file. The fixture is a real world
 * file (names changed): a map and four server blocks for three sites in one file.
 */
class ImportedSiteEditTest extends TestCase
{
    use RefreshDatabase;

    const PATH = '/etc/nginx/sites-enabled/shop.conf';

    protected FakeAgentClient $agent;
    protected FakeDisk $disk;
    protected string $original;
    protected ConfigurationFile $file;

    protected function setUp(): void
    {
        parent::setUp();
        $this->original = file_get_contents(base_path('tests/Fixtures/nginx/shared-file.conf'));
        $this->agent = new FakeAgentClient(null);
        $this->disk = new FakeDisk($this->agent);
        $this->disk->put('/etc/nginx/nginx.conf', "events {}\nhttp {\n    include /etc/nginx/sites-enabled/*;\n}\n");
        $this->disk->put(self::PATH, $this->original);
        $this->app->instance(AgentClient::class, $this->agent);
        Setting::put('nginx.install', ['conf_dir' => '/etc/nginx', 'conf_path' => '/etc/nginx/nginx.conf']);
        Setting::put('agent.info', ['managed_dir' => 'better-nginx']);
        $this->actingAs(User::factory()->create());

        $this->file = ConfigurationFile::create(['path' => self::PATH, 'ownership' => 'discovered', 'role' => 'site', 'is_enabled' => true, 'exists_on_disk' => true,
            'sha256' => hash('sha256', $this->original), 'disk_sha256' => hash('sha256', $this->original), 'content' => $this->original, 'parse_status' => 'full']);
    }

    protected function api()
    {
        return $this->withHeaders(['Referer' => 'http://localhost:5173', 'Accept' => 'application/json']);
    }

    /**
     * What the importer creates, from the discovery of the fixture.
     */
    protected function import(): array
    {
        Setting::put('discovery.servers', $this->servers());
        (new Importer())->import(null);
        return [
            'shop' => Website::whereHas('domains', fn ($q) => $q->where('name', 'shop.example.test'))->firstOrFail(),
            'admin' => Website::whereHas('domains', fn ($q) => $q->where('name', 'admin.example.test'))->firstOrFail(),
        ];
    }

    /**
     * Server entries as ConfigAnalyzer reports them for the fixture.
     */
    protected function servers(): array
    {
        $doc = (new Parser())->parse($this->original, self::PATH);
        $out = [];
        foreach ($doc->directives('server') as $i => $d) {
            $listen = array_map(fn ($l) => ['raw' => implode(' ', $l->args), 'address' => null, 'port' => (int) $l->args[0] ?: 443, 'ssl' => in_array('ssl', $l->args, true), 'http2' => in_array('http2', $l->args, true)], $d->directives('listen'));
            $ssl = collect($listen)->contains('ssl', true);
            $return = $d->first('return') ? implode(' ', $d->first('return')->args) : null;
            $out[] = [
                'file' => self::PATH, 'line' => $d->line, 'context' => 'http', 'loaded' => true, 'block_index' => $i,
                'server_names' => $d->first('server_name')->args, 'listen' => $listen, 'ssl' => $ssl, 'http2' => $ssl,
                'root' => null, 'index' => [], 'certificates' => $ssl ? ['/etc/nginx/ssl/shop/fullchain.pem'] : [], 'certificate_keys' => [],
                'access_log' => [], 'error_log' => [], 'return' => $return, 'locations' => [], 'php_fpm_refs' => [], 'proxy_refs' => [],
                'includes' => [], 'has_if' => false, 'type' => $return && ! $d->first('location') ? 'redirect' : 'proxy',
            ];
        }
        return $out;
    }

    protected function config(Website $site): array
    {
        return $this->api()->getJson("/api/v1/websites/{$site->id}/config")->assertOk()->json('data');
    }

    protected function serverText(string $content, string $name): string
    {
        $doc = (new Parser())->parse($content);
        foreach ($doc->directives('server') as $d) {
            if ($d->first('server_name')->args === [$name] && in_array('ssl', $d->first('listen')->args, true)) {
                return $doc->textOf($d);
            }
        }
        $this->fail("no ssl server block for {$name}");
    }

    public function test_the_www_redirect_is_imported_with_its_https_site(): void
    {
        ['shop' => $shop] = $this->import();

        // redirect (www + apex -> https://apex) and the https block are one website
        $this->assertSame(3, Website::count());
        $this->assertSame([9, 16], $shop->virtualHosts()->orderBy('line')->pluck('line')->all());
        $this->assertTrue($shop->https_redirect);
    }

    public function test_the_tab_shows_this_sites_blocks_and_what_else_is_in_the_file(): void
    {
        ['shop' => $shop] = $this->import();
        $c = $this->config($shop);

        $this->assertSame(hash('sha256', $this->original), $c['sha256']);
        $this->assertTrue($c['adopt_required']);
        $this->assertSame(['redirect', 'https'], array_column($c['blocks'], 'kind'));
        $this->assertTrue($c['blocks'][1]['main']);
        $this->assertStringStartsWith("server {\n    listen 443 ssl http2;\n    server_name shop.example.test;", $c['blocks'][1]['text']);
        $this->assertSame(['map $http_upgrade $connection_upgrade { … }', 'server admin.example.test', 'server feeds.example.test'], array_column($c['others'], 'label'));

        $s = $c['settings'];
        $this->assertSame('100M', $s['client_max_body_size']);
        $this->assertSame('/etc/nginx/ssl/shop/fullchain.pem', $s['certificate']['path']);
        $this->assertSame(['= /1234567.txt', '/api/v1', '/api/dashboard', '/credit', '/storage/', '/'], array_column($s['locations'], 'match'));
        $this->assertSame('http://127.0.0.1:8100', $s['locations'][1]['proxy_pass']);
        $this->assertSame('300', $s['locations'][1]['proxy_read_timeout']);
        $this->assertNull($s['locations'][3]['proxy_pass']);
        $this->assertSame('alias /var/www/landing/', $s['locations'][3]['summary']);
    }

    public function test_editing_one_block_leaves_every_other_byte_of_the_file_alone(): void
    {
        ['shop' => $shop, 'admin' => $admin] = $this->import();
        $c = $this->config($shop);
        $block = $c['blocks'][1];
        $new = str_replace("    server_name shop.example.test;\n", "    server_name shop.example.test shop2.example.test;\n    add_header X-Frame-Options SAMEORIGIN;\n", $block['text']);
        $body = ['base_sha256' => $c['sha256'], 'mode' => 'blocks', 'blocks' => [['line' => $block['line'], 'text' => $new]]];

        // a discovered file is only taken over when the admin says so
        $this->api()->putJson("/api/v1/websites/{$shop->id}/config", $body)->assertStatus(422)
            ->assertJsonPath('message', 'Saving takes this file over: the panel snapshots it first and watches it for outside changes. Confirm to continue.');
        $this->assertSame($this->original, $this->disk->files[self::PATH]);

        $preview = $this->api()->postJson("/api/v1/websites/{$shop->id}/config/preview", $body)->assertOk()->json('data');
        $this->assertSame(['added' => 2, 'removed' => 1], array_intersect_key($preview['stats'], ['added' => 1, 'removed' => 1]));

        $this->api()->putJson("/api/v1/websites/{$shop->id}/config", $body + ['adopt' => true])->assertStatus(202);

        $now = $this->disk->files[self::PATH];
        $old = $this->original;
        $start = strpos($old, $block['text']);
        $this->assertSame(substr($old, 0, $start), substr($now, 0, $start), 'everything before the block is untouched');
        $this->assertSame(substr($old, $start + strlen($block['text'])), substr($now, $start + strlen($new)), 'everything after it too');
        $this->assertSame('managed', $this->file->refresh()->ownership);

        // records follow the file: new domain, and the admin site's block moved down a line
        $this->assertSame(['shop.example.test', 'shop2.example.test'], $shop->refresh()->domains->pluck('name')->all());
        $this->assertSame(109, $admin->virtualHosts()->value('line'));
        $this->assertSame('imported', $shop->source);
        $this->assertNotNull($shop->last_deployed_at);

        // and the next edit finds both sites again
        $this->config($admin);
        $this->assertSame(2, count($this->config($shop->refresh())['blocks']));
    }

    public function test_quick_settings_change_only_their_own_lines(): void
    {
        ['shop' => $shop] = $this->import();
        $c = $this->config($shop);
        $cert = Certificate::create(['name' => 'shop-le', 'source' => 'acme', 'status' => 'valid', 'domains' => ['shop.example.test'],
            'cert_path' => '/var/lib/better-nginx/certs/shop/fullchain.pem', 'key_path' => '/var/lib/better-nginx/certs/shop/privkey.pem']);

        $body = ['base_sha256' => $c['sha256'], 'mode' => 'settings', 'adopt' => true, 'settings' => [
            'client_max_body_size' => '200M',
            'certificate_id' => $cert->id,
            'locations' => [['line' => $c['settings']['locations'][1]['line'], 'proxy_pass' => 'http://127.0.0.1:8200', 'proxy_read_timeout' => '600']],
        ]];
        $preview = $this->api()->postJson("/api/v1/websites/{$shop->id}/config/preview", $body)->assertOk()->json('data');
        $changed = collect($preview['hunks'])->flatMap(fn ($h) => $h['lines'])->where('type', '+')->pluck('text')->map(fn ($t) => trim($t))->all();
        $this->assertSame([
            'client_max_body_size 200M;',
            'ssl_certificate /var/lib/better-nginx/certs/shop/fullchain.pem;',
            'ssl_certificate_key /var/lib/better-nginx/certs/shop/privkey.pem;',
            'proxy_pass http://127.0.0.1:8200;',
            'proxy_read_timeout 600;',
        ], $changed);
        $this->assertSame(5, $preview['stats']['removed']);

        $this->api()->putJson("/api/v1/websites/{$shop->id}/config", $body)->assertStatus(202);
        $now = $this->disk->files[self::PATH];
        // the other /api/... locations and the admin site keep their values
        $this->assertSame(2, substr_count($now, 'proxy_pass http://127.0.0.1:8100;'));
        $this->assertSame($this->serverText($this->original, 'admin.example.test'), $this->serverText($now, 'admin.example.test'));
        $this->assertSame($cert->id, $shop->refresh()->certificate_id);

        // unchanged values are no change at all
        $again = ['base_sha256' => hash('sha256', $now), 'mode' => 'settings', 'settings' => ['client_max_body_size' => '200M']];
        $this->api()->putJson("/api/v1/websites/{$shop->id}/config", $again)->assertStatus(422)->assertJsonPath('message', 'Nothing changed.');
    }

    public function test_a_missing_directive_is_added_next_to_a_related_one(): void
    {
        ['admin' => $admin] = $this->import();
        $c = $this->config($admin);
        $text = str_replace("    client_max_body_size 100M;\n", '', $c['blocks'][0]['text']);
        $this->api()->putJson("/api/v1/websites/{$admin->id}/config", ['base_sha256' => $c['sha256'], 'mode' => 'blocks', 'adopt' => true, 'blocks' => [['line' => $c['blocks'][0]['line'], 'text' => $text]]])->assertStatus(202);

        $c = $this->config($admin->refresh());
        $this->assertNull($c['settings']['client_max_body_size']);
        $this->api()->putJson("/api/v1/websites/{$admin->id}/config", ['base_sha256' => $c['sha256'], 'mode' => 'settings', 'settings' => ['client_max_body_size' => '20m']])->assertStatus(202);
        $this->assertStringContainsString("    server_name admin.example.test;\n    client_max_body_size 20m;\n", $this->disk->files[self::PATH]);
    }

    public function test_bad_edits_are_refused_before_anything_is_written(): void
    {
        ['shop' => $shop] = $this->import();
        $c = $this->config($shop);
        $line = $c['blocks'][1]['line'];
        $put = fn (array $extra) => $this->api()->putJson("/api/v1/websites/{$shop->id}/config", $extra + ['base_sha256' => $c['sha256'], 'mode' => 'blocks', 'adopt' => true]);

        $put(['blocks' => [['line' => $line, 'text' => "server {\n listen 80;\n}\nserver {\n listen 81;\n}"]]])->assertStatus(422)
            ->assertJsonPath('message', "The block at line {$line} must stay exactly one server { ... } block.");
        $put(['blocks' => [['line' => $line, 'text' => "upstream x {\n server 127.0.0.1;\n}"]]])->assertStatus(422);
        $put(['blocks' => [['line' => $line, 'text' => "server {\n listen 80\n}"]]])->assertStatus(422);
        $put(['blocks' => [['line' => 3, 'text' => "server {\n listen 80;\n}"]]])->assertStatus(422);
        $put(['blocks' => [['line' => $line, 'text' => $c['blocks'][1]['text'] . "\n"]]])->assertStatus(422)->assertJsonPath('message', 'Nothing changed.');
        $this->api()->putJson("/api/v1/websites/{$shop->id}/config", ['base_sha256' => str_repeat('a', 64), 'mode' => 'blocks', 'adopt' => true, 'blocks' => [['line' => $line, 'text' => 'server { listen 82; }']]])
            ->assertStatus(422)->assertJsonPath('message', 'The file changed since you opened it. Reload to see the current version.');
        $this->api()->putJson("/api/v1/websites/{$shop->id}/config", ['base_sha256' => $c['sha256'], 'mode' => 'settings', 'adopt' => true, 'settings' => ['locations' => [['line' => $c['settings']['locations'][1]['line'], 'proxy_pass' => 'http://127.0.0.1:8100; include /etc/passwd']]]])
            ->assertStatus(400);

        $this->assertSame($this->original, $this->disk->files[self::PATH]);
        $this->assertSame([], $this->disk->deploys);
        $this->assertSame('discovered', $this->file->refresh()->ownership);
    }

    public function test_a_failed_nginx_test_puts_the_old_file_back_and_keeps_the_records(): void
    {
        ['shop' => $shop, 'admin' => $admin] = $this->import();
        $c = $this->config($shop);
        $this->disk->failTest = 'nginx: [emerg] unknown directive "bogus"';
        $text = str_replace("    client_max_body_size 100M;\n", "    client_max_body_size 100M;\n    bogus on;\n", $c['blocks'][1]['text']);

        $this->api()->putJson("/api/v1/websites/{$shop->id}/config", ['base_sha256' => $c['sha256'], 'mode' => 'blocks', 'adopt' => true, 'blocks' => [['line' => $c['blocks'][1]['line'], 'text' => $text]]])->assertStatus(202);

        $this->assertSame($this->original, $this->disk->files[self::PATH]);
        $this->assertSame('failed_test', $shop->refresh()->settings['last_error']['status']);
        $this->assertSame(108, $admin->virtualHosts()->value('line'));
    }

    public function test_test_runs_nginx_and_changes_nothing(): void
    {
        ['shop' => $shop] = $this->import();
        $c = $this->config($shop);
        $text = str_replace('100M', '50M', $c['blocks'][1]['text']);
        $r = $this->api()->postJson("/api/v1/websites/{$shop->id}/config/test", ['base_sha256' => $c['sha256'], 'mode' => 'blocks', 'adopt' => true, 'blocks' => [['line' => $c['blocks'][1]['line'], 'text' => $text]]])->assertOk()->json('data');
        $this->assertTrue($r['ok']);
        $this->assertSame($this->original, $this->disk->files[self::PATH]);
        $this->assertTrue($this->disk->deploys[0]['test_only']);
    }

    public function test_only_imported_websites_have_this_tab_and_deleting_one_never_touches_the_file(): void
    {
        ['shop' => $shop] = $this->import();
        $managed = Website::create(['name' => 'm', 'slug' => 'm', 'type' => 'static', 'source' => 'managed', 'status' => 'enabled']);
        $this->api()->getJson("/api/v1/websites/{$managed->id}/config")->assertStatus(422);

        // even after the file was adopted for editing
        $c = $this->config($shop);
        $this->api()->putJson("/api/v1/websites/{$shop->id}/config", ['base_sha256' => $c['sha256'], 'mode' => 'settings', 'adopt' => true, 'settings' => ['client_max_body_size' => '10M']])->assertStatus(202);
        $deploys = count($this->disk->deploys);
        $this->api()->deleteJson("/api/v1/websites/{$shop->id}")->assertStatus(202);
        $this->assertNull(Website::find($shop->id));
        $this->assertCount($deploys, $this->disk->deploys);
        $this->assertArrayHasKey(self::PATH, $this->disk->files);
        $this->assertSame(0, VirtualHost::where('website_id', $shop->id)->count());
    }
}
