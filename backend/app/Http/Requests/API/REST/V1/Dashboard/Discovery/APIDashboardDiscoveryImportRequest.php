<?php

namespace App\Http\Requests\API\REST\V1\Dashboard\Discovery;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Negartarh\APIWrapper\Facades\APIResponse;

class APIDashboardDiscoveryImportRequest extends FormRequest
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
            'all' => 'sometimes|boolean',
            'servers' => 'required_without:all|array|max:500',
            'servers.*' => ['string', 'max:1024', 'regex:/^\/.+:\d+$/'],
        ];
    }

    protected function failedValidation(Validator $validator)
    {
        // full bag in errors so the forms can show per-field messages
        throw new HttpResponseException(
            APIResponse::badRequest($validator->errors(), $validator->errors()->first())
        );
    }
}
