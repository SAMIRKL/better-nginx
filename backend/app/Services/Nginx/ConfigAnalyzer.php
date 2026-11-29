<?php

namespace App\Services\Nginx;

use App\Services\Nginx\Parser\Directive;
use App\Services\Nginx\Parser\Document;
use App\Services\Nginx\Parser\Parser;

/**
 * Builds a picture of the effective nginx config from the parsed files:
 * include graph, server blocks, upstreams, and what each file is for.
 *
 * Includes are resolved the way nginx does it (relative to the conf dir, globs
 * sorted, `*` doesn't cross `/`) but only against files we actually have. We
 * never go looking on disk from here.
 */
class ConfigAnalyzer
{
    // block directives we understand. anything else makes the file "partial"
    const KNOWN_BLOCKS = [
        'http', 'events', 'server', 'location', 'upstream', 'map', 'geo', 'split_clients', 'if', 'limit_except',
        'types', 'stream', 'charset_map', 'match',
    ];

    /** @var array<string, Document> */
    protected array $docs = [];

    /** @var array<string, array> per file results */
    protected array $files = [];

    protected array $servers = [];
    protected array $upstreams = [];
    protected array $edges = [];
    protected array $modules = [];
    protected array $warnings = [];

    // set while walking a file nginx didn't load, so its includes may point at unloaded files too
    protected bool $walkingUnloaded = false;

    public function __construct(protected string $mainPath, protected string $confDir)
    {
    }

    /**
     * @param array<string, string> $sources path => content, loaded files first (dump order)
     * @param string[] $loaded paths nginx actually loaded (from -T)
     */
    public function analyze(array $sources, array $loaded): array
    {
        $parser = new Parser();
        foreach ($sources as $path => $content) {
            $this->docs[$path] = $parser->parse($content, $path);
            $doc = $this->docs[$path];
            $this->files[$path] = [
                'path' => $path,
                'loaded' => in_array($path, $loaded, true),
                'parse_status' => $doc->ok() ? 'full' : 'failed',
                'parse_errors' => $doc->errors,
                'notes' => $doc->notes,
                'contexts' => [],
                'included_by' => [],
                'includes' => [],
                'server_blocks' => 0,
                'upstreams' => 0,
                'domains' => [],
                'listen' => [],
                'roots' => [],
                'ssl' => [],
                'upstream_refs' => [],
                'php_fpm_refs' => [],
                'log_paths' => [],
                'warnings' => [],
            ];
            if ($doc->notes !== []) {
                $this->files[$path]['parse_status'] = $doc->ok() ? 'partial' : 'failed';
            }
        }

        // walk from the main file in the main context. Unloaded files (disabled sites)
        // are walked on their own as if they were included from http {}
        if (isset($this->docs[$this->mainPath])) {
            $this->files[$this->mainPath]['contexts'][] = 'main';
            $this->walk($this->expand($this->docs[$this->mainPath]->children, $this->mainPath, [$this->mainPath]), ['main']);
        }
        foreach ($this->files as $path => $info) {
            if (! $info['loaded'] && $path !== $this->mainPath && $this->docs[$path]->ok()) {
                $this->files[$path]['contexts'][] = 'http';
                $this->walkingUnloaded = true;
                $this->walk($this->expand($this->docs[$path]->children, $path, [$path]), ['main', 'http'], false);
                $this->walkingUnloaded = false;
            }
        }

        $this->checkConflicts();
        $this->linkUpstreamRefs();

        foreach ($this->files as $path => &$info) {
            $info['role'] = $this->role($path, $info);
            $info['confidence'] = $this->confidence($path, $info);
            foreach (['domains', 'listen', 'roots', 'upstream_refs', 'php_fpm_refs', 'log_paths', 'contexts', 'included_by'] as $k) {
                $info[$k] = array_values(array_unique($info[$k], SORT_REGULAR));
            }
        }
        unset($info);

        return [
            'files' => $this->files,
            'servers' => $this->servers,
            'upstreams' => $this->upstreams,
            'include_graph' => $this->edges,
            'load_modules' => $this->modules,
            'warnings' => $this->warnings,
        ];
    }

    /**
     * Replace include directives with the content of the included files, recursively.
     * Every node remembers which file it came from.
     *
     * @return array<int, array{d: Directive, file: string, children: ?array}>
     */
    protected function expand(array $children, string $file, array $stack): array
    {
        $out = [];
        foreach ($children as $node) {
            if (! $node instanceof Directive) {
                continue;
            }
            if ($node->name === 'include' && $node->children === null && isset($node->args[0])) {
                foreach ($this->resolveInclude($node->args[0]) as $target) {
                    $this->edges[] = ['from' => $file, 'to' => $target, 'line' => $node->line];
                    $this->files[$file]['includes'][] = $target;
                    $this->files[$target]['included_by'][] = $file;
                    if (in_array($target, $stack, true)) {
                        $this->files[$file]['warnings'][] = "include loop: {$target} (line {$node->line})";
                        continue;
                    }
                    if (! isset($this->docs[$target])) {
                        continue;
                    }
                    $out[] = ['include' => $target, 'd' => $node, 'file' => $file, 'children' => $this->expand($this->docs[$target]->children, $target, [...$stack, $target])];
                }
                continue;
            }
            $out[] = [
                'd' => $node,
                'file' => $file,
                'children' => $node->children === null ? null : $this->expand($node->children, $file, $stack),
            ];
        }
        return $out;
    }

    /**
     * @return string[]
     */
    public function resolveInclude(string $pattern): array
    {
        if (! str_starts_with($pattern, '/')) {
            $pattern = rtrim($this->confDir, '/') . '/' . $pattern;
        }
        if (! preg_match('/[*?\[]/', $pattern)) {
            return isset($this->files[$pattern]) ? [$pattern] : [];
        }
        $matches = [];
        foreach (array_keys($this->files) as $path) {
            if (fnmatch($pattern, $path, FNM_PATHNAME | FNM_PERIOD)) {
                $matches[] = $path;
            }
        }
        sort($matches, SORT_STRING);
        // a glob over a dir with disabled sites must not pull in files nginx didn't load
        if ($this->walkingUnloaded || ! $this->anyLoaded()) {
            return $matches;
        }
        return array_values(array_filter($matches, fn ($p) => $this->files[$p]['loaded']));
    }

    protected function anyLoaded(): bool
    {
        foreach ($this->files as $f) {
            if ($f['loaded']) {
                return true;
            }
        }
        return false;
    }

    protected function walk(array $nodes, array $context, bool $loaded = true): void
    {
        foreach ($nodes as $node) {
            if (isset($node['include'])) {
                $this->files[$node['include']]['contexts'][] = end($context);
                $this->walk($node['children'], $context, $loaded);
                continue;
            }
            /** @var Directive $d */
            $d = $node['d'];
            $here = end($context);

            if ($d->name === 'load_module' && $here === 'main') {
                $this->modules[] = $d->arg(0);
            }

            if ($d->isBlock() && ! in_array($d->name, self::KNOWN_BLOCKS, true) && $d->raw === null) {
                $this->files[$node['file']]['unknown_blocks'][] = $d->name;
            }

            if ($d->name === 'server' && in_array($here, ['http', 'stream'], true) && $d->children !== null) {
                $this->server($node, $here, $loaded);
                continue;
            }
            if ($d->name === 'upstream' && in_array($here, ['http', 'stream'], true) && $d->children !== null) {
                $this->upstream($node, $here);
                continue;
            }
            if ($d->children !== null && in_array($d->name, ['http', 'stream', 'events', 'mail'], true)) {
                if ($d->name === 'mail') {
                    $this->files[$node['file']]['unknown_blocks'][] = 'mail';
                }
                $this->walk($node['children'], [...$context, $d->name], $loaded);
            }
        }
    }

    protected function server(array $node, string $context, bool $loaded): void
    {
        $file = $node['file'];
        $s = [
            'file' => $file,
            'line' => $node['d']->line,
            'context' => $context,
            'loaded' => $loaded,
            'block_index' => $this->files[$file]['server_blocks'],
            'server_names' => [],
            'listen' => [],
            'ssl' => false,
            'http2' => false,
            'root' => null,
            'index' => [],
            'certificates' => [],
            'certificate_keys' => [],
            'access_log' => [],
            'error_log' => [],
            'return' => null,
            'locations' => [],
            'php_fpm_refs' => [],
            'proxy_refs' => [],
            'includes' => [],
            'has_if' => false,
        ];
        $this->files[$file]['server_blocks']++;

        $this->collectServer($node['children'], $s, 0);

        if ($s['listen'] === []) {
            // no listen = listen 80 (or 8000 when not root, but nobody runs that way)
            $s['listen'][] = $this->parseListen($context === 'stream' ? [] : ['80'], true);
        }
        foreach ($s['listen'] as $l) {
            if ($l['ssl']) {
                $s['ssl'] = true;
            }
            if ($l['http2']) {
                $s['http2'] = true;
            }
        }
        $s['type'] = $this->guessType($s);

        $f = &$this->files[$file];
        $f['domains'] = [...$f['domains'], ...$s['server_names']];
        $f['listen'] = [...$f['listen'], ...array_map(fn ($l) => $l['raw'], $s['listen'])];
        if ($s['root']) {
            $f['roots'][] = $s['root'];
        }
        if ($s['certificates']) {
            $f['ssl'][] = ['certificate' => $s['certificates'], 'key' => $s['certificate_keys']];
        }
        $f['php_fpm_refs'] = [...$f['php_fpm_refs'], ...$s['php_fpm_refs']];
        $f['upstream_refs'] = [...$f['upstream_refs'], ...$s['proxy_refs']];
        foreach ([...$s['access_log'], ...$s['error_log']] as $log) {
            $f['log_paths'][] = $log;
        }
        unset($f);

        $this->servers[] = $s;
    }

    /**
     * Server level directives + locations (nested ones flattened with depth).
     * Directives coming from included snippets are attributed to the server.
     */
    protected function collectServer(array $nodes, array &$s, int $depth, ?array &$location = null): void
    {
        foreach ($nodes as $node) {
            if (isset($node['include'])) {
                $s['includes'][] = $node['include'];
                $this->files[$node['include']]['contexts'][] = $location !== null ? 'location' : 'server';
                $this->collectServer($node['children'], $s, $depth, $location);
                continue;
            }
            $d = $node['d'];
            $args = $d->args;

            switch ($d->name) {
                case 'location':
                    $loc = $this->location($d, $node['file'], $depth);
                    $this->collectServer($node['children'] ?? [], $s, $depth + 1, $loc);
                    $s['locations'][] = $loc;
                    continue 2;
                case 'if':
                    $s['has_if'] = true;
                    // directives inside if still matter for refs (proxy_pass inside if, sadly common)
                    $this->collectServer($node['children'] ?? [], $s, $depth, $location);
                    continue 2;
                case 'fastcgi_pass':
                    $s['php_fpm_refs'][] = $args[0] ?? '';
                    break;
                case 'proxy_pass':
                case 'grpc_pass':
                case 'uwsgi_pass':
                    $s['proxy_refs'][] = $args[0] ?? '';
                    break;
            }

            if ($location !== null) {
                if (in_array($d->name, ['proxy_pass', 'fastcgi_pass', 'grpc_pass', 'root', 'alias', 'return', 'try_files', 'rewrite'], true)) {
                    $location['directives'][$d->name] = implode(' ', $args);
                }
                if ($d->name === 'proxy_set_header' && strtolower($args[0] ?? '') === 'upgrade') {
                    $location['websocket'] = true;
                }
                continue;
            }

            switch ($d->name) {
                case 'server_name':
                    $s['server_names'] = [...$s['server_names'], ...$args];
                    break;
                case 'listen':
                    $s['listen'][] = $this->parseListen($args);
                    break;
                case 'ssl':
                    // old style `ssl on;`
                    if (($args[0] ?? '') === 'on') {
                        foreach ($s['listen'] as &$l) {
                            $l['ssl'] = true;
                        }
                        unset($l);
                        $s['ssl'] = true;
                    }
                    break;
                case 'http2':
                    if (($args[0] ?? '') === 'on') {
                        $s['http2'] = true;
                    }
                    break;
                case 'root':
                    $s['root'] = $args[0] ?? null;
                    break;
                case 'index':
                    $s['index'] = $args;
                    break;
                case 'ssl_certificate':
                    $s['certificates'][] = $args[0] ?? '';
                    break;
                case 'ssl_certificate_key':
                    $s['certificate_keys'][] = $args[0] ?? '';
                    break;
                case 'access_log':
                    if (($args[0] ?? 'off') !== 'off') {
                        $s['access_log'][] = $args[0];
                    }
                    break;
                case 'error_log':
                    if (isset($args[0])) {
                        $s['error_log'][] = $args[0];
                    }
                    break;
                case 'return':
                    $s['return'] = implode(' ', $args);
                    break;
            }
        }
    }

    protected function location(Directive $d, string $file, int $depth): array
    {
        $args = $d->args;
        $modifier = null;
        $path = $args[0] ?? '';
        if (in_array($path, ['=', '~', '~*', '^~'], true)) {
            $modifier = $path;
            $path = $args[1] ?? '';
        } elseif (str_starts_with($path, '@')) {
            $modifier = '@';
        }
        return [
            'path' => $path,
            'modifier' => $modifier,
            'line' => $d->line,
            'file' => $file,
            'depth' => $depth,
            'directives' => [],
            'websocket' => false,
        ];
    }

    public function parseListen(array $args, bool $implicit = false): array
    {
        $addr = $args[0] ?? '80';
        $out = [
            'raw' => implode(' ', $args) ?: '80',
            'address' => null,
            'port' => null,
            'unix' => null,
            'ipv6' => false,
            'ssl' => false,
            'http2' => false,
            'quic' => false,
            'default_server' => false,
            'proxy_protocol' => false,
            'implicit' => $implicit,
        ];
        if (str_starts_with($addr, 'unix:')) {
            $out['unix'] = substr($addr, 5);
        } elseif (preg_match('/^\[([0-9a-fA-F:.]+)\](?::(\d+))?$/', $addr, $m)) {
            $out['address'] = $m[1];
            $out['port'] = isset($m[2]) ? (int) $m[2] : 80;
            $out['ipv6'] = true;
        } elseif (ctype_digit($addr)) {
            $out['address'] = '*';
            $out['port'] = (int) $addr;
        } elseif (preg_match('/^(.+):(\d+)$/', $addr, $m)) {
            $out['address'] = $m[1];
            $out['port'] = (int) $m[2];
        } else {
            $out['address'] = $addr;
            $out['port'] = 80;
        }
        foreach (array_slice($args, 1) as $flag) {
            match (true) {
                $flag === 'ssl' => $out['ssl'] = true,
                $flag === 'http2' => $out['http2'] = true,
                $flag === 'quic' => $out['quic'] = true,
                $flag === 'default_server' || $flag === 'default' => $out['default_server'] = true,
                $flag === 'proxy_protocol' => $out['proxy_protocol'] = true,
                default => null,
            };
        }
        return $out;
    }

    protected function guessType(array $s): string
    {
        if ($s['context'] === 'stream') {
            return 'stream';
        }
        if ($s['return'] !== null && preg_match('/^30[1278]\b/', $s['return'])) {
            return 'redirect';
        }
        // whatever handles "/" decides what the site is, a php sub-location doesn't make it a php site
        foreach ($s['locations'] as $loc) {
            if ($loc['path'] === '/' && $loc['modifier'] === null && isset($loc['directives']['proxy_pass'])) {
                return 'proxy';
            }
        }
        if ($s['php_fpm_refs'] !== []) {
            return 'php';
        }
        if ($s['proxy_refs'] !== []) {
            return 'proxy';
        }
        if ($s['root'] !== null) {
            return 'static';
        }
        return 'custom';
    }

    protected function upstream(array $node, string $context): void
    {
        $u = [
            'name' => $node['d']->arg(0),
            'file' => $node['file'],
            'line' => $node['d']->line,
            'context' => $context,
            'method' => 'round_robin',
            'hash_key' => null,
            'keepalive' => null,
            'servers' => [],
            'referenced_by' => [],
        ];
        foreach ($node['children'] ?? [] as $child) {
            if (! isset($child['d'])) {
                continue;
            }
            $d = $child['d'];
            switch ($d->name) {
                case 'server':
                    $srv = ['address' => $d->arg(0), 'weight' => 1, 'max_fails' => null, 'fail_timeout' => null, 'backup' => false, 'down' => false];
                    foreach (array_slice($d->args, 1) as $p) {
                        if (str_contains($p, '=')) {
                            [$k, $v] = explode('=', $p, 2);
                            if (array_key_exists($k, $srv)) {
                                $srv[$k] = $k === 'weight' || $k === 'max_fails' ? (int) $v : $v;
                            }
                        } elseif ($p === 'backup' || $p === 'down') {
                            $srv[$p] = true;
                        }
                    }
                    $u['servers'][] = $srv;
                    break;
                case 'least_conn':
                case 'ip_hash':
                case 'random':
                    $u['method'] = $d->name;
                    break;
                case 'hash':
                    $u['method'] = 'hash';
                    $u['hash_key'] = implode(' ', $d->args);
                    break;
                case 'keepalive':
                    $u['keepalive'] = (int) $d->arg(0);
                    break;
            }
        }
        $this->upstreams[] = $u;
        $this->files[$node['file']]['upstreams']++;
    }

    protected function linkUpstreamRefs(): void
    {
        $names = array_column($this->upstreams, 'name');
        foreach ($this->servers as $si => $s) {
            foreach ([...$s['proxy_refs'], ...$s['php_fpm_refs']] as $ref) {
                $host = preg_replace('#^[a-z]+://#', '', $ref);
                $host = explode('/', $host)[0];
                $i = array_search($host, $names, true);
                if ($i !== false) {
                    $this->upstreams[$i]['referenced_by'][] = ['file' => $s['file'], 'line' => $s['line']];
                }
            }
        }
    }

    /**
     * Same server_name on the same port in two server blocks: nginx ignores the
     * second one and only warns. Worth showing.
     */
    protected function checkConflicts(): void
    {
        $seen = [];
        foreach ($this->servers as $idx => $s) {
            if (! $s['loaded'] || $s['context'] !== 'http') {
                continue;
            }
            foreach ($s['listen'] as $l) {
                foreach ($s['server_names'] as $name) {
                    if ($name === '' || $name === '_') {
                        continue;
                    }
                    $key = strtolower($name) . '|' . ($l['unix'] ?? $l['port']);
                    if (isset($seen[$key]) && $seen[$key][0] !== $idx) {
                        $msg = "server_name {$name} on port " . ($l['port'] ?? $l['unix']) . " is defined twice ({$seen[$key][1]} and {$s['file']}:{$s['line']}), nginx only uses the first";
                        $this->warnings[] = ['type' => 'server_name_conflict', 'message' => $msg, 'file' => $s['file'], 'line' => $s['line']];
                        $this->files[$s['file']]['warnings'][] = $msg;
                    } elseif (! isset($seen[$key])) {
                        $seen[$key] = [$idx, $s['file'] . ':' . $s['line']];
                    }
                }
            }
        }
    }

    protected function role(string $path, array $info): string
    {
        if ($path === $this->mainPath) {
            return 'main';
        }
        if ($info['server_blocks'] > 0) {
            return 'site';
        }
        if ($info['upstreams'] > 0) {
            return 'upstream';
        }
        if (array_intersect($info['contexts'], ['server', 'location']) !== []) {
            return 'snippet';
        }
        return 'other';
    }

    protected function confidence(string $path, array $info): string
    {
        if ($info['parse_status'] === 'failed') {
            return 'failed';
        }
        if ($info['parse_status'] === 'partial' || ! empty($info['unknown_blocks'] ?? [])) {
            return 'partial';
        }
        return 'full';
    }
}
