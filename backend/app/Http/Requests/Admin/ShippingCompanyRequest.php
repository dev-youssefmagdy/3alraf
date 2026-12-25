<?php

namespace App\Http\Requests\Admin;

use App\Models\City;
use Closure;
use Illuminate\Validation\Rule;

class ShippingCompanyRequest extends BaseRequest
{
    public function rules(): array
    {
        return $this->translatable('name') + [
            'sort_order' => ['nullable', 'integer', 'min:0'],
            'is_active' => ['nullable', 'boolean'],
            'rates' => ['nullable', 'array'],
            // a row prices one city (its id) or every city of a governorate ("state:<governorate>", expanded on save)
            'rates.*.city_id' => ['required', 'distinct', fn (string $a, mixed $v, Closure $fail) => (str_starts_with((string) $v, 'state:')
                ? City::byState()->has(substr((string) $v, 6)) : City::whereKey($v)->exists()) || $fail(__('validation.exists', ['attribute' => __('ops.fields.city')]))],
            'rates.*.price' => ['required', 'numeric', 'min:0', 'max:999999999999'],
            'rates.*.cost' => ['nullable', 'numeric', 'min:0', 'max:999999999999'],
            'rates.*.free_over' => ['nullable', 'numeric', 'min:0', 'max:999999999999'],
            'rates.*.eta_min_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'rates.*.eta_max_days' => ['nullable', 'integer', 'min:0', 'max:365', 'gte:rates.*.eta_min_days'],
            'rates.*.supports_cod' => ['nullable', 'boolean'],
            // the form's last field: missing = PHP cut the post at max_input_vars, and saving would drop the prices that never arrived
            'rates_end' => [Rule::requiredIf(! $this->isJson())],
        ];
    }

    public function messages(): array
    {
        return ['rates_end.required' => __('ops.rates_truncated')];
    }

    public function attributes(): array
    {
        return parent::attributes() + [
            'rates.*.city_id' => __('ops.fields.city'), 'rates.*.price' => __('ops.fields.price'), 'rates.*.cost' => __('ops.fields.carrier_cost'),
            'rates.*.free_over' => __('ops.fields.free_over'), 'rates.*.eta_min_days' => __('ops.fields.eta_min'), 'rates.*.eta_max_days' => __('ops.fields.eta_max'),
        ];
    }
}
