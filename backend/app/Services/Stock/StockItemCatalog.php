<?php

namespace App\Services\Stock;

use App\Models\Category;
use App\Models\Product;
use App\Models\StockLevel;
use App\Services\Admin\LowStockService;
use Illuminate\Database\Eloquent\Builder;

/** Stockable items: listed (priced) simple products + variants of enabled variable products. Key = "productId-variantId". */
class StockItemCatalog
{
    /** @return array<int,array{key:string,label:string,sku:?string,cost:string}> */
    public function options(): array
    {
        $out = [];
        foreach (Product::with('variants.values')->whereNotNull('price')->get() as $p) {
            if ($p->isVariable()) {
                foreach ($p->variants->where('is_active', true) as $v) {
                    $out[] = ['key' => $p->id.'-'.$v->id, 'label' => $p->name.' - '.$v->label(), 'sku' => $v->sku, 'cost' => (string) ($v->cost ?? $p->cost)];
                }
            } else {
                $out[] = ['key' => $p->id.'-0', 'label' => $p->name, 'sku' => $p->sku, 'cost' => (string) $p->cost];
            }
        }

        return $out;
    }

    /**
     * Image picker page: stockable products with photo, cost and available stock (active branches), each with its pickable items
     * (one "id-0" item for a simple product, one per active variant otherwise).
     * Filters: q (name / SKU / barcode, product or variant), category_id (incl. sub-categories), brand_id,
     * stock (in | low | out, by total available vs the alert quantity), supplier_id (bought from that supplier before).
     *
     * @param  array{q?:?string,category_id?:mixed,brand_id?:mixed,stock?:?string,supplier_id?:mixed}  $filters
     * @return array{data:array<int,array<string,mixed>>,total:int,next_page:?int}
     */
    public function picker(array $filters, int $page = 1, int $perPage = 24): array
    {
        $available = StockLevel::query()->whereHas('branch', fn ($b) => $b->where('is_active', true))
            ->whereColumn('stock_levels.product_id', 'products.id')->selectRaw('COALESCE(SUM(on_hand - reserved), 0)');
        $alert = 'COALESCE(products.min_stock_alert_qty, '.LowStockService::DEFAULT_ALERT.')';

        $query = Product::query()->whereNotNull('price')->select('products.*')->selectSub($available, 'available')
            ->with(['images', 'variants' => fn ($v) => $v->where('is_active', true), 'variants.values', 'variants.images']);

        if (($q = trim((string) ($filters['q'] ?? ''))) !== '') {
            $like = '%'.addcslashes($q, '\\%_').'%';
            $match = fn (Builder $w) => $w->where('name', 'like', $like)->orWhere('sku', 'like', $like)->orWhere('barcode', 'like', $like);
            $query->where(fn (Builder $w) => $w->where(fn (Builder $p) => $p->where('products.name', 'like', $like)->orWhere('products.sku', 'like', $like)->orWhere('products.barcode', 'like', $like))
                ->orWhereHas('variants', $match));
        }
        if ($id = (int) ($filters['category_id'] ?? 0)) {
            $path = Category::query()->whereKey($id)->value('path');
            $query->whereHas('categories', fn (Builder $c) => $c->whereKey($id)->orWhere('categories.path', 'like', addcslashes((string) $path, '\\%_').'/%'));
        }
        if ($id = (int) ($filters['brand_id'] ?? 0)) {
            $query->where('products.brand_id', $id);
        }
        if ($id = (int) ($filters['supplier_id'] ?? 0)) {
            $query->whereIn('products.id', fn ($s) => $s->select('purchase_order_items.product_id')->from('purchase_order_items')
                ->join('purchase_orders', 'purchase_orders.id', '=', 'purchase_order_items.purchase_order_id')->where('purchase_orders.supplier_id', $id));
        }
        $sum = '('.$available->toRawSql().')';
        match ($filters['stock'] ?? null) {
            'out' => $query->whereRaw("$sum <= 0"),
            'low' => $query->whereRaw("$sum > 0 AND $sum <= $alert"),
            'in' => $query->whereRaw("$sum > $alert"),
            default => null,
        };

        $total = (clone $query)->count();
        $products = $query->orderByDesc('products.id')->forPage($page, $perPage)->get();
        $byVariant = StockLevel::query()->whereHas('branch', fn ($b) => $b->where('is_active', true))->whereIn('product_id', $products->pluck('id'))
            ->groupBy('product_id', 'product_variant_id')->selectRaw('product_id, product_variant_id, SUM(on_hand - reserved) a')->get()
            ->mapWithKeys(fn ($l) => [$l->product_id.'-'.(int) $l->product_variant_id => (int) $l->a]);

        $data = $products->map(function (Product $p) use ($byVariant) {
            $image = $p->primaryImageUrl();
            $full = $p->primaryImageUrl(false);
            $items = $p->isVariable()
                ? $p->variants->map(fn ($v) => ['key' => $p->id.'-'.$v->id, 'label' => $v->label(), 'sku' => $v->sku, 'cost' => (string) ($v->cost ?? $p->cost), 'price' => (string) ($v->price ?? $p->price),
                    'image' => $v->primaryImageUrl() ?? $image, 'image_full' => $v->primaryImageUrl(false) ?? $full, 'available' => $byVariant[$p->id.'-'.$v->id] ?? 0])->values()->all()
                : [['key' => $p->id.'-0', 'label' => '', 'sku' => $p->sku, 'cost' => (string) $p->cost, 'price' => (string) $p->price, 'image' => $image, 'image_full' => $full, 'available' => $byVariant[$p->id.'-0'] ?? 0]];
            $stock = (int) $p->available;

            return ['id' => $p->id, 'name' => $p->name, 'sku' => $p->sku, 'image' => $image, 'image_full' => $full, 'cost' => (string) $p->cost, 'variable' => $p->isVariable(),
                'available' => $stock, 'stock' => $stock <= 0 ? 'out' : ($stock <= (int) ($p->min_stock_alert_qty ?? LowStockService::DEFAULT_ALERT) ? 'low' : 'in'), 'items' => $items];
        })->all();

        return ['data' => $data, 'total' => $total, 'next_page' => $page * $perPage < $total ? $page + 1 : null];
    }

    /**
     * Picker rows for keys already on a document (edit / failed validation): name, variant label, SKU and photo per key.
     *
     * @param  array<int,string>  $keys
     * @return array<string,array{name:string,label:string,sku:?string,image:?string,image_full:?string,price:?string}> price = current selling price (variant's own, else the product's)
     */
    public function describe(array $keys): array
    {
        $ids = array_unique(array_map(fn ($k) => $this->split((string) $k)[0], $keys));
        $products = Product::withTrashed()->with(['images', 'variants' => fn ($v) => $v->withTrashed(), 'variants.values', 'variants.images'])->findMany($ids)->keyBy('id');
        $out = [];
        foreach ($keys as $key) {
            [$pid, $vid] = $this->split((string) $key);
            if (! $p = $products->get($pid)) {
                continue;
            }
            $v = $vid ? $p->variants->firstWhere('id', $vid) : null;
            $out[$key] = ['name' => (string) $p->name, 'label' => $v ? $v->label() : '', 'sku' => $v?->sku ?? $p->sku, 'image' => $v?->primaryImageUrl() ?? $p->primaryImageUrl(),
                'image_full' => $v?->primaryImageUrl(false) ?? $p->primaryImageUrl(false),
                'price' => ($price = $v?->price ?? $p->price) === null ? null : (string) $price];
        }

        return $out;
    }

    /** Valid key (a listed product, or a variant of one)? */
    public function exists(string $key): bool
    {
        [$pid, $vid] = $this->split($key);
        $p = Product::withTrashed()->with('variants')->whereNotNull('price')->find($pid);
        if (! $p) {
            return false;
        }

        return $p->isVariable() ? ($vid > 0 && $p->variants->contains('id', $vid)) : $vid === 0;
    }

    /** @return array{0:int,1:int} */
    public function split(string $key): array
    {
        $parts = explode('-', $key) + [1 => 0];

        return [(int) $parts[0], (int) $parts[1]];
    }

    /**
     * Request rows [{item,quantity,unit_cost?,price?}] -> [{product_id,variant_id,quantity,unit_cost,price?}] (price = new selling price, purchases only).
     *
     * @return array<int,array{product_id:int,variant_id:int,quantity:int,unit_cost:?string}>
     */
    public function normalize(array $rows): array
    {
        return collect($rows)->map(function ($r) {
            [$pid, $vid] = $this->split($r['item']);
            $cost = $r['unit_cost'] ?? null;

            $row = ['product_id' => $pid, 'variant_id' => $vid, 'quantity' => (int) $r['quantity'], 'unit_cost' => ($cost === null || $cost === '') ? null : (string) $cost];

            return filled($r['price'] ?? null) ? $row + ['price' => (string) $r['price']] : $row;
        })->values()->all();
    }
}
