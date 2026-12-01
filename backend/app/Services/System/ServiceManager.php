<?php

namespace App\Services\System;

use App\Models\PhpVersion;
use App\Models\SystemService;
use App\Models\Website;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Audit\Audit;
use App\Services\ActionRefused;

/**
 * systemd units the agent is allowed to see (nginx, php-fpm, our own).
 * The agent checks the unit patterns again, this class adds the rules that
 * need panel knowledge: what a unit is used by and what must never be stopped.
 */
class ServiceManager
{
    const ACTIONS = ['start', 'stop', 'restart', 'reload'];

    public function __construct(protected AgentClient $agent)
    {
    }

    /**
     * @return array{init: string, available: bool, units: array}
     */
    public function list(): array
    {
        $res = $this->agent->call('service.list');
        $versions = PhpVersion::where('present', true)->whereNotNull('fpm_service')->get()->keyBy(fn ($v) => $this->unitName($v->fpm_service));
        $units = collect($res['units'] ?? [])->map(function ($u) use ($versions) {
            $version = $versions[$u['unit']] ?? null;
            $this->remember($u);
            return [
                'unit' => $u['unit'],
                'kind' => $u['kind'],
                'active_state' => $u['active_state'],
                'sub_state' => $u['sub_state'],
                'unit_file_state' => $u['unit_file_state'],
                'main_pid' => $u['main_pid'] ?: null,
                'exec_path' => $u['exec_path'] ?: null,
                'php_version' => $version ? ['id' => $version->id, 'branch' => $version->branch] : null,
                'websites' => $version ? Website::where('php_version_id', $version->id)->where('status', 'enabled')->count() : 0,
                'actions' => $this->allowed($u['unit'], $u['kind']),
                'note' => $this->note($u['unit'], $u['kind']),
            ];
        })->values()->all();

        return ['init' => $res['init'] ?? 'none', 'available' => (bool) ($res['available'] ?? false), 'units' => $units];
    }

    /**
     * Runs one action. nginx goes through nginx.control (it tests the config),
     * php-fpm gets `php-fpm -t` first so a broken pool doesn't take PHP down.
     */
    public function control(string $unit, string $action): array
    {
        $unit = $this->unitName($unit);
        $known = collect($this->agent->call('service.list')['units'] ?? [])->firstWhere('unit', $unit);
        if (! $known) {
            throw new ActionRefused("{$unit} is not one of the services the panel manages.");
        }
        if ($known['kind'] === 'nginx') {
            throw new ActionRefused('Nginx is started and reloaded from its own controls, which test the configuration first.');
        }
        if (! in_array($action, $this->allowed($unit, $known['kind']), true)) {
            throw new ActionRefused($this->note($unit, $known['kind']) ?? "{$action} is not allowed for {$unit}.");
        }

        $test = null;
        if ($known['kind'] === 'php-fpm' && $action !== 'stop') {
            $binary = $this->fpmBinary($unit, $known);
            if ($binary) {
                $test = $this->agent->call('php.test', ['binary' => $binary]);
                if (! ($test['ok'] ?? false)) {
                    Audit::record('service.' . $action, null, ['unit' => $unit, 'reason' => 'config_test_failed'], 'failure');
                    throw new AgentException('php-fpm -t failed, nothing was changed', 'config_test_failed', ['output' => $test['output'] ?? '']);
                }
            }
        }

        try {
            $res = $this->agent->call('service.control', ['unit' => $unit, 'action' => $action], 150);
        } catch (AgentException $e) {
            Audit::record('service.' . $action, null, ['unit' => $unit, 'code' => $e->errorCode], 'failure');
            throw $e;
        }
        Audit::record('service.' . $action, null, ['unit' => $unit, 'state' => $res['state'] ?? null]);
        SystemService::where('unit', $unit)->update(['active_state' => $res['state'] ?? null, 'last_checked_at' => now()]);

        return ['unit' => $unit, 'action' => $action, 'state' => $res['state'] ?? null, 'output' => $res['output'] ?? '', 'test' => $test['output'] ?? null];
    }

    /**
     * Our own units: the agent can't restart itself mid-call and stopping the
     * panel from the panel only locks the admin out. Workers may be restarted.
     */
    public function allowed(string $unit, string $kind): array
    {
        if ($kind === 'better-nginx') {
            return preg_match('/(queue|worker|scheduler)/', $unit) ? ['restart'] : [];
        }
        return self::ACTIONS;
    }

    protected function note(string $unit, string $kind): ?string
    {
        if ($kind === 'nginx') {
            return 'Controlled with the nginx buttons, which run nginx -t first.';
        }
        if ($kind === 'better-nginx' && ! $this->allowed($unit, $kind)) {
            return 'Part of Better Nginx itself. Manage it with systemctl on the server.';
        }
        return null;
    }

    protected function fpmBinary(string $unit, array $known): ?string
    {
        $version = PhpVersion::where('present', true)->get()->first(fn ($v) => $v->fpm_service && $this->unitName($v->fpm_service) === $unit);
        return $version?->fpm_binary ?: ($known['exec_path'] ?? null);
    }

    protected function unitName(string $unit): string
    {
        return str_ends_with($unit, '.service') ? $unit : $unit . '.service';
    }

    protected function remember(array $u): void
    {
        SystemService::updateOrCreate(['unit' => $u['unit']], [
            'kind' => $u['kind'], 'active_state' => $u['active_state'], 'sub_state' => $u['sub_state'],
            'unit_file_state' => $u['unit_file_state'], 'main_pid' => $u['main_pid'] ?: null,
            'exec_start' => $u['exec_start'] ?? null, 'fragment_path' => $u['fragment_path'] ?? null, 'last_checked_at' => now(),
        ]);
    }
}
