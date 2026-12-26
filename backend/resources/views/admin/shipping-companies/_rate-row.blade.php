{{-- $i = row index (or __INDEX__), $r = rate array|null, $cities = [city id | "state:<governorate>" => label]. With a store share (the row's own, else the company's) the customer price is calculated and read-only.
     Absorbed = carrier cost above the customer price (empty cost = same as the price). Both live: ops-form.js.
     Each field sits in a cell of its own: ajax-form.js puts the error text after the field --}}
<div data-repeater-item class="grid grid-cols-2 items-end gap-2 rounded-lg border border-panel-border p-3 sm:grid-cols-4 xl:grid-cols-6">
    <div class="col-span-2"><x-ui.select name="rates[{{ $i }}][city_id]" :label="__('ops.governorate_or_city')" :options="$cities" :value="$r['city_id'] ?? null" :placeholder="__('admin.select')" /></div>
    <div><x-ui.input name="rates[{{ $i }}][cost]" type="number" step="0.01" min="0" :label="__('ops.shipping_carrier_takes')" :value="$r['cost'] ?? null" data-rate-cost /></div>
    <div><x-ui.select name="rates[{{ $i }}][absorb_type]" :label="__('ops.fields.absorb_type')" :options="\App\Enums\DiscountType::options()" :value="$r['absorb_type'] ?? null" :placeholder="__('ops.absorb_as_company')" data-absorb-type /></div>
    <div><x-ui.input name="rates[{{ $i }}][absorb_value]" type="number" step="0.01" min="0" :label="__('ops.fields.absorb_value')" :value="$r['absorb_value'] ?? null" data-absorb-value /></div>
    <div><x-ui.input name="rates[{{ $i }}][price]" type="number" step="0.01" min="0" :label="__('ops.shipping_customer_pays')" :value="$r['price'] ?? null" class="[&_input:read-only]:bg-panel-surface-sunken [&_input:read-only]:text-panel-text-muted" data-rate-price /></div>
    <div><x-ui.input name="rates[{{ $i }}][free_over]" type="number" step="0.01" min="0" :label="__('ops.fields.free_over')" :value="$r['free_over'] ?? null" /></div>
    <div><x-ui.input name="rates[{{ $i }}][min_order]" type="number" step="0.01" min="0" :label="__('orders.fields.min_order')" :value="$r['min_order'] ?? null" /></div>
    <div class="col-span-2 flex items-end gap-2 xl:col-span-1">
        <div><x-ui.input name="rates[{{ $i }}][eta_min_days]" type="number" min="0" :label="__('ops.fields.eta_min')" :value="$r['eta_min_days'] ?? null" /></div>
        <div><x-ui.input name="rates[{{ $i }}][eta_max_days]" type="number" min="0" :label="__('ops.fields.eta_max')" :value="$r['eta_max_days'] ?? null" /></div>
    </div>
    <div class="col-span-2 flex flex-wrap items-center justify-between gap-2 xl:col-span-3">
        <x-ui.checkbox name="rates[{{ $i }}][supports_cod]" :label="__('ops.fields.supports_cod')" :checked="$r['supports_cod'] ?? true" />
        <span class="text-xs text-panel-text-subtle">{{ __('ops.shipping_absorbed') }}: <b class="text-panel-text" data-rate-absorbed>{{ \App\Support\Money::max('0', \App\Support\Money::sub((string) ($r['cost'] ?? $r['price'] ?? 0), (string) ($r['price'] ?? 0))) }}</b></span>
        <button type="button" data-repeater-remove class="btn-sm btn-danger">&times;</button>
    </div>
</div>
