<?php

namespace App\Services\Nginx\Parser;

/**
 * Parse result for one file. The original source is kept as-is, the tree only
 * points into it. Printing the document gives back the exact same bytes.
 */
class Document
{
    /** @var array<int, Directive|Comment> */
    public array $children = [];

    /** @var array<int, array{message: string, line: int, column: int}> */
    public array $errors = [];

    /** @var string[] non fatal notes (lua blocks, etc) */
    public array $notes = [];

    public function __construct(public string $source, public ?string $path = null)
    {
    }

    public function ok(): bool
    {
        return $this->errors === [];
    }

    public function __toString(): string
    {
        return $this->source;
    }

    /**
     * Original text of a node, byte for byte.
     */
    public function textOf(Directive|Comment $node): string
    {
        return substr($this->source, $node->start, $node->end - $node->start);
    }

    /**
     * Replace one node's text and return the new source. The rest of the file
     * (comments, indentation, odd spacing) stays untouched.
     */
    public function splice(Directive|Comment $node, string $replacement): string
    {
        return substr($this->source, 0, $node->start) . $replacement . substr($this->source, $node->end);
    }

    /**
     * Walk every directive depth first. Callback gets (directive, parents[]).
     */
    public function walk(callable $fn): void
    {
        $visit = function (array $nodes, array $parents) use (&$visit, $fn) {
            foreach ($nodes as $node) {
                if (! $node instanceof Directive) {
                    continue;
                }
                $fn($node, $parents);
                if ($node->children !== null) {
                    $visit($node->children, [...$parents, $node]);
                }
            }
        };
        $visit($this->children, []);
    }

    /**
     * @return Directive[]
     */
    public function directives(?string $name = null): array
    {
        return array_values(array_filter(
            $this->children,
            fn ($c) => $c instanceof Directive && ($name === null || $c->name === $name)
        ));
    }
}
