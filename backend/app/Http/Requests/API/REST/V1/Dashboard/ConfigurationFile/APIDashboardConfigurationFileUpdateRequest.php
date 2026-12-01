<?php

namespace App\Http\Requests\API\REST\V1\Dashboard\ConfigurationFile;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Negartarh\APIWrapper\Facades\APIResponse;

class APIDashboardConfigurationFileUpdateRequest extends FormRequest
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
            'content' => ['present', 'nullable', 'string', 'max:1048576'],
            'base_sha256' => ['required', 'string', 'size:64'],
            'summary' => ['nullable', 'string', 'max:200'],
        ];
    }

    protected function failedValidation(Validator $validator)
    {
        throw new HttpResponseException(APIResponse::badRequest($validator->errors(), $validator->errors()->first()));
    }
}
