<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeAgentClient;
use Tests\TestCase;

class SystemAndNginxTest extends TestCase
{
    use RefreshDatabase;

    protected FakeAgentClient $agent;

    protected function setUp(): void
    {
        parent::setUp();
        $this->agent = new FakeAgentClient();
        $this->app->instance(AgentClient::class, $this->agent);
        $this->actingAs(User::factory()->create());
    }

    protected function api()
    {
        return $this->withHeaders(['Referer' => 'http://localhost:5173', 'Accept' => 'application/json']);
    }

    public function test_health_with_agent(): void
    {
        $this->api()->getJson('/api/v1/system/health')
            ->assertOk()
            ->assertJsonPath('data.agent.available', true)
            ->assertJsonPath('data.nginx.installed', true)
            ->assertJsonPath('data.nginx.version', '1.24.0')
            ->assertJsonPath('data.nginx.status', 'running');
    }

    public function test_health_without_agent_still_answers(): void
    {
        $this->agent->on('ping', AgentException::unavailable('socket /run/better-nginx/agent.sock does not exist'));
        $this->api()->getJson('/api/v1/system/health')
            ->assertOk()
            ->assertJsonPath('data.agent.available', false)
            ->assertJsonPath('data.nginx.status', null);
    }

    public function test_agent_unavailable_is_503_on_normal_endpoints(): void
    {
        $this->agent->on('nginx.status', AgentException::unavailable('down'));
        $this->api()->getJson('/api/v1/nginx/status')
            ->assertStatus(503)
            ->assertJsonPath('errors.code', 'agent_unavailable');
    }

    public function test_nginx_test_failure_returns_the_output(): void
    {
        $this->agent->on('nginx.test', ['ok' => false, 'output' => 'nginx: [emerg] unexpected "}" in /etc/nginx/x.conf:4']);
        $this->api()->postJson('/api/v1/nginx/test')
            ->assertStatus(422)
            ->assertJsonPath('errors.details.output', 'nginx: [emerg] unexpected "}" in /etc/nginx/x.conf:4');
        $this->assertDatabaseHas('audit_logs', ['action' => 'nginx.test', 'status' => 'failure']);
    }

    public function test_reload_refused_by_agent_is_reported(): void
    {
        $this->agent->on('nginx.control', new AgentException('nginx -t failed, refusing to reload', 'config_test_failed', ['output' => 'bad']));
        $this->api()->postJson('/api/v1/nginx/reload')
            ->assertStatus(422)
            ->assertJsonPath('errors.code', 'config_test_failed')
            ->assertJsonPath('errors.details.output', 'bad');
        $this->assertDatabaseHas('audit_logs', ['action' => 'nginx.reload', 'status' => 'failure']);
    }

    public function test_reload_ok(): void
    {
        $this->agent->on('nginx.control', fn ($p) => ['ok' => true, 'action' => $p['action'], 'method' => 'systemd', 'running' => true, 'output' => '']);
        $this->api()->postJson('/api/v1/nginx/reload')->assertOk()->assertJsonPath('data.status', 'running');
        $this->assertSame([['nginx.control', ['action' => 'reload']]], array_values(array_filter($this->agent->calls, fn ($c) => $c[0] === 'nginx.control')));
    }

    public function test_unknown_action_is_not_routed(): void
    {
        $this->api()->postJson('/api/v1/nginx/kill')->assertStatus(404);
        $this->assertSame(0, $this->agent->called('nginx.control'));
    }
}
