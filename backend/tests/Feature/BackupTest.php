<?php

namespace Tests\Feature;

use App\Models\Backup;
use App\Models\Deployment;
use App\Models\Setting;
use App\Models\User;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Backups\BackupService;
use App\Services\Config\ChangeSet;
use App\Services\Config\DeploymentService;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Carbon;
use Tests\Support\FakeAgentClient;
use Tests\Support\FakeDisk;
use Tests\TestCase;

class BackupTest extends TestCase
{
    // not RefreshDatabase: its wrapping transaction makes sqlite refuse VACUUM INTO
    use DatabaseMigrations;

    protected FakeAgentClient $agent;
    protected FakeDisk $disk;
    protected string $export;
    /** archives the fake agent "has", id => info */
    protected array $archives = [];
    protected int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->agent = new FakeAgentClient(null);
        $this->disk = new FakeDisk($this->agent);
        $this->disk->put('/etc/nginx/nginx.conf', "events {}\nhttp {\n    include /etc/nginx/conf.d/*.conf;\n}\n");
        $this->app->instance(AgentClient::class, $this->agent);
        Setting::put('nginx.install', ['conf_dir' => '/etc/nginx', 'conf_path' => '/etc/nginx/nginx.conf']);
        Setting::put('agent.info', ['managed_dir' => 'better-nginx']);
        $this->export = sys_get_temp_dir() . '/bn-export-' . uniqid();
        mkdir($this->export);
        config(['betternginx.panel_export_dir' => $this->export]);

        $this->agent->on('backup.create', function ($p) {
            $id = sprintf('bn-20261201-1200%02d-abcdef', ++$this->n);
            if ($p['panel_snapshot']) {
                // what the agent would archive: a real sqlite file in the export dir
                $file = $this->export . '/' . $p['panel_snapshot'];
                $this->assertStringStartsWith("SQLite format 3\0", file_get_contents($file));
                unlink($file);
            }
            $files = array_map(fn ($c) => ['component' => $c, 'path' => "/x/{$c}.conf", 'size' => 10, 'mode' => '0644', 'sha256' => str_repeat('a', 64)], $p['components']);
            $info = ['id' => $id, 'path' => "/var/lib/better-nginx/backups/{$id}.bnbk", 'size' => 1234, 'sha256' => str_repeat('b', 64), 'created_at' => now()->toIso8601String()];
            $this->archives[$id] = $info;
            return $info + ['manifest' => ['id' => $id, 'hostname' => 'web1', 'components' => $p['components'], 'files' => $files]];
        });
        $this->agent->on('backup.list', fn () => array_values($this->archives));
        $this->agent->on('backup.delete', function ($p) {
            unset($this->archives[$p['id']]);
            return ['deleted' => $p['id']];
        });
        $this->agent->on('backup.inspect', fn ($p) => isset($this->archives[$p['id']]) ? ['id' => $p['id']] : throw new AgentException('backup not found', 'not_found'));
        $this->actingAs(User::factory()->create(['username' => 'ana']));
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->export . '/*'));
        rmdir($this->export);
        parent::tearDown();
    }

    protected function api()
    {
        return $this->withHeaders(['Referer' => 'http://localhost:5173', 'Accept' => 'application/json']);
    }

    public function test_manual_backup_with_the_panel_database(): void
    {
        $res = $this->api()->postJson('/api/v1/backups', ['components' => ['nginx_managed', 'php', 'panel'], 'note' => 'before the upgrade'])->assertStatus(202);
        $this->api()->getJson('/api/v1/operations/' . $res->json('data.operation_id'))->assertJsonPath('data.error', null)->assertJsonPath('data.status', 'succeeded');

        $backup = Backup::first();
        $this->assertSame(['completed', 'manual', 'bn-20261201-120001-abcdef'], [$backup->status, $backup->type, $backup->archive_id]);
        $create = collect($this->agent->calls)->firstWhere(0, 'backup.create')[1];
        // a bare name, the agent joins it with its own export dir
        $this->assertMatchesRegularExpression('/^panel-[0-9a-f-]{36}\.sqlite$/', $create['panel_snapshot']);
        $this->assertSame([], glob($this->export . '/*'));

        $list = $this->api()->getJson('/api/v1/backups')->assertOk();
        $list->assertJsonPath('data.backups.data.0.user', 'ana')->assertJsonPath('data.backups.data.0.file_count', 3);
        $this->api()->getJson("/api/v1/backups/{$backup->id}")->assertJsonPath('data.files.2.path', '/x/panel.conf');

        $this->api()->postJson('/api/v1/backups', ['components' => ['/etc/shadow']])->assertStatus(400);
    }

    public function test_verify_sync_and_delete(): void
    {
        $this->api()->postJson('/api/v1/backups', ['components' => ['nginx_managed']])->assertStatus(202);
        $backup = Backup::first();
        $this->api()->postJson("/api/v1/backups/{$backup->id}/verify")->assertOk()->assertJsonPath('data.integrity', 'passed');

        // an archive the agent made itself (safety backup) gets a row, a vanished one is marked
        $this->archives['bn-20261130-090000-zzzzzz'] = ['id' => 'bn-20261130-090000-zzzzzz', 'path' => '/x', 'size' => 9, 'created_at' => '2026-11-30T09:00:00Z'];
        unset($this->archives[$backup->archive_id]);
        $rows = collect($this->api()->getJson('/api/v1/backups')->json('data.backups.data'))->keyBy('archive_id');
        $this->assertSame('missing', $rows[$backup->archive_id]['status']);
        $this->assertSame('imported', $rows['bn-20261130-090000-zzzzzz']['type']);
        $this->assertSame('2026-11-30T09:00:00', substr($rows['bn-20261130-090000-zzzzzz']['created_at'], 0, 19));
        $this->api()->postJson("/api/v1/backups/{$backup->id}/verify")->assertStatus(422);

        $imported = Backup::where('archive_id', 'bn-20261130-090000-zzzzzz')->first();
        $this->api()->deleteJson("/api/v1/backups/{$imported->id}")->assertOk();
        $this->assertArrayNotHasKey('bn-20261130-090000-zzzzzz', $this->archives);
    }

    public function test_restore_needs_confirmation_and_records_the_safety_backup(): void
    {
        $this->api()->postJson('/api/v1/backups', ['components' => ['nginx_managed', 'certs']]);
        $backup = Backup::first();
        $this->agent->on('backup.restore', fn ($p) => $p['dry_run']
            ? ['deploy' => ['status' => 'tested'], 'changed' => 2, 'unchanged' => 5]
            : ['deploy' => ['status' => 'succeeded'], 'changed' => 2, 'unchanged' => 5, 'safety_backup' => ['id' => 'bn-20261201-130000-safety', 'path' => '/x', 'size' => 5, 'created_at' => '2026-12-01T13:00:00Z']]);
        $this->agent->on('file.stat', []);

        // certs are restored by hand
        $this->api()->postJson("/api/v1/backups/{$backup->id}/restore", ['component' => 'certs', 'dry_run' => true])->assertStatus(400);
        $this->api()->postJson("/api/v1/backups/{$backup->id}/restore", ['component' => 'php', 'dry_run' => true])->assertStatus(422)
            ->assertJsonPath('message', "This backup doesn't contain php.");

        $op = $this->api()->postJson("/api/v1/backups/{$backup->id}/restore", ['component' => 'nginx_managed', 'dry_run' => true])->assertStatus(202)->json('data.operation_id');
        $this->api()->getJson("/api/v1/operations/{$op}")->assertJsonPath('data.status', 'succeeded')->assertJsonPath('data.result.changed', 2);
        $this->assertSame('completed', $backup->refresh()->status);

        $this->api()->postJson("/api/v1/backups/{$backup->id}/restore", ['component' => 'nginx_managed', 'dry_run' => false, 'confirm' => 'nope'])->assertStatus(422);
        $this->api()->postJson("/api/v1/backups/{$backup->id}/restore", ['component' => 'nginx_managed', 'dry_run' => false, 'confirm' => $backup->archive_id])->assertStatus(202);
        $this->assertSame('restored', $backup->refresh()->status);
        $this->assertSame('pre_restore', Backup::where('archive_id', 'bn-20261201-130000-safety')->value('type'));

        // a refused restore reports nginx's words
        $this->agent->on('backup.restore', ['deploy' => ['status' => 'failed_test', 'test' => ['ok' => false, 'output' => 'nginx: [emerg] unknown directive "x"']], 'changed' => 1]);
        $op = $this->api()->postJson("/api/v1/backups/{$backup->id}/restore", ['component' => 'nginx_managed', 'dry_run' => true])->json('data.operation_id');
        $this->assertStringContainsString('unknown directive "x"', $this->api()->getJson("/api/v1/operations/{$op}")->json('data.error'));
    }

    public function test_retention_schedule_and_before_deploy(): void
    {
        Setting::put('backups.retention_count', 2);
        $service = app(BackupService::class);
        foreach (range(1, 4) as $i) {
            Carbon::setTestNow(now()->addMinute());
            $service->createNow(['nginx_managed'], 'scheduled');
        }
        $this->api()->postJson('/api/v1/backups', ['components' => ['php']]);
        // two automatic left, the manual one untouched
        $this->assertSame(2, Backup::where('type', 'scheduled')->count());
        $this->assertSame(1, Backup::where('type', 'manual')->count());
        $this->assertCount(3, $this->archives);

        Setting::put('backups.schedule', 'daily');
        Setting::put('backups.schedule_hour', 3);
        Backup::query()->delete();
        $this->assertFalse($service->scheduledDue(Carbon::parse('2026-12-02 02:59')));
        $this->assertTrue($service->scheduledDue(Carbon::parse('2026-12-02 03:10')));
        Carbon::setTestNow('2026-12-02 03:10');
        $this->artisan('backups:scheduled')->assertSuccessful();
        $this->assertFalse($service->scheduledDue(Carbon::parse('2026-12-02 05:00')));
        Setting::put('backups.schedule', 'off');
        $this->assertFalse($service->scheduledDue(Carbon::parse('2026-12-03 05:00')));
        Carbon::setTestNow();

        // backup before deployment, only when turned on and not for test runs
        Setting::put('backups.before_deploy', true);
        $deployments = app(DeploymentService::class);
        $deployments->deploy((new ChangeSet())->write('/etc/nginx/better-nginx/snippets/a.conf', "gzip on;\n"), 'test', 'a', testOnly: true);
        $this->assertSame(0, Backup::where('type', 'pre_deploy')->count());
        $d = $deployments->deploy((new ChangeSet())->write('/etc/nginx/better-nginx/snippets/a.conf', "gzip on;\n"), 'test', 'a');
        $this->assertSame('succeeded', $d->status);
        $this->assertSame(['nginx_managed'], Backup::where('type', 'pre_deploy')->first()->includes);

        $this->api()->putJson('/api/v1/backups/settings', ['schedule' => 'weekly', 'schedule_hour' => 4, 'components' => ['nginx', 'certs'], 'retention_count' => 7, 'before_deploy' => false])
            ->assertOk()->assertJsonPath('data.schedule', 'weekly')->assertJsonPath('data.components', ['nginx', 'certs']);
    }
}
