<?php

namespace Tests\Feature;

use App\Models\ConfigurationFile;
use App\Models\PhpVersion;
use App\Models\Setting;
use App\Models\User;
use App\Models\Website;
use App\Services\Agent\AgentClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeAgentClient;
use Tests\Support\FakeDisk;
use Tests\TestCase;

class ConfigEditorTest extends TestCase
{
    use RefreshDatabase;

    const MAIN = "events {}\nhttp {\n    include /etc/nginx/conf.d/*.conf;\n}\n";
    const MINE = "server {\n    listen 80;\n    server_name mine.test;\n    return 200 \"one\";\n}\n";
    const PATH = '/etc/nginx/conf.d/mine.conf';

    protected FakeAgentClient $agent;
    protected FakeDisk $disk;

    protected function setUp(): void
    {
        parent::setUp();
        $this->agent = new FakeAgentClient(null);
        $this->disk = new FakeDisk($this->agent);
        $this->disk->put('/etc/nginx/nginx.conf', self::MAIN);
        $this->disk->put(self::PATH, self::MINE);
        $this->app->instance(AgentClient::class, $this->agent);
        Setting::put('nginx.install', ['conf_dir' => '/etc/nginx', 'conf_path' => '/etc/nginx/nginx.conf']);
        Setting::put('agent.info', ['managed_dir' => 'better-nginx']);
        $this->actingAs(User::factory()->create());
    }

    protected function api()
    {
        return $this->withHeaders(['Referer' => 'http://localhost:5173', 'Accept' => 'application/json']);
    }

    protected function adopted(): ConfigurationFile
    {
        $row = ConfigurationFile::create(['path' => self::PATH, 'ownership' => 'discovered', 'role' => 'other', 'is_enabled' => true, 'exists_on_disk' => true,
            'sha256' => hash('sha256', self::MINE), 'content' => self::MINE]);
        $this->api()->postJson("/api/v1/config/files/{$row->id}/adopt")->assertOk();
        return $row->refresh();
    }

    protected function save(ConfigurationFile $file, string $content, ?string $base = null)
    {
        return $this->api()->putJson("/api/v1/config/files/{$file->id}", ['content' => $content, 'base_sha256' => $base ?? $file->sha256]);
    }

    public function test_only_adopted_files_can_be_edited(): void
    {
        $row = ConfigurationFile::create(['path' => self::PATH, 'ownership' => 'discovered', 'role' => 'other', 'exists_on_disk' => true, 'sha256' => hash('sha256', self::MINE), 'content' => self::MINE]);
        $this->api()->getJson("/api/v1/config/files/{$row->id}")->assertJsonPath('data.edit_blocked', 'Adopt this file first. Until then the panel only reads it.');
        $this->save($row, 'x')->assertStatus(422);
        $this->assertSame([], $this->disk->deploys);

        $this->api()->postJson("/api/v1/config/files/{$row->id}/adopt")->assertOk();
        $this->api()->getJson("/api/v1/config/files/{$row->id}")->assertJsonPath('data.edit_blocked', null);
    }

    public function test_save_goes_through_the_pipeline_and_shows_up_in_history(): void
    {
        $file = $this->adopted();
        $two = str_replace('"one"', '"two"', self::MINE);
        $this->save($file, $two)->assertStatus(202);
        $this->assertSame($two, $this->disk->files[self::PATH]);
        $file->refresh();
        $this->assertSame(hash('sha256', $two), $file->sha256);

        // a second editor still on the old version can't silently overwrite
        $this->save($file, self::MINE . "# mine\n", hash('sha256', self::MINE))
            ->assertStatus(422)->assertJsonPath('message', 'The file was saved by someone else after you opened it. Reload it and apply your change again.');
        $this->save($file, $two)->assertStatus(422)->assertJsonPath('message', 'Nothing changed.');

        $history = $this->api()->getJson("/api/v1/config/files/{$file->id}/history")->assertOk()->json('data');
        $this->assertCount(1, $history);
        $this->assertTrue($history[0]['current']);

        // restore = the old content as a new deployment
        $three = str_replace('"one"', '"three"', self::MINE);
        $this->save($file->refresh(), $three)->assertStatus(202);
        $old = collect($this->api()->getJson("/api/v1/config/files/{$file->id}/history")->json('data'))->firstWhere('current', false);
        $this->api()->getJson("/api/v1/config/files/{$file->id}/history/{$old['id']}")->assertOk()->assertJsonPath('data.content', $two);
        $this->api()->postJson("/api/v1/config/files/{$file->id}/restore", ['version_id' => $old['id'], 'base_sha256' => $file->refresh()->sha256])->assertStatus(202);
        $this->assertSame($two, $this->disk->files[self::PATH]);
    }

    public function test_check_and_real_test_do_not_change_the_file(): void
    {
        $file = $this->adopted();
        $this->api()->postJson("/api/v1/config/files/{$file->id}/check", ['content' => "server {\n    listen 80\n"])
            ->assertOk()->assertJsonPath('data.parse_errors.0.line', 3)->assertJsonPath('data.test', null);

        $this->disk->failTest = 'nginx: [emerg] unknown directive "retrun" in /etc/nginx/conf.d/mine.conf:4';
        $res = $this->api()->postJson("/api/v1/config/files/{$file->id}/validate", ['content' => str_replace('return', 'retrun', self::MINE), 'test' => true])->assertOk();
        $res->assertJsonPath('data.test.ok', false);
        $this->assertStringContainsString('unknown directive "retrun"', $res->json('data.test.output'));
        $this->assertSame(self::MINE, $this->disk->files[self::PATH]);
        $this->assertTrue(end($this->disk->deploys)['test_only']);

        $this->disk->failTest = null;
        $this->api()->postJson("/api/v1/config/files/{$file->id}/validate", ['content' => self::MINE . "# ok\n", 'test' => true])->assertJsonPath('data.test.ok', true);
        $this->assertSame(self::MINE, $this->disk->files[self::PATH]);
    }

    public function test_generated_files_are_edited_through_their_forms(): void
    {
        $file = $this->adopted();
        Website::factory()->create(['source' => 'managed', 'configuration_file_id' => $file->id, 'name' => 'Shop']);
        $this->save($file, 'x')->assertStatus(422)->assertJsonPath('message', 'Generated from the settings of Shop. Edit the website instead (it has a field for extra directives).');
    }

    public function test_snippets(): void
    {
        $this->api()->postJson('/api/v1/config/snippets', ['name' => 'gzip', 'content' => "gzip on;\n"])->assertStatus(201);
        $path = '/etc/nginx/better-nginx/snippets/gzip.conf';
        $this->assertSame("gzip on;\n", $this->disk->files[$path]);
        $this->api()->postJson('/api/v1/config/snippets', ['name' => 'gzip', 'content' => ''])->assertStatus(422);
        $this->api()->postJson('/api/v1/config/snippets', ['name' => '../evil', 'content' => ''])->assertStatus(422);

        $row = ConfigurationFile::where('path', $path)->first();
        $this->assertNull($this->api()->getJson("/api/v1/config/files/{$row->id}")->json('data.edit_blocked'));
        $this->api()->deleteJson("/api/v1/config/files/{$row->id}")->assertStatus(202);
        $this->assertArrayNotHasKey($path, $this->disk->files);

        // anything else can't be deleted from here
        $file = $this->adopted();
        $this->api()->deleteJson("/api/v1/config/files/{$file->id}")->assertStatus(422);
    }

    public function test_adopted_pool_file_is_tested_with_its_own_php_fpm(): void
    {
        PhpVersion::create(['key' => '/usr/sbin/php-fpm8.3', 'branch' => '8.3', 'present' => true, 'fpm_available' => true, 'fpm_binary' => '/usr/sbin/php-fpm8.3',
            'fpm_service' => 'php8.3-fpm', 'pool_dirs' => ['/etc/php/8.3/fpm/pool.d']]);
        $pool = "[www]\nuser = www-data\n";
        $this->disk->put('/etc/php/8.3/fpm/pool.d/www.conf', $pool);
        $row = ConfigurationFile::create(['path' => '/etc/php/8.3/fpm/pool.d/www.conf', 'ownership' => 'discovered', 'role' => 'php_pool', 'exists_on_disk' => true, 'sha256' => hash('sha256', $pool), 'content' => $pool]);
        $this->api()->postJson("/api/v1/config/files/{$row->id}/adopt")->assertOk();
        $this->save($row->refresh(), $pool . "pm.max_children = 10\n")->assertStatus(202);
        $deploy = end($this->disk->deploys);
        $this->assertSame(['php-fpm', '/usr/sbin/php-fpm8.3', 'php8.3-fpm.service'], [$deploy['target'], $deploy['php_binary'], $deploy['php_unit']]);
    }
}
