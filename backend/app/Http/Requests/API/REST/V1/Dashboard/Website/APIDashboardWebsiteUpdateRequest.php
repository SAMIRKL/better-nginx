<?php

namespace App\Http\Requests\API\REST\V1\Dashboard\Website;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Negartarh\APIWrapper\Facades\APIResponse;

class APIDashboardWebsiteUpdateRequest extends FormRequest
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
        return $this->fieldRules(false);
    }

    public function after(): array
    {
        return [function (\Illuminate\Validation\Validator $validator) {
            if ($validator->errors()->isEmpty()) {
                $this->templateRules($validator, $this->current());
            }
        }];
    }

    // the stored website, so a partial update is checked against the full picture
    protected function current(): array
    {
        $website = $this->route('website');
        return [
            'template' => $website->template,
            'document_root' => $website->document_root,
            'php_pool_id' => $website->php_pool_id,
            'upstream_id' => $website->upstream_id,
            'proxy_target' => $website->setting('proxy_target'),
            'certificate_id' => $website->certificate_id,
            'https_redirect' => $website->https_redirect,
            'custom_config' => $website->custom_config,
        ];
    }

    protected function failedValidation(Validator $validator)
    {
        // full bag in errors so the wizard can show per-field messages
        throw new HttpResponseException(
            APIResponse::badRequest($validator->errors(), $validator->errors()->first())
        );
    }
}
