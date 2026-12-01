<?php

namespace App\Http\Requests\API\REST\V1\Dashboard\Backup;

use App\Services\Backups\BackupService;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Negartarh\APIWrapper\Facades\APIResponse;

class APIDashboardBackupRestoreRequest extends FormRequest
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
            'component' => ['required', 'in:' . implode(',', BackupService::RESTORABLE)],
            'dry_run' => ['required', 'boolean'],
            // a real restore has to be confirmed by typing the archive id
            'confirm' => ['required_if:dry_run,false', 'nullable', 'string', 'max:40'],
        ];
    }

    protected function failedValidation(Validator $validator)
    {
        throw new HttpResponseException(APIResponse::badRequest($validator->errors(), $validator->errors()->first()));
    }
}
