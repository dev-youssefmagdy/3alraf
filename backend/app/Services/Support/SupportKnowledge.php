<?php

namespace App\Services\Support;

use App\Models\Product;
use App\Services\Orders\PriceResolver;
use Illuminate\Support\Facades\DB;

/**
 * The store facts the AI may use for one customer message: matching products with their live price, stock and link. Nothing here is cached and
 * nothing private (cost, exact stock numbers, orders) is included. What is not in these facts the AI must not state.
 */
class SupportKnowledge
{
    public function __construct(private PriceResolver $prices) {}

    /** @return list<array{name:string,price:string,was:?string,in_stock:bool,url:string,options:list<string>}> */
    public function products(string $text): array
    {
        $words = collect(preg_split('/[^\pL\pN]+/u', mb_strtolower($text)))->filter(fn ($w) => mb_strlen($w) >= 3)->unique()->take(12)->values();
        if ($words->isEmpty()) {
            return [];
        }
        $found = Product::query()->where('is_active', true)->whereNotNull('price')->with('variants.values')
            ->where(fn ($q) => $words->each(function ($w) use ($q) {
                $like = '%'.addcslashes($w, '%_\\').'%';
                $q->orWhere('name_ar', 'like', $like)->orWhere('name_en', 'like', $like);
            }))->limit(80)->get();
        // shortcut: ranks by how many of the customer's words are in the name, upgrade to the image / text embeddings search when answers miss products
        $score = fn (Product $p) => $words->filter(fn ($w) => str_contains(mb_strtolower($p->name_ar.' '.$p->name_en), $w))->count();
        $top = $found->sortByDesc($score)->take((int) config('support.products'))->values();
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
                'options' => $p->isVariable() ? $p->variants->where('is_active', true)->map(fn ($v) => $v->label().($v->price !== null ? ' = '.($v->sale_price ?? $v->price) : ''))->values()->all() : []];
        })->all();
    }

    /** The facts as text for the prompt (and for checking that every number in a reply comes from here). */
    public function facts(string $text): string
    {
        $currency = (string) setting('currency_code', 'EGP');
        $lines = array_map(fn ($p) => '- '.$p['name'].' | price '.$p['price'].' '.$currency.($p['was'] ? ' (was '.$p['was'].')' : '').' | '.($p['in_stock'] ? 'in stock' : 'OUT OF STOCK')
            .($p['options'] ? ' | options: '.implode(', ', $p['options']) : '').' | '.$p['url'], $this->products($text));

        return $lines ? implode("\n", $lines) : '(no matching product found in the catalogue)';
    }
}
