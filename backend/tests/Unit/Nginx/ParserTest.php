<?php

namespace Tests\Unit\Nginx;

use App\Services\Nginx\Parser\Comment;
use App\Services\Nginx\Parser\Parser;
use PHPUnit\Framework\TestCase;

class ParserTest extends TestCase
{
    protected function parse(string $src)
    {
        return (new Parser())->parse($src);
    }

    public function test_round_trip_keeps_every_byte(): void
    {
        $src = "# top comment\nuser  www-data;\n\nhttp {\n\tinclude mime.types; # trailing\n    server {\n        listen 80;\n    }\n}\n";
        $doc = $this->parse($src);
        $this->assertTrue($doc->ok());
        $this->assertSame($src, (string) $doc);
        $this->assertInstanceOf(Comment::class, $doc->children[0]);
        $this->assertSame(' top comment', $doc->children[0]->text);
    }

    public function test_nested_blocks_and_args(): void
    {
        $doc = $this->parse('http { server { listen 443 ssl; server_name a.test b.test; location /x { return 200; } } }');
        $server = $doc->directives('http')[0]->first('server');
        $this->assertSame(['443', 'ssl'], $server->first('listen')->args);
        $this->assertSame(['a.test', 'b.test'], $server->first('server_name')->args);
        $this->assertSame(['/x'], $server->first('location')->args);
        $this->assertSame(1, $server->line);
    }

    public function test_quotes_escapes_and_regex_like_nginx(): void
    {
        $doc = $this->parse("location ~ \\.php\$ { add_header X \"a\\\"b; c\"; add_header Y 'it''s'; rewrite ^/(.*)\\\$ /\$1 last; set \$v \${host}x; }");
        $loc = $doc->children[0];
        // backslash before anything other than quote/backslash/t/n/r stays, regexes need it
        $this->assertSame(['~', '\\.php$'], $loc->args);
        $this->assertSame(['X', 'a"b; c'], $loc->children[0]->args);
        $this->assertSame(['$v', '${host}x'], $loc->children[3]->args);
        $this->assertSame('"a\\"b; c"', $loc->children[0]->rawArgs[1]);
    }

    public function test_lua_block_is_kept_raw(): void
    {
        $doc = $this->parse("location /t {\n content_by_lua_block {\n  ngx.say(\"}\") -- not the end }\n  if x then ngx.exit(1) end\n }\n}");
        $this->assertTrue($doc->ok(), json_encode($doc->errors));
        $lua = $doc->children[0]->children[0];
        $this->assertSame('content_by_lua_block', $lua->name);
        $this->assertStringContainsString('ngx.exit(1)', $lua->raw);
        $this->assertNotEmpty($doc->notes);
    }

    public function test_errors_have_line_and_column_and_keep_partial_tree(): void
    {
        $doc = $this->parse("http {\n  server {\n    listen 80;\n    location / {\n");
        $this->assertFalse($doc->ok());
        $this->assertSame('unexpected end of file, expecting "}"', $doc->errors[0]['message']);
        $this->assertSame(5, $doc->errors[0]['line']);
        // what was parsed before the error is still there
        $server = $doc->children[0]->first('server');
        $this->assertSame(['80'], $server->first('listen')->args);

        $doc = $this->parse("server {\n  listen 80\n}\n}");
        $this->assertSame('unexpected "}"', $doc->errors[0]['message']);
        $this->assertSame(3, $doc->errors[0]['line']);

        $doc = $this->parse("add_header X \"oops;\n");
        $this->assertSame('unterminated quoted string', $doc->errors[0]['message']);
        $this->assertSame([1, 14], [$doc->errors[0]['line'], $doc->errors[0]['column']]);
    }

    public function test_splice_only_changes_the_node(): void
    {
        $src = "server {\n    # keep me\n    listen   80;   # odd spacing\n    root /a;\n}\n";
        $doc = $this->parse($src);
        $listen = $doc->children[0]->first('listen');
        $this->assertSame('listen   80;', $doc->textOf($listen));
        $out = $doc->splice($listen, 'listen 8080;');
        $this->assertSame(str_replace('listen   80;', 'listen 8080;', $src), $out);
    }

    public function test_hash_inside_word_is_not_a_comment(): void
    {
        $doc = $this->parse('return 200 a#b;');
        $this->assertSame(['200', 'a#b'], $doc->children[0]->args);
    }
}
