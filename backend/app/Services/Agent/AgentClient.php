<?php

namespace App\Services\Agent;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Http\Client\ConnectionException;

/**
 * Talks to better-nginx-agent over its unix socket.
 *
 * Every request body is signed with the shared key (see docs/SECURITY_MODEL.md).
 * The agent only knows a fixed list of ops, so this class is intentionally dumb:
 * call('nginx.test') and get the data array back, or an AgentException.
 */
class AgentClient
{
    protected ?string $key = null;

    public function __construct(
        protected string $socket,
        protected string $keyFile,
        protected int $timeout = 30,
    ) {
    }

    public function call(string $op, array $params = [], ?int $timeout = null): array
    {
        $body = json_encode([
            'op' => $op,
            // (object) so an empty params goes out as {} and not []
            'params' => (object) $params,
            'request_id' => (string) Str::uuid(),
            'ts' => time(),
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        $ts = (string) time();
        $signature = hash_hmac('sha256', $ts . "\n" . $body, $this->key());

        if (! file_exists($this->socket)) {
            throw AgentException::unavailable('socket ' . $this->socket . ' does not exist (is better-nginx-agent running?)');
        }

        try {
            $response = Http::withOptions(['curl' => [CURLOPT_UNIX_SOCKET_PATH => $this->socket]])
                ->timeout($timeout ?? $this->timeout)
                ->withHeaders(['X-BN-Timestamp' => $ts, 'X-BN-Signature' => $signature])
                ->withBody($body, 'application/json')
                ->post('http://agent/v1/op');
        } catch (ConnectionException $e) {
            throw AgentException::unavailable($e->getMessage());
        }

        $json = $response->json();
        if (! is_array($json)) {
            Log::warning('agent returned non json', ['op' => $op, 'status' => $response->status()]);
            throw new AgentException('Agent returned an unexpected response (HTTP ' . $response->status() . ')', 'bad_response');
        }

        if (! ($json['ok'] ?? false)) {
            $error = $json['error'] ?? [];
            throw new AgentException(
                $error['message'] ?? 'Agent operation failed',
                $error['code'] ?? 'agent_error',
                $error['details'] ?? [],
            );
        }

        return $json['data'] ?? [];
    }

    /**
     * Cheap check used by the dashboard / status bar.
     */
    public function available(): bool
    {
        try {
            $this->call('ping', [], 3);
            return true;
        } catch (AgentException) {
            return false;
        }
    }

    protected function key(): string
    {
        if ($this->key !== null) {
            return $this->key;
        }
        if (! is_readable($this->keyFile)) {
            throw AgentException::unavailable('key file ' . $this->keyFile . ' is not readable by the panel user');
        }
        // key file holds hex, trim the newline editors like to add
        $this->key = trim((string) file_get_contents($this->keyFile));
        return $this->key;
    }
}
