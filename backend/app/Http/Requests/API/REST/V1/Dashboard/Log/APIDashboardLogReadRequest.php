<?php

namespace App\Http\Requests\API\REST\V1\Dashboard\Log;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Negartarh\APIWrapper\Facades\APIResponse;

class APIDashboardLogReadRequest extends FormRequest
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
            // the agent decides which paths are readable (log_roots), this only checks the shape
            'path' => ['required', 'string', 'max:1024', 'starts_with:/', 'not_regex:/[\x00\n]/'],
            'mode' => ['nullable', 'in:tail,follow'],
            'lines' => ['nullable', 'integer', 'min:1', 'max:2000'],
            'before' => ['nullable', 'integer', 'min:0'],
            'after' => ['nullable', 'integer', 'min:0'],
            'filter' => ['nullable', 'array'],
            'filter.text' => ['nullable', 'string', 'max:200'],
            'filter.ip' => ['nullable', 'ip'],
            'filter.status' => ['nullable', 'regex:/^([1-5]xx|[1-5][0-9]{2})$/'],
            'filter.host' => ['nullable', 'string', 'max:253'],
            'filter.since' => ['nullable', 'integer', 'min:0'],
            'filter.until' => ['nullable', 'integer', 'min:0'],
        ];
    }

    protected function failedValidation(Validator $validator)
    {
        throw new HttpResponseException(APIResponse::badRequest($validator->errors(), $validator->errors()->first()));
    }
}
