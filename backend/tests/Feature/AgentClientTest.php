<?php

namespace Tests\Feature;

use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use Tests\TestCase;

/**
 * The real client against a real unix socket. The "agent" is a tiny php process that
 * starts listening after a delay, like the agent coming back from its restart after
 * an update.
 */
class AgentClientTest extends TestCase
{
    private string $dir;
    private $proc = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/bn-agent-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
        file_put_contents($this->dir . '/key', str_repeat('ab', 32) . "\n");
    }

    protected function tearDown(): void
    {
        if ($this->proc) {
            proc_terminate($this->proc);
            proc_close($this->proc);
        }
        array_map('unlink', glob($this->dir . '/*'));
        rmdir($this->dir);
        parent::tearDown();
    }

    /** answers one request with {"ok":true} after $delay seconds; $stale leaves a dead socket file meanwhile */
    private function agentAfter(float $delay, bool $stale = false, bool $answer = true): string
    {
        $sock = $this->dir . '/agent.sock';
        if ($stale) {
            $s = stream_socket_server('unix://' . $sock);
            fclose($s); // the file stays, nobody listens: curl error 7
        }
        $code = <<<'PHP'
            [$sock, $delay, $log, $answer] = array_slice($argv, 1);
            usleep((int) ($delay * 1e6));
            @unlink($sock);
            $srv = stream_socket_server('unix://' . $sock);
            $c = stream_socket_accept($srv, 10);
            $req = '';
            while (! str_contains($req, "\r\n\r\n")) $req .= fread($c, 8192);
            preg_match('/content-length: (\d+)/i', $req, $m);
            $body = substr($req, strpos($req, "\r\n\r\n") + 4);
            while (strlen($body) < (int) $m[1]) $body .= fread($c, 8192);
            file_put_contents($log, $body . "\n", FILE_APPEND);
            if (! $answer) { sleep(5); exit; }
            // a second connection would mean the client sent the op twice
            $out = json_encode(['ok' => true, 'data' => ['pong' => true]]);
            fwrite($c, "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: " . strlen($out) . "\r\nConnection: close\r\n\r\n" . $out);
            fclose($c);
            PHP;
        $this->proc = proc_open([PHP_BINARY, '-r', $code, $sock, (string) $delay, $this->dir . '/request.json', $answer ? '1' : ''], [], $pipes);
        return $sock;
    }

    public function test_a_job_waits_for_the_agent_to_come_back(): void
    {
        $sock = $this->agentAfter(1.0);
        $started = microtime(true);
        $data = (new AgentClient($sock, $this->dir . '/key', 5, 10))->call('ping');

        $this->assertSame(['pong' => true], $data);
        $this->assertGreaterThan(0.9, microtime(true) - $started);
        $this->assertSame('ping', json_decode(trim(file_get_contents($this->dir . '/request.json')), true)['op']);
    }

    public function test_a_dead_socket_file_is_waited_for_too(): void
    {
        $sock = $this->agentAfter(1.0, stale: true);
        $this->assertSame(['pong' => true], (new AgentClient($sock, $this->dir . '/key', 5, 10))->call('ping'));
    }

    public function test_web_requests_do_not_wait(): void
    {
        $sock = $this->agentAfter(2.0);
        $started = microtime(true);
        try {
            (new AgentClient($sock, $this->dir . '/key', 5, 0))->call('ping');
            $this->fail('no agent, should throw');
        } catch (AgentException $e) {
            $this->assertSame('agent_unavailable', $e->errorCode);
            $this->assertStringContainsString('does not exist', $e->getMessage());
        }
        $this->assertLessThan(0.5, microtime(true) - $started);
    }

    public function test_a_timeout_is_not_retried(): void
    {
        // the agent got the op and is still working on it: sending it again could run it twice
        $sock = $this->agentAfter(0, answer: false);
        usleep(300_000);
        $started = microtime(true);
        try {
            (new AgentClient($sock, $this->dir . '/key', 1, 10))->call('nginx.reload');
            $this->fail('timed out, should throw');
        } catch (AgentException $e) {
            $this->assertSame('agent_unavailable', $e->errorCode);
        }
        $this->assertLessThan(3, microtime(true) - $started);
        $this->assertCount(1, file($this->dir . '/request.json', FILE_SKIP_EMPTY_LINES));
    }

    public function test_it_gives_up_after_the_grace_period(): void
    {
        $started = microtime(true);
        try {
            (new AgentClient($this->dir . '/agent.sock', $this->dir . '/key', 5, 1))->call('ping');
            $this->fail('no agent, should throw');
        } catch (AgentException $e) {
            $this->assertSame('agent_unavailable', $e->errorCode);
        }
        $this->assertGreaterThan(0.9, microtime(true) - $started);
        $this->assertLessThan(2.5, microtime(true) - $started);
    }
}
