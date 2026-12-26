<?php

use App\Enums\StockMovementType as T;
use App\Models\Admin;
use App\Models\Branch;
use App\Models\City;
use App\Models\Customer;
use App\Models\Order;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\ShippingCompany;
use App\Models\ShippingRate;
use App\Models\StaticPage;
use App\Services\Orders\OrderQuoteService;
use App\Services\Stock\StockLedger;
use App\Support\Money;
use Database\Seeders\FoundationSeeder;
use Illuminate\Support\Facades\Storage;

// Minimum order (the shipping zone's own, else the setting min_order_amount, default 300): goods subtotal before the coupon, without shipping. Web + API refuse, the POS is exempt.
beforeEach(function () {
    $this->seed(FoundationSeeder::class);
    Storage::fake('media');
    Storage::fake('private');
    codUpfront(false);
    config(['checkout.min_order_default' => 300]); // the real default (tests/TestCase.php switches it off for the other suites)
    $this->s = '/ar';
    $this->product = Product::create(['type' => 'simple', 'name' => ['ar' => 'منتج'], 'slug' => 'p1', 'sku' => 'P1', 'barcode' => '2000000000008']);
    listProduct($this->product, ['price' => 100, 'cost' => 60, 'is_active' => true]);
    app(StockLedger::class)->record(Branch::first()->id, $this->product->id, 0, T::PURCHASE_IN, 10, '60.00');
    $this->customer = Customer::where('email', 'customer@egy.test')->first();
    $this->actingAs($this->customer, 'web');
    $this->payload = ['name' => 'Sara', 'phone' => '01100000111', 'city_id' => City::first()->id, 'address' => 'St 2',
        'shipping_company_id' => ShippingCompany::first()->id, 'payment_method_id' => PaymentMethod::where('type', 'cod')->first()->id];
    $this->add = fn (int $qty) => $this->postJson("{$this->s}/cart/items", ['product_id' => $this->product->id, 'variant_id' => 0, 'quantity' => $qty]);
    $this->zoneMinimum = fn (int $cityId, ?int $amount) => ShippingRate::where('city_id', $cityId)->update(['min_order' => $amount]);
});

it('ships with a 300 default and lets the admin change it in general settings', function () {
    expect((require config_path('checkout.php'))['min_order_default'])->toBe(300.0)
        ->and(app(OrderQuoteService::class)->minimum())->toBe('300.00');

    $this->actingAs(Admin::query()->where('email', 'owner@egy.test')->first(), 'admin');
    $this->get('/admin/settings/general')->assertOk()->assertSee('min_order_amount', false);
    $p = ['name' => 'Shop', 'currency_code' => 'EGP', 'currency_symbol' => 'EGP', 'default_locale' => 'ar', 'locales' => ['ar', 'en'], 'timezone' => 'Africa/Cairo'];
    $this->putJson('/admin/settings/general', $p + ['min_order_amount' => -1])->assertStatus(422)->assertJsonValidationErrors('min_order_amount');
    $this->putJson('/admin/settings/general', $p)->assertOk();                                  // field not sent: the default stays
    expect(app(OrderQuoteService::class)->minimum())->toBe('300.00');
    $this->putJson('/admin/settings/general', $p + ['min_order_amount' => 150])->assertOk();
    expect(app(OrderQuoteService::class)->minimum())->toBe('150.00');
    $this->getJson('/api/v1/store')->assertOk()->assertJsonPath('data.min_order_amount', '150.00');
});

it('refuses a web checkout below the minimum and sends the checkout page back to the cart', function () {
    ($this->add)(2)->assertOk()->assertJsonPath('data.min_order.amount', '300.00')->assertJsonPath('data.min_order.remaining', '100.00');
    $this->get("{$this->s}/checkout")->assertRedirect(route('storefront.cart.show', ['locale' => 'ar']));
    $payload = withSavedAddress($this->payload);
    $this->postJson("{$this->s}/checkout/validate", $payload)->assertStatus(422)->assertJsonValidationErrors('cart');
    $this->postJson("{$this->s}/checkout", $payload)->assertStatus(422)->assertJsonValidationErrors('cart');
    expect(Order::count())->toBe(0);
});

it('still opens the checkout page when a cart item went off sale, and still refuses the order', function () {
    ($this->add)(3)->assertOk();
    $this->product->update(['is_active' => false]);   // the cart cannot be priced any more: no silent bounce, the page's own quote says why
    $this->get("{$this->s}/checkout")->assertOk();
    $this->postJson("{$this->s}/checkout", withSavedAddress($this->payload))->assertStatus(422)->assertJsonValidationErrors('cart');
    expect(Order::count())->toBe(0);
});

it('measures the minimum before the coupon and without shipping', function () {
    ($this->add)(3)->assertOk()->assertJsonPath('data.min_order.remaining', '0.00');
    $this->get("{$this->s}/checkout")->assertOk();
    $payload = withSavedAddress($this->payload + ['discount_code' => 'WELCOME10']); // 300 goods -> 270 after the coupon: still allowed
    $this->postJson("{$this->s}/checkout/validate", $payload)->assertOk();
    $res = $this->postJson("{$this->s}/checkout", $payload)->assertOk();
    $order = Order::where('number', $res->json('data.number'))->first();
    expect((string) $order->subtotal)->toBe('300.00')->and((string) $order->discount)->toBe('30.00');
});

it('refuses an API checkout below the minimum and reports what is missing on the cart', function () {
    $h = ['Authorization' => 'Bearer '.$this->customer->createToken('t', ['customer'])->plainTextToken];
    $this->postJson('/api/v1/cart/items', ['product_id' => $this->product->id, 'variant_id' => 0, 'quantity' => 2], $h)->assertOk()
        ->assertJsonPath('data.min_order.remaining', '100.00');
    $payload = withSavedAddress($this->payload);
    $this->postJson('/api/v1/checkout/validate', $payload, $h)->assertStatus(422)->assertJsonValidationErrors('cart');
    $this->postJson('/api/v1/checkout', $payload, $h)->assertStatus(422)->assertJsonValidationErrors('cart');
    expect(Order::count())->toBe(0);
});

it('accepts an order that reaches the lower minimum of its zone, on the web and in the API', function () {
    ($this->zoneMinimum)($this->payload['city_id'], 150);
    $payload = withSavedAddress($this->payload);

    ($this->add)(2)->assertOk()->assertJsonPath('data.min_order', ['amount' => '150.00', 'remaining' => '0.00']);   // 200 of goods: below the general 300
    $this->get("{$this->s}/checkout")->assertOk();
    $this->postJson("{$this->s}/checkout/validate", $payload)->assertOk();
    $this->postJson("{$this->s}/checkout", $payload)->assertOk();
    expect(Order::count())->toBe(1);

    $h = ['Authorization' => 'Bearer '.$this->customer->createToken('t', ['customer'])->plainTextToken];
    $this->postJson('/api/v1/cart/items', ['product_id' => $this->product->id, 'variant_id' => 0, 'quantity' => 2], $h)->assertOk()->assertJsonPath('data.min_order.remaining', '0.00');
    $this->postJson('/api/v1/checkout/validate', $payload, $h)->assertOk()->assertJsonPath('data.min_order.amount', '150.00');
    $this->postJson('/api/v1/checkout', $payload, $h)->assertCreated();
    expect(Order::count())->toBe(2);
});

it('refuses an order below the higher minimum of its zone and names that minimum, on the web and in the API', function () {
    ($this->zoneMinimum)($this->payload['city_id'], 500);
    $payload = withSavedAddress($this->payload);
    $zone = ['city_id' => $payload['city_id'], 'shipping_company_id' => $payload['shipping_company_id']];
    $missing = ['amount' => '500.00', 'remaining' => '200.00'];

    ($this->add)(3)->assertOk()->assertJsonPath('data.min_order', ['amount' => '300.00', 'remaining' => '0.00']);   // other zones still follow the general 300
    $this->get("{$this->s}/checkout")->assertOk()->assertSee('data-zone-min-note', false);
    $this->postJson("{$this->s}/cart/quote", $zone)->assertOk()->assertJsonPath('data.min_order', $missing);        // what the checkout page shows
    $text = fn () => ['cart' => __('orders.min_order_required', ['min' => Money::format('500'), 'more' => Money::format('200')])];
    $this->postJson("{$this->s}/checkout/validate", $payload)->assertStatus(422)->assertJsonValidationErrors($text());
    $this->postJson("{$this->s}/checkout", $payload)->assertStatus(422)->assertJsonValidationErrors($text());

    $h = ['Authorization' => 'Bearer '.$this->customer->createToken('t', ['customer'])->plainTextToken];
    $this->getJson('/api/v1/cart', $h)->assertOk()->assertJsonPath('data.min_order', ['amount' => '300.00', 'remaining' => '0.00']);   // the same cart: the customer's
    $this->postJson('/api/v1/cart/quote', $zone, $h)->assertOk()->assertJsonPath('data.min_order', $missing);
    $this->postJson('/api/v1/checkout/validate', $payload, $h)->assertStatus(422)->assertJsonValidationErrors($text());
    $this->postJson('/api/v1/checkout', $payload, $h)->assertStatus(422)->assertJsonValidationErrors($text());
    expect(Order::count())->toBe(0);
});

it('asks the cart for the lowest minimum among the zones that can be shipped to', function () {
    [$a, $b, $c] = ShippingRate::orderBy('id')->pluck('city_id')->all();   // the three seeded zones
    ($this->add)(1)->assertOk();
    $asked = fn () => $this->getJson("{$this->s}/cart")->assertOk()->json('data.min_order.amount');

    ($this->zoneMinimum)($a, 1000);
    expect($asked())->toBe('300.00');          // b and c follow the general one
    ($this->zoneMinimum)($b, 900);
    ($this->zoneMinimum)($c, 950);
    expect($asked())->toBe('900.00');          // every zone has its own: the general one applies to nobody
    ShippingCompany::create(['name' => ['ar' => 'موقوفة'], 'is_active' => false])->rates()->create(['city_id' => $a, 'price' => 10, 'min_order' => 50]);
    expect($asked())->toBe('900.00');          // an inactive company ships nowhere
    ($this->zoneMinimum)($c, 0);
    expect($asked())->toBe('0.00');            // 0 = no minimum there
    ShippingRate::query()->delete();
    expect($asked())->toBe('300.00');          // no zones: the general one
});

it('lets the POS sell below the minimum', function () {
    ($this->zoneMinimum)($this->payload['city_id'], 500);
    $this->actingAs(Admin::query()->where('email', 'owner@egy.test')->first(), 'admin');
    $this->postJson('/admin/pos/orders', ['items' => [['product_id' => $this->product->id, 'variant_id' => 0, 'qty' => 1]], 'customer_id' => $this->customer->id] + $this->payload)->assertOk();
    expect((string) Order::first()->subtotal)->toBe('100.00');
});

it('has the exchange and returns policy page in both languages, linked from the footer', function () {
    $page = StaticPage::where('slug', 'returns-policy')->firstOrFail();
    expect($page->is_active)->toBeTrue()->and($page->getTranslation('content', 'ar'))->toContain('300')->and($page->getTranslation('content', 'en'))->toContain('cannot be returned or exchanged');
    $this->get('/ar/page/returns-policy')->assertOk()->assertSee('سياسة الاستبدال والاسترجاع');
    $this->get('/en/page/returns-policy')->assertOk()->assertSee('Exchange & Returns Policy');
    $this->get('/ar')->assertOk()->assertSee('page/returns-policy', false);
});

it('says on the policy page that a governorate can have its own minimum, and leaves a line that an admin has edited alone', function () {
    $page = StaticPage::where('slug', 'returns-policy')->firstOrFail();
    expect($page->getTranslation('content', 'ar'))->toContain('وقد يختلف في بعض المحافظات')->and($page->getTranslation('content', 'en'))->toContain('It may differ in some governorates');

    $page->setTranslation('content', 'ar', "- الحد الأدنى 250 جنيه.\nسطر آخر")->save();
    (require database_path('migrations/2027_02_05_000100_set_zone_minimum_in_returns_policy.php'))->up();
    expect($page->fresh()->getTranslation('content', 'ar'))->toBe("- الحد الأدنى 250 جنيه.\nسطر آخر");
});
