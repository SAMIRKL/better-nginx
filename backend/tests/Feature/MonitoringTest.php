<?php

namespace Tests\Feature;

use App\Models\MonitoringMetric;
use App\Models\PanelNotification;
use App\Models\Setting;
use App\Models\User;
use App\Models\Website;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Monitoring\MetricsCollector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Support\FakeAgentClient;
use Tests\TestCase;

class MonitoringTest extends TestCase
{
    use RefreshDatabase;

    protected FakeAgentClient $agent;
    // what the fake server reports, tests change it between samples
    protected array $net = ['eth0' => [1000, 500]];
    protected int $requests = 100;
    protected bool $running = true;
    protected int $diskUsed = 50;
    protected array $errorLog = ['size' => 100, 'lines' => []];

    protected function setUp(): void
    {
        parent::setUp();
        $this->agent = new FakeAgentClient(null);
        $this->app->instance(AgentClient::class, $this->agent);

        $this->agent->on('system.metrics', fn () => [
            'time' => time(), 'uptime_seconds' => 1000,
            'cpu' => ['usage_percent' => 12.5, 'cores' => 2, 'load1' => 0.5, 'load5' => 0.4, 'load15' => 0.3],
            'memory' => ['total' => 1000, 'available' => 600, 'used' => 400, 'swap_total' => 0, 'swap_used' => 0],
            'disks' => [
                ['mount' => '/', 'device' => '/dev/sda1', 'fs_type' => 'ext4', 'total' => 100, 'used' => $this->diskUsed, 'free' => 100 - $this->diskUsed],
                // same device mounted twice and a tmpfs: neither counts
                ['mount' => '/srv', 'device' => '/dev/sda1', 'fs_type' => 'ext4', 'total' => 100, 'used' => $this->diskUsed, 'free' => 0],
                ['mount' => '/run', 'device' => 'tmpfs', 'fs_type' => 'tmpfs', 'total' => 10, 'used' => 10, 'free' => 0],
            ],
            'network' => array_merge([['name' => 'lo', 'rx_bytes' => 9, 'tx_bytes' => 9]], array_map(fn ($n, $v) => ['name' => $n, 'rx_bytes' => $v[0], 'tx_bytes' => $v[1]], array_keys($this->net), $this->net)),
        ]);
        $this->agent->on('nginx.status', fn () => ['install' => ['found' => true, 'build' => ['version' => '1.24.0', 'edition' => 'oss']], 'running' => $this->running]);
        $this->agent->on('nginx.stub_status', fn () => ['available' => true, 'active' => 3, 'reading' => 0, 'writing' => 1, 'waiting' => 2, 'accepts' => 10, 'handled' => 10, 'requests' => $this->requests]);
        $this->agent->on('php.processes', [['pid' => 10, 'config' => '/etc/php/8.3/fpm/php-fpm.conf', 'pools' => ['www' => 2, 'shop' => 3], 'rss_bytes' => 5000]]);
        $this->agent->on('log.list', fn () => ['files' => [
            ['path' => '/var/log/nginx/error.log', 'name' => 'error.log', 'size' => $this->errorLog['size'], 'mtime' => time(), 'compressed' => false, 'rotated' => false],
            ['path' => '/var/log/nginx/error.log.1', 'name' => 'error.log.1', 'size' => 50, 'mtime' => time(), 'compressed' => false, 'rotated' => true],
        ], 'roots' => ['/var/log/nginx'], 'logrotate' => '']);
        $this->agent->on('log.read', fn ($p) => ['path' => $p['path'], 'size' => $this->errorLog['size'], 'lines' => $this->errorLog['lines'], 'start_offset' => 0, 'end_offset' => $this->errorLog['size'], 'exhausted' => true, 'rotated' => false, 'compressed' => false]);
    }

    protected function values(string $metric): array
    {
        return MonitoringMetric::where('metric', $metric)->orderBy('id')->get()->map(fn ($m) => [$m->label, $m->value])->all();
    }

    public function test_rates_come_from_two_samples_and_restarts_are_not_negative(): void
    {
        $c = app(MetricsCollector::class);
        Carbon::setTestNow('2026-12-01 10:00:00');
        $c->collect();
        // first sample: gauges only, nothing to make a rate from
        $this->assertSame([], $this->values('nginx.rps'));
        $this->assertSame([], $this->values('net.rx_rate'));
        $this->assertSame([[null, 12.5]], $this->values('cpu.usage'));
        $this->assertSame([[null, 40.0]], $this->values('mem.used_percent'));
        // one disk, counted once; tmpfs left out
        $this->assertSame([['/', 50.0]], $this->values('disk.used_percent'));
        $this->assertEqualsCanonicalizing([['www', 2.0], ['shop', 3.0]], $this->values('php.workers'));

        Carbon::setTestNow('2026-12-01 10:01:00');
        $this->requests = 160;
        $this->net = ['eth0' => [7000, 1100]];
        $c->collect();
        $this->assertSame([[null, 1.0]], $this->values('nginx.rps'));
        $this->assertSame([['eth0', 100.0]], $this->values('net.rx_rate'));
        $this->assertSame([['eth0', 10.0]], $this->values('net.tx_rate'));

        // nginx restarted, counter back to 5: no rate this time, then a normal one
        Carbon::setTestNow('2026-12-01 10:02:00');
        $this->requests = 5;
        $c->collect();
        $this->assertCount(1, $this->values('nginx.rps'));
        Carbon::setTestNow('2026-12-01 10:03:00');
        $this->requests = 65;
        $c->collect();
        $this->assertSame([null, 1.0], $this->values('nginx.rps')[1]);
    }

    public function test_error_log_lines_are_counted_from_where_the_last_run_stopped(): void
    {
        $c = app(MetricsCollector::class);
        $c->collect();
        // the history of the file is not counted
        $this->assertSame([[null, 0.0]], $this->values('nginx.error_lines'));
        $this->assertSame(0, $this->agent->called('log.read'));

        $this->errorLog = ['size' => 300, 'lines' => [
            ['offset' => 100, 'text' => '2026/12/01 10:00:00 [error] 1#1: *1 open() failed'],
            ['offset' => 150, 'text' => '2026/12/01 10:00:01 [warn] 1#1: something'],
            ['offset' => 200, 'text' => '2026/12/01 10:00:02 [crit] 1#1: *2 SSL_do_handshake() failed'],
        ]];
        $c->collect();
        $this->assertSame(2.0, $this->values('nginx.error_lines')[1][1]);
        // asked for what came after the old end, only from the live file
        $read = collect($this->agent->calls)->firstWhere(0, 'log.read')[1];
        $this->assertSame(['path' => '/var/log/nginx/error.log', 'mode' => 'follow', 'after' => 100, 'lines' => 5000], $read);
    }

    public function test_unavailable_sources_store_nothing_and_say_why(): void
    {
        $this->agent->on('nginx.stub_status', ['available' => false, 'reason' => 'stub_status endpoint not reachable']);
        $this->agent->on('php.processes', []);
        app(MetricsCollector::class)->collect();
        $this->assertSame([], $this->values('nginx.active'));
        $a = Setting::get('monitoring.availability');
        $this->assertFalse($a['stub_status']['available']);
        $this->assertSame('stub_status endpoint not reachable', $a['stub_status']['reason']);
        $this->assertFalse($a['php']['available']);
        $this->assertTrue($a['system']['available']);

        // agent gone: no values at all, one notification however often it runs
        $this->agent->on('system.metrics', AgentException::unavailable('socket missing'));
        app(MetricsCollector::class)->collect();
        app(MetricsCollector::class)->collect();
        $this->assertFalse(Setting::get('monitoring.availability')['system']['available']);
        $this->assertSame(1, PanelNotification::where('title', 'like', '%agent is not answering%')->count());
    }

    public function test_nginx_down_and_full_disk_notify_once_and_again_after_recovery(): void
    {
        $c = app(MetricsCollector::class);
        $this->running = false;
        $this->diskUsed = 95;
        $c->collect();
        $c->collect();
        $this->assertSame(1, PanelNotification::where('title', 'Nginx is not running')->count());
        $this->assertSame(1, PanelNotification::where('title', 'like', 'Disk / is 95%')->count());
        $this->assertSame('critical', PanelNotification::where('title', 'Nginx is not running')->value('level'));

        // back up, then down again: that's a new event
        $this->running = true;
        $c->collect();
        $this->running = false;
        $c->collect();
        $this->assertSame(2, PanelNotification::where('title', 'Nginx is not running')->count());
    }

    public function test_prune_keeps_the_retention(): void
    {
        Setting::put('monitoring.retention_days', 2);
        MonitoringMetric::insert([
            ['metric' => 'cpu.usage', 'label' => null, 'value' => 1, 'recorded_at' => now()->subDays(3)],
            ['metric' => 'cpu.usage', 'label' => null, 'value' => 2, 'recorded_at' => now()->subDay()],
        ]);
        $this->assertSame(1, app(MetricsCollector::class)->prune());
        $this->assertSame(1, MonitoringMetric::count());
    }

    public function test_series_are_averaged_into_buckets_and_metric_names_are_checked(): void
    {
        $this->actingAs(User::factory()->create());
        Carbon::setTestNow('2026-12-01 12:00:00');
        // 24h range = 6 minute buckets
        foreach ([[0, 10], [1, 20], [2, 30], [7, 50]] as [$min, $v]) {
            MonitoringMetric::insert(['metric' => 'cpu.usage', 'label' => null, 'value' => $v, 'recorded_at' => Carbon::parse('2026-12-01 11:00:00')->addMinutes($min)]);
        }
        MonitoringMetric::insert(['metric' => 'cpu.usage', 'label' => null, 'value' => 99, 'recorded_at' => now()->subDays(2)]);
        $res = $this->getJson('/api/v1/monitoring/series?metrics[]=cpu.usage&range=24h')->assertOk();
        $points = $res->json('data.series')['cpu.usage'][0]['points'];
        $this->assertSame([20, 50], array_map(fn ($p) => (int) $p[1], $points));

        $this->getJson('/api/v1/monitoring/series?metrics[]=nope&range=24h')->assertStatus(400);
        $this->getJson('/api/v1/monitoring/series?metrics[]=cpu.usage&range=1y')->assertStatus(400);
    }

    public function test_dashboard_reports_what_it_cannot_read_instead_of_numbers(): void
    {
        $this->actingAs(User::factory()->create());
        $this->agent->on('service.list', ['init' => 'none', 'available' => false, 'units' => []]);
        $this->errorLog = ['size' => 100, 'lines' => [
            ['offset' => 0, 'text' => '2026/12/01 10:00:00 [error] 1#1: *1 open() "/x" failed'],
            ['offset' => 50, 'text' => '2026/12/01 10:00:01 [notice] 1#1: signal process started'],
        ]];
        $d = $this->getJson('/api/v1/dashboard')->assertOk()->json('data');
        $this->assertTrue($d['nginx']['running']);
        $this->assertSame(3, $d['nginx']['stub_status']['active']);
        // no stored sample yet, so no request rate
        $this->assertNull($d['nginx']['rps']);
        $this->assertCount(1, $d['errors']['lines']);
        $this->assertSame('error', $d['errors']['lines'][0]['level']);
        $this->assertFalse($d['services']['systemd']);

        $this->agent->on('nginx.status', AgentException::unavailable('socket missing'));
        $this->agent->on('system.metrics', AgentException::unavailable('socket missing'));
        $d = $this->getJson('/api/v1/dashboard')->assertOk()->json('data');
        $this->assertSame(['available' => false, 'reason' => $d['nginx']['reason']], $d['nginx']);
        $this->assertArrayNotHasKey('cpu', $d['system']);
        // database blocks still work
        $this->assertSame(0, $d['websites']['total']);
    }

    public function test_logs_go_through_the_agent_and_are_linked_to_websites(): void
    {
        $this->actingAs(User::factory()->create());
        Website::create(['name' => 'Shop', 'slug' => 'shop-test', 'primary_domain' => 'shop.test', 'type' => 'static', 'status' => 'enabled']);
        $this->agent->on('log.list', ['files' => [
            ['path' => '/var/log/nginx/shop-test.access.log.2.gz', 'name' => 'shop-test.access.log.2.gz', 'size' => 10, 'mtime' => 1, 'compressed' => true, 'rotated' => true],
            ['path' => '/var/log/nginx/shop-test.access.log', 'name' => 'shop-test.access.log', 'size' => 10, 'mtime' => 1, 'compressed' => false, 'rotated' => false],
            ['path' => '/var/log/nginx/error.log', 'name' => 'error.log', 'size' => 10, 'mtime' => 1, 'compressed' => false, 'rotated' => false],
        ], 'roots' => ['/var/log/nginx'], 'logrotate' => '']);
        $files = $this->getJson('/api/v1/logs')->assertOk()->json('data.files');
        $this->assertSame(['/var/log/nginx/error.log', '/var/log/nginx/shop-test.access.log', '/var/log/nginx/shop-test.access.log.2.gz'], array_column($files, 'path'));
        $this->assertSame('Shop', $files[1]['website']['name']);
        // the rotated copy belongs to the same site
        $this->assertSame('Shop', $files[2]['website']['name']);
        $this->assertNull($files[0]['website']);

        $this->getJson('/api/v1/logs/read?path=/var/log/nginx/error.log&mode=follow&after=40&filter[status]=5xx&filter[ip]=10.0.0.1')->assertOk();
        $params = collect($this->agent->calls)->where(0, 'log.read')->last()[1];
        $this->assertSame(40, $params['after']);
        $this->assertSame('follow', $params['mode']);
        $this->assertEquals((object) ['status' => '5xx', 'ip' => '10.0.0.1'], $params['filter']);

        // the agent decides what is readable, its refusal comes through as is
        $this->agent->on('log.read', new AgentException('path not allowed by policy: /etc/shadow is outside the log roots', 'path_denied'));
        $this->getJson('/api/v1/logs/read?path=/etc/shadow')->assertStatus(422)->assertJsonPath('message', 'path not allowed by policy: /etc/shadow is outside the log roots');
        $this->getJson('/api/v1/logs/read?path=relative.log')->assertStatus(400);
        $this->getJson('/api/v1/logs/read?path=/var/log/nginx/error.log&filter[status]=abc')->assertStatus(400);
    }

    public function test_notifications_can_be_read_and_cleared(): void
    {
        $this->actingAs(User::factory()->create());
        $a = PanelNotification::raise('error', 'A', null, 'deployment');
        PanelNotification::raise('warning', 'B', null, 'ssl');
        PanelNotification::raiseOnce('x', 'info', 'C', null, 'monitoring');

        $res = $this->getJson('/api/v1/notifications')->assertOk();
        $this->assertSame(3, $res->json('data.unread'));
        // the dedupe key is bookkeeping, not shown
        $this->assertEquals([], $res->json('data.notifications.data.0.context'));

        $this->postJson('/api/v1/notifications/read', ['ids' => [$a->id]])->assertOk()->assertJsonPath('data.unread', 2);
        // newest first, the read one left out
        $this->assertSame(['C', 'B'], array_column($this->getJson('/api/v1/notifications?unread=1')->json('data.notifications.data'), 'title'));
        $this->deleteJson('/api/v1/notifications/read')->assertOk()->assertJsonPath('data.deleted', 1);
        $this->postJson('/api/v1/notifications/read')->assertOk()->assertJsonPath('data.unread', 0);
        $this->assertSame(2, PanelNotification::count());
    }
}
