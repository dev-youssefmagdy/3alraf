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
use App\Models\StaticPage;
use App\Services\Orders\OrderQuoteService;
use App\Services\Stock\StockLedger;
use Database\Seeders\FoundationSeeder;
use Illuminate\Support\Facades\Storage;

// Minimum order (setting min_order_amount, default 300): goods subtotal before the coupon, without shipping. Web + API refuse, the POS is exempt.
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

it('lets the POS sell below the minimum', function () {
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
