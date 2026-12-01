<?php

namespace Tests\Support;

/**
 * In-memory files behind FakeAgentClient for config engine tests. config.deploy
 * follows the agent's rules: expected_sha256 preconditions (null = don't check,
 * '' = must not exist), all-or-nothing, test_only never changes anything.
 * The real thing is covered by tests/integration against the docker sandbox.
 */
class FakeDisk
{
    public array $files = [];
    public array $deploys = [];
    /** set to a string to make the next "nginx -t" fail with that output */
    public ?string $failTest = null;
    public ?string $failReload = null;

    public function __construct(public FakeAgentClient $agent)
    {
        $agent->on('file.stat', fn ($p) => array_map(fn ($path) => $this->stat($path), $p['paths']));
        $agent->on('file.read', fn ($p) => $this->stat($p['path']) + ['content' => $this->files[$p['path']] ?? null]);
        $agent->on('config.deploy', fn ($p) => $this->deploy($p));
    }

    public function put(string $path, string $content): self
    {
        $this->files[$path] = $content;
        return $this;
    }

    public function stat(string $path): array
    {
        if (! array_key_exists($path, $this->files)) {
            return ['path' => $path, 'exists' => false, 'size' => 0, 'mtime' => 0];
        }
        return ['path' => $path, 'exists' => true, 'size' => strlen($this->files[$path]), 'mtime' => time(), 'sha256' => hash('sha256', $this->files[$path])];
    }

    protected function deploy(array $p): array
    {
        $this->deploys[] = $p;
        $conflicts = [];
        foreach ($p['changes'] as $c) {
            $expected = $c['expected_sha256'] ?? null;
            if ($expected === null) continue;
            $current = isset($this->files[$c['path']]) ? hash('sha256', $this->files[$c['path']]) : '';
            if ($current !== $expected) {
                $conflicts[] = $c['path'];
            }
        }
        if ($conflicts) {
            return ['status' => 'conflict', 'files' => [], 'restore_status' => 'not_needed', 'conflicts' => $conflicts];
        }

        $before = $this->files;
        foreach ($p['changes'] as $c) {
            match ($c['action']) {
                'write' => $this->files[$c['path']] = $c['content'],
                'delete' => $this->forget($c['path']),
                'rename' => $this->move($c['path'], $c['rename_to']),
            };
        }

        if ($this->failTest !== null) {
            $this->files = $before;
            return ['status' => 'failed_test', 'files' => [], 'test' => ['ok' => false, 'output' => $this->failTest], 'restore_status' => 'restored', 'restore_test' => ['ok' => true, 'output' => 'ok']];
        }
        if ($p['test_only'] ?? false) {
            $this->files = $before;
            return ['status' => 'tested', 'files' => [], 'test' => ['ok' => true, 'output' => 'syntax is ok'], 'restore_status' => 'restored'];
        }
        if ($this->failReload !== null) {
            $this->files = $before;
            return ['status' => 'failed_reload', 'files' => [], 'test' => ['ok' => true, 'output' => 'syntax is ok'], 'reload' => ['ok' => false, 'output' => $this->failReload], 'restore_status' => 'restored', 'warnings' => [$this->failReload]];
        }
        return ['status' => 'succeeded', 'files' => [], 'test' => ['ok' => true, 'output' => 'syntax is ok'], 'reload' => ['ok' => true, 'output' => ''], 'restore_status' => 'not_needed'];
    }

    protected function forget(string $path): void
    {
        unset($this->files[$path]);
    }

    protected function move(string $from, string $to): void
    {
        $this->files[$to] = $this->files[$from];
        unset($this->files[$from]);
    }
}
