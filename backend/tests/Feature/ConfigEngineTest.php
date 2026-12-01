<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\ConfigurationFile;
use App\Models\Deployment;
use App\Models\PanelNotification;
use App\Models\Setting;
use App\Models\User;
use App\Services\Agent\AgentClient;
use App\Services\Config\ChangeSet;
use App\Services\Config\DeploymentService;
use App\Services\Config\ManagedLayout;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeAgentClient;
use Tests\Support\FakeDisk;
use Tests\TestCase;

class ConfigEngineTest extends TestCase
{
    use RefreshDatabase;

    const MAIN = "user www-data;\nevents {}\nhttp {\n    include /etc/nginx/mime.types;\n    include /etc/nginx/conf.d/*.conf;\n    include /etc/nginx/sites-enabled/*;\n}\n";
    const SITE = "server {\n    listen 80;\n    server_name a.test;\n    root /var/www/a;\n}\n";
    const SITE_PATH = '/etc/nginx/better-nginx/sites/a.test.conf';
    const HOOK_PATH = '/etc/nginx/conf.d/zz-better-nginx.conf';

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
        Setting::put('agent.info', ['managed_dir' => 'better-nginx']);
        $this->actingAs(User::factory()->create());
    }

    protected function api()
    {
        return $this->withHeaders(['Referer' => 'http://localhost:5173', 'Accept' => 'application/json']);
    }

    protected function service(): DeploymentService
    {
        return app(DeploymentService::class);
    }

    protected function deploySite(string $content = self::SITE): Deployment
    {
        $changes = (new ChangeSet())->write(self::SITE_PATH, $content);
        app(ManagedLayout::class)->ensureHook($changes);
        return $this->service()->deploy($changes, 'website', 'a.test');
    }

    public function test_integration_point_from_http_block(): void
    {
        $layout = app(ManagedLayout::class);
        $this->assertSame(['status' => 'needed', 'hook_path' => self::HOOK_PATH, 'via' => 'hook'], $layout->integration());

        // only sites-enabled/* -> hook goes there, without .conf
        $this->disk->put('/etc/nginx/nginx.conf', "http {\n    include sites-enabled/*;\n}\n");
        $this->assertSame('/etc/nginx/sites-enabled/zz-better-nginx', $layout->integration()['hook_path']);

        // nothing to hook into -> the admin has to add one line, we don't edit nginx.conf
        $this->disk->put('/etc/nginx/nginx.conf', "http {\n    server { listen 80; }\n}\n");
        $this->assertSame('manual', $layout->integration()['status']);

        // some other loaded file already includes our dir -> don't add a second include
        $this->disk->put('/etc/nginx/nginx.conf', self::MAIN);
        ConfigurationFile::create(['path' => '/etc/nginx/conf.d/mine.conf', 'ownership' => 'discovered', 'role' => 'other', 'is_enabled' => true,
            'content' => "include /etc/nginx/better-nginx/sites/*.conf;\n"]);
        $this->assertSame(['status' => 'present', 'hook_path' => null, 'via' => 'other_file', 'include' => '/etc/nginx/conf.d/mine.conf'], $layout->integration());

        // an old version of our hook gets rewritten, a foreign file with that name doesn't
        ConfigurationFile::where('path', '/etc/nginx/conf.d/mine.conf')->delete();
        $this->disk->put(self::HOOK_PATH, "# Managed by Better Nginx. old\ninclude /etc/nginx/better-nginx/sites/*.conf;\n");
        $this->assertSame(['status' => 'needed', 'hook_path' => self::HOOK_PATH, 'via' => 'hook', 'stale' => true], $layout->integration());
        $this->disk->put(self::HOOK_PATH, "include /somewhere/else/*.conf;\n");
        $this->assertSame('manual', $layout->integration()['status']);
        unset($this->disk->files[self::HOOK_PATH]);

        // admin already includes our dir by hand
        $this->disk->put('/etc/nginx/nginx.conf', "http {\n    include /etc/nginx/better-nginx/sites/*.conf;\n}\n");
        $this->assertSame('present', $layout->integration()['status']);
    }

    public function test_successful_deploy_records_everything(): void
    {
        $deployment = $this->deploySite();

        $this->assertSame('succeeded', $deployment->status);
        $this->assertSame(self::SITE, $this->disk->files[self::SITE_PATH]);
        $this->assertStringContainsString('include /etc/nginx/better-nginx/sites/*.conf;', $this->disk->files[self::HOOK_PATH]);

        // what we sent: new files must not exist yet
        $sent = collect($this->disk->deploys[0]['changes'])->keyBy('path');
        $this->assertSame('', $sent[self::SITE_PATH]['expected_sha256']);

        $row = ConfigurationFile::where('path', self::SITE_PATH)->first();
        $this->assertSame('managed', $row->ownership);
        $this->assertSame('site', $row->role);
        $this->assertSame(hash('sha256', self::SITE), $row->sha256);
        $this->assertSame('hook', ConfigurationFile::where('path', self::HOOK_PATH)->value('role'));

        $file = $deployment->snapshot->files->firstWhere('path', self::SITE_PATH);
        $this->assertFalse($file->existed_before);
        $this->assertSame(self::SITE, $file->after_content);
        $this->assertSame(['applied'], $deployment->operations->pluck('status')->unique()->values()->all());
        $this->assertTrue(AuditLog::where('action', 'config.deploy')->where('status', 'success')->exists());
    }

    public function test_syntax_error_never_reaches_the_agent(): void
    {
        $deployment = $this->deploySite("server {\n    listen 80;\n");

        $this->assertSame('failed_validation', $deployment->status);
        $this->assertStringContainsString(self::SITE_PATH . ':', $deployment->diagnostics['errors'][0]);
        $this->assertSame([], $this->disk->deploys);
        $this->assertArrayNotHasKey(self::SITE_PATH, $this->disk->files);
    }

    public function test_unmanaged_files_need_adoption_first(): void
    {
        $path = '/etc/nginx/sites-available/legacy';
        $this->disk->put($path, self::SITE);
        ConfigurationFile::create(['path' => $path, 'ownership' => 'discovered', 'role' => 'site', 'sha256' => hash('sha256', self::SITE)]);

        $deployment = $this->service()->deploy((new ChangeSet())->write($path, str_replace('a.test', 'b.test', self::SITE)), 'editor', 'legacy');
        $this->assertSame('failed_validation', $deployment->status);
        $this->assertStringContainsString('Adopt it first', $deployment->diagnostics['errors'][0]);
        $this->assertSame([], $this->disk->deploys);

        // also nothing outside the conf dir, whatever the path looks like
        $deployment = $this->service()->deploy((new ChangeSet())->write('/etc/nginx/better-nginx/../nginx.conf', 'x;'), 'editor', 'sneaky');
        $this->assertSame('failed_validation', $deployment->status);
    }

    public function test_outside_edit_is_a_conflict_and_marks_the_file_external(): void
    {
        $this->deploySite();
        $this->disk->put(self::SITE_PATH, self::SITE . "# hand edit\n");

        $deployment = $this->deploySite(str_replace('a.test', 'c.test', self::SITE));

        $this->assertSame('conflict', $deployment->status);
        $this->assertCount(1, $this->disk->deploys); // only the first one went through
        $this->assertStringEndsWith("# hand edit\n", $this->disk->files[self::SITE_PATH]);
        $this->assertSame('external', ConfigurationFile::where('path', self::SITE_PATH)->value('ownership'));

        // and stays blocked until someone reviews it
        $again = $this->deploySite(str_replace('a.test', 'c.test', self::SITE));
        $this->assertSame('failed_validation', $again->status);
    }

    public function test_failed_nginx_test_is_reported_and_restored(): void
    {
        $this->deploySite();
        $this->disk->failTest = 'nginx: [emerg] unknown directive "foo"';

        $deployment = $this->deploySite(str_replace('root', 'foo bar;\n    root', self::SITE));

        $this->assertSame('failed_test', $deployment->status);
        $this->assertSame('restored', $deployment->restore_status);
        $this->assertSame('nginx: [emerg] unknown directive "foo"', $deployment->test_output);
        $this->assertSame(self::SITE, $this->disk->files[self::SITE_PATH]);
        // our record still points at the version that is live
        $this->assertSame(hash('sha256', self::SITE), ConfigurationFile::where('path', self::SITE_PATH)->value('sha256'));
        $this->assertTrue(PanelNotification::where('category', 'deployment')->exists());
    }

    public function test_test_only_changes_nothing(): void
    {
        $changes = (new ChangeSet())->write(self::SITE_PATH, self::SITE);
        $deployment = $this->service()->deploy($changes, 'editor', 'dry run', testOnly: true);

        $this->assertSame('tested', $deployment->status);
        $this->assertArrayNotHasKey(self::SITE_PATH, $this->disk->files);
        $this->assertNull(ConfigurationFile::where('path', self::SITE_PATH)->first());
    }

    public function test_rollback_through_the_api(): void
    {
        $first = $this->deploySite();
        $v2 = str_replace('a.test', 'a2.test', self::SITE);
        $second = $this->deploySite($v2);
        $this->assertSame('succeeded', $second->status);

        $this->api()->getJson("/api/v1/config/deployments/{$second->id}")
            ->assertOk()
            ->assertJsonPath('data.can_rollback', true)
            ->assertJsonPath('data.changes.0.stats', ['added' => 1, 'removed' => 1]);

        // rolling back the *first* one would undo the second too: conflict, nothing written
        $this->api()->postJson("/api/v1/config/deployments/{$first->id}/rollback")
            ->assertStatus(422)
            ->assertJsonPath('errors.status', 'conflict');
        $this->assertSame($v2, $this->disk->files[self::SITE_PATH]);

        $this->api()->postJson("/api/v1/config/deployments/{$second->id}/rollback")
            ->assertStatus(202)
            ->assertJsonStructure(['data' => ['operation_id', 'deployment_id']]);
        $this->assertSame(self::SITE, $this->disk->files[self::SITE_PATH]);
        $this->assertSame(hash('sha256', self::SITE), ConfigurationFile::where('path', self::SITE_PATH)->value('sha256'));

        // rolling back the very first deployment removes the files it created
        $this->api()->postJson("/api/v1/config/deployments/{$first->id}/rollback")->assertStatus(202);
        $this->assertArrayNotHasKey(self::SITE_PATH, $this->disk->files);
        $this->assertArrayNotHasKey(self::HOOK_PATH, $this->disk->files);
        $this->assertNull(ConfigurationFile::where('path', self::SITE_PATH)->first());
    }

    public function test_drift_then_accept(): void
    {
        $this->deploySite();
        $edited = self::SITE . "# tuned by hand\n";
        $this->disk->put(self::SITE_PATH, $edited);

        $this->api()->postJson('/api/v1/config/drift')
            ->assertOk()
            ->assertJsonPath('data.changed', [self::SITE_PATH]);
        $row = ConfigurationFile::where('path', self::SITE_PATH)->first();
        $this->assertSame('external', $row->ownership);
        $this->assertTrue(PanelNotification::where('category', 'drift')->exists());

        $this->api()->getJson("/api/v1/config/files/{$row->id}/diff")
            ->assertOk()
            ->assertJsonPath('data.identical', false)
            ->assertJsonPath('data.stats', ['added' => 1, 'removed' => 0]);

        $this->api()->postJson("/api/v1/config/files/{$row->id}/accept")->assertOk()->assertJsonPath('data.ownership', 'managed');
        $row->refresh();
        $this->assertSame(hash('sha256', $edited), $row->sha256);
        $this->assertSame($edited, $row->content);
        $this->assertSame($edited, $this->disk->files[self::SITE_PATH]); // accept never writes

        $this->api()->postJson('/api/v1/config/drift')->assertJsonPath('data.changed', []);
    }

    public function test_drift_then_overwrite_needs_confirmation(): void
    {
        $this->deploySite();
        $this->disk->put(self::SITE_PATH, "garbage\n");
        $this->api()->postJson('/api/v1/config/drift');
        $row = ConfigurationFile::where('path', self::SITE_PATH)->first();

        $this->api()->postJson("/api/v1/config/files/{$row->id}/overwrite", ['confirm' => 'yes'])->assertStatus(400);
        $this->assertSame("garbage\n", $this->disk->files[self::SITE_PATH]);

        $this->api()->postJson("/api/v1/config/files/{$row->id}/overwrite", ['confirm' => 'a.test.conf'])->assertStatus(202);
        $this->assertSame(self::SITE, $this->disk->files[self::SITE_PATH]);
        $this->assertSame('managed', $row->refresh()->ownership);

        // the outside version is kept in the snapshot of that deployment
        $deployment = Deployment::where('trigger', 'overwrite_external')->first();
        $this->assertSame("garbage\n", $deployment->snapshot->files->first()->before_content);
    }

    public function test_adopt_takes_a_snapshot_and_does_not_write(): void
    {
        $path = '/etc/nginx/sites-available/legacy';
        $this->disk->put($path, self::SITE);
        $row = ConfigurationFile::create(['path' => $path, 'ownership' => 'discovered', 'role' => 'site', 'sha256' => hash('sha256', self::SITE)]);

        $this->api()->postJson("/api/v1/config/files/{$row->id}/adopt")->assertOk()->assertJsonPath('data.ownership', 'managed');
        $this->assertSame([], $this->disk->deploys);
        $this->assertSame(self::SITE, \App\Models\ConfigSnapshotFile::where('path', $path)->value('before_content'));

        // now it can be deployed to like any managed file
        $deployment = $this->service()->deploy((new ChangeSet())->write($path, str_replace('a.test', 'b.test', self::SITE)), 'editor', 'legacy');
        $this->assertSame('succeeded', $deployment->status);
    }
}
