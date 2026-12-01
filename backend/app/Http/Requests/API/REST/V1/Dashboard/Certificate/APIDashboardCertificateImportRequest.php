<?php

namespace App\Http\Requests\API\REST\V1\Dashboard\Certificate;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Negartarh\APIWrapper\Facades\APIResponse;

class APIDashboardCertificateImportRequest extends FormRequest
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
            'name' => ['nullable', 'string', 'max:80', 'regex:/^[a-z0-9][a-z0-9._-]*$/', 'unique:certificates,name'],
            'certificate' => ['required', 'string', 'max:65536', 'regex:/-----BEGIN CERTIFICATE-----/'],
            'private_key' => ['required', 'string', 'max:16384', 'regex:/-----BEGIN ([A-Z]+ )?PRIVATE KEY-----/'],
            'chain' => ['nullable', 'string', 'max:65536', 'regex:/-----BEGIN CERTIFICATE-----/'],
        ];
    }

    protected function failedValidation(Validator $validator)
    {
        // errors only, never the input (the import request carries a private key)
        throw new HttpResponseException(APIResponse::badRequest($validator->errors(), $validator->errors()->first()));
    }
}
