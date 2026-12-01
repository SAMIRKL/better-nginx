<?php

namespace App\Http\Requests\API\REST\V1\Dashboard\Certificate;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Negartarh\APIWrapper\Facades\APIResponse;

class APIDashboardCertificateUpdateRequest extends FormRequest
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
            'auto_renew' => ['sometimes', 'boolean'],
            'acme_email' => ['sometimes', 'nullable', 'email', 'max:200'],
        ];
    }

    protected function failedValidation(Validator $validator)
    {
        // errors only, never the input (the import request carries a private key)
        throw new HttpResponseException(APIResponse::badRequest($validator->errors(), $validator->errors()->first()));
    }
}
