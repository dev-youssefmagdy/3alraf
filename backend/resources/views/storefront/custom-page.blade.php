@php($bc = [[__('store.breadcrumb_home'), route('storefront.home')], [$page->title, url()->current()]])
<x-layouts.storefront :title="$page->title" :description="$page->title.' - '.setting('name').'. '.__('store.seo_default_desc')" :breadcrumbs="$bc">
    {{-- Custom page (design 28:9674 / 28:10039, lower part): pop H1 → GET filter form in a pop-soft panel (price min / max, sort, Apply) → product grid 2 / 3 / 4 / 5 → pagination. --}}
    <x-breadcrumbs :items="$bc" />
    <h1 class="page-title !text-pop-600 [overflow-wrap:anywhere]">{{ $page->title }}</h1>
    @if ($coupons->isNotEmpty())
        {{-- The page's coupons a shopper can use right now: the code with a copy button, what it gives, on what, and until when. --}}
        <ul class="mt-4 grid gap-3 sm:grid-cols-2 lg:mt-5 lg:grid-cols-3" aria-label="{{ __('growth.page_coupons') }}" data-page-coupons>
            @foreach ($coupons as $coupon)
                <li class="rounded-3xl border-2 border-dashed border-pop-100 bg-white p-4">
                    <div class="flex items-center justify-between gap-3">
                        <bdi dir="ltr" class="min-w-0 text-xl font-extrabold tracking-wide text-pop-600 [overflow-wrap:anywhere]">{{ $coupon->code }}</bdi>
                        <x-ui.button variant="secondary" size="sm" icon="copy" class="shrink-0" data-copy="{{ $coupon->code }}">{{ __('growth.copy_code') }}</x-ui.button>
                    </div>
                    <p class="mt-2 text-sm font-bold text-slate-950">
                        @if ((float) $coupon->value > 0)
                            @if ($coupon->type === \App\Enums\DiscountType::PERCENT){{ __('store.off', ['p' => (float) $coupon->value]) }}@else{{ __('orders.fields.discount') }}: <bdi dir="ltr">{{ \App\Support\Money::format($coupon->value) }}</bdi>@endif
                            @if ($coupon->free_shipping) + @endif
                        @endif
                        @if ($coupon->free_shipping){{ __('orders.fields.free_shipping') }}@endif
                    </p>
                    <p class="mt-1 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs/5 text-slate-600">
                        @forelse ($coupon->categories as $category)<a href="{{ route('storefront.category.show', $category->slug) }}" class="link">{{ $category->name }}</a>@empty<span>{{ $coupon->scope?->label() }}</span>@endforelse
                        @if ((float) $coupon->min_order > 0)<span>{{ __('orders.fields.min_order') }}: <bdi dir="ltr">{{ \App\Support\Money::format($coupon->min_order) }}</bdi></span>@endif
                        @if ($coupon->max_discount !== null)<span>{{ __('orders.fields.max_discount') }}: <bdi dir="ltr">{{ \App\Support\Money::format($coupon->max_discount) }}</bdi></span>@endif
                        @if ($coupon->ends_at)<span>{{ __('growth.coupon_until') }} <bdi dir="ltr">{{ $coupon->ends_at->format('Y-m-d') }}</bdi></span>@endif
                        <span class="w-full">{{ __('store.discount_code_hint') }}</span>
                    </p>
                </li>
            @endforeach
        </ul>
    @endif
    <form method="GET" class="mt-4 grid gap-3 rounded-3xl bg-pop-50 p-4 sm:grid-cols-2 lg:mt-5 lg:grid-cols-[1fr_1fr_1fr_auto] lg:items-end lg:px-5 lg:py-4">
        <x-input class="space-y-1" name="price_min" type="number" step="0.01" min="0" inputmode="decimal" :label="__('growth.fields.price_min')" :value="request('price_min')" />
        <x-input class="space-y-1" name="price_max" type="number" step="0.01" min="0" inputmode="decimal" :label="__('growth.fields.price_max')" :value="request('price_max')" />
        <x-select class="space-y-1 sm:col-span-2 lg:col-span-1" name="sort" :label="__('growth.fields.sort')" :options="collect($sorts)->mapWithKeys(fn ($s) => [$s => __('growth.sort.'.$s)])->all()" :value="request('sort', $page->filters['sort'] ?? 'newest')" />
        <input type="hidden" name="lang" value="{{ app()->getLocale() }}">
        <button class="btn btn-pop w-full sm:col-span-2 lg:col-span-1 lg:w-auto lg:min-h-12 lg:px-6">{{ __('growth.apply') }}</button>
    </form>
    <div class="mt-5 grid grid-cols-2 gap-3 sm:grid-cols-3 lg:mt-6 lg:grid-cols-4 lg:gap-5 xl:grid-cols-5">
        @forelse ($items as $item)<x-product-card :product="$item" :eager="$loop->index < 4" />@empty<x-empty-state type="search" :title="__('store.no_results')" :text="__('store.no_results_text')" />@endforelse
    </div>
    <div class="mt-8">{{ $items->links('storefront._pagination') }}</div>
</x-layouts.storefront>
