<?php

use App\Enums\StockMovementType as T;
use App\Models\Admin;
use App\Models\Attribute;
use App\Models\AttributeValue;
use App\Models\Branch;
use App\Models\Bundle;
use App\Models\BundleItem;
use App\Models\City;
use App\Models\Customer;
use App\Models\DiscountCode;
use App\Models\DiscountCodeUsage;
use App\Models\FlashSale;
use App\Models\FlashSaleItem;
use App\Models\Order;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\ShippingCompany;
use App\Services\BarcodeService;
use App\Services\Stock\StockLedger;
use App\Services\Storefront\CardPresenter;
use App\Services\Support\SupportKnowledge;
use Database\Seeders\FoundationSeeder;
use Illuminate\Support\Facades\Storage;

// One reduction per unit (docs/CALCULATIONS.md "Definitions", step 1, "Flash sale"): a code counts only on lines at their full price, a flash sale is taken off
// the full price and never off the sale price, and an order has one code.
beforeEach(function () {
    $this->seed(FoundationSeeder::class);
    Storage::fake('media');
    Storage::fake('private');
    codUpfront(false);
    $this->stock = fn (Product $p, int $variantId = 0) => app(StockLedger::class)->record(Branch::first()->id, $p->id, $variantId, T::PURCHASE_IN, 10, '10.00');
    $this->mk = function (string $slug, $price, $sale = null) {
        $p = Product::create(['type' => 'simple', 'name' => ['ar' => "منتج $slug"], 'slug' => $slug, 'sku' => $slug, 'barcode' => app(BarcodeService::class)->generateUnique()]);
        listProduct($p, ['price' => $price, 'sale_price' => $sale, 'cost' => 10]);
        ($this->stock)($p);

        return $p;
    };
    $this->flash = function (Product $p, $value, ?int $limit = null, string $type = 'percent') {
        $sale = FlashSale::create(['name' => ['ar' => 'عرض'], 'starts_at' => now()->subHour(), 'ends_at' => now()->addHour(), 'is_active' => true]);

        return FlashSaleItem::create(['flash_sale_id' => $sale->id, 'product_id' => $p->id, 'product_variant_id' => 0, 'discount_type' => $type, 'value' => $value, 'qty_limit' => $limit]);
    };
    $this->bundle = function ($price, Product ...$parts) {
        $b = Bundle::create(['name' => ['ar' => 'باقة'], 'slug' => 'pack', 'price' => $price, 'is_active' => true]);
        foreach ($parts as $p) {
            BundleItem::create(['bundle_id' => $b->id, 'product_id' => $p->id, 'product_variant_id' => 0, 'quantity' => 1]);
        }

        return $b;
    };
    $this->code = fn (string $code, array $o = []) => DiscountCode::create($o + ['code' => $code, 'type' => 'percent', 'value' => 10, 'scope' => 'all', 'is_active' => true, 'min_order' => 0]);
    ($this->code)('AHLAN10');

    $this->customer = Customer::where('email', 'customer@egy.test')->first();
    $this->actingAs($this->customer, 'web');
    $this->payload = ['name' => 'Sara', 'phone' => '01100000111', 'city_id' => City::first()->id, 'address' => 'St 2',
        'shipping_company_id' => ShippingCompany::first()->id, 'payment_method_id' => PaymentMethod::where('type', 'cod')->first()->id];
    $this->add = fn (array $item) => $this->postJson('/ar/cart/items', $item + ['variant_id' => 0, 'quantity' => 1])->assertOk();
    $this->quote = fn (?string $code) => $this->postJson('/ar/cart/quote', ['discount_code' => $code, 'city_id' => $this->payload['city_id'], 'shipping_company_id' => $this->payload['shipping_company_id']]);
    $this->checkout = fn (?string $code) => $this->postJson('/ar/checkout', withSavedAddress($this->payload + ['discount_code' => $code]));
    $this->order = fn (?string $code) => Order::with('items')->where('number', ($this->checkout)($code)->assertOk()->json('data.number'))->firstOrFail();
});

it('refuses a code when everything in the cart is already reduced, on the web and in the API', function (array $item) {
    ($this->add)($item);
    $refused = ['discount_code' => trans('orders.discount.no_eligible', [], 'ar')];

    ($this->quote)('AHLAN10')->assertStatus(422)->assertJsonValidationErrors($refused);
    ($this->checkout)('AHLAN10')->assertStatus(422)->assertJsonValidationErrors($refused);
    $h = ['Authorization' => 'Bearer '.$this->customer->createToken('t', ['customer'])->plainTextToken, 'Accept-Language' => 'ar'];
    $this->postJson('/api/v1/cart/quote', ['discount_code' => 'AHLAN10'], $h)->assertStatus(422)->assertJsonValidationErrors($refused);
    expect(Order::count())->toBe(0);

    expect((string) ($this->order)(null)->discount)->toBe('0.00');   // the same cart without the code
})->with([
    'flash price' => fn () => ['product_id' => tap(($this->mk)('p', 200), fn ($p) => ($this->flash)($p, 10))->id],
    'sale price' => fn () => ['product_id' => ($this->mk)('p', 200, 150)->id],
    'bundle' => fn () => ['bundle_id' => ($this->bundle)(300, ($this->mk)('p', 200), ($this->mk)('q', 200))->id],
]);

it("compares a variant with its own price, not with the product's", function () {
    $size = Attribute::create(['name' => ['ar' => 'المقاس'], 'code' => 'size', 'type' => 'text']);
    $shirt = Product::create(['type' => 'variable', 'name' => ['ar' => 'قميص'], 'slug' => 'shirt', 'sku' => 'SH']);
    listProduct($shirt, ['price' => 100, 'cost' => 10]);
    // M: own price 150, on sale at 120 (above the product's 100, still reduced). L: own price 130, no sale
    foreach (['M' => [150, 120], 'L' => [130, null]] as $label => [$price, $sale]) {
        $value = AttributeValue::create(['attribute_id' => $size->id, 'value' => $label]);
        $v = ProductVariant::create(['product_id' => $shirt->id, 'combination_hash' => (string) $value->id, 'sku' => "SH-$label", 'barcode' => app(BarcodeService::class)->generateUnique(),
            'price' => $price, 'sale_price' => $sale, 'is_active' => true]);
        $v->values()->attach($value->id);
        ($this->stock)($shirt, $v->id);
        ($this->add)(['product_id' => $shirt->id, 'variant_id' => $v->id]);
    }

    $order = ($this->order)('AHLAN10');

    expect((string) $order->subtotal)->toBe('250.00')->and((string) $order->discount)->toBe('13.00')
        ->and($order->items->mapWithKeys(fn ($i) => [$i->sku => (string) $i->line_discount])->all())->toBe(['SH-M' => '0.00', 'SH-L' => '13.00']);
});

it('takes a code off the full-price lines of a mixed cart only, to the cent', function () {
    ($this->code)('BIG10', ['min_order' => 600]);   // the minimum of a code still looks at the whole subtotal
    ($this->add)(['product_id' => ($this->mk)('full-a', 33.33)->id]);
    ($this->add)(['product_id' => ($this->mk)('full-b', 66.65)->id]);
    ($this->add)(['product_id' => ($this->mk)('sale', 200, 150)->id]);
    ($this->flash)($flash = ($this->mk)('flash', 100), 10);
    ($this->add)(['product_id' => $flash->id]);
    ($this->add)(['bundle_id' => ($this->bundle)(300, ($this->mk)('part-a', 200), ($this->mk)('part-b', 200))->id]);

    ($this->quote)('BIG10')->assertOk()->assertJsonPath('data.totals.subtotal', '639.98')->assertJsonPath('data.totals.discount', '10.00');   // 10% of 99.98 (it was 64.00: 10% of everything)
    $order = ($this->order)('BIG10');

    expect((string) $order->discount)->toBe('10.00')->and((string) $order->total)->toBe('669.98')   // 639.98 − 10.00 + 40.00 shipping
        ->and($order->items->mapWithKeys(fn ($i) => [$i->sku => (string) $i->line_discount])->all())
        ->toBe(['full-a' => '3.33', 'full-b' => '6.67', 'sale' => '0.00', 'flash' => '0.00', 'part-a' => '0.00', 'part-b' => '0.00']);
});

it('counts a code on the units beyond the flash quantity, which are back at the full price', function () {
    $p = ($this->mk)('p', 100);
    $flash = ($this->flash)($p, 20, limit: 2);
    ($this->add)(['product_id' => $p->id, 'quantity' => 3]);

    $order = ($this->order)('AHLAN10');

    expect((string) $order->subtotal)->toBe('260.00')->and((string) $order->discount)->toBe('10.00')
        ->and($order->items->map(fn ($i) => [$i->quantity, (string) $i->unit_price, (string) $i->line_discount])->all())->toBe([[2, '80.00', '0.00'], [1, '100.00', '10.00']])
        ->and($flash->fresh()->sold)->toBe(2);
});

// price 100, sale price 90
it('charges the lower of flash price and sale price, the same on card, product page, cart and order', function (string $type, int $value, string $price, string $subtotal, bool $isFlash) {
    $p = ($this->mk)('p', 100, 90);
    $flash = ($this->flash)($p, $value, type: $type);

    $card = app(CardPresenter::class)->decorate(Product::whereKey($p->id)->get())->first()->display;
    expect([$card['price'], $card['old'], $card['flash']])->toBe([$price, '100.00', $isFlash]);
    $page = $this->get('/ar/product/p')->assertOk()->viewData('picker')['variants'][0];
    expect([$page['price'], $page['old'], $page['flash_ends'] !== null])->toBe([$price, '100.00', $isFlash]);
    expect(app(SupportKnowledge::class)->products('منتج')[0]['price'])->toBe($price);

    ($this->add)(['product_id' => $p->id, 'quantity' => 2])
        ->assertJsonPath('data.items.0.unit_price', $price)->assertJsonPath('data.totals.subtotal', $subtotal)->assertJsonPath('data.flash', $isFlash);
    $order = ($this->order)(null);
    expect((string) $order->items->sole()->unit_price)->toBe($price)->and((string) $order->subtotal)->toBe($subtotal)
        ->and($flash->fresh()->sold)->toBe($isFlash ? 2 : 0);   // a flash sale that gives nothing uses none of its units
    $this->getJson('/api/v1/products/p')->assertOk()->assertJsonPath('data.variants.0.price', $price);
})->with([
    'percent, flash lower' => ['percent', 15, '85.00', '170.00', true],
    'percent, both equal' => ['percent', 10, '90.00', '180.00', false],
    'percent, sale lower' => ['percent', 5, '90.00', '180.00', false],
    'fixed, flash lower' => ['price', 70, '70.00', '140.00', true],
    'fixed, sale lower' => ['price', 95, '90.00', '180.00', false],
]);

it('still gives free shipping with a free-shipping code when everything is already reduced', function () {
    ($this->code)('SHIPFREE', ['value' => 0, 'free_shipping' => true]);
    ($this->add)(['product_id' => ($this->mk)('p', 200, 150)->id]);

    $order = ($this->order)('SHIPFREE');

    expect((string) $order->discount)->toBe('0.00')->and((string) $order->shipping_discount)->toBe('40.00')->and((string) $order->total)->toBe('150.00');
});

it('follows the same rule at the POS', function () {
    $full = ['product_id' => ($this->mk)('full', 200)->id, 'qty' => 1];
    $reduced = ['product_id' => ($this->mk)('reduced', 200, 150)->id, 'qty' => 1];
    $this->actingAs(Admin::query()->where('email', 'owner@egy.test')->first(), 'admin');
    $pos = fn (string $url, array $items) => $this->postJson("/admin/pos/$url", ['items' => $items, 'customer_id' => $this->customer->id, 'discount_code' => 'AHLAN10'] + $this->payload);

    $pos('quote', [$full, $reduced])->assertOk()->assertJsonPath('data.totals.discount', '20.00');
    $pos('orders', [$reduced])->assertStatus(422)->assertJsonValidationErrors('discount_code');
    expect(Order::count())->toBe(0);
    $pos('orders', [$full, $reduced])->assertOk();
    expect((string) Order::sole()->discount)->toBe('20.00');
});

it('keeps one code per order: another code replaces the first and a list of codes is refused', function () {
    $second = ($this->code)('SECOND5', ['value' => 5]);
    ($this->add)(['product_id' => ($this->mk)('p', 200)->id]);
    ($this->quote)('AHLAN10')->assertOk()->assertJsonPath('data.totals.discount', '20.00');
    ($this->quote)('SECOND5')->assertOk()->assertJsonPath('data.totals.discount', '10.00');

    $list = ['discount_code' => ['AHLAN10', 'SECOND5']] + $this->payload;
    $this->postJson('/ar/cart/quote', $list)->assertStatus(422)->assertJsonValidationErrors('discount_code');
    $this->postJson('/ar/checkout', withSavedAddress($list))->assertStatus(422)->assertJsonValidationErrors('discount_code');
    expect(Order::count())->toBe(0);

    $order = ($this->order)('SECOND5');
    expect((string) $order->discount)->toBe('10.00')->and($order->discount_code_id)->toBe($second->id)->and(DiscountCodeUsage::count())->toBe(1);

    $this->actingAs(Admin::query()->where('email', 'owner@egy.test')->first(), 'admin');
    $this->postJson('/admin/pos/quote', $list + ['items' => [['product_id' => Product::first()->id, 'qty' => 1]]])->assertStatus(422)->assertJsonValidationErrors('discount_code');
    $this->postJson('/api/v1/cart/quote', $list)->assertStatus(422)->assertJsonValidationErrors('discount_code');
});
