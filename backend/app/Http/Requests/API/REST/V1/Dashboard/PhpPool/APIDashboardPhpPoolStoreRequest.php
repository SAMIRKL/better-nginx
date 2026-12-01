<?php

namespace App\Http\Requests\API\REST\V1\Dashboard\PhpPool;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Negartarh\APIWrapper\Facades\APIResponse;

class APIDashboardPhpPoolStoreRequest extends FormRequest
{
    use PoolRules;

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
            'name' => ['required', 'string', 'regex:' . self::NAME],
            ...$this->fieldRules(true),
        ];
    }

    public function after(): array
    {
        return [fn (\Illuminate\Validation\Validator $validator) => $this->poolRules($validator, [])];
    }

    protected function failedValidation(Validator $validator)
    {
        throw new HttpResponseException(APIResponse::badRequest($validator->errors(), $validator->errors()->first()));
    }
}
