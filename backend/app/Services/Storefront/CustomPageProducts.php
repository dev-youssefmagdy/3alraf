<?php

namespace App\Services\Storefront;

use App\Enums\DiscountScope;
use App\Models\Category;
use App\Models\CustomPage;
use App\Models\DiscountCode;
use App\Models\FlashSaleItem;
use App\Models\Product;
use App\Services\Lists\ProductListResolver;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

/**
 * Product grid of a custom page: manually added products first (page order), then products matching the stored filters (+ shopper refinements).
 * Also the coupons picked for the page, each shown only while a shopper can use it (the offers page).
 */
class CustomPageProducts
{
    public function __construct(private ProductListResolver $lists) {}

    /** @param array{price_min?:?string,price_max?:?string,sort?:?string} $refine  shopper refinements from the query string */
    public function paginate(CustomPage $page, array $refine = [], int $perPage = 24): LengthAwarePaginator
    {
        $f = $page->filters ?? [];
        $pinned = $page->products()->pluck('products.id')->map(fn ($i) => (int) $i)->all();
        $hasFilters = ! empty(array_intersect_key($f, array_flip(['categories', 'brands', 'attribute_values', 'price_min', 'price_max', 'flash_sale', 'on_sale'])));

        $q = Product::query()->where('is_active', true)->whereNotNull('price')->with('images');

        $min = $refine['price_min'] ?? null;
        $max = $refine['price_max'] ?? null;
        $q->where(function ($w) use ($f, $pinned, $hasFilters) {
            if ($pinned) {
                $w->orWhereIn('id', $pinned);
            }
            if ($hasFilters || ! $pinned) {
                $w->orWhere(fn ($m) => $this->applyFilters($m, $f));
            }
        });
        // shopper refinements narrow the filtered set but never hide pinned products
        if (($min !== null && $min !== '') || ($max !== null && $max !== '')) {
            $q->where(function ($w) use ($pinned, $min, $max) {
                if ($pinned) {
                    $w->orWhereIn('id', $pinned);
                }
                $w->orWhere(function ($m) use ($min, $max) {
                    if ($min !== null && $min !== '') {
                        $m->whereRaw('COALESCE(sale_price, price) >= ?', [$min]);
                    }
                    if ($max !== null && $max !== '') {
                        $m->whereRaw('COALESCE(sale_price, price) <= ?', [$max]);
                    }
                });
            });
        }

        if ($pinned) {
            $q->orderByRaw('CASE WHEN id IN ('.implode(',', $pinned).') THEN 0 ELSE 1 END')
                ->orderByRaw('FIELD(id, '.implode(',', array_reverse($pinned)).') DESC');
        }
        match ($refine['sort'] ?? $f['sort'] ?? 'newest') {
            'price_asc' => $q->orderByRaw('COALESCE(sale_price, price) asc'),
            'price_desc' => $q->orderByRaw('COALESCE(sale_price, price) desc'),
            'best_selling' => ($sold = $this->lists->soldRanking()) ? $q->orderByRaw('FIELD(id, '.implode(',', array_reverse($sold)).') DESC') : null,
            default => null,
        };

        return $q->orderByDesc('id')->paginate($perPage)->withQueryString();
    }

    private function applyFilters($m, array $f): void
    {
        if (! empty($f['categories'])) {
            $paths = Category::whereIn('id', $f['categories'])->pluck('path');
            $ids = Category::query()->where(function ($c) use ($paths) {
                foreach ($paths as $p) {
                    $c->orWhere('path', $p)->orWhere('path', 'like', $p.'/%');
                }
            })->pluck('id');
            $m->whereHas('categories', fn ($c) => $c->whereIn('categories.id', $ids));
        }
        if (! empty($f['brands'])) {
            $m->whereIn('brand_id', $f['brands']);
        }
        if (! empty($f['attribute_values'])) {
            $m->whereHas('variants.values', fn ($v) => $v->whereIn('attribute_values.id', $f['attribute_values']));
        }
        if (isset($f['price_min'])) {
            $m->whereRaw('COALESCE(sale_price, price) >= ?', [$f['price_min']]);
        }
        if (isset($f['price_max'])) {
            $m->whereRaw('COALESCE(sale_price, price) <= ?', [$f['price_max']]);
        }
        $flash = fn () => FlashSaleItem::query()
            ->whereHas('flashSale', fn ($s) => $s->where('is_active', true)->where('starts_at', '<=', now())->where('ends_at', '>=', now()))->select('product_id');
        if (! empty($f['flash_sale'])) {
            $m->whereIn('id', $flash());
        }
        if (! empty($f['on_sale'])) {
            // every discounted product: in a running flash sale, or with a sale price of its own or on one of its variants
            // (a variant without a price of its own is compared with the product's, as ProductVariant::effectivePrice does)
            $m->where(fn ($s) => $s->whereIn('id', $flash())->orWhereColumn('sale_price', '<', 'price')
                ->orWhereHas('variants', fn ($v) => $v->where('is_active', true)->whereRaw('product_variants.sale_price < COALESCE(product_variants.price, products.price)')));
        }
    }

    /**
     * The coupons picked on the page form that a shopper can use right now (active, inside their dates, uses left), soonest ending first.
     * A coupon limited to categories carries them as `categories`, to name and link them.
     *
     * @return Collection<int,DiscountCode>
     */
    public function coupons(CustomPage $page): Collection
    {
        if (! $ids = $page->filters['coupons'] ?? []) {
            return collect();
        }
        $live = DiscountCode::query()->whereIn('id', $ids)->where('is_active', true)
            ->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>=', now()))
            ->where(fn ($q) => $q->whereNull('usage_limit')->orWhereColumn('used_count', '<', 'usage_limit'))
            ->orderByRaw('ends_at IS NULL, ends_at')->get();
        $scoped = $live->where('scope', DiscountScope::CATEGORIES);
        $categories = Category::query()->whereIn('id', $scoped->pluck('category_ids')->flatten())->where('is_active', true)->get()->keyBy('id');

        return $live->each(fn (DiscountCode $c) => $c->setRelation('categories', $categories->only($c->scope === DiscountScope::CATEGORIES ? (array) $c->category_ids : [])));
    }
}
