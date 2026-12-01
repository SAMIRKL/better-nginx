<?php

namespace App\Services\Config;

/**
 * A list of file changes that go through the deployment pipeline together.
 * Either all of them end up live or none of them does (the agent restores on failure).
 */
class ChangeSet
{
    /** @var array<int, array{path: string, action: string, content: ?string, rename_to: ?string, link_target: ?string, hook: bool, overwrite: bool}> */
    public array $changes = [];

    public function __construct(
        public string $target = 'nginx', // nginx | php
        public ?string $phpBinary = null,
        public ?string $phpUnit = null,
    ) {
    }

    public function write(string $path, string $content): self
    {
        $this->changes[] = ['path' => $path, 'action' => 'write', 'content' => $content, 'rename_to' => null, 'link_target' => null, 'hook' => false, 'overwrite' => false];
        return $this;
    }

    public function delete(string $path): self
    {
        $this->changes[] = ['path' => $path, 'action' => 'delete', 'content' => null, 'rename_to' => null, 'link_target' => null, 'hook' => false, 'overwrite' => false];
        return $this;
    }

    public function rename(string $path, string $to): self
    {
        $this->changes[] = ['path' => $path, 'action' => 'rename', 'content' => null, 'rename_to' => $to, 'link_target' => null, 'hook' => false, 'overwrite' => false];
        return $this;
    }

    /**
     * The include file that plugs our managed dir into nginx.conf. It lives outside
     * the managed dir (conf.d/, sites-enabled/), so validation needs to know it's ours.
     */
    public function hook(string $path, string $content): self
    {
        $this->changes[] = ['path' => $path, 'action' => 'write', 'content' => $content, 'rename_to' => null, 'link_target' => null, 'hook' => true, 'overwrite' => false];
        return $this;
    }

    /**
     * Write over a file that was changed outside the panel. Only after the admin
     * looked at the outside version and confirmed.
     */
    public function overwriteExternal(string $path, string $content): self
    {
        $this->changes[] = ['path' => $path, 'action' => 'write', 'content' => $content, 'rename_to' => null, 'link_target' => null, 'hook' => false, 'overwrite' => true];
        return $this;
    }

    public function merge(ChangeSet $other): self
    {
        foreach ($other->changes as $change) {
            $this->changes[] = $change;
        }
        return $this;
    }

    public function paths(): array
    {
        $paths = [];
        foreach ($this->changes as $c) {
            $paths[] = $c['path'];
            if ($c['rename_to']) {
                $paths[] = $c['rename_to'];
            }
        }
        return array_values(array_unique($paths));
    }

    public function isEmpty(): bool
    {
        return $this->changes === [];
    }
}
