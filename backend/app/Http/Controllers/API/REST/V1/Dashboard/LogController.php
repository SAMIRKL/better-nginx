<?php

namespace App\Http\Controllers\API\REST\V1\Dashboard;

use App\Http\Requests\API\REST\V1\Dashboard\Log\APIDashboardLogDownloadRequest;
use App\Http\Requests\API\REST\V1\Dashboard\Log\APIDashboardLogReadRequest;
use App\Models\Website;
use App\Services\Agent\AgentClient;
use App\Services\Audit\Audit;
use Illuminate\Http\Response;
use Negartarh\APIWrapper\Facades\APIResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Logs are read through the agent, which only opens files under its log_roots.
 * Nothing here is cached or copied into the database.
 */
class LogController
{
    public function __construct(protected AgentClient $agent)
    {
    }

    public function index(): Response
    {
        $list = $this->agent->call('log.list');

        // which website writes where (custom path or the default the builder uses)
        $owners = [];
        foreach (Website::get(['id', 'name', 'slug', 'primary_domain', 'access_log', 'error_log']) as $w) {
            $site = ['id' => $w->id, 'name' => $w->name, 'domain' => $w->primary_domain];
            $owners[$w->access_log ?: "/var/log/nginx/{$w->slug}.access.log"] = $site + ['kind' => 'access'];
            $owners[$w->error_log ?: "/var/log/nginx/{$w->slug}.error.log"] = $site + ['kind' => 'error'];
        }

        $files = [];
        foreach ($list['files'] ?? [] as $f) {
            // rotated copies belong to the live file: access.log.1 -> access.log
            $base = preg_replace('/(\.\d+)?(\.gz)?$|-\d{8}(\.gz)?$/', '', $f['path']);
            $owner = $owners[$base] ?? null;
            $files[] = $f + [
                'kind' => $owner['kind'] ?? (str_contains($f['name'], 'error') ? 'error' : (str_contains($f['name'], 'access') ? 'access' : 'other')),
                'website' => $owner ? ['id' => $owner['id'], 'name' => $owner['name'], 'domain' => $owner['domain']] : null,
                'live_path' => $base,
            ];
        }
        usort($files, fn ($a, $b) => [$a['rotated'], $a['live_path'], $a['path']] <=> [$b['rotated'], $b['live_path'], $b['path']]);

        return APIResponse::ok([
            'files' => $files,
            'roots' => $list['roots'] ?? [],
            'logrotate' => $list['logrotate'] ?: null,
        ]);
    }

    /**
     * tail: the last N lines before `before` (0 = end of file).
     * follow: lines written after `after`, used by the live view every couple of seconds.
     */
    public function read(APIDashboardLogReadRequest $request): Response
    {
        $data = $request->validated();
        $filter = array_filter($data['filter'] ?? [], fn ($v) => $v !== null && $v !== '');
        foreach (['since', 'until'] as $k) {
            if (isset($filter[$k])) {
                $filter[$k] = (int) $filter[$k];
            }
        }
        $params = [
            'path' => $data['path'],
            'mode' => $data['mode'] ?? 'tail',
            'lines' => (int) ($data['lines'] ?? 200),
            'before' => (int) ($data['before'] ?? 0),
            'after' => (int) ($data['after'] ?? 0),
            // the agent decodes strictly, an empty filter has to be {} not []
            'filter' => (object) $filter,
        ];
        return APIResponse::ok($this->agent->call('log.read', $params, 30));
    }

    public function download(APIDashboardLogDownloadRequest $request): StreamedResponse
    {
        $path = $request->validated('path');
        // fails (path_denied / not_found) before any header is sent
        $first = $this->agent->call('log.chunk', ['path' => $path, 'offset' => 0, 'length' => 4 << 20]);
        Audit::record('log.downloaded', null, ['path' => $path, 'size' => $first['size'] ?? null]);
        $name = preg_replace('/[^A-Za-z0-9._-]/', '_', basename($path));
        // the file keeps growing while we read, stop at the size it had when we started
        $size = (int) ($first['size'] ?? 0);

        return response()->stream(function () use ($path, $first, $size) {
            $chunk = $first;
            $sent = 0;
            while (true) {
                $bytes = base64_decode($chunk['data'] ?? '');
                $bytes = substr($bytes, 0, max(0, $size - $sent));
                echo $bytes;
                $sent += strlen($bytes);
                flush();
                if ($sent >= $size || ($chunk['next'] ?? 0) <= ($chunk['offset'] ?? 0)) {
                    break;
                }
                $chunk = $this->agent->call('log.chunk', ['path' => $path, 'offset' => $chunk['next'], 'length' => 4 << 20]);
            }
        }, 200, [
            'Content-Type' => str_ends_with($path, '.gz') ? 'application/gzip' : 'text/plain; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="' . $name . '"',
            'Content-Length' => (string) $size,
            'Cache-Control' => 'no-store',
        ]);
    }
}
