<?php

namespace App\Http\Requests\API\REST\V1\Dashboard\Monitoring;

use App\Services\Monitoring\MetricsCollector;
use App\Services\Monitoring\MetricSeries;
use Illuminate\Validation\Rule;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Negartarh\APIWrapper\Facades\APIResponse;

class APIDashboardMonitoringSeriesRequest extends FormRequest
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
            'metrics' => ['required', 'array', 'min:1', 'max:10'],
            'metrics.*' => ['string', 'distinct', Rule::in(MetricsCollector::METRICS)],
            'range' => ['required', Rule::in(array_keys(MetricSeries::RANGES))],
        ];
    }

    protected function failedValidation(Validator $validator)
    {
        throw new HttpResponseException(APIResponse::badRequest($validator->errors(), $validator->errors()->first()));
    }
}
