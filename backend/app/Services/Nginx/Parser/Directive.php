<?php

namespace App\Services\Nginx\Parser;

/**
 * One directive: `listen 80 default_server;` or a block `server { ... }`.
 *
 * start/end are byte offsets into the original source, so callers can cut the
 * exact original text out (or splice a replacement in) without re-printing.
 */
class Directive
{
    /** @var array<int, Directive|Comment>|null null for simple directives */
    public ?array $children = null;

    // raw body of *_by_lua_block, those are lua and we don't parse them
    public ?string $raw = null;

    public function __construct(
        public string $name,
        /** @var string[] unquoted values */
        public array $args,
        public int $line,
        public int $column,
        public int $start,
        public int $end = 0,
        /** @var string[] args exactly as written (with quotes) */
        public array $rawArgs = [],
    ) {
    }

    public function isBlock(): bool
    {
        return $this->children !== null || $this->raw !== null;
    }

    /**
     * @return Directive[]
     */
    public function directives(?string $name = null): array
    {
        $out = [];
        foreach ($this->children ?? [] as $child) {
            if ($child instanceof Directive && ($name === null || $child->name === $name)) {
                $out[] = $child;
            }
        }
        return $out;
    }

    public function first(string $name): ?Directive
    {
        foreach ($this->children ?? [] as $child) {
            if ($child instanceof Directive && $child->name === $name) {
                return $child;
            }
        }
        return null;
    }

    public function arg(int $i = 0): ?string
    {
        return $this->args[$i] ?? null;
    }

    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'args' => $this->args,
            'line' => $this->line,
            'block' => $this->children === null ? null : array_map(fn ($c) => $c->toArray(), $this->children),
            'raw' => $this->raw,
        ];
    }
}
