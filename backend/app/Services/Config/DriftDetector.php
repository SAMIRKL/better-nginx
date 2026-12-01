<?php

namespace App\Services\Config;

use App\Models\ConfigurationFile;
use App\Models\PanelNotification;
use App\Services\Agent\AgentClient;
use App\Services\Audit\Audit;

/**
 * Compares the hash of every managed file with what's on disk. Anything we
 * didn't write ourselves flips the file to "external" and blocks deploys on it
 * until the admin accepts the disk version or overwrites it.
 */
class DriftDetector
{
    public function __construct(protected AgentClient $agent)
    {
    }

    /**
     * @return array{checked: int, changed: string[], missing: string[]}
     */
    public function run(): array
    {
        $result = ['checked' => 0, 'changed' => [], 'missing' => []];
        $files = ConfigurationFile::managed()->get();

        foreach ($files->chunk(500) as $chunk) {
            $stat = collect($this->agent->call('file.stat', ['paths' => $chunk->pluck('path')->values()->all()]))->keyBy('path');
            foreach ($chunk as $row) {
                $result['checked']++;
                $s = $stat[$row->path] ?? null;
                if (! $s || ($s['error'] ?? null)) {
                    continue; // denied / unreadable: don't guess
                }
                if (! ($s['exists'] ?? false)) {
                    static::markExternal($row, null, missing: true);
                    $result['missing'][] = $row->path;
                } elseif ($row->sha256 && $s['sha256'] !== $row->sha256) {
                    static::markExternal($row, $s['sha256']);
                    $result['changed'][] = $row->path;
                } else {
                    $row->update(['last_seen_at' => now()]);
                }
            }
        }

        if ($result['changed'] || $result['missing']) {
            $paths = array_merge($result['changed'], $result['missing']);
            PanelNotification::raise(
                'warning',
                count($paths) === 1 ? 'A managed file was changed outside Better Nginx' : count($paths) . ' managed files were changed outside Better Nginx',
                implode(', ', array_slice($paths, 0, 5)) . (count($paths) > 5 ? ' …' : '') . '. Deploys touching them are blocked until you review them.',
                'drift',
                ['paths' => $paths],
            );
            Audit::record('config.drift_detected', null, ['changed' => $result['changed'], 'missing' => $result['missing']], 'warning', null);
        }
        return $result;
    }

    public static function markExternal(ConfigurationFile $row, ?string $diskSha, bool $missing = false): void
    {
        $row->update([
            'ownership' => 'external',
            'disk_sha256' => $diskSha,
            'exists_on_disk' => ! $missing,
            'external_detected_at' => $row->external_detected_at ?? now(),
        ]);
    }
}
