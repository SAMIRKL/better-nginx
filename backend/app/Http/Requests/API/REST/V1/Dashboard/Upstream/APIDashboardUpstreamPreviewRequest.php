<?php

namespace App\Http\Requests\API\REST\V1\Dashboard\Upstream;

use App\Models\Upstream;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Negartarh\APIWrapper\Facades\APIResponse;

class APIDashboardUpstreamPreviewRequest extends FormRequest
{
    use UpstreamRules;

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
            'name' => ['sometimes', 'string', 'max:63', 'regex:/^[a-z][a-z0-9_-]{0,62}$/'],
            'id' => ['nullable', 'integer', 'exists:upstreams,id'],
            ...$this->fieldRules(false),
        ];
    }

    public function after(): array
    {
        return [fn (\Illuminate\Validation\Validator $validator) => $this->methodRules($validator, null)];
    }

    /**
     * The saved upstream, for checks that need both old and new values.
     */
    protected function current(): ?array
    {
        $upstream = $this->route('upstream');
        if (! $upstream instanceof Upstream) {
            return null;
        }
        return $upstream->only(['method', 'hash_key', 'keepalive']) + [
            'consistent' => $upstream->settings['consistent'] ?? false,
            'servers' => $upstream->servers->map->only(['address', 'weight', 'max_fails', 'fail_timeout', 'backup', 'down'])->all(),
        ];
    }

    protected function failedValidation(Validator $validator)
    {
        throw new HttpResponseException(APIResponse::badRequest($validator->errors(), $validator->errors()->first()));
    }
}
