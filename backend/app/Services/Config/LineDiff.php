<?php

namespace App\Services\Config;

/**
 * Small line based diff (LCS) for showing what a deployment changes.
 * Config files are small, so the plain O(n*m) table is fine once the common
 * head/tail is cut off. Huge rewrites fall back to "everything replaced".
 */
class LineDiff
{
    const MAX_CELLS = 4_000_000;

    /**
     * @return array<int, array{type: string, old: ?int, new: ?int, text: string}> type is ' ', '-' or '+'
     */
    public static function lines(?string $old, ?string $new): array
    {
        $a = static::split($old);
        $b = static::split($new);

        // common prefix / suffix first, most edits are small
        $head = 0;
        while ($head < count($a) && $head < count($b) && $a[$head] === $b[$head]) {
            $head++;
        }
        $tail = 0;
        while ($tail < count($a) - $head && $tail < count($b) - $head && $a[count($a) - 1 - $tail] === $b[count($b) - 1 - $tail]) {
            $tail++;
        }

        $out = [];
        for ($i = 0; $i < $head; $i++) {
            $out[] = ['type' => ' ', 'old' => $i + 1, 'new' => $i + 1, 'text' => $a[$i]];
        }

        $midA = array_slice($a, $head, count($a) - $head - $tail);
        $midB = array_slice($b, $head, count($b) - $head - $tail);
        foreach (static::middle($midA, $midB) as [$type, $ia, $ib]) {
            $out[] = [
                'type' => $type,
                'old' => $ia === null ? null : $head + $ia + 1,
                'new' => $ib === null ? null : $head + $ib + 1,
                'text' => $type === '+' ? $midB[$ib] : $midA[$ia],
            ];
        }

        for ($i = 0; $i < $tail; $i++) {
            $oi = count($a) - $tail + $i;
            $ni = count($b) - $tail + $i;
            $out[] = ['type' => ' ', 'old' => $oi + 1, 'new' => $ni + 1, 'text' => $a[$oi]];
        }
        return $out;
    }

    /**
     * Group the diff into hunks with some context, like `diff -u`.
     *
     * @return array<int, array{old_start: int, new_start: int, lines: array}>
     */
    public static function hunks(?string $old, ?string $new, int $context = 3): array
    {
        $lines = static::lines($old, $new);
        $changed = [];
        foreach ($lines as $i => $l) {
            if ($l['type'] !== ' ') {
                $changed[] = $i;
            }
        }
        if (! $changed) {
            return [];
        }

        $hunks = [];
        $start = max(0, $changed[0] - $context);
        $end = min(count($lines) - 1, $changed[0] + $context);
        foreach (array_slice($changed, 1) as $i) {
            if ($i - $context <= $end + 1) {
                $end = min(count($lines) - 1, $i + $context);
                continue;
            }
            $hunks[] = [$start, $end];
            $start = max(0, $i - $context);
            $end = min(count($lines) - 1, $i + $context);
        }
        $hunks[] = [$start, $end];

        return array_map(function ($h) use ($lines) {
            $slice = array_slice($lines, $h[0], $h[1] - $h[0] + 1);
            $oldStart = collect($slice)->pluck('old')->filter()->first() ?? 0;
            $newStart = collect($slice)->pluck('new')->filter()->first() ?? 0;
            return ['old_start' => $oldStart, 'new_start' => $newStart, 'lines' => $slice];
        }, $hunks);
    }

    public static function stats(?string $old, ?string $new): array
    {
        $added = $removed = 0;
        foreach (static::lines($old, $new) as $l) {
            if ($l['type'] === '+') $added++;
            if ($l['type'] === '-') $removed++;
        }
        return ['added' => $added, 'removed' => $removed];
    }

    protected static function split(?string $text): array
    {
        if ($text === null || $text === '') {
            return [];
        }
        $lines = explode("\n", $text);
        // a trailing newline is not an extra empty line
        if (end($lines) === '') {
            array_pop($lines);
        }
        return $lines;
    }

    /**
     * @return array<int, array{0: string, 1: ?int, 2: ?int}>
     */
    protected static function middle(array $a, array $b): array
    {
        $n = count($a);
        $m = count($b);
        if ($n === 0 || $m === 0 || $n * $m > self::MAX_CELLS) {
            $ops = [];
            for ($i = 0; $i < $n; $i++) $ops[] = ['-', $i, null];
            for ($j = 0; $j < $m; $j++) $ops[] = ['+', null, $j];
            return $ops;
        }

        // lcs length table, from the end so we can walk forward afterwards
        $t = array_fill(0, $n + 1, array_fill(0, $m + 1, 0));
        for ($i = $n - 1; $i >= 0; $i--) {
            for ($j = $m - 1; $j >= 0; $j--) {
                $t[$i][$j] = $a[$i] === $b[$j] ? $t[$i + 1][$j + 1] + 1 : max($t[$i + 1][$j], $t[$i][$j + 1]);
            }
        }

        $ops = [];
        $i = $j = 0;
        while ($i < $n && $j < $m) {
            if ($a[$i] === $b[$j]) {
                $ops[] = [' ', $i++, $j++];
            } elseif ($t[$i + 1][$j] >= $t[$i][$j + 1]) {
                $ops[] = ['-', $i++, null];
            } else {
                $ops[] = ['+', null, $j++];
            }
        }
        while ($i < $n) $ops[] = ['-', $i++, null];
        while ($j < $m) $ops[] = ['+', null, $j++];
        return $ops;
    }
}
