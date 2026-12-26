<?php

namespace App\Services\Orders;

use App\DTOs\Orders\CheckoutData;

/** Cart rows + customer-safe totals (OrderCalculator via OrderQuoteService); shared by the web JSON cart and the mobile API. */
class CartSummary
{
    public function __construct(private CartService $cart, private OrderQuoteService $quotes) {}

    /** @return array{items:array,totals?:array,flash?:bool} */
    public function build(?CheckoutData $d = null): array
    {
        $out = ['items' => $this->cart->view()];
        $d ??= new CheckoutData(packagingOptionId: $this->cart->packagingOptionId());
        if ($lines = $this->cart->lines()) {
            $q = $this->quotes->quote($lines, $d);
            // a row shows the price that is charged (flash price included), as the product page and the order do; a row split by the flash quantity keeps its price without the flash sale
            $priced = collect($q['lines'])->whereNull('bundle_id')->groupBy(fn (array $l) => $l['product_id'].'-'.$l['variant_id']);
            foreach ($out['items'] as &$row) {
                $own = $priced->get($row['product_id'].'-'.$row['variant_id']);
                if ($own?->count() === 1) {
                    $row['unit_price'] = $own->first()['unit_price'];
                }
            }
            unset($row);
            $out['totals'] = $q['totals']->forCustomer() + ['codFeeLabel' => $q['cod_fee_label'][app()->getLocale()] ?? reset($q['cod_fee_label'])];
            $out['packaging'] = $q['packaging'] ? ['id' => $q['packaging']->id, 'name' => $q['packaging']->name] : null;
            $out['flash'] = collect($q['lines'])->contains(fn ($l) => $l['flash']);
            // minimum order and what the cart still needs: of the chosen shipping zone, or the lowest one until it is chosen (web cart, mini cart, checkout page and the app)
            $out['min_order'] = $this->quotes->minimumFor($q);
        }

        return $out;
    }
}
