<?php

namespace App\Services\Support;

use App\Models\Product;
use App\Services\Orders\PriceResolver;
use Illuminate\Support\Facades\DB;

/**
 * The store facts the AI may use for one customer message: matching products with their stock and link. Prices are left out of the facts on
 * purpose (the link is the answer to a price question), and nothing private (cost, exact stock numbers, orders) is included. What is not in
 * these facts the AI must not state.
 */
class SupportKnowledge
{
    public function __construct(private PriceResolver $prices, private SupportCatalog $catalog) {}

    /** @return list<array{name:string,price:string,was:?string,in_stock:bool,url:string,options:list<string>}> */
    public function products(string $text): array
    {
        $ids = $this->catalog->ranked($text, (int) config('support.products'));
        $top = Product::query()->with('variants.values')->findMany($ids)->sortBy(fn (Product $p) => array_search($p->id, $ids, true))->values();
        $stock = DB::table('stock_levels as sl')->join('branches as b', 'b.id', '=', 'sl.branch_id')->where('b.is_active', true)->whereNull('b.deleted_at')
            ->whereIn('sl.product_id', $top->pluck('id'))->groupBy('sl.product_id')->selectRaw('sl.product_id, SUM(sl.on_hand - sl.reserved) as available')->pluck('available', 'product_id');

        return $top->map(function (Product $p) use ($stock) {
            $regular = (string) $p->price;
            $price = $p->sale_price !== null ? (string) $p->sale_price : $regular;
            if (! $p->isVariable() && ($flash = $this->prices->flashItem($p->id, 0))) {
                $price = $this->prices->flashPrice($flash, $price, $regular);
            }

            return ['name' => trim($p->name_ar.' / '.$p->name_en, ' /'), 'price' => $price, 'was' => (float) $price < (float) $regular ? $regular : null,
                'in_stock' => (float) ($stock[$p->id] ?? 0) > 0, 'url' => route('storefront.product.show', ['locale' => (string) (setting('default_locale') ?: 'ar'), 'slug' => $p->slug]),
                'options' => $p->isVariable() ? $p->variants->where('is_active', true)->map(fn ($v) => $v->label())->values()->all() : []];
        })->all();
    }

    /** The facts as text for the prompt (and for checking that every number in a reply comes from here). */
    public function facts(string $text): string
    {
        $lines = array_map(fn ($p) => '- '.$p['name'].' | '.($p['in_stock'] ? 'in stock' : 'OUT OF STOCK')
            .($p['options'] ? ' | options: '.implode(', ', $p['options']) : '').' | '.$p['url'], $this->products($text));

        return $lines ? implode("\n", $lines) : '(no matching product found in the catalogue)';
    }
}
