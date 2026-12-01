<?php

namespace App\Http\Requests\API\REST\V1\Dashboard\Upstream;

use App\Services\Proxy\UpstreamManager;
use Illuminate\Validation\Validator;

trait UpstreamRules
{
    // 127.0.0.1:3000, app.internal:8080, [::1]:3000, unix:/run/app.sock
    const ADDRESS = '/^(unix:\/[A-Za-z0-9._\/-]+|[A-Za-z0-9.-]+:\d{1,5}|\[[0-9A-Fa-f:]+\]:\d{1,5})$/';

    protected function fieldRules(bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';
        return [
            'method' => ['sometimes', 'in:' . implode(',', UpstreamManager::METHODS)],
            'hash_key' => ['nullable', 'string', 'max:100', 'regex:/^\$[a-z0-9_]+$/'],
            'consistent' => ['sometimes', 'boolean'],
            'keepalive' => ['nullable', 'integer', 'min:1', 'max:1024'],
            'servers' => [$req, 'array', 'min:1', 'max:64'],
            'servers.*.address' => ['required', 'string', 'max:300', 'distinct', 'regex:' . self::ADDRESS],
            'servers.*.weight' => ['nullable', 'integer', 'min:1', 'max:100'],
            'servers.*.max_fails' => ['nullable', 'integer', 'min:0', 'max:100'],
            'servers.*.fail_timeout' => ['nullable', 'string', 'regex:/^\d{1,4}(s|m|h)?$/'],
            'servers.*.backup' => ['sometimes', 'boolean'],
            'servers.*.down' => ['sometimes', 'boolean'],
        ];
    }

    protected function methodRules(Validator $validator, ?array $current = null): void
    {
        $data = array_merge($current ?? [], $this->all());
        $method = $data['method'] ?? 'round_robin';
        if ($method === 'hash' && blank($data['hash_key'] ?? null)) {
            $validator->errors()->add('hash_key', 'Hash needs a key, for example $request_uri or $remote_addr.');
        }
        // nginx refuses "backup" with these balancing methods
        if (in_array($method, ['ip_hash', 'hash', 'random'])) {
            foreach ($data['servers'] ?? [] as $i => $server) {
                if (! empty($server['backup'])) {
                    $validator->errors()->add("servers.{$i}.backup", 'Backup servers cannot be used with ' . str_replace('_', ' ', $method) . '.');
                }
            }
        }
        $servers = $data['servers'] ?? [];
        if ($servers && collect($servers)->every(fn ($s) => ! empty($s['down']) || ! empty($s['backup']))) {
            $validator->errors()->add('servers', 'At least one server has to be active.');
        }
        foreach (app(UpstreamManager::class)->capabilityProblems($data) as $field => $message) {
            $validator->errors()->add($field, $message);
        }
    }
}
