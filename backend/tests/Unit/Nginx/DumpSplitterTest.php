<?php

namespace Tests\Unit\Nginx;

use App\Services\Nginx\DumpSplitter;
use PHPUnit\Framework\TestCase;

class DumpSplitterTest extends TestCase
{
    public function test_splits_files_and_strips_the_extra_newline(): void
    {
        $dump = "# configuration file /etc/nginx/nginx.conf:\nevents {}\nhttp { include /etc/nginx/conf.d/*.conf; }\n\n"
            . "# configuration file /etc/nginx/conf.d/a.conf:\nserver { listen 80; }\n"
            . "# configuration file /etc/nginx/conf.d/no-newline.conf:\nupstream u { server 1.2.3.4; }\n";
        $files = DumpSplitter::split($dump);
        $this->assertSame(['/etc/nginx/nginx.conf', '/etc/nginx/conf.d/a.conf', '/etc/nginx/conf.d/no-newline.conf'], array_keys($files));
        $this->assertSame("events {}\nhttp { include /etc/nginx/conf.d/*.conf; }\n", $files['/etc/nginx/nginx.conf']);
        $this->assertSame('server { listen 80; }', $files['/etc/nginx/conf.d/a.conf']);
    }

    public function test_real_sandbox_dump_round_trips(): void
    {
        $fixture = json_decode(file_get_contents(__DIR__ . '/../../Fixtures/agent/sandbox.json'), true);
        $files = DumpSplitter::split($fixture['nginx.dump []']['config']);
        $this->assertArrayHasKey('/etc/nginx/nginx.conf', $files);
        $this->assertArrayHasKey('/etc/nginx/sites-enabled/blog.test', $files);
        // the content must be byte-identical to what's on disk (file.stat sha256)
        $stats = collect(array_values(array_filter($fixture, fn ($v, $k) => str_starts_with($k, 'file.stat'), ARRAY_FILTER_USE_BOTH))[0])->keyBy('path');
        foreach ($files as $path => $content) {
            $this->assertSame($stats[$path]['sha256'], hash('sha256', $content), $path);
        }
    }

    public function test_diagnostics(): void
    {
        $d = DumpSplitter::diagnostics("nginx: [warn] conflicting server name \"a.test\" on 0.0.0.0:80, ignored\nnginx: [emerg] unknown directive \"foo\" in /etc/nginx/conf.d/x.conf:3\nnginx: configuration file /etc/nginx/nginx.conf test failed");
        $this->assertCount(2, $d);
        $this->assertSame('warn', $d[0]['level']);
        $this->assertSame(['/etc/nginx/conf.d/x.conf', 3], [$d[1]['file'], $d[1]['line']]);
    }
}
