<?php

namespace App\Http\Requests\Admin;

use App\Enums\DiscountType;
use App\Models\City;
use Closure;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class ShippingCompanyRequest extends BaseRequest
{
    public function rules(): array
    {
        $upTo100 = function (string $a, mixed $v, Closure $fail) {
            if ($this->input(Str::replaceLast('value', 'type', $a)) === DiscountType::PERCENT->value && (float) $v > 100) {
                $fail(__('orders.flash.percent_max'));
            }
        };

        return $this->translatable('name') + [
            'sort_order' => ['nullable', 'integer', 'min:0'],
            'is_active' => ['nullable', 'boolean'],
            // the store's share of the carrier cost: here for every row, on a row for that row only. Type and value come together, and the
            // customer price is then calculated from the carrier cost instead of typed (ShippingCompanyService::customerPrice)
            'absorb_type' => ['nullable', 'required_with:absorb_value', Rule::in(DiscountType::values())],
            'absorb_value' => ['nullable', 'required_with:absorb_type', 'numeric', 'min:0', 'max:999999999999', $upTo100],
            'rates' => ['nullable', 'array'],
            // a row prices one city (its id) or every city of a governorate ("state:<governorate>", expanded on save)
            'rates.*.city_id' => ['required', 'distinct', fn (string $a, mixed $v, Closure $fail) => (str_starts_with((string) $v, 'state:')
                ? City::byState()->has(substr((string) $v, 6)) : City::whereKey($v)->exists()) || $fail(__('validation.exists', ['attribute' => __('ops.fields.city')]))],
            'rates.*.price' => ['nullable', 'required_without_all:absorb_type,rates.*.absorb_type', 'numeric', 'min:0', 'max:999999999999'],
            'rates.*.cost' => ['nullable', 'required_with:absorb_type,rates.*.absorb_type', 'numeric', 'min:0', 'max:999999999999'],
            'rates.*.absorb_type' => ['nullable', 'required_with:rates.*.absorb_value', Rule::in(DiscountType::values())],
            'rates.*.absorb_value' => ['nullable', 'required_with:rates.*.absorb_type', 'numeric', 'min:0', 'max:999999999999', $upTo100],
            'rates.*.free_over' => ['nullable', 'numeric', 'min:0', 'max:999999999999'],
            'rates.*.min_order' => ['nullable', 'numeric', 'min:0', 'max:999999'],   // empty = the general minimum, 0 = none
            'rates.*.eta_min_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'rates.*.eta_max_days' => ['nullable', 'integer', 'min:0', 'max:365', 'gte:rates.*.eta_min_days'],
            'rates.*.supports_cod' => ['nullable', 'boolean'],
            // the form's last field: missing = PHP cut the post at max_input_vars, and saving would drop the prices that never arrived
            'rates_end' => [Rule::requiredIf(! $this->isJson())],
        ];
    }

    public function messages(): array
    {
        return ['rates_end.required' => __('ops.rates_truncated'), 'rates.*.cost.required_with' => __('ops.absorb_needs_cost'),
            'required_with' => __('validation.required'), 'required_without_all' => __('validation.required')];
    }

    public function attributes(): array
    {
        return parent::attributes() + [
            'rates.*.city_id' => __('ops.fields.city'), 'rates.*.price' => __('ops.fields.price'), 'rates.*.cost' => __('ops.fields.carrier_cost'),
            'rates.*.absorb_type' => __('ops.fields.absorb_type'), 'rates.*.absorb_value' => __('ops.fields.absorb_value'), 'rates.*.min_order' => __('orders.fields.min_order'),
            'rates.*.free_over' => __('ops.fields.free_over'), 'rates.*.eta_min_days' => __('ops.fields.eta_min'), 'rates.*.eta_max_days' => __('ops.fields.eta_max'),
        ];
    }
}
