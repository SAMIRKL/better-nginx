<?php

namespace App\Http\Requests\API\REST\V1\Dashboard\Security;

use App\Models\Setting;
use App\Services\Security\SiteSecurity;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Negartarh\APIWrapper\Facades\APIResponse;

class APIDashboardWebsiteSecurityUpdateRequest extends FormRequest
{
    // values end up inside quoted nginx strings: no line breaks, backslashes or $ (variables)
    const HEADER_VALUE = '/^[^\\\\\r\n$]*$/';
    const PATH = '/^\/[A-Za-z0-9._~\/@+-]*$/';

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'ip_default' => ['required', 'in:allow,deny'],
            'ip_rules' => ['present', 'array', 'max:200'],
            'ip_rules.*.action' => ['required', 'in:allow,deny'],
            'ip_rules.*.source' => ['required', 'string', 'max:50'],

            'basic_auth' => ['required', 'array'],
            'basic_auth.enabled' => ['required', 'boolean'],
            'basic_auth.realm' => ['nullable', 'string', 'max:100', 'regex:/^[^"\\\\\r\n$]*$/'],
            'basic_auth.users' => ['present', 'array', 'max:50'],
            // no ":" — it separates the name from the hash in the file
            'basic_auth.users.*.username' => ['required', 'string', 'distinct', 'regex:/^[A-Za-z0-9._@-]{1,64}$/'],
            'basic_auth.users.*.password' => ['nullable', 'string', 'min:8', 'max:128'],

            'rate_limit' => ['required', 'array'],
            'rate_limit.enabled' => ['required', 'boolean'],
            'rate_limit.rate' => ['required', 'string', 'regex:/^[1-9]\d{0,4}r\/[sm]$/'],
            'rate_limit.burst' => ['required', 'integer', 'min:0', 'max:10000'],
            'rate_limit.nodelay' => ['required', 'boolean'],

            'conn_limit' => ['required', 'array'],
            'conn_limit.enabled' => ['required', 'boolean'],
            'conn_limit.per_ip' => ['required', 'integer', 'min:1', 'max:10000'],

            'headers' => ['required', 'array'],
            'headers.frame_options' => ['nullable', 'in:DENY,SAMEORIGIN'],
            'headers.nosniff' => ['required', 'boolean'],
            'headers.referrer_policy' => ['nullable', 'in:' . implode(',', SiteSecurity::REFERRER_POLICIES)],
            'headers.permissions_policy' => ['nullable', 'string', 'max:2000', 'regex:' . self::HEADER_VALUE, 'not_regex:/\'/'],
            'headers.csp' => ['nullable', 'string', 'max:4000', 'regex:' . self::HEADER_VALUE, 'not_regex:/"/'],
            'headers.hsts' => ['required', 'array'],
            'headers.hsts.enabled' => ['required', 'boolean'],
            'headers.hsts.max_age' => ['required', 'integer', 'min:0', 'max:63072000'],
            'headers.hsts.include_subdomains' => ['required', 'boolean'],
            'headers.hsts.preload' => ['required', 'boolean'],

            'tls_profile' => ['required', 'in:intermediate,modern'],
            'block_hidden' => ['required', 'boolean'],
            'block_sensitive' => ['required', 'boolean'],

            'path_rules' => ['present', 'array', 'max:30'],
            'path_rules.*.path' => ['required', 'string', 'max:200', 'distinct', 'regex:' . self::PATH, 'not_in:/', 'not_regex:/^\/\.well-known(\/|$)/'],
            'path_rules.*.action' => ['required', 'in:deny,allow_ips'],
            'path_rules.*.ips' => ['array', 'max:100'],
            'path_rules.*.ips.*' => ['string', 'max:50'],
        ];
    }

    public function after(): array
    {
        return [function (\Illuminate\Validation\Validator $v) {
            $data = $this->all();
            foreach ($data['ip_rules'] ?? [] as $i => $r) {
                if (! self::validSource($r['source'] ?? '')) {
                    $v->errors()->add("ip_rules.{$i}.source", 'Enter an IP address or a CIDR range like 203.0.113.0/24.');
                }
            }
            foreach ($data['path_rules'] ?? [] as $i => $r) {
                if (($r['action'] ?? '') !== 'allow_ips') {
                    continue;
                }
                if (empty($r['ips'])) {
                    $v->errors()->add("path_rules.{$i}.ips", 'List the addresses that may open this path.');
                }
                foreach ($r['ips'] ?? [] as $ip) {
                    if (! self::validSource((string) $ip)) {
                        $v->errors()->add("path_rules.{$i}.ips", "{$ip} is not an IP address or CIDR range.");
                        break;
                    }
                }
            }
            $hsts = $data['headers']['hsts'] ?? [];
            if (! empty($hsts['preload']) && (empty($hsts['include_subdomains']) || ($hsts['max_age'] ?? 0) < 31536000)) {
                $v->errors()->add('headers.hsts.preload', 'Preload needs includeSubDomains and a max-age of at least one year.');
            }

            // only what the installed nginx was built with
            $caps = Setting::get('nginx.capabilities') ?? [];
            $needs = [
                'basic_auth.enabled' => ['auth_basic', ! empty($data['basic_auth']['enabled'])],
                'rate_limit.enabled' => ['limit_req', ! empty($data['rate_limit']['enabled'])],
                'conn_limit.enabled' => ['limit_conn', ! empty($data['conn_limit']['enabled'])],
                'ip_rules' => ['access', ! empty($data['ip_rules']) || ($data['ip_default'] ?? '') === 'deny'],
                'path_rules' => ['geo', ! empty($data['path_rules'])],
            ];
            foreach ($needs as $field => [$cap, $used]) {
                if ($used && ($caps[$cap] ?? 'unknown') === 'unavailable') {
                    $v->errors()->add($field, "This nginx was built without the {$cap} module.");
                }
            }
            if (! empty($data['path_rules']) && ($caps['map'] ?? 'unknown') === 'unavailable') {
                $v->errors()->add('path_rules', 'This nginx was built without the map module.');
            }
        }];
    }

    public static function validSource(string $source): bool
    {
        $parts = explode('/', $source);
        if (count($parts) > 2 || ! filter_var($parts[0], FILTER_VALIDATE_IP)) {
            return false;
        }
        if (count($parts) === 1) {
            return true;
        }
        $max = str_contains($parts[0], ':') ? 128 : 32;
        return ctype_digit($parts[1]) && (int) $parts[1] <= $max;
    }

    protected function failedValidation(Validator $validator)
    {
        throw new HttpResponseException(APIResponse::badRequest($validator->errors(), $validator->errors()->first()));
    }
}
