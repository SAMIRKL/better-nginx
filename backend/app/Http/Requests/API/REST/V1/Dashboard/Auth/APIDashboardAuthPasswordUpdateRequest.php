<?php

namespace App\Http\Requests\API\REST\V1\Dashboard\Auth;

use Illuminate\Foundation\Http\FormRequest;
use Negartarh\APIWrapper\Facades\APIResponse;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Http\Exceptions\HttpResponseException;

class APIDashboardAuthPasswordUpdateRequest extends FormRequest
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
            'current_password' => ['required', 'string'],
            'password' => ['required', 'string', 'min:10', 'max:255', 'confirmed', 'different:current_password'],
        ];
    }

    /**
     * Handle a failed validation attempt.
     *
     * @param  \Illuminate\Contracts\Validation\Validator  $validator
     * @return void
     *
     * @throws \Illuminate\Validation\ValidationException
     */
    protected function failedValidation(Validator $validator)
    {
        // full bag in errors so the forms can show per-field messages
        throw new HttpResponseException(
            APIResponse::badRequest($validator->errors(), $validator->errors()->first())
        );
    }
}
