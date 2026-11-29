<?php

namespace Tests\Support;

use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;

/**
 * Replays agent responses recorded from the docker sandbox
 * (tests/Fixtures/agent/*.json, made with `php artisan bn:record-agent`).
 * Unknown calls fail loudly, so a test can't silently pass on missing data.
 */
class FakeAgentClient extends AgentClient
{
    public array $calls = [];
    protected array $responses = [];
    protected array $overrides = [];

    public function __construct(?string $fixture = 'sandbox')
    {
        parent::__construct('/nonexistent.sock', '/nonexistent.key');
        if ($fixture) {
            $this->responses = json_decode(file_get_contents(base_path("tests/Fixtures/agent/{$fixture}.json")), true);
        }
    }

    public static function responseKey(string $op, array $params): string
    {
        ksort($params);
        return $op . ' ' . json_encode($params, JSON_UNESCAPED_SLASHES);
    }

    /**
     * Force a response (array) or failure (AgentException) for an op, any params.
     */
    public function on(string $op, array|AgentException|\Closure $response): self
    {
        $this->overrides[$op] = $response;
        return $this;
    }

    public function call(string $op, array $params = [], ?int $timeout = null): array
    {
        $this->calls[] = [$op, $params];
        if (isset($this->overrides[$op])) {
            $r = $this->overrides[$op];
            if ($r instanceof \Closure) {
                $r = $r($params);
            }
            if ($r instanceof AgentException) {
                throw $r;
            }
            return $r;
        }
        $key = static::responseKey($op, $params);
        if (! array_key_exists($key, $this->responses)) {
            throw new \RuntimeException("FakeAgentClient: no recorded response for {$key}");
        }
        $r = $this->responses[$key];
        if (isset($r['__error'])) {
            throw new AgentException($r['__error']['message'], $r['__error']['code'], $r['__error']['details'] ?? []);
        }
        return $r;
    }

    public function called(string $op): int
    {
        return count(array_filter($this->calls, fn ($c) => $c[0] === $op));
    }
}
