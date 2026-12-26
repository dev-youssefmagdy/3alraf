<?php

namespace App\Services\Orders;

use App\DTOs\Orders\CalculatorInput;
use App\DTOs\Orders\CheckoutData;
use App\DTOs\Orders\CodFeeConfig;
use App\DTOs\Orders\OrderTotals;
use App\Enums\AffiliateStatus;
use App\Enums\PaymentMethodType;
use App\Models\Affiliate;
use App\Models\DiscountCode;
use App\Models\PackagingOption;
use App\Models\PaymentMethod;
use App\Models\Setting;
use App\Models\ShippingRate;
use App\Services\Affiliates\AffiliateCommissionService;
use App\Support\Money;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Turns cart lines + checkout selections into priced lines and OrderTotals. Prices come from PriceResolver,
 * discount from DiscountValidator, every number from OrderCalculator (the only math).
 */
class OrderQuoteService
{
    public function __construct(private PriceResolver $prices, private DiscountValidator $discounts, private OrderCalculator $calculator, private AffiliateCommissionService $affiliates, private BundleResolver $bundles) {}

    /**
     * @param  array<int,array{product_id:int,variant_id:int,qty:int,bundle_id?:int}>  $cartLines
     * @return array{affiliate:?Affiliate,affiliate_percent:string,lines:array,totals:OrderTotals,discount:?DiscountCode,rate:?ShippingRate,method:?PaymentMethod,prepay:?PaymentMethod,cod_fee_label:array}
     */
    public function quote(array $cartLines, CheckoutData $d, bool $lock = false): array
    {
        if (! $cartLines) {
            throw ValidationException::withMessages(['cart' => __('orders.cart_empty')]);
        }

        $lines = [];
        $flashUsed = []; // flash units granted per flash item across ALL lines of this quote
        foreach ($cartLines as $c) {
            if (($c['bundle_id'] ?? 0) > 0) { // bundle line -> component lines at allocated prices (no flash; CALCULATIONS.md "Bundles")
                $bundle = $this->bundles->live((int) $c['bundle_id']);
                $components = $bundle ? $this->bundles->components($bundle) : null;
                if (! $bundle || ! $components) {
                    throw ValidationException::withMessages(['cart' => __('orders.item_unavailable')]);
                }
                foreach ($this->bundles->expand($bundle, $components, (int) $c['qty'], (string) Str::uuid()) as $l) {
                    $lines[] = ['key' => count($lines)] + $l;
                }

                continue;
            }
            $item = $this->prices->item($c['product_id'], $c['variant_id']);
            if (! $item) {
                throw ValidationException::withMessages(['cart' => __('orders.item_unavailable')]);
            }
            foreach ($this->prices->segments($item, $c['qty'], $lock, $flashUsed) as $seg) {
                $lines[] = ['key' => count($lines), 'product_id' => $item['product']->id, 'variant_id' => $item['variant']?->id ?? 0, 'name' => $item['name'],
                    'sku' => $item['sku'], 'barcode' => $item['barcode'], 'unit_price' => $seg['unit_price'], 'unit_cost' => $item['cost'], 'qty' => $seg['qty'],
                    'flash' => $seg['flash'], 'eligible' => Money::cmp($seg['unit_price'], $item['full_price']) >= 0]; // a code counts only on full-price lines
            }
        }

        $discountModel = null;
        $rule = null;
        if ($d->discountCode) {
            $res = $this->discounts->validate($d->discountCode, $lines, $d->customerId, $lock, $d->email, $d->phone);
            $discountModel = $res['model'];
            $rule = $res['rule'];
            foreach ($lines as &$l) {
                $l['eligible'] = $res['eligible'][$l['key']] ?? false;
            }
            unset($l);
        }

        $rate = null;
        if ($d->shippingCompanyId && $d->cityId) {
            $rate = ShippingRate::where('shipping_company_id', $d->shippingCompanyId)->where('city_id', $d->cityId)
                ->whereHas('company', fn ($q) => $q->where('is_active', true))->first();
            if (! $rate) {
                throw ValidationException::withMessages(['shipping_company_id' => __('orders.shipping_unavailable')]);
            }
        }

        $method = null;
        if ($d->paymentMethodId) {
            $method = PaymentMethod::available()->find($d->paymentMethodId);
            if (! $method) {
                throw ValidationException::withMessages(['payment_method_id' => __('orders.payment_unavailable')]);
            }
            if ($method->type === PaymentMethodType::COD && $rate && ! $rate->supports_cod) {
                throw ValidationException::withMessages(['payment_method_id' => __('orders.cod_unavailable')]);
            }
        }

        $prepay = null;
        if ($d->prepayMethodId && $method?->type === PaymentMethodType::COD) {
            $prepay = PaymentMethod::available()->whereIn('type', [PaymentMethodType::ONLINE->value, PaymentMethodType::WALLET->value])->find($d->prepayMethodId);
            if (! $prepay) {
                throw ValidationException::withMessages(['prepay_method_id' => __('orders.prepay_unavailable')]);
            }
        }

        $packaging = null;
        if ($d->packagingOptionId) {
            $packaging = PackagingOption::active()->find($d->packagingOptionId); // active, else 422
            if (! $packaging) {
                throw ValidationException::withMessages(['packaging_option_id' => __('orders.packaging.unavailable')]);
            }
        }

        $affiliate = $d->affiliateId ? Affiliate::where('status', AffiliateStatus::APPROVED->value)->find($d->affiliateId) : null;
        $affiliatePercent = $affiliate ? $this->affiliates->percentFor($affiliate) : '0';

        $settings = Setting::map();
        $totals = $this->calculator->calculate(new CalculatorInput(
            lines: array_map(fn ($l) => ['key' => $l['key'], 'unit_price' => $l['unit_price'], 'unit_cost' => $l['unit_cost'], 'qty' => $l['qty'], 'eligible' => $l['eligible']], $lines),
            discount: $rule,
            shipping: $rate ? ['price' => (string) $rate->price, 'cost' => $rate->cost !== null ? (string) $rate->cost : null, 'free_over' => $rate->free_over !== null ? (string) $rate->free_over : null] : null,
            taxRate: (string) ($settings['tax_rate'] ?? '0'),
            pricesIncludeTax: (bool) ($settings['prices_include_tax'] ?? false),
            feePercent: $method ? (string) $method->fee_percent : '0',
            feeFixed: $method ? (string) $method->fee_fixed : '0',
            feeBearer: $method ? $method->fee_bearer->value : 'customer',
            affiliatePercent: $affiliatePercent,
            isCod: $method?->type === PaymentMethodType::COD,
            codCollectShippingUpfront: (bool) setting('cod_collect_shipping_upfront', config('payments.cod_upfront_default', true)),
            codFee: CodFeeConfig::fromSettings($settings),
            cityId: $d->cityId,
            packagingFee: $packaging ? (string) $packaging->price : '0',
            packagingCost: $packaging ? (string) $packaging->cost : '0',
        ));

        return ['lines' => $lines, 'totals' => $totals, 'discount' => $discountModel, 'rate' => $rate, 'method' => $method, 'affiliate' => $affiliate, 'affiliate_percent' => $affiliatePercent, 'prepay' => $prepay, 'packaging' => $packaging, 'cod_fee_label' => CodFeeConfig::fromSettings($settings)->labels()];
    }

    /** COD with a shipping fee to prepay needs a chosen online/wallet method (strict checkout only; live quotes stay lenient). */
    public function assertPrepay(array $quote): void
    {
        if ($quote['method']?->type === PaymentMethodType::COD && bccomp($quote['totals']->prepaidShipping, '0', 2) > 0 && ! $quote['prepay']) {
            throw ValidationException::withMessages(['prepay_method_id' => __('orders.prepay_required')]);
        }
    }

    /**
     * Minimum goods subtotal for a customer order: the zone's own (`shipping_rates.min_order`) when its price row has one, else the general
     * setting (Settings → General `min_order_amount`, default config checkout.min_order_default); 0 = none.
     */
    public function minimum(?ShippingRate $rate = null): string
    {
        return Money::max('0', (string) ($rate?->min_order ?? setting('min_order_amount') ?? config('checkout.min_order_default', 300)));
    }

    /**
     * The minimum that applies to a quote and what is still missing. Measured on the goods subtotal BEFORE the coupon and without shipping,
     * so a coupon never blocks an order.
     *
     * @return array{amount:string,remaining:string}
     */
    public function minimumFor(array $quote): array
    {
        $min = $quote['rate'] ? $this->minimum($quote['rate']) : $this->lowestMinimum();

        return ['amount' => $min, 'remaining' => Money::max('0', Money::sub($min, $quote['totals']->subtotal))];
    }

    /** Strict checkout only (web + API); live quotes stay lenient and the POS skips it. */
    public function assertMinimum(array $quote): void
    {
        $min = $this->minimumFor($quote);
        if (Money::cmp($min['remaining'], '0') > 0) {
            throw ValidationException::withMessages(['cart' => __('orders.min_order_required', ['min' => Money::format($min['amount']), 'more' => Money::format($min['remaining'])])]);
        }
    }

    /** Before the zone is known (cart, mini cart, app cart): the lowest minimum of the zones we ship to, so the cart never stops an order that one of them accepts. */
    private function lowestMinimum(): string
    {
        return ShippingRate::whereHas('company', fn ($q) => $q->where('is_active', true))->distinct()->get(['min_order'])
            ->map(fn (ShippingRate $r) => $this->minimum($r))->min() ?? $this->minimum();
    }
}
