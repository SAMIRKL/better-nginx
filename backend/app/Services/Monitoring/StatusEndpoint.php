<?php

namespace App\Services\Monitoring;

use App\Models\Deployment;
use App\Models\Setting;
use App\Services\ActionRefused;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Audit\Audit;
use App\Services\Config\ChangeSet;
use App\Services\Config\DeploymentService;
use App\Services\Config\ManagedLayout;

/**
 * The agent reads stub_status from one fixed loopback URL (agent.json
 * stub_status_url). If nginx doesn't answer there, this writes a small server
 * block that does, only reachable from the server itself.
 */
class StatusEndpoint
{
    public function __construct(protected AgentClient $agent, protected ManagedLayout $layout, protected DeploymentService $deployments)
    {
    }

    public function path(): ?string
    {
        $sites = $this->layout->dir('sites');
        // 00- like the common file, so it sorts before the websites
        return $sites ? $sites . '/00-better-nginx-status.conf' : null;
    }

    public function describe(): array
    {
        $caps = Setting::get('nginx.capabilities') ?? [];
        try {
            // asked live, agent.json may have changed since the last discovery
            $url = $this->agent->call('agent.info', [], 5)['stub_status_url'] ?? null;
            $stub = $this->agent->call('nginx.stub_status', [], 5);
        } catch (AgentException $e) {
            $url = Setting::get('agent.info')['stub_status_url'] ?? null;
            $stub = ['available' => false, 'reason' => $e->getMessage()];
        }
        return [
            'url' => $url,
            'answering' => (bool) ($stub['available'] ?? false),
            'reason' => $stub['reason'] ?? null,
            'module' => $caps['stub_status'] ?? 'unknown',
            'managed_file' => $this->path(),
        ];
    }

    public function content(string $url): string
    {
        $u = parse_url($url);
        $host = $u['host'] ?? '';
        $port = (int) ($u['port'] ?? 80);
        $path = $u['path'] ?? '/';
        if (($u['scheme'] ?? '') !== 'http' || ! in_array($host, ['127.0.0.1', 'localhost', '[::1]', '::1'], true) || ! preg_match('#^/[A-Za-z0-9._/-]*$#', $path)) {
            throw new ActionRefused('The agent\'s stub_status_url must be a loopback http address.');
        }
        $listen = in_array($host, ['[::1]', '::1'], true) ? "[::1]:{$port}" : "127.0.0.1:{$port}";
        return "# Managed by Better Nginx. Local status page for the monitoring, only reachable from this server.\n"
            . "server {\n"
            . "    listen {$listen};\n"
            . "    access_log off;\n\n"
            . "    location = {$path} {\n"
            . "        stub_status;\n"
            . "        allow 127.0.0.1;\n"
            . "        allow ::1;\n"
            . "        deny all;\n"
            . "    }\n\n"
            . "    location / {\n"
            . "        return 404;\n"
            . "    }\n"
            . "}\n";
    }

    public function enable(): Deployment
    {
        $state = $this->describe();
        if ($state['answering']) {
            throw new ActionRefused('Nginx already answers at ' . $state['url'] . '.');
        }
        if ($state['module'] === 'unavailable') {
            throw new ActionRefused('This nginx was built without the stub_status module.');
        }
        if (! $state['url'] || ! $state['managed_file']) {
            throw new ActionRefused('Run discovery first, the agent address and the managed folder are not known yet.');
        }
        $port = (int) (parse_url($state['url'], PHP_URL_PORT) ?: 80);
        // nginx -t doesn't notice a port somebody else holds, the reload would just fail to bind
        foreach ($this->agent->call('system.ports') as $p) {
            if ((int) ($p['port'] ?? 0) === $port && in_array($p['address'] ?? '', ['127.0.0.1', '0.0.0.0', '::', '::1'], true)) {
                throw new ActionRefused("Port {$port} is already in use by " . ($p['process'] ?? 'another program') . '. Change stub_status_url in agent.json.');
            }
        }

        $changes = (new ChangeSet())->write($state['managed_file'], $this->content($state['url']));
        $integration = $this->layout->integration();
        if (! $this->layout->ensureHook($changes, $integration)) {
            throw new ActionRefused($integration['reason'] ?? 'Nginx has no include where managed config can be plugged in.');
        }
        $deployment = $this->deployments->deploy($changes, 'monitoring', 'Enable the local stub_status endpoint');
        Audit::record('monitoring.stub_status', null, ['deployment_id' => $deployment->id, 'status' => $deployment->status]);
        return $deployment;
    }
}
