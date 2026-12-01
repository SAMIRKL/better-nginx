<?php

namespace Tests\Feature;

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

class PhpPoolTest extends TestCase
{
    use RefreshDatabase;

    const DIR = '/etc/php/8.3/fpm/pool.d';

    protected FakeAgentClient $agent;
    protected FakeDisk $disk;
    protected PhpVersion $version;

    protected function setUp(): void
    {
        parent::setUp();
        $this->agent = new FakeAgentClient(null);
        $this->disk = new FakeDisk($this->agent);
        $this->app->instance(AgentClient::class, $this->agent);
        Setting::put('nginx.install', ['conf_dir' => '/etc/nginx', 'conf_path' => '/etc/nginx/nginx.conf']);
        Setting::put('agent.info', ['managed_dir' => 'better-nginx']);
        $this->version = PhpVersion::create([
            'key' => '/usr/sbin/php-fpm8.3', 'branch' => '8.3', 'version' => '8.3.6', 'present' => true, 'fpm_available' => true,
            'fpm_binary' => '/usr/sbin/php-fpm8.3', 'fpm_service' => 'php8.3-fpm', 'pool_dirs' => [self::DIR],
        ]);
        PhpPool::create(['php_version_id' => $this->version->id, 'name' => 'www', 'ownership' => 'discovered', 'user' => 'www-data', 'group' => 'www-data',
            'listen' => '/run/php/php8.3-fpm.sock', 'listen_type' => 'unix', 'listen_owner' => 'www-data', 'listen_group' => 'www-data', 'pm' => 'dynamic', 'pm_max_children' => 5]);
        // what the agent reports after a change: only the pool it already knew
        $this->agent->on('php.detect', ['cli' => [], 'fpm' => [[
            'binary' => '/usr/sbin/php-fpm8.3', 'branch' => '8.3', 'version' => '8.3.6', 'config_file' => '/etc/php/8.3/fpm/php-fpm.conf', 'ini_path' => '',
            'pool_dirs' => [self::DIR], 'pool_files' => [], 'unit' => 'php8.3-fpm.service', 'unit_state' => 'active', 'test_ok' => true,
            'pools' => [['name' => 'www', 'file' => self::DIR . '/www.conf', 'values' => ['user' => 'www-data', 'listen' => '/run/php/php8.3-fpm.sock', 'pm' => 'dynamic'], 'listener' => ['type' => 'unix', 'exists' => true]]],
        ]]]);
        $this->actingAs(User::factory()->create());
    }

    protected function api()
    {
        return $this->withHeaders(['Referer' => 'http://localhost:5173', 'Accept' => 'application/json']);
    }

    protected function create(array $data = [])
    {
        return $this->api()->postJson("/api/v1/php/versions/{$this->version->id}/pools", [
            'name' => 'shop', 'pm' => 'dynamic', 'pm_max_children' => 8, 'pm_start_servers' => 2, 'pm_min_spare_servers' => 1, 'pm_max_spare_servers' => 4,
            'php_settings' => ['php_admin_value[memory_limit]' => '256M', 'php_admin_flag[log_errors]' => 'on'],
            ...$data,
        ]);
    }

    public function test_create_writes_a_tested_pool_file_next_to_the_others(): void
    {
        $id = $this->create()->assertStatus(201)->json('data.pool.id');
        $path = self::DIR . '/bn-shop.conf';
        $this->assertSame(
            "; Managed by Better Nginx. Changes made here are detected as outside edits.\n; pool: {$id} (shop)\n\n[shop]\nuser = www-data\ngroup = www-data\n"
            . "listen = /run/php/php8.3-fpm-shop.sock\nlisten.owner = www-data\nlisten.group = www-data\nlisten.mode = 0660\n\n"
            . "pm = dynamic\npm.max_children = 8\npm.start_servers = 2\npm.min_spare_servers = 1\npm.max_spare_servers = 4\npm.max_requests = 500\n\n"
            . "php_admin_flag[log_errors] = on\nphp_admin_value[memory_limit] = 256M\n",
            $this->disk->files[$path],
        );
        // tested and reloaded as php-fpm, with this version's binary and unit
        $deploy = end($this->disk->deploys);
        $this->assertSame(['php-fpm', '/usr/sbin/php-fpm8.3', 'php8.3-fpm.service'], [$deploy['target'], $deploy['php_binary'], $deploy['php_unit']]);

        $pool = PhpPool::find($id);
        $this->assertSame('managed', $pool->ownership);
        $file = ConfigurationFile::find($pool->configuration_file_id);
        $this->assertSame(['php_pool', 'managed'], [$file->role, $file->ownership]);
        // the refresh after deploy kept the managed pool and the discovered one
        $this->assertSame(['shop', 'www'], PhpPool::orderBy('name')->pluck('name')->all());
    }

    public function test_never_overwrites_an_existing_pool_or_file(): void
    {
        $this->create(['name' => 'www'])->assertStatus(422)->assertJsonPath('message', 'PHP 8.3 already has a pool named www.');
        $this->disk->put(self::DIR . '/bn-legacy.conf', "[legacy]\n");
        $this->create(['name' => 'legacy'])->assertStatus(422)->assertJsonPath('message', self::DIR . '/bn-legacy.conf already exists. Pick another name.');
        $this->create(['name' => 'other', 'listen' => '/run/php/php8.3-fpm.sock'])->assertStatus(422)->assertJsonPath('message', '/run/php/php8.3-fpm.sock is already used by pool www.');
        $this->assertSame("[legacy]\n", $this->disk->files[self::DIR . '/bn-legacy.conf']);
        $this->assertSame(['www'], PhpPool::pluck('name')->all());
        $this->assertSame([], $this->disk->deploys);
    }

    public function test_validation_keeps_the_ini_clean(): void
    {
        $this->create(['listen' => '9000'])->assertStatus(400)->assertJsonStructure(['errors' => ['listen']]);
        $this->create(['listen' => '0.0.0.0:9000'])->assertStatus(400);
        $this->create(['user' => 'root'])->assertStatus(400);
        $this->create(['php_settings' => ['php_admin_value[x]' => "1\nuser = root"]])->assertStatus(400);
        $this->create(['php_settings' => ['php_admin_value[x]' => '1 ; comment']])->assertStatus(400);
        $this->create(['php_settings' => ['user' => 'root']])->assertStatus(400)->assertJsonStructure(['errors' => ['php_settings']]);
        $this->create(['pm_start_servers' => 6])->assertStatus(400)->assertJsonStructure(['errors' => ['pm_start_servers']]);
        $this->create(['pm_max_spare_servers' => 20])->assertStatus(400)->assertJsonStructure(['errors' => ['pm_max_spare_servers']]);
        $this->create(['name' => '../x'])->assertStatus(400);
        $this->create(['listen' => '127.0.0.1:9010', 'pm' => 'static'])->assertStatus(201);
    }

    public function test_failed_fpm_test_restores_the_pool(): void
    {
        $id = $this->create()->json('data.pool.id');
        $live = $this->disk->files[self::DIR . '/bn-shop.conf'];
        $this->disk->failTest = "ERROR: [pool shop] cannot get uid for user 'nobody-here'";
        $this->api()->putJson("/api/v1/php/pools/{$id}", ['user' => 'nobody-here'])->assertStatus(202);
        $this->assertSame('www-data', PhpPool::find($id)->user);
        $this->assertSame($live, $this->disk->files[self::DIR . '/bn-shop.conf']);
    }

    public function test_discovered_pools_are_read_only_and_used_pools_stay(): void
    {
        $www = PhpPool::where('name', 'www')->first();
        $this->api()->putJson("/api/v1/php/pools/{$www->id}", ['pm_max_children' => 50])->assertStatus(422);
        $this->api()->deleteJson("/api/v1/php/pools/{$www->id}")->assertStatus(422);

        $id = $this->create()->json('data.pool.id');
        $site = Website::factory()->create(['php_pool_id' => $id, 'php_version_id' => $this->version->id]);
        $this->api()->deleteJson("/api/v1/php/pools/{$id}")->assertStatus(422);
        $site->update(['php_pool_id' => null]);
        $this->api()->deleteJson("/api/v1/php/pools/{$id}")->assertStatus(202);
        $this->assertArrayNotHasKey(self::DIR . '/bn-shop.conf', $this->disk->files);
        $this->assertNull(PhpPool::find($id));
    }

    public function test_listing_preview_and_reload(): void
    {
        $this->api()->getJson('/api/v1/php')->assertOk()->assertJsonPath('data.0.branch', '8.3')->assertJsonPath('data.0.pools.0.name', 'www');
        $this->api()->getJson("/api/v1/php/versions/{$this->version->id}/pool-defaults?name=blog")->assertOk()
            ->assertJsonPath('data.listen', '/run/php/php8.3-fpm-blog.sock')->assertJsonPath('data.pool_dir', self::DIR);
        $this->api()->postJson("/api/v1/php/versions/{$this->version->id}/pools/preview", ['name' => 'blog', 'pm' => 'ondemand', 'pm_max_children' => 3])
            ->assertOk()->assertJsonPath('data.path', self::DIR . '/bn-blog.conf');
        $this->assertSame([], $this->disk->deploys);

        $this->agent->on('php.reload', ['ok' => true, 'output' => 'systemctl reload php8.3-fpm.service: active']);
        $this->api()->postJson("/api/v1/php/versions/{$this->version->id}/reload")->assertOk();
        $this->assertContains(['php.reload', ['binary' => '/usr/sbin/php-fpm8.3', 'unit' => 'php8.3-fpm']], $this->agent->calls);
    }
}
