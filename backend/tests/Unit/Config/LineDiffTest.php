<?php

namespace Tests\Unit\Config;

use App\Services\Config\LineDiff;
use PHPUnit\Framework\TestCase;

class LineDiffTest extends TestCase
{
    public function test_identical_text_has_no_hunks(): void
    {
        $this->assertSame([], LineDiff::hunks("a\nb\n", "a\nb\n"));
        $this->assertSame(['added' => 0, 'removed' => 0], LineDiff::stats("a\nb\n", "a\nb\n"));
    }

    public function test_changed_line_in_the_middle(): void
    {
        $old = "server {\n    listen 80;\n    server_name a.test;\n    root /var/www/a;\n}\n";
        $new = "server {\n    listen 80;\n    server_name b.test;\n    root /var/www/a;\n}\n";
        $lines = LineDiff::lines($old, $new);
        $changed = array_values(array_filter($lines, fn ($l) => $l['type'] !== ' '));
        $this->assertSame([
            ['type' => '-', 'old' => 3, 'new' => null, 'text' => '    server_name a.test;'],
            ['type' => '+', 'old' => null, 'new' => 3, 'text' => '    server_name b.test;'],
        ], $changed);
        $this->assertSame(['added' => 1, 'removed' => 1], LineDiff::stats($old, $new));
    }

    public function test_new_and_deleted_files(): void
    {
        $this->assertSame(['added' => 2, 'removed' => 0], LineDiff::stats(null, "a\nb\n"));
        $this->assertSame(['added' => 0, 'removed' => 2], LineDiff::stats("a\nb\n", null));
    }

    public function test_far_apart_changes_make_two_hunks_with_context(): void
    {
        $old = implode("\n", range(1, 30)) . "\n";
        $new = str_replace(["\n3\n", "\n25\n"], ["\nthree\n", "\ntwenty five\n"], $old);
        $hunks = LineDiff::hunks($old, $new, 2);
        $this->assertCount(2, $hunks);
        $this->assertSame(1, $hunks[0]['old_start']);
        $this->assertSame(23, $hunks[1]['old_start']);
        // 2 context + '-' + '+' + 2 context
        $this->assertCount(6, $hunks[1]['lines']);
    }

    public function test_insertions_keep_line_numbers_right(): void
    {
        $lines = LineDiff::lines("a\nc\n", "a\nb\nc\n");
        $this->assertSame([' ', '+', ' '], array_column($lines, 'type'));
        $this->assertSame([1, null, 2], array_column($lines, 'old'));
        $this->assertSame([1, 2, 3], array_column($lines, 'new'));
    }
}
