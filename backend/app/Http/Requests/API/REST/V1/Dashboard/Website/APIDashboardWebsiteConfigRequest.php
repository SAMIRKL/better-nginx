<?php

namespace App\Http\Requests\API\REST\V1\Dashboard\Website;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Negartarh\APIWrapper\Facades\APIResponse;

/**
 * Edit of an imported website's own server block(s): either the raw text of the
 * blocks, or the quick settings. base_sha256 is the file version the page loaded.
 */
class APIDashboardWebsiteConfigRequest extends FormRequest
{
    use WebsiteRules;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'base_sha256' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/'],
            'mode' => ['required', 'in:blocks,settings'],
            'adopt' => ['sometimes', 'boolean'],

            'blocks' => ['required_if:mode,blocks', 'array', 'max:20'],
            'blocks.*.line' => ['required', 'integer', 'min:1'],
            'blocks.*.text' => ['required', 'string', 'max:200000'],

            // only the fields that changed are sent; values are checked again where they're used
            'settings' => ['required_if:mode,settings', 'array'],
            'settings.client_max_body_size' => ['sometimes', 'nullable', 'string', 'regex:' . self::BODY_SIZE],
            'settings.certificate_id' => ['sometimes', 'nullable', 'integer', 'exists:certificates,id'],
            'settings.locations' => ['sometimes', 'array', 'max:100'],
            'settings.locations.*.line' => ['required', 'integer', 'min:1'],
            'settings.locations.*.proxy_pass' => ['sometimes', 'nullable', 'string', 'max:300', 'regex:' . self::PROXY_TARGET],
            'settings.locations.*.proxy_read_timeout' => ['sometimes', 'nullable', 'string', 'regex:' . self::TIMEOUT],
            'settings.locations.*.proxy_connect_timeout' => ['sometimes', 'nullable', 'string', 'regex:' . self::TIMEOUT],
            'settings.locations.*.proxy_send_timeout' => ['sometimes', 'nullable', 'string', 'regex:' . self::TIMEOUT],
        ];
    }

    protected function failedValidation(Validator $validator)
    {
        throw new HttpResponseException(
            APIResponse::badRequest($validator->errors(), $validator->errors()->first())
        );
    }
}
