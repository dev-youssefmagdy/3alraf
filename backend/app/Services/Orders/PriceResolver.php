<?php

namespace App\Services\Orders;

use App\Enums\FlashDiscountType;
use App\Models\FlashSaleItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Support\Money;

/**
 * unit_price resolution (docs/CALCULATIONS.md "Definitions" + "Flash sale"):
 * the lower of flash-sale price (active, quantity available) and sale_price if set, else price (variant overrides first).
 * The two reductions never add up: a percent flash sale is taken off the full price, not off the sale price.
 */
class PriceResolver
{
    /**
     * Sellable item snapshot, or null when not purchasable (inactive, deleted, no price, unknown/inactive variant).
     *
     * @return array{product:Product,variant:?ProductVariant,price:string,full_price:string,cost:string,name:string,sku:?string,barcode:?string}|null `price` = now, without a flash sale; `full_price` = before any reduction
     */
    public function item(int $productId, int $variantId = 0): ?array
    {
        $product = Product::with('variants.values')->whereKey($productId)->where('is_active', true)->whereNotNull('price')->first();

        return $product ? $this->itemFor($product, $variantId) : null;
    }

    /**
     * Same snapshot as item() for an already loaded product (eager-load `variants.values` to avoid per-row queries, e.g. the Gift Finder
     * scoring every live bundle). Applies the same listing gate item() puts in its query: active, priced, not soft-deleted.
     *
     * @return array{product:Product,variant:?ProductVariant,price:string,full_price:string,cost:string,name:string,sku:?string,barcode:?string}|null `price` = now, without a flash sale; `full_price` = before any reduction
     */
    public function itemFor(Product $product, int $variantId = 0): ?array
    {
        if (! $product->is_active || $product->price === null || $product->trashed()) {
            return null;
        }

        $variant = null;
        if ($product->isVariable()) {
            $variant = $product->variants->where('is_active', true)->firstWhere('id', $variantId);
            if (! $variant) {
                return null;
            }
        } elseif ($variantId !== 0) {
            return null;
        }

        // a variant with its own price carries its own sale price; otherwise the product's price + sale price apply
        $src = ($variant && $variant->price !== null) ? $variant : $product;
        $price = $src->sale_price !== null ? (string) $src->sale_price : (string) $src->price;
        $cost = ($variant && $variant->cost !== null) ? (string) $variant->cost : (string) ($product->cost ?? '0');

        return [
            'product' => $product, 'variant' => $variant, 'price' => Money::round($price), 'full_price' => Money::round((string) $src->price), 'cost' => Money::round($cost),
            'name' => $product->name.($variant ? ' - '.$variant->label() : ''),
            'sku' => $variant?->sku ?? $product->sku, 'barcode' => $variant?->barcode ?? $product->barcode,
        ];
    }

    /**
     * Running flash-sale item for product/variant (exact variant first, then product-wide), with units remaining
     * after $consumed (flash units already granted per flash item id earlier in the same quote).
     */
    public function flashItem(int $productId, int $variantId, bool $lock = false, array $consumed = []): ?FlashSaleItem
    {
        $q = FlashSaleItem::query()->where('product_id', $productId)->whereIn('product_variant_id', array_unique([$variantId, 0]))
            ->whereHas('flashSale', fn ($f) => $f->where('is_active', true)->where('starts_at', '<=', now())->where('ends_at', '>=', now()))
            ->orderByDesc('product_variant_id');
        if ($lock) {
            $q->lockForUpdate();
        }

        return $q->get()->first(fn (FlashSaleItem $i) => $this->left($i, $consumed) === null || $this->left($i, $consumed) > 0);
    }

    /** Flash units still available for this quote: remaining − consumed by earlier lines (null = unlimited). */
    private function left(FlashSaleItem $i, array $consumed): ?int
    {
        $rem = $i->remaining();

        return $rem === null ? null : max(0, $rem - ($consumed[$i->id] ?? 0));
    }

    /** What a unit costs in the flash sale: percent off the FULL price, or the fixed flash price; never above the current price (sale price if set). */
    public function flashPrice(FlashSaleItem $item, string $current, string $full): string
    {
        $p = $item->discount_type === FlashDiscountType::PERCENT
            ? Money::sub($full, Money::percent($full, (string) $item->value))
            : Money::round((string) $item->value);

        return Money::min($p, $current);
    }

    /**
     * Split $qty into priced segments: units within the flash-sale remaining quantity use the flash price, the rest the price without it.
     * A flash sale that is not below the sale price changes nothing: no flash segment, and none of its units are used.
     * $consumed (flash item id => units) is shared by all lines of ONE quote and updated here, so a product-wide item used by
     * several variant lines never grants more than its remaining units in total (CALCULATIONS.md §Flash sale).
     *
     * @return array<int,array{unit_price:string,qty:int,flash:?FlashSaleItem}>
     */
    public function segments(array $item, int $qty, bool $lock = false, array &$consumed = []): array
    {
        $variantId = $item['variant']?->id ?? 0;
        $flash = $this->flashItem($item['product']->id, $variantId, $lock, $consumed);
        $fp = $flash ? $this->flashPrice($flash, $item['price'], $item['full_price']) : $item['price'];
        if (Money::cmp($fp, $item['price']) >= 0) {
            return [['unit_price' => $item['price'], 'qty' => $qty, 'flash' => null]];
        }
        $rem = $this->left($flash, $consumed);
        $flashQty = $rem === null ? $qty : min($qty, $rem);
        $consumed[$flash->id] = ($consumed[$flash->id] ?? 0) + $flashQty;
        $out = [['unit_price' => $fp, 'qty' => $flashQty, 'flash' => $flash]];
        if ($qty > $flashQty) {
            $out[] = ['unit_price' => $item['price'], 'qty' => $qty - $flashQty, 'flash' => null];
        }

        return $out;
    }
}
