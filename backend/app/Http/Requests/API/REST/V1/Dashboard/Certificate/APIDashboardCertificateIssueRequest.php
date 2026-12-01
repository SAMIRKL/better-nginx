<?php

namespace App\Http\Requests\API\REST\V1\Dashboard\Certificate;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Negartarh\APIWrapper\Facades\APIResponse;
use App\Models\Website;

class APIDashboardCertificateIssueRequest extends FormRequest
{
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
            'domains' => ['required', 'array', 'min:1', 'max:100'],
            'domains.*' => ['required', 'string', 'max:253', 'distinct', 'regex:/^(\*\.)?([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/i'],
            'challenge' => ['required', 'in:http-01,dns-01'],
            'dns_provider_id' => ['required_if:challenge,dns-01', 'nullable', 'integer', 'exists:dns_providers,id'],
            'directory' => ['sometimes', 'string', 'in:' . implode(',', array_keys(config('betternginx.acme_directories')))],
            'email' => ['nullable', 'email', 'max:200'],
            'key_type' => ['sometimes', 'in:ecdsa,rsa2048,rsa4096'],
            'auto_renew' => ['sometimes', 'boolean'],
            'website_ids' => ['sometimes', 'array', 'max:50'],
            'website_ids.*' => ['integer', 'exists:websites,id'],
            'https_redirect' => ['sometimes', 'boolean'],
        ];
    }

    public function after(): array
    {
        return [function (\Illuminate\Validation\Validator $validator) {
            $domains = array_map('strtolower', (array) $this->input('domains', []));
            foreach ($domains as $i => $domain) {
                if (str_starts_with($domain, '*.') && $this->input('challenge') !== 'dns-01') {
                    $validator->errors()->add("domains.{$i}", 'Wildcard certificates need the DNS-01 challenge.');
                }
            }
            $covers = function (string $name) use ($domains) {
                foreach ($domains as $d) {
                    if ($d === $name || (str_starts_with($d, '*.') && str_ends_with($name, substr($d, 1)) && substr_count($name, '.') === substr_count($d, '.'))) {
                        return true;
                    }
                }
                return false;
            };
            foreach (Website::with('domains')->whereIn('id', (array) $this->input('website_ids', []))->get() as $website) {
                if (! $website->isManaged()) {
                    $validator->errors()->add('website_ids', "{$website->name} is not managed by the panel, its config can't be changed from here.");
                    continue;
                }
                $missing = $website->domains->pluck('name')->reject($covers)->values()->all();
                if ($missing) {
                    $validator->errors()->add('website_ids', ($website->primary_domain ?? $website->name) . ' also answers for ' . implode(', ', $missing) . ', which this certificate would not cover. Add them to the certificate.');
                }
            }
        }];
    }

    protected function failedValidation(Validator $validator)
    {
        // errors only, never the input (the import request carries a private key)
        throw new HttpResponseException(APIResponse::badRequest($validator->errors(), $validator->errors()->first()));
    }
}
