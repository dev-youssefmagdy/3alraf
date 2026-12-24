{{-- Purchase order line pop-up: the order line, the counted variant and its product, each with its photos. Needs $key + $d (PurchaseOrderSuggestionType::details()).
     Photos are lazy, so the browser only loads them once the modal is open. --}}
@php
    $f = fn ($k) => __('marketing.suggestions.fields.'.$k);
    $po = fn ($k) => __('marketing.suggestions.purchase.'.$k);
    $money = fn ($v) => $v === null ? '—' : number_format((float) $v, 2);
    $sections = array_filter(['variant' => $d['variant'], 'product' => $d['product']]);
@endphp
<x-ui.modal :id="'item-'.$key" :title="$d['name']" size="lg">
    <dl class="divide-y divide-panel-border" data-item-line>
        <x-ui.kv :label="$po('quantity')" :value="$d['quantity']" />
        <x-ui.kv :label="$po('unit_cost')" kind="money" :value="$money($d['unit_cost'])" />
        <x-ui.kv :label="$po('total')" kind="money" :value="$money($d['quantity'] * (float) $d['unit_cost'])" />
    </dl>
    @foreach ($sections as $kind => $m)
        @php $isVariant = $kind === 'variant'; @endphp
        <section class="mt-5" data-item-{{ $kind }}>
            <h4 class="mb-2 font-bold">{{ $po($kind) }}</h4>
            @if ($m->images->isNotEmpty())
                <div class="grid grid-cols-3 gap-2 sm:grid-cols-4">
                    @foreach ($m->images as $img)
                        <a href="{{ $img->url }}" target="_blank" rel="noopener"><x-media-img :src="$img->thumb_url" :alt="$d['name']" class="aspect-square w-full rounded border border-panel-border object-cover" /></a>
                    @endforeach
                </div>
            @else
                <p class="text-sm text-panel-text-subtle">{{ $po('no_photos') }}</p>
            @endif
            <dl class="mt-2 divide-y divide-panel-border">
                <x-ui.kv :label="$f('name')" :value="$isVariant ? $m->label() : $m->name" />
                <x-ui.kv :label="$f('sku')"><bdi dir="ltr">{{ $m->sku ?: '—' }}</bdi></x-ui.kv>
                <x-ui.kv :label="$f('barcode')"><bdi dir="ltr">{{ $m->barcode ?: '—' }}</bdi></x-ui.kv>
                @unless ($isVariant)
                    <x-ui.kv :label="$f('brand_id')" :value="$m->brand?->name ?? '—'" />
                    <x-ui.kv :label="$f('category')" :value="$m->categories->pluck('name')->implode('، ') ?: '—'" />
                @endunless
                {{-- a variant without its own price / cost uses the product's --}}
                <x-ui.kv :label="$f('price')" kind="money" :value="$money($m->price ?? $d['product']->price)" />
                <x-ui.kv :label="$f('sale_price')" kind="money" :value="$money($isVariant && $m->price === null ? ($m->sale_price ?? $d['product']->sale_price) : $m->sale_price)" />
                <x-ui.kv :label="$f('cost')" kind="money" :value="$money($m->cost ?? $d['product']->cost)" />
                <x-ui.kv :label="$po('available')" :value="$d[$kind.'_stock']" />
                <x-ui.kv :label="$f('status')" :value="$f($m->is_active ? 'is_active' : 'inactive')" />
            </dl>
            @if (! $isVariant && filled($m->description))
                <div class="mt-3 text-sm">@include('marketer.suggestions._value', ['value' => $m->description, 'html' => true])</div>
            @endif
        </section>
    @endforeach
</x-ui.modal>
