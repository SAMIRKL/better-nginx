<?php

namespace App\Http\Requests\API\REST\V1\Dashboard\PhpPool;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Negartarh\APIWrapper\Facades\APIResponse;

class APIDashboardPhpPoolPreviewRequest extends FormRequest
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
            'name' => ['sometimes', 'string', 'regex:' . self::NAME],
            ...$this->fieldRules(false),
        ];
    }

    public function after(): array
    {
        return [fn (\Illuminate\Validation\Validator $validator) => $this->poolRules($validator, $this->route('phpPool')?->only(['pm', 'pm_max_children', 'pm_start_servers', 'pm_min_spare_servers', 'pm_max_spare_servers']) ?? [])];
    }

    protected function failedValidation(Validator $validator)
    {
        throw new HttpResponseException(APIResponse::badRequest($validator->errors(), $validator->errors()->first()));
    }
}
