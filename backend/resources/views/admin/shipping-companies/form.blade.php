@php
    $rows = old('rates', $rows);
@endphp
<x-resource-form :route="$route" :editing="$editing" :model="$model" width="max-w-5xl">
    <x-ui.lang-tabs name="name" :label="__('admin.fields.name')" :languages="$languages" :values="$model->getTranslations('name')" />
    <div class="grid gap-4 sm:grid-cols-2">
        <x-ui.input name="sort_order" type="number" min="0" :label="__('admin.fields.sort_order')" :value="$model->sort_order ?? 0" />
        <div class="flex items-end"><x-ui.checkbox name="is_active" :label="__('admin.fields.is_active')" :checked="$model->is_active" /></div>
    </div>
    {{-- the store's share of the carrier cost for every row that has no choice of its own; live: ops-form.js --}}
    <div data-absorb-default class="border-t border-panel-border pt-4">
        <div class="grid gap-4 sm:grid-cols-2">
            <div><x-ui.select name="absorb_type" :label="__('ops.fields.absorb_type')" :options="\App\Enums\DiscountType::options()" :value="$model->absorb_type" :placeholder="__('ops.absorb_none')" data-absorb-type /></div>
            <div><x-ui.input name="absorb_value" type="number" step="0.01" min="0" :label="__('ops.fields.absorb_value')" :value="$model->absorb_value" data-absorb-value /></div>
        </div>
        <p class="field-help">{{ __('ops.absorb_help') }}</p>
    </div>
    <div data-repeater class="space-y-2 border-t border-panel-border pt-4">
        <div class="flex items-center justify-between">
            <h3 class="text-sm font-semibold text-panel-text">{{ __('ops.rates') }}</h3>
            <button type="button" data-repeater-add class="btn-sm btn-secondary">+ {{ __('ops.add_rate') }}</button>
        </div>
        <p class="field-help">{{ __('ops.rates_help') }}</p>
        <div data-repeater-list class="space-y-2">
            @foreach ($rows as $k => $r)
                @include('admin.shipping-companies._rate-row', ['i' => $k, 'r' => $r, 'cities' => $cities])
            @endforeach
        </div>
        <template data-repeater-template>@include('admin.shipping-companies._rate-row', ['i' => '__INDEX__', 'r' => ['supports_cod' => true], 'cities' => $cities])</template>
        {{-- after every price row on purpose: its absence tells the server the post was cut short (ShippingCompanyRequest) --}}
        <input type="hidden" name="rates_end" value="1">
    </div>
</x-resource-form>
