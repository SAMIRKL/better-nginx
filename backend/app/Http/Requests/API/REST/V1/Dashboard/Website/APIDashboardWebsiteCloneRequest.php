<?php

namespace App\Http\Requests\API\REST\V1\Dashboard\Website;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Negartarh\APIWrapper\Facades\APIResponse;

class APIDashboardWebsiteCloneRequest extends FormRequest
{
    use WebsiteRules;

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
            'domains' => ['required', 'array', 'min:1', 'max:50'],
            'domains.*' => ['required', 'string', 'max:253', 'distinct', 'regex:' . self::DOMAIN],
        ];
    }

    protected function failedValidation(Validator $validator)
    {
        throw new HttpResponseException(
            APIResponse::badRequest($validator->errors(), $validator->errors()->first())
        );
    }
}
