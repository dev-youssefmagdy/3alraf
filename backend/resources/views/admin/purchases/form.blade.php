@php
    $canPrice = auth('admin')->user()?->can('products.edit') ?? false;
    $t = collect(__('ops.picker'))->only(['variants', 'choose_variant', 'added', 'tap_to_add', 'zoom', 'cost', 'count', 'items_count', 'remove', 'increase', 'decrease', 'error', 'stock_in', 'stock_low', 'stock_out'])->all()
        + ['quantity' => __('ops.fields.quantity'), 'unit_cost' => __('ops.fields.unit_cost'), 'price' => __('ops.fields.selling_price'), 'profit' => __('admin.fields.profit_percent')];
    $addBtn = 'ibtn ibtn-soft mb-0.5 shrink-0';
@endphp
<x-resource-form route="admin.purchases" :editing="$editing" :model="$po" width="max-w-7xl" :title="$editing ? __('admin.edit').': '.$po->number : __('ops.new_purchase')">
    <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
        <div class="flex items-end gap-2">
            <x-ui.select name="supplier_id" :label="__('ops.fields.supplier')" :options="$suppliers" :value="$po->supplier_id" :placeholder="__('admin.select')" searchable required class="min-w-0 flex-1" />
            @can('suppliers.create')<button type="button" class="{{ $addBtn }}" data-modal-open="po-add-supplier" title="{{ __('ops.picker.add_supplier') }}" aria-label="{{ __('ops.picker.add_supplier') }}"><x-ui.icon name="plus" /></button>@endcan
        </div>
        <div class="flex items-end gap-2">
            <x-ui.select name="branch_id" :label="__('ops.fields.branch')" :options="$branches" :value="$po->branch_id" :placeholder="__('admin.select')" searchable required class="min-w-0 flex-1" />
            @can('branches.create')<button type="button" class="{{ $addBtn }}" data-modal-open="po-add-branch" title="{{ __('ops.picker.add_branch') }}" aria-label="{{ __('ops.picker.add_branch') }}"><x-ui.icon name="plus" /></button>@endcan
        </div>
        <x-ui.input name="ordered_at" type="date" :label="__('ops.fields.ordered_at')" :value="$po->ordered_at?->toDateString()" required />
        <x-ui.input name="supplier_invoice_number" :label="__('ops.fields.supplier_invoice_number')" :value="$po->supplier_invoice_number" maxlength="100" />
        <x-ui.input name="supplier_invoice_date" type="date" :label="__('ops.fields.supplier_invoice_date')" :value="$po->supplier_invoice_date?->toDateString()" />
        <div data-field>
            <label class="form-label" for="f-invoice_file">{{ __('ops.fields.invoice_file') }}</label>
            <input id="f-invoice_file" type="file" name="invoice_file" accept="image/*,.pdf" class="form-control">
            @if ($po->invoice_url)
                <div class="mt-1 flex flex-wrap items-center gap-x-4">
                    <a href="{{ $po->invoice_url }}" target="_blank" rel="noopener" class="text-sm text-panel-accent-text underline">{{ __('ops.picker.view_invoice') }}</a>
                    <x-ui.checkbox name="remove_invoice_file" :label="__('ops.picker.remove_invoice')" />
                </div>
            @endif
        </div>
    </div>
    <x-ui.textarea name="note" :label="__('ops.fields.note')" :value="$po->note" />

    {{-- Extra costs as a list (replaces the shipping / other cost amounts); rows post as expenses[n][label|amount] --}}
    <div data-repeater data-po-expenses class="space-y-2 border-t border-panel-border pt-4">
        <input type="hidden" name="expenses_list" value="1">
        <div class="flex items-center justify-between gap-3">
            <div><h3 class="text-panel-h4 font-bold text-panel-text">{{ __('ops.expenses') }}</h3><p class="text-sm text-panel-text-muted">{{ __('ops.picker.expenses_hint') }}</p></div>
            <button type="button" data-repeater-add class="btn-sm btn-secondary shrink-0"><x-ui.icon name="plus" class="size-4" /> {{ __('ops.picker.add_expense') }}</button>
        </div>
        <div data-repeater-list class="space-y-2">
            @foreach ($expenses as $k => $e)
                @include('admin.purchases._expense-row', ['i' => $k, 'e' => $e])
            @endforeach
        </div>
        <template data-repeater-template>@include('admin.purchases._expense-row', ['i' => '__INDEX__', 'e' => null])</template>
    </div>

    {{-- Image picker (left) + chosen items (right); behaviour in resources/js/lib/purchase-picker.js. Rows post as items[n][item|quantity|unit_cost|price]. --}}
    <div data-po-picker data-url="{{ route('admin.purchases.picker') }}" data-rows='@json($rows)' data-t='@json($t)' data-can-price="{{ $canPrice ? 1 : 0 }}"
        class="grid items-start gap-4 border-t border-panel-border pt-4 lg:grid-cols-[minmax(0,1fr)_24rem]">
        <section class="min-w-0 space-y-3" aria-labelledby="po-picker-title">
            <div>
                <h3 id="po-picker-title" class="text-panel-h4 font-bold text-panel-text">{{ __('ops.picker.title') }}</h3>
                <p class="text-sm text-panel-text-muted">{{ __('ops.picker.hint') }}</p>
            </div>
            <div class="relative">
                <x-ui.icon name="search" class="pointer-events-none absolute start-3.5 top-1/2 size-[18px] -translate-y-1/2 text-panel-text-subtle" />
                <input type="search" data-po-filter="q" class="form-control !ps-10" placeholder="{{ __('ops.picker.search') }}" aria-label="{{ __('ops.picker.search') }}" autocomplete="off">
            </div>
            <div class="grid gap-2 sm:grid-cols-2 xl:grid-cols-4">
                @foreach ([
                    'category_id' => [__('ops.picker.category'), ['' => __('ops.picker.all_categories')] + $categories],
                    'brand_id' => [__('ops.picker.brand'), ['' => __('ops.picker.all_brands')] + $brands],
                    'stock' => [__('ops.picker.stock'), ['' => __('ops.picker.all_stock'), 'in' => __('ops.picker.stock_in'), 'low' => __('ops.picker.stock_low'), 'out' => __('ops.picker.stock_out')]],
                    'from_supplier' => [__('ops.picker.supplier'), ['' => __('ops.picker.all_products'), '1' => __('ops.picker.from_supplier')]],
                ] as $key => [$label, $options])
                    <select data-po-filter="{{ $key }}" data-search class="form-control" aria-label="{{ $label }}">
                        @foreach ($options as $value => $text)<option value="{{ $value }}">{{ $text }}</option>@endforeach
                    </select>
                @endforeach
            </div>
            <div class="flex items-center justify-between gap-3 text-sm text-panel-text-muted">
                <span data-po-count aria-live="polite"></span>
                <button type="button" data-po-clear class="btn-sm btn-ghost">{{ __('ops.picker.clear') }}</button>
            </div>
            <div data-po-grid class="grid grid-flow-row-dense grid-cols-2 gap-3 sm:grid-cols-3 xl:grid-cols-4"></div>
            <p data-po-empty hidden class="rounded-xl border border-dashed border-panel-border-strong p-6 text-center text-sm text-panel-text-muted">{{ __('ops.picker.empty') }}</p>
            <div class="flex justify-center"><button type="button" data-po-more hidden class="btn btn-secondary">{{ __('ops.picker.more') }}</button></div>
        </section>

        <section class="space-y-3 rounded-2xl border border-panel-border bg-panel-surface p-4 lg:sticky lg:top-20" aria-labelledby="po-items-title">
            <div class="flex items-center justify-between gap-3">
                <h3 id="po-items-title" class="text-panel-h4 font-bold text-panel-text">{{ __('ops.picker.order_items') }}</h3>
                <span data-po-items-count class="badge badge-accent"></span>
            </div>
            {{-- "items" errors (none chosen / a refused selling price) land after this field --}}
            <div data-field><input type="hidden" name="items" disabled><div data-po-rows class="divide-y divide-panel-border"></div></div>
            <p data-po-none class="py-6 text-center text-sm text-panel-text-muted">{{ __('ops.picker.none') }}</p>
            @if ($canPrice)
                <div class="flex items-end gap-2 border-t border-panel-border pt-3">
                    <label class="block min-w-0 flex-1"><span class="mb-1 block text-xs font-semibold text-panel-text-subtle">{{ __('ops.picker.profit_all') }}</span>
                        <input type="number" step="0.01" min="-100" inputmode="decimal" data-po-profit-all class="form-control"></label>
                    <button type="button" data-po-profit-apply class="btn btn-secondary">{{ __('ops.picker.apply_all') }}</button>
                </div>
            @endif
            @if ($canPrice)<p class="text-xs text-panel-text-subtle">{{ __('ops.fields.selling_price') }}: {{ __('ops.picker.price_hint') }}</p>@endif
            <dl class="space-y-1 border-t border-panel-border pt-3 text-sm">
                <div class="flex justify-between"><dt class="text-panel-text-muted">{{ __('ops.picker.items_total') }}</dt><dd data-po-sum="items">0.00</dd></div>
                <div class="flex justify-between"><dt class="text-panel-text-muted">{{ __('ops.expenses') }}</dt><dd data-po-sum="expenses">0.00</dd></div>
                <div class="flex justify-between border-t border-panel-border pt-2 text-base font-bold text-panel-text"><dt>{{ __('ops.fields.total') }}</dt><dd data-po-sum="total">0.00</dd></div>
            </dl>
        </section>
    </div>
    <datalist id="po-expense-labels"><option value="{{ __('ops.fields.shipping_cost') }}"></option><option value="{{ __('ops.fields.other_cost') }}"></option></datalist>
    @can('purchases.receive')<x-ui.checkbox name="receive" :label="__('ops.save_and_receive')" :checked="false" />@endcan

    <x-slot:after>
        <x-ui.modal id="po-photo" :title="__('ops.picker.zoom')" size="lg"><div data-po-photo></div></x-ui.modal>
        @can('suppliers.create')
            <x-ui.modal id="po-add-supplier" :title="__('ops.picker.add_supplier')">
                <form data-ajax-form data-no-redirect data-quick-add="f-supplier_id" data-validate-url="{{ route('admin.suppliers.validate') }}" action="{{ route('admin.suppliers.store') }}" method="POST" class="space-y-4" novalidate>
                    @csrf
                    <input type="hidden" name="is_active" value="1">
                    <div data-field><label class="form-label" for="qs-name">{{ __('admin.fields.name') }}<span class="ms-0.5 text-panel-danger-solid">*</span></label><input id="qs-name" name="name" class="form-control" required></div>
                    <div class="grid gap-4 sm:grid-cols-2">
                        <div data-field><label class="form-label" for="qs-contact">{{ __('ops.fields.contact_name') }}</label><input id="qs-contact" name="contact_name" class="form-control"></div>
                        <div data-field><label class="form-label" for="qs-phone">{{ __('ops.fields.phone') }}</label><input id="qs-phone" name="phone" class="form-control"></div>
                        <div data-field><label class="form-label" for="qs-email">{{ __('ops.fields.email') }}</label><input id="qs-email" type="email" name="email" class="form-control"></div>
                        <div data-field><label class="form-label" for="qs-address">{{ __('ops.fields.address') }}</label><input id="qs-address" name="address" class="form-control"></div>
                    </div>
                    <div class="flex justify-end gap-2"><button type="button" data-modal-close class="btn btn-secondary">{{ __('admin.cancel') }}</button><button type="submit" class="btn btn-primary">{{ __('admin.save') }}</button></div>
                </form>
            </x-ui.modal>
        @endcan
        @can('branches.create')
            <x-ui.modal id="po-add-branch" :title="__('ops.picker.add_branch')">
                <form data-ajax-form data-no-redirect data-quick-add="f-branch_id" data-validate-url="{{ route('admin.branches.validate') }}" action="{{ route('admin.branches.store') }}" method="POST" class="space-y-4" novalidate>
                    @csrf
                    <input type="hidden" name="is_active" value="1">
                    <x-ui.lang-tabs name="name" :label="__('admin.fields.name')" :languages="$languages" />
                    <div class="grid gap-4 sm:grid-cols-2">
                        <div data-field><label class="form-label" for="qb-city">{{ __('ops.fields.city') }}</label>
                            <select id="qb-city" name="city_id" data-search class="form-control"><option value="">{{ __('admin.select') }}</option>@foreach ($cities as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach</select></div>
                        <div data-field><label class="form-label" for="qb-phone">{{ __('ops.fields.phone') }}</label><input id="qb-phone" name="phone" class="form-control"></div>
                    </div>
                    <div data-field><label class="form-label" for="qb-address">{{ __('ops.fields.address') }}</label><input id="qb-address" name="address" class="form-control"></div>
                    <div class="flex justify-end gap-2"><button type="button" data-modal-close class="btn btn-secondary">{{ __('admin.cancel') }}</button><button type="submit" class="btn btn-primary">{{ __('admin.save') }}</button></div>
                </form>
            </x-ui.modal>
        @endcan
    </x-slot:after>
</x-resource-form>
