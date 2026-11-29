<?php

namespace App\Services\Nginx\Parser;

/**
 * Hand written parser for nginx config syntax, following ngx_conf_read_token()
 * closely enough that whatever nginx accepts we accept too.
 *
 * It never throws on bad input. Syntax errors end up in Document::$errors with
 * line/column, and the tree contains whatever was parsed before the error.
 */
class Parser
{
    protected string $src = '';
    protected int $len = 0;
    protected int $pos = 0;
    protected int $line = 1;
    protected int $lineStart = 0;
    protected Document $doc;

    public function parse(string $source, ?string $path = null): Document
    {
        $this->src = $source;
        $this->len = strlen($source);
        $this->pos = 0;
        $this->line = 1;
        $this->lineStart = 0;
        $this->doc = new Document($source, $path);

        try {
            $this->block($this->doc->children, false);
        } catch (SyntaxError $e) {
            $this->doc->errors[] = ['message' => $e->getMessage(), 'line' => $e->errLine, 'column' => $e->errColumn];
        }

        return $this->doc;
    }

    /**
     * Statements until '}' (inBlock) or EOF, appended straight into $nodes so a
     * syntax error still leaves the part we did parse in the tree.
     *
     * @param array<int, Directive|Comment> $nodes
     */
    protected function block(array &$nodes, bool $inBlock): void
    {
        while (true) {
            $tok = $this->token();

            if ($tok === null) {
                if ($inBlock) {
                    throw $this->error('unexpected end of file, expecting "}"');
                }
                return;
            }

            [$type, $value, $raw, $line, $col, $start] = $tok;

            if ($type === 'comment') {
                $nodes[] = new Comment($value, $line, $start, $this->pos);
                continue;
            }
            if ($type === '}') {
                if (! $inBlock) {
                    throw $this->error('unexpected "}"', $line, $col);
                }
                return;
            }
            if ($type === ';' || $type === '{') {
                throw $this->error('unexpected "' . $type . '"', $line, $col);
            }

            // directive name, then args until ; or {
            $directive = new Directive($value, [], $line, $col, $start);
            while (true) {
                $next = $this->token();
                if ($next === null) {
                    throw $this->error('unexpected end of file, expecting ";" or "}"');
                }
                [$ntype, $nvalue, $nraw] = $next;
                if ($ntype === 'comment') {
                    // nginx allows a comment between args, nothing to keep there
                    continue;
                }
                if ($ntype === ';') {
                    $directive->end = $this->pos;
                    $nodes[] = $directive;
                    break;
                }
                if ($ntype === '}') {
                    throw $this->error('unexpected "}"', $next[3], $next[4]);
                }
                if ($ntype === '{') {
                    $nodes[] = $directive;
                    if (str_ends_with($directive->name, '_by_lua_block') || $directive->name === 'lua_block') {
                        $directive->raw = $this->rawBlock();
                        $this->doc->notes[] = 'line ' . $line . ': ' . $directive->name . ' body kept as raw lua';
                    } else {
                        $directive->children = [];
                        $this->block($directive->children, true);
                    }
                    $directive->end = $this->pos;
                    break;
                }
                $directive->args[] = $nvalue;
                $directive->rawArgs[] = $nraw;
            }
        }
    }

    /**
     * Next token or null at EOF.
     * Returns [type, value, raw, line, column, startOffset]
     */
    protected function token(): ?array
    {
        $this->skipSpace();
        if ($this->pos >= $this->len) {
            return null;
        }

        $line = $this->line;
        $col = $this->pos - $this->lineStart + 1;
        $start = $this->pos;
        $ch = $this->src[$this->pos];

        if ($ch === '#') {
            $end = strpos($this->src, "\n", $this->pos);
            $end = $end === false ? $this->len : $end;
            $text = substr($this->src, $this->pos + 1, $end - $this->pos - 1);
            $this->pos = $end;
            return ['comment', rtrim($text, "\r"), '#' . $text, $line, $col, $start];
        }

        if ($ch === ';' || $ch === '{' || $ch === '}') {
            $this->pos++;
            return [$ch, $ch, $ch, $line, $col, $start];
        }

        if ($ch === '"' || $ch === "'") {
            $quote = $ch;
            $this->pos++;
            $value = '';
            while (true) {
                if ($this->pos >= $this->len) {
                    throw $this->error('unterminated quoted string', $line, $col);
                }
                $c = $this->src[$this->pos];
                if ($c === '\\' && $this->pos + 1 < $this->len) {
                    $value .= $this->unescape($this->src[$this->pos + 1]);
                    $this->pos += 2;
                    continue;
                }
                if ($c === "\n") {
                    $this->newline();
                }
                if ($c === $quote) {
                    $this->pos++;
                    break;
                }
                $value .= $c;
                $this->pos++;
            }
            return ['word', $value, substr($this->src, $start, $this->pos - $start), $line, $col, $start];
        }

        // plain word. `${var}` keeps its braces, `\x` escapes a char
        $value = '';
        while ($this->pos < $this->len) {
            $c = $this->src[$this->pos];
            if ($c === '\\' && $this->pos + 1 < $this->len) {
                // same rule as ngx_conf_read_token: only these are unescaped, "\." in a regex stays
                $value .= $this->unescape($this->src[$this->pos + 1]);
                $this->pos += 2;
                continue;
            }
            if ($c === '$' && ($this->src[$this->pos + 1] ?? '') === '{') {
                $close = strpos($this->src, '}', $this->pos);
                if ($close === false) {
                    throw $this->error('unterminated variable', $line, $col);
                }
                $value .= substr($this->src, $this->pos, $close - $this->pos + 1);
                $this->pos = $close + 1;
                continue;
            }
            if (ctype_space($c) || $c === ';' || $c === '{' || $c === '}') {
                break;
            }
            // a quote in the middle of a word is just a char for nginx
            $value .= $c;
            $this->pos++;
        }
        return ['word', $value, substr($this->src, $start, $this->pos - $start), $line, $col, $start];
    }

    protected function unescape(string $n): string
    {
        return match ($n) {
            '"', "'", '\\' => $n,
            't' => "\t",
            'n' => "\n",
            'r' => "\r",
            default => '\\' . $n,
        };
    }

    protected function skipSpace(): void
    {
        while ($this->pos < $this->len) {
            $c = $this->src[$this->pos];
            if ($c === "\n") {
                $this->pos++;
                $this->line++;
                $this->lineStart = $this->pos;
            } elseif ($c === ' ' || $c === "\t" || $c === "\r") {
                $this->pos++;
            } else {
                return;
            }
        }
    }

    protected function newline(): void
    {
        $this->line++;
        $this->lineStart = $this->pos + 1;
    }

    /**
     * Raw lua body. Counts braces, skips lua strings and comments so a "}" in a
     * string doesn't end the block early. Returns the text between the braces.
     */
    protected function rawBlock(): string
    {
        $startLine = $this->line;
        $start = $this->pos;
        $depth = 1;
        while ($this->pos < $this->len) {
            $c = $this->src[$this->pos];
            if ($c === "\n") {
                $this->newline();
                $this->pos++;
                continue;
            }
            if ($c === '-' && ($this->src[$this->pos + 1] ?? '') === '-') {
                $end = strpos($this->src, "\n", $this->pos);
                $this->pos = $end === false ? $this->len : $end;
                continue;
            }
            if ($c === '"' || $c === "'") {
                $this->pos++;
                while ($this->pos < $this->len && $this->src[$this->pos] !== $c) {
                    if ($this->src[$this->pos] === '\\') {
                        $this->pos++;
                    } elseif ($this->src[$this->pos] === "\n") {
                        $this->newline();
                    }
                    $this->pos++;
                }
                $this->pos++;
                continue;
            }
            if ($c === '{') {
                $depth++;
            } elseif ($c === '}') {
                $depth--;
                if ($depth === 0) {
                    $body = substr($this->src, $start, $this->pos - $start);
                    $this->pos++;
                    return $body;
                }
            }
            $this->pos++;
        }
        throw $this->error('unexpected end of file inside lua block', $startLine, 1);
    }

    protected function error(string $message, ?int $line = null, ?int $column = null): SyntaxError
    {
        return new SyntaxError(
            $message,
            $line ?? $this->line,
            $column ?? ($this->pos - $this->lineStart + 1),
        );
    }
}
