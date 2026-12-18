<?php

namespace App\Http\Requests\Marketing\Api;

use App\DTOs\Marketing\MarketingQuery;
use App\Models\MarketingAgent;
use App\Support\Marketing\MarketingResponse;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Carbon;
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
            // A market report is refused without sources, a confidence per finding and its limitations (never an unsourced claim).
            'marketing-api.market-reports.store' => ['title' => ['required', 'string', 'min:3', 'max:200'], 'report_date' => ['nullable', 'date_format:Y-m-d'],
                'summary' => ['required', 'string', 'max:5000'],
                'sources' => ['required', 'array', 'min:1', 'max:40'], 'sources.*' => ['string', 'max:1000', 'regex:#^https?://#i'],
                'findings' => ['required', 'array', 'min:1', 'max:40'], 'findings.*.text' => ['required', 'string', 'max:2000'],
                'findings.*.confidence' => ['required', Rule::in(['low', 'medium', 'high'])], 'findings.*.source' => ['nullable', 'string', 'max:1000', 'regex:#^https?://#i'],
                'implications' => ['required', 'string', 'max:5000'],
                'recommended_actions' => ['required', 'array', 'min:1', 'max:20'], 'recommended_actions.*' => ['string', 'max:1000'],
                'limitations' => ['required', 'string', 'max:5000']],
            'marketing-api.campaign-briefs.store' => ['name' => ['required', 'string', 'min:3', 'max:120'], 'summary' => ['required', 'string', 'max:5000'],
                'objective' => ['required', 'string', 'max:1000'], 'audience' => ['nullable', 'string', 'max:1000'], 'key_message' => ['nullable', 'string', 'max:1000'],
                'offer' => ['nullable', 'string', 'max:1000'], 'budget_note' => ['nullable', 'string', 'max:500'],
                'product_ids' => ['nullable', 'array', 'max:50'], 'product_ids.*' => ['integer', 'min:1'],
                'platforms' => ['nullable', 'array', 'max:3'], 'platforms.*' => [Rule::in((array) config('social.platforms'))],
                'starts_on' => ['nullable', 'date_format:Y-m-d'], 'ends_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:starts_on']],
            'marketing-api.content-calendar', 'marketing-api.campaigns.index', 'marketing-api.customer-insights', 'marketing-api.social-analytics' => $list,
            'marketing-api.reviews.index' => ['product_id' => ['nullable', 'integer', 'min:1'], 'max_rating' => ['nullable', 'integer', 'min:1', 'max:5']] + $list,
            'marketing-api.agent-runs.index' => ['agent' => ['nullable', $agent], 'status' => ['nullable', Rule::in(['started', 'succeeded', 'failed'])]] + $list,
            'marketing-api.agent-runs.store' => ['agent' => ['required', $agent], 'request' => ['required', 'string', 'min:3', 'max:500']],
            'marketing-api.agent-runs.finish' => ['status' => ['required', Rule::in(['succeeded', 'failed'])], 'summary' => ['nullable', 'string', 'max:5000'],
                'tools' => ['nullable', 'array', 'max:60'], 'tools.*' => ['string', 'max:80'], 'error' => ['nullable', 'string', 'max:500']],
            default => [],
        };
    }

    /** The validated date range and paging as the query object of the analytics services. */
    public function toQuery(): MarketingQuery
    {
        return MarketingQuery::make($this->validated('from'), $this->validated('to'), (int) ($this->validated('page') ?? 1), $this->validated('per_page') ? (int) $this->validated('per_page') : null);
    }

    public function withValidator(Validator $v): void
    {
        $v->after(function (Validator $v) {
            // top-level names only: `data` and `tools` are free-form below that
            $max = (int) config('marketing.max_range_days', 366);
            if ($this->filled('from') && $this->filled('to') && $v->errors()->isEmpty() && Carbon::parse($this->input('from'))->diffInDays(Carbon::parse($this->input('to'))) >= $max) {
                $v->errors()->add('to', __('marketing.api.range_too_long', ['max' => $max]));
            }
            if ($this->route()->getName() === 'marketing-api.memory.store') {
                // a report or a brief has its own endpoint with its own required parts: the plain note endpoint must not be a way around them
                in_array($this->input('kind'), ['market_report', 'campaign_brief'], true) && $v->errors()->add('kind', 'Use save_market_report / save_campaign_brief for this kind.');
                strlen((string) json_encode($this->input('data'))) > 20000 && $v->errors()->add('data', 'data is too large.');
            }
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
