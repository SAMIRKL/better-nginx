<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\PhpVersion;
use App\Models\User;
use App\Models\Website;
use App\Services\Agent\AgentClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeAgentClient;
use Tests\TestCase;

class ServiceTest extends TestCase
{
    use RefreshDatabase;

    protected FakeAgentClient $agent;
    protected bool $phpOk = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->agent = new FakeAgentClient(null);
        $this->app->instance(AgentClient::class, $this->agent);
        $unit = fn ($name, $kind, $state = 'active') => ['unit' => $name, 'kind' => $kind, 'active_state' => $state, 'sub_state' => 'running', 'unit_file_state' => 'enabled',
            'main_pid' => 100, 'exec_start' => '', 'exec_path' => $kind === 'php-fpm' ? '/usr/sbin/php-fpm8.3' : '', 'fragment_path' => ''];
        $this->agent->on('service.list', ['init' => 'systemd', 'available' => true, 'units' => [
            $unit('nginx.service', 'nginx'), $unit('php8.3-fpm.service', 'php-fpm'),
            $unit('better-nginx-agent.service', 'better-nginx'), $unit('better-nginx-queue.service', 'better-nginx'),
        ]]);
        $this->agent->on('service.control', fn ($p) => ['output' => '', 'state' => $p['action'] === 'stop' ? 'inactive' : 'active']);
        $this->agent->on('php.test', fn () => ['ok' => $this->phpOk, 'output' => $this->phpOk ? 'test is successful' : "ERROR: [pool www] 'pm.max_children' must be a positive value"]);
        $this->actingAs(User::factory()->create());
    }

    protected function api()
    {
        return $this->withHeaders(['Referer' => 'http://localhost:5173', 'Accept' => 'application/json']);
    }

    public function test_list_says_what_each_unit_is_used_for_and_allows(): void
    {
        $v = PhpVersion::create(['key' => 'php8.3', 'branch' => '8.3', 'present' => true, 'fpm_available' => true, 'fpm_service' => 'php8.3-fpm', 'fpm_binary' => '/usr/sbin/php-fpm8.3']);
        Website::factory()->create(['php_version_id' => $v->id, 'status' => 'enabled']);
        $units = collect($this->api()->getJson('/api/v1/services')->assertOk()->json('data.units'))->keyBy('unit');

        $this->assertSame(['id' => $v->id, 'branch' => '8.3'], $units['php8.3-fpm.service']['php_version']);
        $this->assertSame(1, $units['php8.3-fpm.service']['websites']);
        $this->assertSame([], $units['better-nginx-agent.service']['actions']);
        $this->assertSame(['restart'], $units['better-nginx-queue.service']['actions']);
        $this->assertStringContainsString('nginx -t', $units['nginx.service']['note']);
    }

    public function test_php_fpm_is_tested_before_a_restart(): void
    {
        PhpVersion::create(['key' => 'php8.3', 'branch' => '8.3', 'present' => true, 'fpm_available' => true, 'fpm_service' => 'php8.3-fpm', 'fpm_binary' => '/usr/sbin/php-fpm8.3']);
        $this->api()->postJson('/api/v1/services/php8.3-fpm/restart')->assertOk()->assertJsonPath('data.state', 'active');
        $this->assertContains(['php.test', ['binary' => '/usr/sbin/php-fpm8.3']], $this->agent->calls);

        $this->phpOk = false;
        $calls = count($this->agent->calls);
        $this->api()->postJson('/api/v1/services/php8.3-fpm.service/reload')
            ->assertStatus(422)->assertJsonPath('errors.code', 'config_test_failed');
        $this->assertNotContains('service.control', array_column(array_slice($this->agent->calls, $calls), 0));
        $this->assertSame('failure', AuditLog::latest('id')->first()->status);

        // stop doesn't need a valid config
        $this->api()->postJson('/api/v1/services/php8.3-fpm/stop')->assertOk()->assertJsonPath('data.state', 'inactive');
    }

    public function test_refusals(): void
    {
        $this->api()->postJson('/api/v1/services/nginx/stop')->assertStatus(422);
        $this->api()->postJson('/api/v1/services/better-nginx-agent/restart')->assertStatus(422)->assertJsonPath('message', 'Part of Better Nginx itself. Manage it with systemctl on the server.');
        $this->api()->postJson('/api/v1/services/better-nginx-queue/stop')->assertStatus(422);
        $this->api()->postJson('/api/v1/services/better-nginx-queue/restart')->assertOk();
        $this->api()->postJson('/api/v1/services/sshd/stop')->assertStatus(422);
        $this->api()->postJson('/api/v1/services/php8.3-fpm/enable')->assertStatus(404);
        $this->assertSame(1, collect($this->agent->calls)->where(0, 'service.control')->count());
    }
}
