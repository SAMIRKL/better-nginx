<?php

namespace App\Services\Config;

use App\Models\ConfigurationFile;
use App\Models\Setting;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Nginx\Parser\Directive;
use App\Services\Nginx\Parser\Parser;

/**
 * Where our files live and how nginx gets to load them.
 *
 * Managed dir = <nginx conf dir>/better-nginx/{sites,upstreams,snippets}. nginx only
 * sees it through one hook file that we drop next to an include glob that http {}
 * already has (conf.d/*.conf or sites-enabled/*). We never edit nginx.conf on our own.
 */
class ManagedLayout
{
    const HOOK_NAME = 'zz-better-nginx';

    public function __construct(protected AgentClient $agent)
    {
    }

    public function confDir(): ?string
    {
        return Setting::get('nginx.install')['conf_dir'] ?? null;
    }

    public function confPath(): ?string
    {
        return Setting::get('nginx.install')['conf_path'] ?? null;
    }

    public function managedDir(): ?string
    {
        $confDir = $this->confDir();
        if (! $confDir) {
            return null;
        }
        $name = Setting::get('agent.info')['managed_dir'] ?? config('betternginx.managed_dir_name');
        return rtrim($confDir, '/') . '/' . $name;
    }

    public function dir(string $kind): ?string
    {
        $managed = $this->managedDir();
        return $managed ? $managed . '/' . $kind : null; // sites | upstreams | snippets
    }

    public function isManagedPath(string $path): bool
    {
        $managed = $this->managedDir();
        if (! $managed || str_contains($path, '/../') || str_ends_with($path, '/..')) {
            return false;
        }
        return str_starts_with($path, $managed . '/');
    }

    public function hookContent(): string
    {
        $managed = $this->managedDir();
        return "# Managed by Better Nginx. Loads the upstreams and websites created in the panel.\n"
            . "# Removing this file turns all of them off; the panel offers to put it back.\n"
            . "include {$managed}/upstreams/*.conf;\n"
            . "include {$managed}/sites/*.conf;\n";
    }

    /**
     * Figure out the integration point.
     *
     * status: present (hook exists or nginx.conf already includes our dir)
     *         needed  (we know where to put the hook, it's just not there yet)
     *         manual  (http {} has no include glob we can use, admin must add one line)
     *         unknown (nginx not discovered yet / main config unreadable)
     */
    public function integration(): array
    {
        $confPath = $this->confPath();
        $confDir = $this->confDir();
        if (! $confPath || ! $confDir) {
            return ['status' => 'unknown', 'reason' => 'Run discovery first, the nginx config location is not known yet.'];
        }

        try {
            $main = $this->agent->call('file.read', ['path' => $confPath]);
        } catch (AgentException $e) {
            return ['status' => 'unknown', 'reason' => 'Cannot read ' . $confPath . ': ' . $e->getMessage()];
        }

        $doc = (new Parser())->parse($main['content'] ?? '', $confPath);
        $http = collect($doc->directives('http'))->first();
        if (! $http) {
            return ['status' => 'manual', 'reason' => 'nginx.conf has no http {} block.'];
        }

        $managed = $this->managedDir();
        $globs = [];
        foreach ($http->directives('include') as $inc) {
            /** @var Directive $inc */
            $value = $inc->arg(0) ?? '';
            if ($value === '') {
                continue;
            }
            if ($value[0] !== '/') {
                $value = rtrim($confDir, '/') . '/' . $value;
            }
            if (str_starts_with($value, $managed . '/')) {
                // admin wired it by hand, nothing for us to add
                return ['status' => 'present', 'hook_path' => null, 'via' => 'main_config', 'include' => $value];
            }
            $globs[] = $value;
        }

        $hookPath = null;
        // conf.d/*.conf style wins, files there are http level by convention
        foreach ($globs as $g) {
            if (str_ends_with($g, '/*.conf')) {
                $hookPath = substr($g, 0, -strlen('*.conf')) . self::HOOK_NAME . '.conf';
                break;
            }
        }
        if (! $hookPath) {
            foreach ($globs as $g) {
                if (str_ends_with($g, '/*')) {
                    $hookPath = substr($g, 0, -1) . self::HOOK_NAME;
                    break;
                }
            }
        }
        if (! $hookPath) {
            return [
                'status' => 'manual',
                'reason' => 'The http {} block has no include glob (like conf.d/*.conf) to hook into.',
                'suggested_line' => "include {$managed}/sites/*.conf;",
            ];
        }

        $stat = $this->agent->call('file.stat', ['paths' => [$hookPath]]);
        $exists = (bool) ($stat[0]['exists'] ?? false);

        if ($exists && ($stat[0]['sha256'] ?? null) !== hash('sha256', $this->hookContent())) {
            // there is a hook, but not the current one (older version, or edited)
            $current = $this->agent->call('file.read', ['path' => $hookPath])['content'] ?? '';
            if (! str_contains($current, 'Managed by Better Nginx')) {
                return [
                    'status' => 'manual',
                    'hook_path' => $hookPath,
                    'reason' => "{$hookPath} exists and was not written by Better Nginx. Rename it, or include {$managed}/sites/*.conf yourself.",
                    'suggested_line' => "include {$managed}/sites/*.conf;",
                ];
            }
            return ['status' => 'needed', 'hook_path' => $hookPath, 'via' => 'hook', 'stale' => true];
        }

        // some other loaded file (from discovery) may already include our dir. a second
        // include would load every site twice ("conflicting server name")
        if (! $exists) {
            $other = ConfigurationFile::where('is_enabled', true)
                ->where('path', '!=', $hookPath)
                ->where('content', 'like', '%' . $managed . '/sites/%')
                ->get()
                ->first(function ($f) use ($managed) {
                    return preg_match('#^\s*include\s+["\']?' . preg_quote($managed, '#') . '/sites/#m', (string) $f->content);
                });
            if ($other) {
                return ['status' => 'present', 'hook_path' => null, 'via' => 'other_file', 'include' => $other->path];
            }
        }

        return [
            'status' => $exists ? 'present' : 'needed',
            'hook_path' => $hookPath,
            'via' => 'hook',
        ];
    }

    /**
     * Our hook loads upstreams/ too. When the admin wired the managed dir by hand
     * they may have included sites/ only; returns the line to add in that case.
     */
    public function upstreamsMissing(?array $integration = null): ?string
    {
        $integration ??= $this->integration();
        if (($integration['via'] ?? null) === 'hook' || $integration['status'] !== 'present') {
            // our own hook, or not integrated yet (the hook will be added)
            return null;
        }
        $dir = $this->dir('upstreams');
        $pattern = '#^\s*include\s+["\']?' . preg_quote($dir, '#') . '/#m';
        $sources = [];
        if ($integration['via'] === 'main_config') {
            $sources[] = $this->agent->call('file.read', ['path' => $this->confPath()])['content'] ?? '';
        } else {
            $sources[] = (string) ConfigurationFile::where('path', $integration['include'] ?? '')->value('content');
        }
        foreach ($sources as $content) {
            if (preg_match($pattern, $content)) {
                return null;
            }
        }
        return "include {$dir}/*.conf;";
    }

    /**
     * Adds the hook file to the change set when it isn't there yet.
     * Returns false when we can't integrate automatically.
     */
    public function ensureHook(ChangeSet $changes, ?array $integration = null): bool
    {
        $integration ??= $this->integration();
        if ($integration['status'] === 'present') {
            return true;
        }
        if ($integration['status'] !== 'needed') {
            return false;
        }
        $changes->hook($integration['hook_path'], $this->hookContent());
        return true;
    }
}
