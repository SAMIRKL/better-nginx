<?php

namespace App\Http\Requests\API\REST\V1\Dashboard\Backup;

use App\Services\Backups\BackupService;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Negartarh\APIWrapper\Facades\APIResponse;

class APIDashboardBackupSettingsUpdateRequest extends FormRequest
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
            'schedule' => ['required', 'in:off,daily,weekly'],
            'schedule_hour' => ['required', 'integer', 'min:0', 'max:23'],
            'components' => ['required', 'array', 'min:1'],
            'components.*' => ['string', 'distinct', 'in:' . implode(',', BackupService::COMPONENTS)],
            'retention_count' => ['required', 'integer', 'min:1', 'max:365'],
            'before_deploy' => ['required', 'boolean'],
        ];
    }

    protected function failedValidation(Validator $validator)
    {
        throw new HttpResponseException(APIResponse::badRequest($validator->errors(), $validator->errors()->first()));
    }
}
