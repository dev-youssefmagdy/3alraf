<?php

namespace App\Http\Requests\Marketing\Api;

use App\Models\MarketingAgent;
use App\Support\Marketing\MarketingResponse;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\Rule;

/** Every AI department endpoint of the marketing API (rules by route name). Unknown fields ⇒ 422. */
class AiDepartmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $kind = Rule::in((array) config('ai_department.memory_kinds'));
        $agent = Rule::in(MarketingAgent::keys());
        $list = ['from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'page' => ['nullable', 'integer', 'min:1'], 'per_page' => ['nullable', 'integer', 'min:1', 'max:'.(int) config('marketing.per_page_max', 100)]];

        return match ($this->route()->getName()) {
            'marketing-api.memory.index' => ['kind' => ['nullable', $kind], 'search' => ['nullable', 'string', 'max:100']] + $list,
            'marketing-api.memory.store' => ['kind' => ['required', $kind], 'title' => ['required', 'string', 'min:3', 'max:200'],
                'body' => ['required', 'string', 'max:20000'], 'data' => ['nullable', 'array'], 'occurred_on' => ['nullable', 'date_format:Y-m-d']],
            'marketing-api.agent-runs.index' => ['agent' => ['nullable', $agent], 'status' => ['nullable', Rule::in(['started', 'succeeded', 'failed'])]] + $list,
            'marketing-api.agent-runs.store' => ['agent' => ['required', $agent], 'request' => ['required', 'string', 'min:3', 'max:500']],
            'marketing-api.agent-runs.finish' => ['status' => ['required', Rule::in(['succeeded', 'failed'])], 'summary' => ['nullable', 'string', 'max:5000'],
                'tools' => ['nullable', 'array', 'max:60'], 'tools.*' => ['string', 'max:80'], 'error' => ['nullable', 'string', 'max:500']],
            default => [],
        };
    }

    public function withValidator(Validator $v): void
    {
        $v->after(function (Validator $v) {
            // top-level names only: `data` and `tools` are free-form below that
            foreach (array_keys(array_diff_key($this->all(), $this->rules())) as $k) {
                $v->errors()->add($k, __('marketing.suggestions.errors.unknown_field', ['field' => $k]));
            }
        });
    }

    protected function failedValidation(Validator $validator): void
    {
        throw new HttpResponseException(MarketingResponse::error(422, 'validation_failed', $validator->errors()->first(), $validator->errors()->toArray()));
    }
}
