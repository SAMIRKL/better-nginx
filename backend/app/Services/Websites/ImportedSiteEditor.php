<?php

namespace App\Services\Websites;

use App\Http\Requests\API\REST\V1\Dashboard\Website\APIDashboardWebsiteConfigRequest as Rules;
use App\Models\Certificate;
use App\Models\ConfigurationFile;
use App\Models\Deployment;
use App\Models\Domain;
use App\Models\Operation;
use App\Models\VirtualHost;
use App\Models\Website;
use App\Services\ActionRefused;
use App\Services\Agent\AgentClient;
use App\Services\Audit\Audit;
use App\Services\Config\ChangeSet;
use App\Services\Config\ConfigAdopter;
use App\Services\Config\DeploymentService;
use App\Services\Config\LineDiff;
use App\Services\Nginx\ConfigAnalyzer;
use App\Services\Nginx\Parser\Directive;
use App\Services\Nginx\Parser\Document;
use App\Services\Nginx\Parser\Parser;
use Illuminate\Support\Facades\DB;

/**
 * Edits websites that were imported from an existing config file.
 *
 * The file often holds more than this one site (a map, other server blocks, the
 * admin's comments), so we never re-render it. Only the byte range of this site's
 * own server block(s) is replaced; everything else stays exactly as it was. The
 * write itself is a normal deployment: snapshot, nginx -t, reload, verify, and
 * the old file comes back if anything fails.
 */
class ImportedSiteEditor
{
    const TIMEOUTS = ['proxy_read_timeout', 'proxy_connect_timeout', 'proxy_send_timeout'];

    public function __construct(
        protected AgentClient $agent,
        protected DeploymentService $deployments,
        protected ConfigAdopter $adopter,
    ) {
    }

    /**
     * What the Configuration tab shows: this site's blocks, the rest of the file
     * (read only, so the admin knows what shares the file) and the quick settings.
     */
    public function show(Website $website): array
    {
        $ctx = $this->load($website);
        $main = $this->mainBlock($ctx['blocks']);
        $mine = array_map(fn ($b) => $b['directive']->start, $ctx['blocks']);

        $others = [];
        foreach ($ctx['doc']->directives() as $d) {
            if (in_array($d->start, $mine, true)) {
                continue;
            }
            $others[] = ['line' => $d->line, 'label' => $this->label($d)];
        }

        return [
            'path' => $ctx['file']->path,
            'sha256' => $ctx['sha256'],
            'ownership' => $ctx['file']->ownership,
            'adopt_required' => $ctx['file']->ownership === 'discovered',
            'blocks' => array_map(fn ($b) => [
                'line' => $b['directive']->line,
                'end_line' => $this->lineAt($ctx['content'], $b['directive']->end),
                'text' => $ctx['doc']->textOf($b['directive']),
                'server_names' => $b['directive']->first('server_name')?->args ?? [],
                'kind' => $this->kind($b['directive']),
                'main' => $b === $main,
            ], $ctx['blocks']),
            'others' => $others,
            'settings' => $this->settingsOf($main['directive'], $ctx['blocks']),
        ];
    }

    /**
     * The new file and its diff, nothing is written.
     */
    public function preview(Website $website, array $input): array
    {
        $ctx = $this->load($website);
        $this->assertBase($ctx, $input['base_sha256']);
        [$content] = $this->build($ctx, $input);
        return [
            'path' => $ctx['file']->path,
            'changed' => $content !== $ctx['content'],
            'stats' => LineDiff::stats($ctx['content'], $content),
            'hunks' => LineDiff::hunks($ctx['content'], $content),
        ];
    }

    /**
     * Real nginx -t with the new file in place, then the old file always goes back.
     */
    public function test(Website $website, array $input): array
    {
        $ctx = $this->load($website);
        $this->assertBase($ctx, $input['base_sha256']);
        [$content] = $this->build($ctx, $input);
        $this->assertChanged($ctx, $content);
        $this->adoptIfAsked($ctx, (bool) ($input['adopt'] ?? false));

        $deployment = $this->deployments->deploy($this->changes($ctx, $content), 'website', 'Test edit of ' . basename($ctx['file']->path), $website, testOnly: true);
        return [
            'ok' => $deployment->status === 'tested',
            'status' => $deployment->status,
            'output' => $deployment->test_output ?? implode("\n", $deployment->diagnostics['errors'] ?? []),
        ];
    }

    /**
     * @return array{deployment: Deployment, operation: ?Operation}
     */
    public function save(Website $website, array $input): array
    {
        $ctx = $this->load($website);
        $this->assertBase($ctx, $input['base_sha256']);
        [$content, $offsets] = $this->build($ctx, $input);
        $this->assertChanged($ctx, $content);
        $this->adoptIfAsked($ctx, (bool) ($input['adopt'] ?? false));

        $deployment = $this->deployments->prepare(
            $this->changes($ctx, $content),
            'website',
            'Edit ' . ($website->primary_domain ?? $website->name) . ' in ' . basename($ctx['file']->path),
            $website,
            // someone saving the same file in between means our offsets are wrong
            mustMatch: [$ctx['file']->path => $ctx['sha256']],
            // where each server block of this file starts after the edit, to find them again
            meta: ['intent' => 'edit_config', 'hosts' => $offsets],
        );
        Audit::record('website.edit_config', $website, ['deployment_id' => $deployment->id, 'status' => $deployment->status, 'path' => $ctx['file']->path]);

        if ($deployment->status !== 'pending') {
            $this->deployed($website, $deployment);
            return ['deployment' => $deployment, 'operation' => null];
        }
        return ['deployment' => $deployment->refresh(), 'operation' => $this->deployments->dispatch($deployment)];
    }

    /**
     * Called through WebsiteManager::deployed() once the deployment finished.
     */
    public function deployed(Website $website, Deployment $deployment): void
    {
        $settings = $website->settings ?? [];
        if ($deployment->status !== 'succeeded') {
            // the agent put the old file back, our records still describe it
            $settings['last_error'] = ['deployment_id' => $deployment->id, 'status' => $deployment->status, 'at' => now()->toIso8601String()];
            $website->update(['settings' => $settings]);
            return;
        }

        $file = $website->file()->first();
        $doc = (new Parser())->parse((string) $file?->content, $file?->path);
        $byStart = [];
        foreach ($this->serverBlocks($doc) as $d) {
            $byStart[$d->start] = $d;
        }

        DB::transaction(function () use ($website, $deployment, $byStart, $settings) {
            foreach ($deployment->diagnostics['meta']['hosts'] ?? [] as $hostId => $start) {
                $host = VirtualHost::find($hostId);
                $d = $byStart[$start] ?? null;
                if ($host && $d) {
                    $host->update($this->hostFields($d));
                }
            }

            // the website record follows its main block
            $blocks = $website->virtualHosts()->get()->map(fn ($h) => ['host' => $h, 'directive' => $byStart[$deployment->diagnostics['meta']['hosts'][$h->id] ?? -1] ?? null])
                ->filter(fn ($b) => $b['directive'])->values()->all();
            if ($blocks) {
                $main = $this->mainBlock($blocks)['directive'];
                $names = array_values(array_unique(array_map('strtolower', array_filter($main->first('server_name')?->args ?? [], fn ($n) => $n !== '' && $n !== '_'))));
                if ($names) {
                    $website->domains()->delete();
                    foreach ($names as $i => $name) {
                        Domain::create(['website_id' => $website->id, 'name' => $name, 'is_primary' => $i === 0]);
                    }
                }
                $cert = $main->first('ssl_certificate')?->arg(0);
                $website->certificate_id = $cert ? Certificate::where('cert_path', $cert)->value('id') : null;
                $website->document_root = $main->first('root')?->arg(0);
            }
            unset($settings['last_error']);
            $website->settings = $settings;
            $website->last_deployed_at = now();
            $website->save();
        });
    }

    /**
     * Current file from disk (not our copy: discovered files may have been edited
     * since the last discovery) and this website's blocks in it.
     */
    protected function load(Website $website): array
    {
        if ($website->source !== 'imported') {
            throw new ActionRefused('Websites created in the panel are edited with their settings form.');
        }
        $file = $website->file()->first();
        if (! $file) {
            throw new ActionRefused('The config file of this website is not known any more. Run discovery again.');
        }
        if ($file->ownership === 'external') {
            throw new ActionRefused('The file was changed outside Better Nginx. Accept or overwrite that change in Configuration first.');
        }

        $disk = $this->agent->call('file.read', ['path' => $file->path]);
        if (! ($disk['exists'] ?? false)) {
            throw new ActionRefused($file->path . ' is no longer on disk. Run discovery again.');
        }
        $content = (string) ($disk['content'] ?? '');
        $doc = (new Parser())->parse($content, $file->path);
        if (! $doc->ok()) {
            $e = $doc->errors[0];
            throw new ActionRefused("{$file->path} has a syntax error at line {$e['line']} ({$e['message']}). Fix it in Configuration first.");
        }

        $servers = $this->serverBlocks($doc);
        $blocks = [];
        foreach ($website->virtualHosts()->orderBy('line')->get() as $host) {
            $d = $this->locate($servers, $host);
            if (! $d) {
                throw new ActionRefused("The server block for {$this->namesOf($host->server_names)} is not where discovery found it (line {$host->line}). Run discovery again.");
            }
            $blocks[] = ['host' => $host, 'directive' => $d];
        }
        if (! $blocks) {
            throw new ActionRefused('No server block is linked to this website. Import it again from Discovery.');
        }

        return [
            'file' => $file,
            'content' => $content,
            'sha256' => $disk['sha256'] ?? hash('sha256', $content),
            'doc' => $doc,
            'servers' => $servers,
            'blocks' => $blocks,
        ];
    }

    /**
     * New content + where every server block of the file will start afterwards.
     *
     * @return array{0: string, 1: array<int, int>} [content, host id => start offset]
     */
    protected function build(array $ctx, array $input): array
    {
        $edits = ($input['mode'] ?? 'blocks') === 'settings'
            ? $this->settingsEdits($ctx, $input['settings'] ?? [])
            : $this->blockEdits($ctx, $input['blocks'] ?? []);

        // back to front, so earlier offsets stay valid
        usort($edits, fn ($a, $b) => $b[0] <=> $a[0]);
        $content = $ctx['content'];
        $last = PHP_INT_MAX;
        foreach ($edits as [$start, $end, $text]) {
            if ($end > $last) {
                throw new ActionRefused('Two changes touch the same part of the file.');
            }
            $content = substr($content, 0, $start) . $text . substr($content, $end);
            $last = $start;
        }

        $doc = (new Parser())->parse($content, $ctx['file']->path);
        if (! $doc->ok()) {
            $e = $doc->errors[0];
            throw new ActionRefused("Line {$e['line']}: {$e['message']}");
        }

        // a block moves by the size difference of every edit before it
        $offsets = [];
        $hosts = VirtualHost::where('configuration_file_id', $ctx['file']->id)->get();
        foreach ($hosts as $host) {
            $d = $this->locate($ctx['servers'], $host);
            if (! $d) {
                continue;
            }
            $shift = 0;
            foreach ($edits as [$start, $end, $text]) {
                if ($end <= $d->start && ! ($start === $end && $start === $d->start)) {
                    $shift += strlen($text) - ($end - $start);
                }
            }
            $offsets[$host->id] = $d->start + $shift;
        }

        return [$content, $offsets];
    }

    /**
     * Raw text of each block, as typed in the editor. Each one has to stay exactly
     * one server block: a second block or a top level directive would end up in a
     * context the admin didn't look at.
     */
    protected function blockEdits(array $ctx, array $blocks): array
    {
        $edits = [];
        foreach ($blocks as $b) {
            $current = collect($ctx['blocks'])->first(fn ($x) => $x['directive']->line === (int) $b['line']);
            if (! $current) {
                throw new ActionRefused("There is no block of this website at line {$b['line']}. Reload and try again.");
            }
            $text = str_replace("\r\n", "\n", (string) $b['text']);
            $doc = (new Parser())->parse($text);
            if (! $doc->ok()) {
                $e = $doc->errors[0];
                throw new ActionRefused("Block at line {$b['line']}, line {$e['line']} of it: {$e['message']}");
            }
            $top = $doc->directives();
            if (count($top) !== 1 || $top[0]->name !== 'server' || $top[0]->children === null) {
                throw new ActionRefused("The block at line {$b['line']} must stay exactly one server { ... } block.");
            }
            // keep the original indentation of the closing brace etc., only trim what the editor added
            $text = rtrim($text);
            $d = $current['directive'];
            if ($text !== $ctx['doc']->textOf($d)) {
                $edits[] = [$d->start, $d->end, $text];
            }
        }
        return $edits;
    }

    /**
     * Quick settings, applied as the smallest possible text changes: a value is
     * replaced in place, a missing directive goes on its own line next to a
     * related one. Values that didn't change produce no edit at all.
     */
    protected function settingsEdits(array $ctx, array $settings): array
    {
        $src = $ctx['content'];
        $main = $this->mainBlock($ctx['blocks'])['directive'];
        $edits = [];

        if (array_key_exists('client_max_body_size', $settings) && $settings['client_max_body_size'] !== null) {
            $value = (string) $settings['client_max_body_size'];
            $this->assertValue($value, Rules::BODY_SIZE, 'Upload size');
            $edits = [...$edits, ...$this->setDirective($src, $main, 'client_max_body_size', [$value], ['server_name', 'listen'])];
        }

        if (! empty($settings['certificate_id'])) {
            $cert = Certificate::find($settings['certificate_id']);
            if (! $cert || ! $cert->cert_path || ! $cert->key_path) {
                throw new ActionRefused('That certificate has no files on this server.');
            }
            $ssl = array_filter($ctx['blocks'], fn ($b) => $this->hasSsl($b['directive']));
            if (! $ssl) {
                throw new ActionRefused('No block of this website listens with ssl, so it has no certificate to change.');
            }
            foreach ($ssl as $b) {
                $edits = [...$edits, ...$this->setDirective($src, $b['directive'], 'ssl_certificate', [$cert->cert_path], ['server_name', 'listen'])];
                $edits = [...$edits, ...$this->setDirective($src, $b['directive'], 'ssl_certificate_key', [$cert->key_path], ['ssl_certificate', 'server_name', 'listen'])];
            }
        }

        foreach ($settings['locations'] ?? [] as $l) {
            $location = collect($main->directives('location'))->first(fn ($d) => $d->line === (int) ($l['line'] ?? 0));
            if (! $location) {
                throw new ActionRefused('A location changed in the file since you opened it. Reload and try again.');
            }
            $proxy = $location->first('proxy_pass');
            if (isset($l['proxy_pass']) && $l['proxy_pass'] !== null) {
                if (! $proxy) {
                    throw new ActionRefused('location ' . implode(' ', $location->args) . ' does not proxy, change it in the editor below.');
                }
                $this->assertValue($l['proxy_pass'], Rules::PROXY_TARGET, 'Proxy target');
                $edits = [...$edits, ...$this->setDirective($src, $location, 'proxy_pass', [$l['proxy_pass']], [])];
            }
            foreach (self::TIMEOUTS as $name) {
                if (isset($l[$name]) && $l[$name] !== null) {
                    $this->assertValue($l[$name], Rules::TIMEOUT, $name);
                    $edits = [...$edits, ...$this->setDirective($src, $location, $name, [$l[$name]], ['proxy_pass'])];
                }
            }
        }

        return $edits;
    }

    /**
     * Replace `name ...;` inside $block, or add it after the last of $after (same
     * indentation). Returns [] when the value is already what we want.
     */
    protected function setDirective(string $src, Directive $block, string $name, array $args, array $after): array
    {
        $line = $name . ' ' . implode(' ', $args) . ';';
        $existing = $block->directives($name);
        if ($existing) {
            $d = end($existing);
            if ($d->args === $args) {
                return [];
            }
            return [[$d->start, $d->end, $line]];
        }

        $anchor = null;
        foreach ($after as $candidate) {
            $found = $block->directives($candidate);
            if ($found) {
                $anchor = end($found);
                break;
            }
        }
        $anchor ??= $block->directives()[0] ?? null;
        if (! $anchor) {
            throw new ActionRefused('The block is empty, add ' . $name . ' in the editor below.');
        }
        return [[$anchor->end, $anchor->end, "\n" . $this->indentOf($src, $anchor->start) . $line]];
    }

    protected function indentOf(string $src, int $offset): string
    {
        $nl = strrpos(substr($src, 0, $offset), "\n");
        $lineStart = $nl === false ? 0 : $nl + 1;
        $prefix = substr($src, $lineStart, $offset - $lineStart);
        return preg_match('/^[ \t]*$/', $prefix) ? $prefix : '    ';
    }

    protected function settingsOf(Directive $main, array $blocks): array
    {
        $cert = $main->first('ssl_certificate')?->arg(0);
        return [
            'line' => $main->line,
            'client_max_body_size' => $main->first('client_max_body_size')?->arg(0),
            'ssl' => $this->hasSsl($main),
            'certificate' => [
                'path' => $cert,
                'key' => $main->first('ssl_certificate_key')?->arg(0),
                'certificate_id' => $cert ? Certificate::where('cert_path', $cert)->value('id') : null,
            ],
            'locations' => array_map(function (Directive $l) {
                $out = [
                    'line' => $l->line,
                    'match' => implode(' ', $l->args),
                    'proxy_pass' => $l->first('proxy_pass')?->arg(0),
                ];
                foreach (self::TIMEOUTS as $name) {
                    $out[$name] = $l->first($name)?->arg(0);
                }
                // what a non proxy location does, for the read-only row
                $out['summary'] = collect(['root', 'alias', 'return', 'try_files', 'fastcgi_pass'])
                    ->map(fn ($n) => $l->first($n) ? $n . ' ' . implode(' ', $l->first($n)->rawArgs ?: $l->first($n)->args) : null)
                    ->filter()->first();
                return $out;
            }, $main->directives('location')),
        ];
    }

    /**
     * Server blocks in http context (top level of an included file, or inside
     * http {}). Not stream servers, not `server` lines inside upstream {}.
     *
     * @return Directive[]
     */
    protected function serverBlocks(Document $doc): array
    {
        $out = [];
        $doc->walk(function (Directive $d, array $parents) use (&$out) {
            $parent = end($parents) ?: null;
            if ($d->name === 'server' && $d->children !== null && ($parent === null || $parent->name === 'http')) {
                $out[] = $d;
            }
        });
        return $out;
    }

    /**
     * The block discovery recorded, if it's still there: same line and names, or
     * (when lines moved because of an edit above it) the one block with the same
     * names and listen lines.
     */
    protected function locate(array $servers, VirtualHost $host): ?Directive
    {
        $names = $this->sorted($host->server_names ?? []);
        foreach ($servers as $d) {
            if ($d->line === $host->line && $this->sorted($d->first('server_name')?->args ?? []) === $names) {
                return $d;
            }
        }
        $listen = $this->sorted(array_column($host->listen ?? [], 'raw'));
        $same = array_values(array_filter($servers, fn ($d) => $this->sorted($d->first('server_name')?->args ?? []) === $names
            && $this->sorted(array_map(fn ($l) => implode(' ', $l->args), $d->directives('listen'))) === $listen));
        return count($same) === 1 ? $same[0] : null;
    }

    protected function hostFields(Directive $d): array
    {
        $analyzer = new ConfigAnalyzer('', '');
        $listen = array_map(fn ($l) => $analyzer->parseListen($l->args), $d->directives('listen'));
        return [
            'line' => $d->line,
            'server_names' => $d->first('server_name')?->args ?? [],
            'listen' => $listen ?: [$analyzer->parseListen(['80'], true)],
            'ssl' => $this->hasSsl($d),
            'root' => $d->first('root')?->arg(0),
            'locations' => array_map(fn ($l) => ['path' => end($l->args), 'line' => $l->line], $d->directives('location')),
        ];
    }

    /**
     * The block the quick settings work on: the https one that serves the site,
     * not the http -> https redirect next to it.
     */
    protected function mainBlock(array $blocks): array
    {
        foreach ($blocks as $b) {
            if ($this->hasSsl($b['directive']) && $this->kind($b['directive']) !== 'redirect') {
                return $b;
            }
        }
        foreach ($blocks as $b) {
            if ($this->kind($b['directive']) !== 'redirect') {
                return $b;
            }
        }
        return $blocks[0];
    }

    protected function kind(Directive $d): string
    {
        if ($d->first('return') && ! $d->first('location') && ! $d->first('root') && ! $d->first('proxy_pass')) {
            return 'redirect';
        }
        return $this->hasSsl($d) ? 'https' : 'http';
    }

    protected function hasSsl(Directive $d): bool
    {
        foreach ($d->directives('listen') as $l) {
            if (in_array('ssl', $l->args, true)) {
                return true;
            }
        }
        return $d->first('ssl')?->arg(0) === 'on';
    }

    protected function label(Directive $d): string
    {
        return match (true) {
            $d->name === 'server' => 'server ' . ($this->namesOf($d->first('server_name')?->args ?? []) ?: '(no server_name)'),
            $d->children !== null => $d->name . ' ' . implode(' ', $d->args) . ' { … }',
            default => $d->name . ' ' . implode(' ', $d->args) . ';',
        };
    }

    protected function changes(array $ctx, string $content): ChangeSet
    {
        return (new ChangeSet())->write($ctx['file']->path, $content);
    }

    /**
     * The first save takes the file over (snapshot of what's on disk now). Until
     * the admin says so, discovered files stay read only.
     */
    protected function adoptIfAsked(array &$ctx, bool $adopt): void
    {
        if ($ctx['file']->ownership !== 'discovered') {
            return;
        }
        if (! $adopt) {
            throw new ActionRefused('Saving takes this file over: the panel snapshots it first and watches it for outside changes. Confirm to continue.');
        }
        $ctx['file'] = $this->adopter->adopt($ctx['file']);
    }

    protected function assertBase(array $ctx, string $base): void
    {
        if (! hash_equals($ctx['sha256'], $base)) {
            throw new ActionRefused('The file changed since you opened it. Reload to see the current version.');
        }
    }

    protected function assertChanged(array $ctx, string $content): void
    {
        if ($content === $ctx['content']) {
            throw new ActionRefused('Nothing changed.');
        }
    }

    protected function assertValue(string $value, string $pattern, string $what): void
    {
        if (! preg_match($pattern, $value)) {
            throw new ActionRefused("{$what}: \"{$value}\" is not a valid value.");
        }
    }

    protected function lineAt(string $content, int $offset): int
    {
        return substr_count($content, "\n", 0, max(0, $offset - 1)) + 1;
    }

    protected function sorted(array $names): array
    {
        $names = array_map('strtolower', $names);
        sort($names);
        return $names;
    }

    protected function namesOf(array $names): string
    {
        return implode(' ', array_filter($names, fn ($n) => $n !== ''));
    }
}
