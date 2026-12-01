<?php

namespace App\Http\Requests\API\REST\V1\Dashboard\DnsProvider;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Negartarh\APIWrapper\Facades\APIResponse;

class APIDashboardDnsProviderStoreRequest extends FormRequest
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
            'name' => ['required', 'string', 'max:100'],
            'driver' => ['required', 'in:cloudflare'],
            // a scoped token (Zone:DNS:Edit), never the global api key
            'api_token' => ['required', 'string', 'min:20', 'max:200', 'regex:/^[A-Za-z0-9_-]+$/'],
            'zone_id' => ['nullable', 'string', 'regex:/^[a-f0-9]{32}$/'],
            'test_domain' => ['nullable', 'string', 'max:253', 'regex:/^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/i'],
        ];
    }

    protected function failedValidation(Validator $validator)
    {
        // errors only, never the input (the import request carries a private key)
        throw new HttpResponseException(APIResponse::badRequest($validator->errors(), $validator->errors()->first()));
    }
}
