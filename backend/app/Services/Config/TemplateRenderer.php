<?php

namespace App\Services\Config;

/**
 * Tiny template language for nginx snippets:
 *
 *   {{ name }}            value, must be a safe nginx token (see token())
 *   {{{ name }}}          raw, multi line (custom directives). parsed with the whole file later
 *   {{#if name}}..{{else}}..{{/if}}
 *   {{#each list}}..{{ this }} / {{ this.key }}..{{/each}}
 *
 * Anything else in the template ($uri, regexes, braces) passes through untouched.
 * Values are checked instead of escaped: a ; { } quote or newline in a domain or
 * path is never what the admin meant, so we refuse instead of producing a config
 * that does something else.
 */
class TemplateRenderer
{
    const TAG = '/\{\{\{\s*([\w.]+)\s*\}\}\}|\{\{\s*(#if|#each|else|\/if|\/each)\s*([\w.]*)\s*\}\}|\{\{\s*([\w.]+)\s*\}\}/';

    public function render(string $template, array $vars): string
    {
        $tokens = $this->tokenize($template);
        $pos = 0;
        $tree = $this->parse($tokens, $pos, null);
        return $this->evaluate($tree, $vars);
    }

    /**
     * Header comments at the top of a template file:  # key: value
     */
    public static function meta(string $template): array
    {
        $meta = [];
        foreach (explode("\n", $template) as $line) {
            if (! preg_match('/^#\s*([a-z_]+):\s*(.*)$/', trim($line), $m)) {
                break;
            }
            $meta[$m[1]] = trim($m[2]);
        }
        return $meta;
    }

    /**
     * Template body without the meta header.
     */
    public static function body(string $template): string
    {
        $lines = explode("\n", $template);
        while ($lines && preg_match('/^#\s*[a-z_]+:/', trim($lines[0]))) {
            array_shift($lines);
        }
        return ltrim(implode("\n", $lines), "\n");
    }

    public static function token(mixed $value, string $name = 'value'): string
    {
        if (is_bool($value)) {
            return $value ? 'on' : 'off';
        }
        $value = (string) $value;
        if ($value === '') {
            throw new TemplateException("{$name} is empty");
        }
        if (preg_match('/[\s;{}"\'`#$\\\\]/', $value)) {
            throw new TemplateException("{$name} contains characters that are not allowed in nginx config: " . json_encode($value));
        }
        return $value;
    }

    protected function tokenize(string $template): array
    {
        // a block tag alone on its line shouldn't leave an empty line behind
        $template = preg_replace('/^[ \t]*(\{\{\s*(?:#if|#each|else|\/if|\/each)[^}]*\}\})[ \t]*\n/m', '$1', $template);
        $tokens = [];
        $offset = 0;
        preg_match_all(self::TAG, $template, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        foreach ($matches as $m) {
            [$whole, $at] = $m[0];
            if ($at > $offset) {
                $tokens[] = ['text', substr($template, $offset, $at - $offset)];
            }
            if (($m[1][0] ?? '') !== '') {
                $tokens[] = ['raw', $m[1][0]];
            } elseif (($m[2][0] ?? '') !== '') {
                $tokens[] = [$m[2][0], $m[3][0] ?? ''];
            } else {
                $tokens[] = ['var', $m[4][0]];
            }
            $offset = $at + strlen($whole);
        }
        if ($offset < strlen($template)) {
            $tokens[] = ['text', substr($template, $offset)];
        }
        return $tokens;
    }

    protected function parse(array $tokens, int &$pos, ?string $until): array
    {
        $nodes = [];
        while ($pos < count($tokens)) {
            [$type, $value] = $tokens[$pos++];
            switch ($type) {
                case '#if':
                    $then = $this->parse($tokens, $pos, 'if');
                    $else = [];
                    if (($tokens[$pos - 1][0] ?? null) === 'else') {
                        $else = $this->parse($tokens, $pos, 'if');
                    }
                    $nodes[] = ['if', $value, $then, $else];
                    break;
                case '#each':
                    $nodes[] = ['each', $value, $this->parse($tokens, $pos, 'each')];
                    break;
                case 'else':
                    if ($until !== 'if') {
                        throw new TemplateException('{{else}} outside of {{#if}}');
                    }
                    return $nodes;
                case '/if':
                case '/each':
                    if ($until !== substr($type, 1)) {
                        throw new TemplateException("unexpected {{{$type}}}");
                    }
                    return $nodes;
                default:
                    $nodes[] = [$type, $value];
            }
        }
        if ($until !== null) {
            throw new TemplateException("{{#{$until}}} is never closed");
        }
        return $nodes;
    }

    protected function evaluate(array $nodes, array $vars): string
    {
        $out = '';
        foreach ($nodes as $node) {
            switch ($node[0]) {
                case 'text':
                    $out .= $node[1];
                    break;
                case 'var':
                    $out .= static::token($this->lookup($vars, $node[1]), $node[1]);
                    break;
                case 'raw':
                    $out .= rtrim((string) $this->lookup($vars, $node[1], true));
                    break;
                case 'if':
                    $value = $this->lookup($vars, $node[1], true);
                    $out .= $this->evaluate(! empty($value) ? $node[2] : $node[3], $vars);
                    break;
                case 'each':
                    foreach ((array) $this->lookup($vars, $node[1], true) as $item) {
                        $out .= $this->evaluate($node[2], [...$vars, 'this' => $item]);
                    }
                    break;
            }
        }
        return $out;
    }

    protected function lookup(array $vars, string $name, bool $optional = false): mixed
    {
        $value = data_get($vars, $name);
        if ($value === null && ! $optional) {
            throw new TemplateException("{$name} is not set");
        }
        return $value;
    }
}
