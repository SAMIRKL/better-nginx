<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Backup;
use App\Models\User;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Backups\BackupService;
use App\Services\Updates\UpdateService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Tests\Support\FakeAgentClient;
use Tests\TestCase;

class UpdateTest extends TestCase
{
    use RefreshDatabase;

    protected FakeAgentClient $agent;
    protected string $data;
    protected string $pkg;

    protected function setUp(): void
    {
        parent::setUp();
        $this->agent = new FakeAgentClient(null);
        $this->app->instance(AgentClient::class, $this->agent);
        $this->data = sys_get_temp_dir() . '/bn-update-' . uniqid();
        mkdir($this->data . '/updates/incoming', 0o777, true);
        config(['betternginx.data_dir' => $this->data, 'betternginx.version' => '1.0.0', 'betternginx.update.feed_url' => null]);
        $this->pkg = 'better-nginx-1.1.0-linux-' . UpdateService::arch() . '.tar.gz';

        $this->agent->on('update.status', ['current' => '1.0.0', 'state' => null, 'packages' => [], 'release_key' => true]);
        $this->agent->on('update.history', []);
        $this->agent->on('update.inspect', fn ($p) => ['name' => $p['name'], 'version' => '1.1.0', 'current' => '1.0.0', 'newer' => true, 'changelog' => '- fixes']);
        $this->agent->on('update.apply', fn ($p) => ['id' => 'x', 'kind' => 'update', 'status' => 'running', 'from' => '1.0.0', 'to' => '1.1.0']);
        $this->actingAs(User::factory()->create());
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->data));
        parent::tearDown();
    }

    protected function backupResult(string $status): void
    {
        $this->mock(BackupService::class, function ($m) use ($status) {
            $m->shouldReceive('createNow')->once()->withArgs(fn ($components, $type) => $type === 'pre_update' && in_array('panel', $components))
                ->andReturnUsing(fn () => Backup::create(['uuid' => 'u1', 'name' => 'Before update', 'type' => 'pre_update', 'status' => $status, 'includes' => [], 'error' => $status === 'failed' ? 'disk full' : null]));
        });
    }

    public function test_status_includes_history_and_says_when_no_feed_is_set(): void
    {
        $this->getJson('/api/v1/updates')->assertOk()
            ->assertJsonPath('data.current', '1.0.0')
            ->assertJsonPath('data.feed_configured', false)
            ->assertJsonPath('data.history', []);
        // no feed: an honest "not configured", no request anywhere
        Http::fake();
        $this->postJson('/api/v1/updates/check')->assertOk()->assertJsonPath('data.configured', false);
        Http::assertNothingSent();
    }

    public function test_feed_check(): void
    {
        config(['betternginx.update.feed_url' => 'https://releases.test/better-nginx/latest.json']);
        Http::fake(['releases.test/*' => Http::sequence()
            ->push([
                'version' => '1.1.0', 'changelog' => '- fixes',
                'packages' => [UpdateService::arch() => ['file' => $this->pkg, 'sha256' => str_repeat('a', 64)]],
            ])
            // a feed pointing at a path, or at a file of another version, is refused
            ->push(['version' => '1.1.0', 'packages' => [UpdateService::arch() => ['file' => '../../etc/passwd']]])
            ->push(['version' => '1.2.0', 'packages' => [UpdateService::arch() => ['file' => $this->pkg]]]),
        ]);
        $this->postJson('/api/v1/updates/check')->assertOk()
            ->assertJsonPath('data.version', '1.1.0')
            ->assertJsonPath('data.newer', true)
            ->assertJsonPath('data.file', $this->pkg);
        $this->postJson('/api/v1/updates/check')->assertStatus(422);
        $this->postJson('/api/v1/updates/check')->assertStatus(422);
    }

    public function test_daily_check_tells_about_a_new_version_once(): void
    {
        config(['betternginx.update.feed_url' => 'https://releases.test/better-nginx/latest.json']);
        $feed = fn (string $v) => ['version' => $v, 'packages' => [UpdateService::arch() => ['file' => "better-nginx-{$v}-linux-" . UpdateService::arch() . '.tar.gz']]];
        Http::fake(['releases.test/*' => Http::sequence()
            ->push($feed('1.0.0'))   // what's running: nothing to say
            ->push($feed('1.1.0'))
            ->push($feed('1.1.0'))   // same version the next day: not again, even once read
            ->push($feed('1.2.0'))
            ->push('', 503),         // feed down: no notification about it
        ]);

        $this->artisan('updates:check')->assertSuccessful()->expectsOutput('nothing new');
        $this->assertDatabaseCount('notifications', 0);

        $this->artisan('updates:check')->assertSuccessful()->expectsOutput('1.1.0 is available, notification left');
        $this->assertDatabaseHas('notifications', ['category' => 'updates', 'level' => 'info', 'title' => 'Better Nginx 1.1.0 is available']);
        \App\Models\PanelNotification::query()->update(['read_at' => now()]);
        $this->artisan('updates:check')->assertSuccessful()->expectsOutput('nothing new');

        $this->artisan('updates:check')->assertSuccessful();
        $this->assertDatabaseHas('notifications', ['title' => 'Better Nginx 1.2.0 is available']);
        $this->artisan('updates:check')->assertFailed();
        $this->assertDatabaseCount('notifications', 2);
    }

    public function test_a_dropped_connection_to_the_feed_is_tried_again(): void
    {
        \Illuminate\Support\Sleep::fake();
        config(['betternginx.update.feed_url' => 'https://releases.test/better-nginx/latest.json']);
        $ok = ['version' => '1.1.0', 'packages' => [UpdateService::arch() => ['file' => $this->pkg]]];
        Http::fake(['releases.test/*' => Http::sequence()
            ->pushFailedConnection()->push($ok)                                          // flaky: works on the 2nd try
            ->pushFailedConnection()->pushFailedConnection()->pushFailedConnection()     // down
            ->push('', 404)->push($ok),                                                  // an HTTP error is an answer, not retried
        ]);
        $this->postJson('/api/v1/updates/check')->assertOk()->assertJsonPath('data.version', '1.1.0');
        $this->postJson('/api/v1/updates/check')->assertStatus(422)->assertJsonPath('message', fn ($m) => str_starts_with($m, 'Could not read the update feed'));
        $this->postJson('/api/v1/updates/check')->assertStatus(422);
        Http::assertSentCount(6);
    }

    public function test_daily_check_is_quiet_with_the_feed_off(): void
    {
        Http::fake();
        $this->artisan('updates:check')->assertSuccessful()->expectsOutput('nothing new');
        Http::assertNothingSent();
        $this->assertDatabaseCount('notifications', 0);
    }

    public function test_download_checks_the_feed_sha256(): void
    {
        config(['betternginx.update.feed_url' => 'https://releases.test/better-nginx/latest.json']);
        $body = 'package bytes';
        $feed = ['version' => '1.1.0', 'packages' => [UpdateService::arch() => ['file' => $this->pkg, 'sha256' => hash('sha256', $body)]]];
        Http::fake([
            'releases.test/better-nginx/latest.json' => Http::response($feed),
            "releases.test/better-nginx/{$this->pkg}.sig" => Http::response("format=bnrel1\n"),
            "releases.test/better-nginx/{$this->pkg}" => Http::response($body),
        ]);
        $this->postJson('/api/v1/updates/download')->assertOk()->assertJsonPath('data.version', '1.1.0');
        $this->assertSame($body, file_get_contents("{$this->data}/updates/incoming/{$this->pkg}"));
        $this->assertSame(1, $this->agent->called('update.inspect'));

        unlink("{$this->data}/updates/incoming/{$this->pkg}");
        Http::fake([
            'releases.test/better-nginx/latest.json' => Http::response($feed),
            "releases.test/better-nginx/{$this->pkg}.sig" => Http::response("format=bnrel1\n"),
            "releases.test/better-nginx/{$this->pkg}" => Http::response('something else'),
        ]);
        $this->postJson('/api/v1/updates/download')->assertStatus(422)->assertJsonPath('message', "{$this->pkg} does not match the checksum in the feed.");
        $this->assertFileDoesNotExist("{$this->data}/updates/incoming/{$this->pkg}");
        $this->assertSame([], glob("{$this->data}/updates/incoming/.*.part"));
    }

    public function test_upload_puts_the_package_in_the_inbox_and_asks_the_agent(): void
    {
        $this->post('/api/v1/updates/upload', [
            'package' => UploadedFile::fake()->createWithContent('../../evil.tar.gz', 'x'),
            'signature' => UploadedFile::fake()->createWithContent('evil.tar.gz.sig', 'x'),
        ], ['Accept' => 'application/json'])->assertStatus(422);
        $this->assertSame(0, $this->agent->called('update.inspect'));

        $this->post('/api/v1/updates/upload', [
            'package' => UploadedFile::fake()->createWithContent($this->pkg, 'pkg'),
            'signature' => UploadedFile::fake()->createWithContent('whatever.sig', 'sig'),
        ], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('data.version', '1.1.0');
        $this->assertFileExists("{$this->data}/updates/incoming/{$this->pkg}");
        $this->assertSame('sig', file_get_contents("{$this->data}/updates/incoming/{$this->pkg}.sig"));

        $this->deleteJson("/api/v1/updates/packages/{$this->pkg}")->assertOk();
        $this->assertFileDoesNotExist("{$this->data}/updates/incoming/{$this->pkg}");
    }

    public function test_apply_backs_up_first(): void
    {
        $this->backupResult('completed');
        $this->postJson('/api/v1/updates/apply', ['name' => $this->pkg])->assertStatus(202)
            ->assertJsonPath('data.state.status', 'running');
        $ops = array_column($this->agent->calls, 0);
        $this->assertSame(['update.inspect', 'update.apply'], $ops);
        $this->assertSame(['name' => $this->pkg, 'allow_downgrade' => false], $this->agent->calls[1][1]);
        $this->assertTrue(AuditLog::where('action', 'update.started')->exists());
    }

    public function test_failed_backup_stops_the_update(): void
    {
        $this->backupResult('failed');
        $this->postJson('/api/v1/updates/apply', ['name' => $this->pkg])->assertStatus(422)
            ->assertJsonPath('message', 'The backup before the update failed, so nothing was changed: disk full');
        $this->assertSame(0, $this->agent->called('update.apply'));
    }

    public function test_apply_without_backup_and_agent_refusals(): void
    {
        $this->mock(BackupService::class, fn ($m) => $m->shouldNotReceive('createNow'));
        $this->postJson('/api/v1/updates/apply', ['name' => $this->pkg, 'backup' => false])->assertStatus(202);

        $this->agent->on('update.inspect', new AgentException('package sha256 does not match the signed one', 'bad_signature'));
        $this->postJson('/api/v1/updates/apply', ['name' => $this->pkg, 'backup' => false])->assertStatus(422)
            ->assertJsonPath('errors.code', 'bad_signature');
        $this->postJson('/api/v1/updates/apply', ['name' => 'better-nginx-latest.tar.gz'])->assertStatus(400);
    }

    public function test_rollback_needs_the_typed_confirmation(): void
    {
        $this->agent->on('update.rollback', ['kind' => 'rollback', 'status' => 'running', 'from' => '1.1.0', 'to' => '1.0.0']);
        $this->postJson('/api/v1/updates/rollback', [])->assertStatus(400);
        $this->postJson('/api/v1/updates/rollback', ['confirm' => 'yes'])->assertStatus(400);
        $this->assertSame(0, $this->agent->called('update.rollback'));
        $this->postJson('/api/v1/updates/rollback', ['confirm' => 'rollback'])->assertStatus(202)->assertJsonPath('data.state.to', '1.0.0');
        $this->assertTrue(AuditLog::where('action', 'update.rollback')->exists());
    }
}
