<?php

namespace App\Http\Requests\API\REST\V1\Dashboard\ConfigurationFile;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Negartarh\APIWrapper\Facades\APIResponse;

class APIDashboardConfigurationFileOverwriteRequest extends FormRequest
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
            // the outside edit gets replaced, the ui makes the admin type the file name
            'confirm' => ['required', 'string', 'in:' . basename($this->route('configurationFile')->path)],
        ];
    }

    public function messages(): array
    {
        return ['confirm.in' => 'Type the file name to confirm.'];
    }

    protected function failedValidation(Validator $validator)
    {
        throw new HttpResponseException(
            APIResponse::badRequest($validator->errors(), $validator->errors()->first())
        );
    }
}
