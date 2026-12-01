<?php

namespace App\Http\Requests\API\REST\V1\Dashboard\PhpPool;

use Illuminate\Validation\Validator;

/**
 * Pool values end up in an ini file read by root (php-fpm master), so the
 * formats are strict: no line breaks, no ini comments, nothing that adds a key.
 */
trait PoolRules
{
    const NAME = '/^[a-z][a-z0-9_-]{0,30}$/';
    const ACCOUNT = '/^[a-z_][a-z0-9_-]{0,31}$/';
    // a unix socket, or a loopback address. a bare port makes php-fpm listen on every interface
    const LISTEN = '/^(\/[A-Za-z0-9._\/-]+\.sock|127\.\d{1,3}\.\d{1,3}\.\d{1,3}:\d{2,5}|\[::1\]:\d{2,5})$/';
    const SETTING_KEY = '/^php_(admin_)?(value|flag)\[[A-Za-z0-9_.]{1,64}\]$/';

    protected function fieldRules(bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';
        return [
            'user' => ['sometimes', 'string', 'regex:' . self::ACCOUNT, 'not_in:root'],
            'group' => ['sometimes', 'string', 'regex:' . self::ACCOUNT, 'not_in:root'],
            'listen' => ['sometimes', 'string', 'max:200', 'regex:' . self::LISTEN, 'not_regex:/\/\.\.?\//'],
            'listen_owner' => ['sometimes', 'nullable', 'string', 'regex:' . self::ACCOUNT],
            'listen_group' => ['sometimes', 'nullable', 'string', 'regex:' . self::ACCOUNT],
            'listen_mode' => ['sometimes', 'nullable', 'string', 'regex:/^0[0-7]{3}$/'],
            'pm' => [$req, 'in:static,dynamic,ondemand'],
            'pm_max_children' => [$req, 'integer', 'min:1', 'max:1000'],
            'pm_start_servers' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:1000'],
            'pm_min_spare_servers' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:1000'],
            'pm_max_spare_servers' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:1000'],
            'pm_max_requests' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:1000000'],
            'pm_process_idle_timeout' => ['sometimes', 'nullable', 'string', 'regex:/^\d{1,5}[smhd]?$/'],
            'php_settings' => ['sometimes', 'array', 'max:50'],
            'php_settings.*' => ['nullable', 'string', 'max:500', 'regex:/^[^\r\n\0;]*$/'],
        ];
    }

    /**
     * Key format, and the dynamic pm ordering php-fpm itself insists on.
     */
    protected function poolRules(Validator $validator, array $current = []): void
    {
        foreach (array_keys($this->input('php_settings', []) ?? []) as $key) {
            if (! preg_match(self::SETTING_KEY, (string) $key)) {
                $validator->errors()->add('php_settings', "{$key}: use php_value[name], php_flag[name], php_admin_value[name] or php_admin_flag[name].");
            }
        }
        $data = array_merge($current, $this->all());
        if (($data['pm'] ?? null) !== 'dynamic') {
            return;
        }
        $max = (int) ($data['pm_max_children'] ?? 0);
        $min = (int) ($data['pm_min_spare_servers'] ?? 1);
        $spare = (int) ($data['pm_max_spare_servers'] ?? 3);
        $start = (int) ($data['pm_start_servers'] ?? $min);
        if ($min > $spare) {
            $validator->errors()->add('pm_min_spare_servers', 'Min spare servers can\'t be more than max spare servers.');
        }
        if ($spare > $max) {
            $validator->errors()->add('pm_max_spare_servers', 'Max spare servers can\'t be more than max children.');
        }
        if ($start < $min || $start > $spare) {
            $validator->errors()->add('pm_start_servers', 'Start servers has to be between min and max spare servers.');
        }
    }
}
