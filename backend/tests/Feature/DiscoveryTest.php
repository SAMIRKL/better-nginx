<?php

namespace Tests\Feature;

use App\Models\Certificate;
use App\Models\ConfigurationFile;
use App\Models\DiscoveryRun;
use App\Models\Operation;
use App\Models\PhpPool;
use App\Models\User;
use App\Models\Website;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeAgentClient;
use Tests\TestCase;

class DiscoveryTest extends TestCase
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

    protected function runDiscovery(): array
    {
        // queue is sync in tests, so the job has finished when this returns
        $res = $this->api()->postJson('/api/v1/discovery/run')->assertStatus(202)->json('data');
        return $res;
    }

    public function test_discovery_reads_the_sandbox_and_persists_everything(): void
    {
        $ref = $this->runDiscovery();

        $op = Operation::find($ref['operation_id']);
        $this->assertSame('succeeded', $op->status, (string) $op->error);
        $run = DiscoveryRun::find($ref['run_id']);
        // an unloaded broken file makes the run "partial", not "completed"
        $this->assertSame('partial', $run->status);
        $this->assertSame(7, $run->summary['server_blocks']);
        $this->assertSame(6, $run->summary['enabled_server_blocks']);
        $this->assertSame(1, $run->summary['invalid_files']);
        $this->assertSame('1.24.0', $run->nginx['version']);

        $broken = ConfigurationFile::where('path', '/etc/nginx/sites-available/broken.test')->first();
        $this->assertSame('failed', $broken->parse_status);
        $this->assertFalse($broken->is_enabled);
        $this->assertSame(8, $broken->parse_errors[0]['line']);

        // symlinked site: path as nginx sees it, real path for edits
        $shop = ConfigurationFile::where('path', '/etc/nginx/sites-enabled/shop.test')->first();
        $this->assertTrue($shop->is_symlink);
        $this->assertSame('/etc/nginx/sites-available/shop.test', $shop->real_path);
        $this->assertNull(ConfigurationFile::where('path', '/etc/nginx/sites-available/shop.test')->first());

        // nothing found is ever marked managed
        $this->assertSame(0, ConfigurationFile::where('ownership', 'managed')->count());

        $this->assertSame(['shop', 'www'], PhpPool::orderBy('name')->pluck('name')->all());
        $this->assertTrue(PhpPool::where('name', 'www')->first()->listener_ok);
        $cert = Certificate::first();
        $this->assertSame(['shop.test'], $cert->domains);
        $this->assertSame('valid', $cert->status);

        // and the agent was only asked read-only things
        $ops = array_unique(array_column($this->agent->calls, 0));
        $this->assertEmpty(array_intersect($ops, ['config.deploy', 'nginx.control', 'service.control', 'php.reload']));
    }

    public function test_latest_endpoint_and_files_never_list_content(): void
    {
        $this->runDiscovery();
        $this->api()->getJson('/api/v1/discovery/latest')
            ->assertOk()
            ->assertJsonPath('data.status', 'partial')
            ->assertJsonPath('data.capabilities.http2_directive', 'unavailable')
            ->assertJsonStructure(['data' => ['configurations' => [['path', 'role', 'confidence', 'status']]]]);

        $index = $this->api()->getJson('/api/v1/config/files?role=site')->assertOk();
        $this->assertArrayNotHasKey('content', $index->json('data.data.0'));

        $id = ConfigurationFile::where('path', '/etc/nginx/sites-enabled/blog.test')->value('id');
        $this->api()->getJson("/api/v1/config/files/{$id}")
            ->assertOk()
            ->assertJsonPath('data.writable', false)
            ->assertJsonPath('data.analysis.domains', ['blog.test', 'www.blog.test']);
    }

    public function test_import_creates_read_only_records_and_merges_https_redirects(): void
    {
        $this->runDiscovery();
        $servers = $this->api()->getJson('/api/v1/discovery/servers')->assertOk()->json('data');
        $byKey = collect($servers)->keyBy('key');
        $this->assertFalse($byKey['/etc/nginx/conf.d/status.conf:1']['importable']);
        $this->assertFalse($byKey['/etc/nginx/sites-enabled/shop.test:1']['importable']);

        $res = $this->api()->postJson('/api/v1/discovery/import', ['all' => true])->assertOk()->json('data');
        $this->assertCount(5, $res['imported']);

        $shop = Website::where('name', 'shop.test')->with('virtualHosts')->first();
        $this->assertSame('imported', $shop->source);
        $this->assertTrue($shop->https_redirect);
        $this->assertCount(2, $shop->virtualHosts);
        $this->assertSame('shop', $shop->phpPool->name);
        $this->assertNotNull($shop->certificate_id);
        $this->assertSame('disabled', Website::where('name', 'old-landing.test')->value('status'));

        // import must not write anything on the server
        $this->assertSame(0, $this->agent->called('config.deploy'));
        // second import is a no-op
        $again = $this->api()->postJson('/api/v1/discovery/import', ['servers' => ['/etc/nginx/sites-enabled/blog.test:2']])->assertOk()->json('data');
        $this->assertSame([], $again['imported']);
        $this->assertSame('already imported', $again['skipped'][0]['reason']);
    }

    public function test_failed_dump_is_a_failed_discovery(): void
    {
        $this->agent->on('nginx.dump', [
            'exit_code' => 1,
            'config' => '',
            'stderr' => 'nginx: [emerg] unknown directive "foo" in /etc/nginx/conf.d/x.conf:3',
            'truncated' => false,
        ]);
        // file reads/stats differ now, answer them generically
        $this->agent->on('file.read', fn ($p) => ['path' => $p['path'], 'content' => "server { listen 80; }\n", 'sha256' => hash('sha256', "server { listen 80; }\n")]);
        $this->agent->on('file.stat', fn ($p) => array_map(fn ($path) => ['path' => $path, 'exists' => true], $p['paths']));

        $ref = $this->runDiscovery();
        $this->assertSame('failed', Operation::find($ref['operation_id'])->status);
        $run = DiscoveryRun::find($ref['run_id']);
        $this->assertSame('failed', $run->status);
        $this->assertSame(1, $run->dump_exit_code);
        $this->assertStringContainsString('unknown directive', $run->dump_stderr);
        $this->assertDatabaseHas('notifications', ['category' => 'discovery', 'level' => 'error']);
    }

    public function test_agent_down_fails_the_operation_honestly(): void
    {
        $this->agent->on('nginx.detect', AgentException::unavailable('socket missing'));
        $ref = $this->runDiscovery();
        $op = Operation::find($ref['operation_id']);
        $this->assertSame('failed', $op->status);
        $this->assertStringContainsString('not reachable', $op->error);
        $this->assertSame('failed', DiscoveryRun::find($ref['run_id'])->status);
    }

    public function test_second_run_while_running_returns_the_same_operation(): void
    {
        $run = DiscoveryRun::create(['status' => 'running']);
        $op = Operation::start('discovery', $run);
        $run->update(['operation_id' => $op->id]);

        $this->api()->postJson('/api/v1/discovery/run')
            ->assertOk()
            ->assertJsonPath('data.operation_id', $op->id)
            ->assertJsonPath('data.already_running', true);
    }

    public function test_requires_login(): void
    {
        auth()->logout();
        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Accept' => 'application/json'])->postJson('/api/v1/discovery/run')->assertStatus(401);
    }
}
