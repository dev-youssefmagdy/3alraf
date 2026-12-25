<?php

use App\Enums\StockMovementType as T;
use App\Models\Attribute;
use App\Models\AttributeValue;
use App\Models\Banner;
use App\Models\Branch;
use App\Models\Brand;
use App\Models\Category;
use App\Models\City;
use App\Models\Customer;
use App\Models\FlashSale;
use App\Models\FlashSaleItem;
use App\Models\Order;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\ShippingCompany;
use App\Services\BarcodeService;
use App\Services\Stock\StockLedger;
use Database\Seeders\FoundationSeeder;
use Illuminate\Support\Facades\Cache;

beforeEach(function () {
    Cache::flush();
    $this->seed(FoundationSeeder::class);
    codUpfront(false);   // legacy tests: carrier collects the full total
    $this->s = '/ar';
    $this->branch = Branch::first();
    $this->city = City::first();
    $this->company = ShippingCompany::first();
    $this->cod = PaymentMethod::where('type', 'cod')->first();
    $this->cat = Category::create(['name' => ['ar' => 'أجهزة', 'en' => 'Devices'], 'slug' => 'devices', 'path' => 'x', 'depth' => 0, 'is_active' => true]);
    $this->cat->update(['path' => (string) $this->cat->id]);
    $this->sub = Category::create(['parent_id' => $this->cat->id, 'name' => ['ar' => 'هواتف', 'en' => 'Phones'], 'slug' => 'phones', 'path' => $this->cat->id.'/x', 'depth' => 1, 'is_active' => true]);
    $this->sub->update(['path' => $this->cat->id.'/'.$this->sub->id]);
    $this->brand = Brand::create(['name' => ['ar' => 'سوني', 'en' => 'Sony'], 'slug' => 'sony', 'is_active' => true]);
    $this->mk = function (string $slug, $price, ?Category $cat = null, ?Brand $brand = null, $sale = null) {
        $p = Product::create(['type' => 'simple', 'name' => ['ar' => "منتج $slug", 'en' => "P $slug"], 'slug' => $slug, 'sku' => strtoupper($slug), 'barcode' => app(BarcodeService::class)->generateUnique(), 'brand_id' => $brand?->id]);
        if ($cat) {
            $p->categories()->attach($cat->id);
        }
        listProduct($p, ['price' => $price, 'sale_price' => $sale, 'cost' => 10, 'is_active' => true]);
        app(StockLedger::class)->record($this->branch->id, $p->id, 0, T::PURCHASE_IN, 50, '10.00');

        return $p;
    };
    $this->p1 = ($this->mk)('cheap', 100, $this->sub, $this->brand);
    $this->p2 = ($this->mk)('mid', 300, $this->cat);
    $this->p3 = ($this->mk)('sale', 500, $this->sub, null, 400);
});

// Web checkout is signed-in-only (commit 21780b3, REQUIREMENTS.md): run these flows as a logged-in customer.
beforeEach(function () {
    $this->actingAs(Customer::where('email', 'customer@egy.test')->first(), 'web');
});

test('home renders menu, rails, flash sale countdown and banners', function () {
    $fs = FlashSale::create(['name' => ['ar' => 'عرض', 'en' => 'Flash'], 'starts_at' => now()->subHour(), 'ends_at' => now()->addDay(), 'is_active' => true]);
    FlashSaleItem::create(['flash_sale_id' => $fs->id, 'product_id' => $this->p1->id, 'product_variant_id' => 0, 'discount_type' => 'percent', 'value' => 20]);
    Banner::create(['placement' => 'home_hero', 'title' => ['ar' => 'بانر', 'en' => 'Hero'], 'images' => ['ar' => 'banners/x.webp'], 'link_url' => '/ar', 'sort_order' => 1, 'is_active' => true]);

    $this->get("{$this->s}")->assertOk()->assertSee('dir="rtl"', false)->assertSee('أجهزة')->assertSee('data-swiper="hero"', false)->assertSee('data-countdown', false)
        ->assertSee('منتج cheap')->assertSee('80.00')->assertSee('data-cart-count', false)->assertSee('hreflang="en"', false)->assertSee('application/ld+json', false);
    $this->get('/en')->assertOk()->assertSee('dir="ltr"', false)->assertSee('Devices');
});

test('category listing filters by subtree, brand, price, sort and serves an AJAX fragment', function () {
    $this->get("{$this->s}/category/devices")->assertOk()->assertSee('منتج cheap')->assertSee('منتج mid')->assertSee('منتج sale')->assertSee('هواتف');
    $this->get("{$this->s}/category/phones")->assertOk()->assertSee('منتج cheap')->assertDontSee('منتج mid');
    $this->get("{$this->s}/category/devices?brands[]={$this->brand->id}")->assertOk()->assertSee('منتج cheap')->assertDontSee('منتج mid');
    $this->get("{$this->s}/category/devices?price_min=250&price_max=450")->assertOk()->assertSee('منتج mid')->assertSee('منتج sale')->assertDontSee('منتج cheap');

    $json = $this->getJson("{$this->s}/category/devices?sort=price_desc")->assertOk()->json();
    expect($json['count'])->toBe(3)->and($json['html'])->toContain('data-product-card');
    expect(strpos($json['html'], 'منتج mid'))->toBeLessThan(strpos($json['html'], 'منتج cheap')); // 300 before 100
    $this->get("{$this->s}/category/nope")->assertNotFound();
});

test('attribute filter works with variants', function () {
    $attr = Attribute::create(['name' => ['ar' => 'اللون', 'en' => 'Color'], 'code' => 'color', 'type' => 'color']);
    $red = AttributeValue::create(['attribute_id' => $attr->id, 'value' => 'Red', 'color_hex' => '#f00']);
    $v = ProductVariant::create(['product_id' => $this->p2->id, 'combination_hash' => (string) $red->id, 'sku' => 'MID-R', 'barcode' => '2000000000011', 'is_active' => true]);
    $v->values()->attach($red->id);
    $this->get("{$this->s}/category/devices")->assertOk()->assertSee('اللون')->assertSee('Red');
    $this->get("{$this->s}/category/devices?values[]={$red->id}")->assertOk()->assertSee('منتج mid')->assertDontSee('منتج cheap');
});

test('search results and suggestions', function () {
    $this->get("{$this->s}/search?q=mid")->assertOk()->assertSee('منتج mid')->assertDontSee('منتج cheap');
    $this->get("{$this->s}/search")->assertOk();
    $this->getJson("{$this->s}/search/suggest?q=cheap")->assertOk()->assertJsonPath('products.0.name', 'منتج cheap')->assertJsonPath('products.0.price', '100.00');
    $this->getJson("{$this->s}/search/suggest?q=ه")->assertOk()->assertJsonPath('products', []);
    $this->getJson("{$this->s}/search/suggest?q=هوات")->assertOk()->assertJsonPath('categories.0.name', 'هواتف');
});

test('product page exposes the variant picker with stock, barcode and flash price, plus SEO', function () {
    $attr = Attribute::create(['name' => ['ar' => 'المقاس', 'en' => 'Size'], 'code' => 'size', 'type' => 'text']);
    $m = AttributeValue::create(['attribute_id' => $attr->id, 'value' => 'M']);
    $l = AttributeValue::create(['attribute_id' => $attr->id, 'value' => 'L']);
    $p = Product::create(['type' => 'variable', 'name' => ['ar' => 'قميص', 'en' => 'Shirt'], 'slug' => 'shirt', 'sku' => 'SH', 'meta_description' => ['ar' => 'وصف ميتا', 'en' => 'meta']]);
    listProduct($p, ['price' => 200, 'cost' => 50, 'is_active' => true]);
    foreach ([$m, $l] as $i => $val) {
        $v = ProductVariant::create(['product_id' => $p->id, 'combination_hash' => (string) $val->id, 'sku' => "SH-$i", 'barcode' => '200000000010'.$i, 'is_active' => true]);
        $v->values()->attach($val->id);
        if ($i === 0) {
            app(StockLedger::class)->record($this->branch->id, $p->id, $v->id, T::PURCHASE_IN, 3, '50.00');
        }
    }
    $res = $this->get("{$this->s}/product/shirt")->assertOk()->assertSee('data-option', false)->assertSee('"@type":"Product"', false)->assertSee('og:title', false)->assertSee('وصف ميتا', false);
    $picker = $res->viewData('picker');
    expect($picker['variable'])->toBeTrue()->and($picker['options'][0]['values'])->toHaveCount(2)->and($picker['variants'])->toHaveCount(2);
    expect($picker['variants'][0]['stock'])->toBe(3)->and($picker['variants'][0]['in_stock'])->toBeTrue()->and($picker['variants'][1]['in_stock'])->toBeFalse()
        ->and($picker['variants'][0]['barcode'])->toBe('2000000000100');

    $fs = FlashSale::create(['name' => ['ar' => 'ع', 'en' => 'F'], 'starts_at' => now()->subHour(), 'ends_at' => now()->addDay(), 'is_active' => true]);
    FlashSaleItem::create(['flash_sale_id' => $fs->id, 'product_id' => $p->id, 'product_variant_id' => 0, 'discount_type' => 'percent', 'value' => 10]);
    $picker = $this->get("{$this->s}/product/shirt")->viewData('picker');
    expect($picker['variants'][0]['price'])->toBe('180.00')->and($picker['variants'][0]['old'])->toBe('200.00')->and($picker['variants'][0]['flash_ends'])->not->toBeNull();
});

test('cart page, live quote with partial selections, shipping options and checkout flow', function () {
    $this->get("{$this->s}/cart")->assertOk()->assertSee('data-cart-page', false);
    $this->withCredentials()->postJson("{$this->s}/cart/items", ['product_id' => $this->p1->id, 'variant_id' => 0, 'quantity' => 2])->assertOk();
    $this->withCredentials()->getJson("{$this->s}/cart")->assertOk()->assertJsonPath('data.items.0.slug', 'cheap')->assertJsonPath('data.totals.subtotal', '200.00');
    // quote without shipping/payment/customer fields must not 422
    $this->withCredentials()->postJson("{$this->s}/cart/quote", [])->assertOk()->assertJsonPath('data.totals.subtotal', '200.00');
    $this->withCredentials()->postJson("{$this->s}/cart/quote", ['discount_code' => 'NOPE'])->assertStatus(422)->assertJsonValidationErrors('discount_code');

    $this->withCredentials()->get("{$this->s}/checkout")->assertOk()->assertSee('data-checkout', false)->assertSee($this->cod->name);
    $opts = $this->withCredentials()->getJson("{$this->s}/checkout/shipping?city_id={$this->city->id}")->assertOk()->json('data.options');
    expect($opts)->not->toBeEmpty()->and($opts[0])->toHaveKeys(['id', 'name', 'fee', 'total', 'supports_cod']);
    expect(bccomp($opts[0]['total'], '200.00', 2))->toBeGreaterThanOrEqual(0);

    $payload = withSavedAddress(['name' => 'Ali', 'phone' => '01000000100', 'city_id' => $this->city->id, 'address' => 'St 1', 'shipping_company_id' => $this->company->id, 'payment_method_id' => $this->cod->id]);
    $res = $this->withCredentials()->postJson("{$this->s}/checkout", $payload)->assertOk();
    $token = $res->json('data.token');
    $this->get("{$this->s}/order/$token")->assertOk()->assertSee($res->json('data.number'))->assertSee('منتج cheap');
    $this->get("{$this->s}/order/$token?invoice=1")->assertOk();
    $this->withCredentials()->get("{$this->s}/checkout")->assertRedirect("{$this->s}/cart"); // cart emptied
});

test('account area for a logged in customer', function () {
    $this->app['auth']->forgetGuards(); // API / guest-cart flow: no web session
    $this->postJson("{$this->s}/register", ['name' => 'Sara', 'email' => 'sara@egy.test', 'password' => 'secret123', 'password_confirmation' => 'secret123'])->assertOk();
    $c = Customer::where('email', 'sara@egy.test')->first();
    expect($c)->not->toBeNull();
    $this->actingAs($c, 'web')->get("{$this->s}/account")->assertOk()->assertSee('sara@egy.test');
    $this->actingAs($c, 'web')->putJson("{$this->s}/account/profile", ['name' => 'Sara B', 'email' => 'sara@egy.test'])->assertOk();
    expect($c->fresh()->name)->toBe('Sara B');
    $this->postJson("{$this->s}/register", ['name' => 'X', 'email' => 'sara@egy.test', 'password' => 'secret123', 'password_confirmation' => 'secret123'])->assertStatus(302); // already authenticated
    $this->get("{$this->s}/account")->assertOk();
    auth('web')->logout();
    $this->get("{$this->s}/account")->assertRedirect();
});

test('sitemap, custom/static pages keep working inside the new layout', function () {
    $this->get('/sitemap.xml')->assertOk()->assertHeader('Content-Type', 'application/xml; charset=UTF-8')->assertSee('/ar/product/cheap', false)->assertSee('/en/category/devices', false);
    $this->get("{$this->s}/page/about")->assertOk()->assertSee('data-cart-count', false);
    $this->get('/offers')->assertOk()->assertSee('data-cart-count', false)->assertSee('?lang=en', false);
});

test('web checkout is signed-in only: guests are redirected to login (page) or get 401 (JSON); the cart stays open', function () {
    $this->app['auth']->forgetGuards();
    $this->get("{$this->s}/cart")->assertOk();
    $this->get("{$this->s}/checkout")->assertRedirect();
    $this->postJson("{$this->s}/checkout", ['name' => 'Ali'])->assertStatus(401);
    $this->postJson("{$this->s}/checkout/validate", [])->assertStatus(401);
});

test('Phone: checkout snapshots national number + code on the order and renders it concatenated (bdi ltr)', function () {
    $this->withCredentials()->postJson("{$this->s}/cart/items", ['product_id' => $this->p1->id, 'variant_id' => 0, 'quantity' => 1])->assertOk();
    $c = Customer::where('email', 'customer@egy.test')->first();
    $a = $c->addresses()->create(['label' => 'T', 'name' => 'Ali', 'phone' => '01008489183', 'phone_country_code' => '+20', 'city_id' => $this->city->id, 'address' => 'St 1']);
    $res = $this->withCredentials()->postJson("{$this->s}/checkout", ['address_id' => $a->id, 'shipping_company_id' => $this->company->id, 'payment_method_id' => $this->cod->id])->assertOk();
    $o = Order::where('public_token', $res->json('data.token'))->first();
    expect($o->customer_phone)->toBe('01008489183')->and($o->phone_country_code)->toBe('+20')->and($o->phone_full)->toBe('+201008489183');
    $this->get("{$this->s}/order/{$o->public_token}")->assertOk()->assertSee('<bdi dir="ltr">+20 100 848 9183</bdi>', false);
});

test('all products page lists every sellable product, pages through AJAX for the infinite scroll and is in the sitemap', function () {
    $this->get("{$this->s}/products")->assertOk()->assertSee('كل المنتجات')->assertSee('منتج cheap')->assertSee('منتج mid')->assertSee('منتج sale')
        ->assertSee('data-load-more', false)->assertDontSee('noindex', false);
    $this->get('/en/products')->assertOk()->assertSee('All products');

    // the script asks for the next page as JSON and appends its cards
    $one = $this->getJson("{$this->s}/products?per_page=1&sort=price_asc")->assertOk()->json();
    expect($one['count'])->toBe(3)->and($one['html'])->toContain('منتج cheap')->not->toContain('منتج mid')->and($one['pagination'])->toContain('rel="next"');
    preg_match('/href="([^"]+)"[^>]*rel="next"/', $one['pagination'], $m);
    $two = $this->getJson(html_entity_decode($m[1]))->assertOk()->json();
    expect($two['html'])->toContain('منتج mid')->not->toContain('منتج cheap');
    $this->get("{$this->s}/products?page=99")->assertNotFound();

    // an empty listing is not indexable and stays out of the sitemap
    $empty = Category::create(['name' => ['ar' => 'قسم فاضي', 'en' => 'Empty'], 'slug' => 'empty-cat', 'path' => 'x', 'depth' => 0, 'is_active' => true]);
    $empty->update(['path' => (string) $empty->id]);
    $idle = Brand::create(['name' => ['ar' => 'ماركة فاضية', 'en' => 'Idle'], 'slug' => 'idle-brand', 'is_active' => true]);
    $this->get("{$this->s}/category/empty-cat")->assertOk()->assertSee('noindex', false);
    $this->get("{$this->s}/brand/idle-brand")->assertOk()->assertSee('noindex', false);
    $this->get('/sitemap.xml')->assertOk()->assertSee('/ar/products', false)->assertSee('/ar/category/devices', false)->assertSee('/ar/category/phones', false)
        ->assertDontSee('empty-cat', false)->assertDontSee('idle-brand', false);
});

test('address forms offer the governorate first, then its cities, and addresses show both', function () {
    $cairo = City::create(['country_id' => $this->city->country_id, 'name' => ['ar' => 'المطرية', 'en' => 'El Matareya'], 'state' => ['ar' => 'القاهرة', 'en' => 'Cairo'], 'is_active' => true, 'sort_order' => 900]);
    $delta = City::create(['country_id' => $this->city->country_id, 'name' => ['ar' => 'المطرية', 'en' => 'El Matareya'], 'state' => ['ar' => 'الدقهلية', 'en' => 'Dakahlia'], 'is_active' => true, 'sort_order' => 901]);
    $c = Customer::where('email', 'customer@egy.test')->first();
    $c->addresses()->create(['label' => 'T', 'name' => 'Ali', 'phone' => '01008489183', 'phone_country_code' => '+20', 'city_id' => $delta->id, 'address' => 'St 1']);

    foreach (["{$this->s}/account", "{$this->s}/checkout"] as $url) {
        if ($url === "{$this->s}/checkout") {
            $this->withCredentials()->postJson("{$this->s}/cart/items", ['product_id' => $this->p1->id, 'variant_id' => 0, 'quantity' => 1])->assertOk();
        }
        $this->get($url)->assertOk()->assertSee('data-city-picker', false)->assertSee('data-state-select', false)
            ->assertSee('<option value="القاهرة"', false)->assertSee('<option value="الدقهلية"', false)
            ->assertSee('<option value="'.$cairo->id.'" data-state="القاهرة"', false)->assertSee('<option value="'.$delta->id.'" data-state="الدقهلية"', false)
            ->assertSee('الدقهلية - المطرية - St 1');
    }
    expect($delta->label)->toBe('الدقهلية - المطرية')->and((new City(['name' => ['ar' => 'السويس'], 'state' => ['ar' => 'السويس']]))->label)->toBe('السويس');
});
