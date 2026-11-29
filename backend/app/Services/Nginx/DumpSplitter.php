<?php

namespace App\Services\Nginx;

/**
 * Splits `nginx -T` stdout back into files.
 *
 * nginx prints every file it loaded as
 *     # configuration file /etc/nginx/nginx.conf:
 *     <content>
 *     <one extra newline>
 * in the order it read them. Files included twice only show up once.
 */
class DumpSplitter
{
    const HEADER = '/^# configuration file (\/.+):$/m';

    /**
     * @return array<string, string> path => content, in dump order
     */
    public static function split(string $dump): array
    {
        $files = [];
        if (! preg_match_all(self::HEADER, $dump, $matches, PREG_OFFSET_CAPTURE)) {
            return $files;
        }
        $count = count($matches[0]);
        for ($i = 0; $i < $count; $i++) {
            $path = $matches[1][$i][0];
            $headerEnd = $matches[0][$i][1] + strlen($matches[0][$i][0]) + 1;
            $end = $i + 1 < $count ? $matches[0][$i + 1][1] : strlen($dump);
            $content = substr($dump, $headerEnd, max(0, $end - $headerEnd));
            // nginx appends one newline after each file
            if (str_ends_with($content, "\n")) {
                $content = substr($content, 0, -1);
            }
            // a file containing a line that looks like our header would confuse us;
            // first one wins and the caller compares hashes with what's on disk anyway
            if (! array_key_exists($path, $files)) {
                $files[$path] = $content;
            }
        }
        return $files;
    }

    /**
     * Pull [warn]/[emerg] lines out of nginx -T stderr.
     *
     * @return array<int, array{level: string, message: string, file: ?string, line: ?int}>
     */
    public static function diagnostics(string $stderr): array
    {
        $out = [];
        foreach (preg_split('/\R/', $stderr) as $line) {
            if (! preg_match('/\[(warn|emerg|alert|crit|error|notice)\]\s+(?:\d+#\d+:\s+)?(.*)$/', $line, $m)) {
                continue;
            }
            if ($m[1] === 'notice') {
                continue;
            }
            $file = null;
            $lineNo = null;
            if (preg_match('/ in (\/\S+):(\d+)$/', $m[2], $loc)) {
                $file = $loc[1];
                $lineNo = (int) $loc[2];
            }
            $out[] = ['level' => $m[1], 'message' => trim($m[2]), 'file' => $file, 'line' => $lineNo];
        }
        return $out;
    }
}
