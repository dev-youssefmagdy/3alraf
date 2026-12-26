<?php

use App\Enums\PaymentProvider;
use App\Enums\StockMovementType as T;
use App\Models\Admin;
use App\Models\Banner;
use App\Models\Branch;
use App\Models\City;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Governorate;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\ShippingCompany;
use App\Models\StockLevel;
use App\Models\StockMovement;
use App\Models\StockTransfer;
use App\Models\Supplier;
use App\Services\Payments\Drivers\PaymobGateway;
use App\Services\Payments\PaymentGatewayFactory;
use App\Services\PurchaseService;
use App\Services\ShippingCompanyService;
use App\Services\Stock\StockLedger;
use Database\Seeders\FoundationSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->seed(FoundationSeeder::class);
    Storage::fake('media');
    Storage::fake('private');
    $this->t = '/admin';
    $this->branch = Branch::first();
    $this->product = Product::create(['type' => 'simple', 'name' => ['ar' => 'منتج'], 'slug' => 'p1', 'sku' => 'P1', 'barcode' => '2000000000008']);
    listProduct($this->product, ['price' => 100, 'cost' => 0, 'is_active' => true]);
    $this->ledger = app(StockLedger::class);
});

function actAsEgy(): void
{
    test()->actingAs(Admin::query()->where('email', 'owner@egy.test')->first(), 'admin');
}

it('keeps weighted average cost and an exact ledger', function () {
    $b = $this->branch->id;
    $p = $this->product->id;
    $this->ledger->record($b, $p, 0, T::PURCHASE_IN, 10, '10.00');
    expect($this->ledger->avgCost($b, $p))->toBe('10.00');
    $this->ledger->record($b, $p, 0, T::PURCHASE_IN, 10, '20.00');          // (100+200)/20 = 15
    expect($this->ledger->avgCost($b, $p))->toBe('15.00')->and($this->ledger->onHand($b, $p))->toBe(20);

    $out = $this->ledger->record($b, $p, 0, T::SALE_OUT, 10);              // valued at avg, avg unchanged
    expect((string) $out->unit_cost)->toBe('15.00')->and($out->quantity)->toBe(-10)->and($out->balance_after)->toBe(10)->and($this->ledger->avgCost($b, $p))->toBe('15.00');

    $this->ledger->record($b, $p, 0, T::PURCHASE_IN, 10, '25.00');          // (10*15+10*25)/20 = 20
    expect($this->ledger->avgCost($b, $p))->toBe('20.00');

    // half-up rounding: (3*10 + 4*10.33)/7 = 10.188571 -> 10.19
    expect($this->ledger->weightedAverage(3, '10.00', 4, '10.33'))->toBe('10.19');

    // invariant: on_hand == sum of signed movements
    expect((int) StockMovement::where('product_id', $p)->sum('quantity'))->toBe(StockLevel::where('product_id', $p)->value('on_hand'))->toBe(20);

    // the product cost follows the weighted average of purchases
    expect((string) Product::whereKey($p)->value('cost'))->toBe('20.00');
});

it('refuses negative stock unless backorder allowed and resets average when empty', function () {
    $b = $this->branch->id;
    $p = $this->product->id;
    $this->ledger->record($b, $p, 0, T::PURCHASE_IN, 5, '8.00');
    expect(fn () => $this->ledger->record($b, $p, 0, T::SALE_OUT, 6))->toThrow(ValidationException::class);
    expect($this->ledger->onHand($b, $p))->toBe(5)->and(StockMovement::count())->toBe(1);

    $this->ledger->record($b, $p, 0, T::SALE_OUT, 5);
    $this->ledger->record($b, $p, 0, T::PURCHASE_IN, 2, '12.00');           // empty shelf -> avg = new cost
    expect($this->ledger->avgCost($b, $p))->toBe('12.00');

    settings(['allow_backorder' => true]);
    $this->ledger->record($b, $p, 0, T::SALE_OUT, 5);
    expect($this->ledger->onHand($b, $p))->toBe(-3);
});

it('runs purchase, transfer and adjustment flows through the admin', function () {
    actAsEgy();
    $b2 = Branch::query()->create(['name' => ['ar' => 'فرع 2'], 'is_active' => true]);
    $supplier = Supplier::first();
    $item = $this->product->id.'-0';

    // validation + creation received immediately
    $this->postJson("{$this->t}/purchases/validate", [])->assertStatus(422)->assertJsonValidationErrors(['supplier_id', 'items']);
    $this->postJson("{$this->t}/purchases/validate", ['supplier_id' => $supplier->id, 'branch_id' => $this->branch->id, 'ordered_at' => '2026-10-01', 'items' => [['item' => '999-0', 'quantity' => 1, 'unit_cost' => 1]]])->assertJsonValidationErrors(['items.0.item']);
    $this->postJson("{$this->t}/purchases", ['supplier_id' => $supplier->id, 'branch_id' => $this->branch->id, 'ordered_at' => '2026-10-01', 'shipping_cost' => 5, 'items' => [['item' => $item, 'quantity' => 10, 'unit_cost' => 10]]])->assertOk();
    $po = PurchaseOrder::first();
    expect($po->number)->toBe(sprintf('PO-%06d', $po->id))->and((string) $po->total_cost)->toBe('105.00')->and($po->isDraft())->toBeTrue()
        ->and($this->ledger->onHand($this->branch->id, $this->product->id))->toBe(0);
    $this->postJson("{$this->t}/purchases/{$po->id}/receive")->assertOk();
    $this->postJson("{$this->t}/purchases", ['supplier_id' => $supplier->id, 'branch_id' => $this->branch->id, 'ordered_at' => '2026-10-02', 'receive' => 1, 'items' => [['item' => $item, 'quantity' => 10, 'unit_cost' => 20]]])->assertOk();
    expect($this->ledger->onHand($this->branch->id, $this->product->id))->toBe(20)->and($this->ledger->avgCost($this->branch->id, $this->product->id))->toBe('15.00');
    $this->postJson("{$this->t}/purchases/{$po->id}/receive")->assertStatus(422); // locked
    $this->get("{$this->t}/purchases")->assertOk();
    $this->get("{$this->t}/purchases/{$po->id}")->assertOk()->assertSee($po->number);
    $this->get("{$this->t}/purchases/create")->assertOk();
    $this->getJson("{$this->t}/purchases/datatable?draw=1&start=0&length=10")->assertOk()->assertJsonPath('recordsTotal', 2);

    // transfer: draft -> in transit -> received, cost carried
    $this->postJson("{$this->t}/stock-transfers", ['from_branch_id' => $this->branch->id, 'to_branch_id' => $this->branch->id, 'items' => [['item' => $item, 'quantity' => 1]]])->assertJsonValidationErrors(['to_branch_id']);
    $this->postJson("{$this->t}/stock-transfers", ['from_branch_id' => $this->branch->id, 'to_branch_id' => $b2->id, 'items' => [['item' => $item, 'quantity' => 50]]])->assertOk();
    $tr = StockTransfer::first();
    $this->postJson("{$this->t}/stock-transfers/{$tr->id}/send")->assertStatus(422);           // insufficient
    expect($tr->fresh()->status->value)->toBe('draft')->and($this->ledger->onHand($this->branch->id, $this->product->id))->toBe(20);
    $this->putJson("{$this->t}/stock-transfers/{$tr->id}", ['from_branch_id' => $this->branch->id, 'to_branch_id' => $b2->id, 'items' => [['item' => $item, 'quantity' => 8]]])->assertOk();
    $this->postJson("{$this->t}/stock-transfers/{$tr->id}/send")->assertOk();
    expect($this->ledger->onHand($this->branch->id, $this->product->id))->toBe(12)->and($this->ledger->onHand($b2->id, $this->product->id))->toBe(0);
    $this->postJson("{$this->t}/stock-transfers/{$tr->id}/receive")->assertOk();
    expect($this->ledger->onHand($b2->id, $this->product->id))->toBe(8)->and($this->ledger->avgCost($b2->id, $this->product->id))->toBe('15.00')
        ->and($tr->fresh()->status->value)->toBe('received');
    $this->get("{$this->t}/stock-transfers/{$tr->id}")->assertOk();

    // adjustment
    $this->postJson("{$this->t}/stock-adjustments", ['branch_id' => $b2->id, 'type' => 'decrease', 'reason' => 'damaged', 'items' => [['item' => $item, 'quantity' => 3]]])->assertOk();
    $this->postJson("{$this->t}/stock-adjustments", ['branch_id' => $b2->id, 'type' => 'decrease', 'reason' => 'lost', 'items' => [['item' => $item, 'quantity' => 30]]])->assertStatus(422);
    $this->postJson("{$this->t}/stock-adjustments", ['branch_id' => $b2->id, 'type' => 'increase', 'reason' => 'found', 'items' => [['item' => $item, 'quantity' => 5, 'unit_cost' => 25]]])->assertOk();
    // (5*15 + 5*25)/10 = 20
    expect($this->ledger->onHand($b2->id, $this->product->id))->toBe(10)->and($this->ledger->avgCost($b2->id, $this->product->id))->toBe('20.00');
    $this->get("{$this->t}/stock-adjustments")->assertOk();
    $this->get("{$this->t}/stock-adjustments/create")->assertOk();

    // ledger/stock pages
    $this->get("{$this->t}/stock")->assertOk();
    $this->get("{$this->t}/stock/movements")->assertOk();
    $this->getJson("{$this->t}/stock/datatable?draw=1&start=0&length=10")->assertOk()->assertJsonPath('recordsTotal', 2);
    $this->getJson("{$this->t}/stock/movements/datatable?draw=1&start=0&length=50&type=purchase_in")->assertOk()->assertJsonPath('recordsFiltered', 2);
});

it('shows on a city price row what the customer pays, what the carrier takes and what the store absorbs', function () {
    $co = ShippingCompany::create(['name' => ['ar' => 'بوسطة'], 'is_active' => true]);
    $co->rates()->create(['city_id' => City::first()->id, 'price' => 30, 'cost' => 45.5, 'supports_cod' => true]);
    actAsEgy();

    $this->get("{$this->t}/shipping-companies/{$co->id}/edit")->assertOk()
        ->assertSee(__('ops.shipping_customer_pays'))->assertSee(__('ops.shipping_carrier_takes'))
        ->assertSee('data-rate-absorbed>15.50<', false);             // 45.50 - 30
});

it('prices a whole governorate in one row of the shipping form, lets a city row of its own win, and reads the list back the same way', function () {
    actAsEgy();
    $s = ['ar' => 'تجربة', 'en' => 'Testland'];
    [$a, $b, $c] = collect(['أ', 'ب', 'ج'])->map(fn ($n) => City::create(['name' => ['ar' => $n], 'state' => $s, 'is_active' => true]))->all();
    City::create(['name' => ['ar' => 'د'], 'state' => $s, 'is_active' => false]);
    $form = ['name' => ['ar' => 'بوسطة'], 'is_active' => 1];

    $this->postJson("{$this->t}/shipping-companies/validate", $form + ['rates' => [['city_id' => 'state:مفيش', 'price' => 1]]])->assertJsonValidationErrors(['rates.0.city_id']);
    $this->postJson("{$this->t}/shipping-companies", $form + ['rates' => [['city_id' => 'state:تجربة', 'price' => 116, 'cost' => 132.24, 'supports_cod' => 1], ['city_id' => $b->id, 'price' => 130]]])->assertOk();
    $co = ShippingCompany::latest('id')->first();
    expect($co->rates()->pluck('price', 'city_id')->all())->toEqual([$a->id => '116.00', $b->id => '130.00', $c->id => '116.00']);   // none for the inactive city

    // read back: the governorate row, then the city that differs
    expect(array_column(app(ShippingCompanyService::class)->formRows($co), 'price', 'city_id'))->toBe(['state:تجربة' => '116.00', $b->id => '130.00']);
    $this->get("{$this->t}/shipping-companies/{$co->id}/edit")->assertOk()->assertSee('value="state:تجربة" selected', false);

    // a form post that was cut short (its last field never arrived) saves nothing
    $this->put("{$this->t}/shipping-companies/{$co->id}", $form + ['rates' => []], ['Accept' => 'application/json'])->assertJsonValidationErrors(['rates_end']);
    expect($co->rates()->count())->toBe(3);
});

it('calculates the customer price from the carrier cost and the store share', function () {
    actAsEgy();
    $cases = [   // share type, share value, carrier cost, customer price
        ['percent', 40, 100, '60.00'],
        ['percent', 40, 132.24, '79.34'],     // share 52.896 -> 52.90
        ['percent', 30, 1.15, '0.80'],        // share 0.345 -> 0.35 (half up)
        ['percent', 0, 100, '100.00'],
        ['percent', 100, 100, '0.00'],
        ['fixed', 40, 116, '76.00'],
        ['fixed', 150, 100, '0.00'],          // never more than the carrier takes
    ];
    $rows = array_map(fn ($c, $i) => ['city_id' => City::create(['name' => ['ar' => "م$i"], 'is_active' => true])->id,
        'absorb_type' => $c[0], 'absorb_value' => $c[1], 'cost' => $c[2], 'price' => 999], $cases, array_keys($cases));   // a posted price is ignored

    $this->postJson("{$this->t}/shipping-companies", ['name' => ['ar' => 'بوسطة'], 'is_active' => 1, 'rates' => $rows])->assertOk();

    expect(ShippingCompany::latest('id')->first()->rates()->orderBy('id')->pluck('price')->all())->toBe(array_column($cases, 3));
});

it('applies the company share to every row without its own, and recalculates those rows when only the company share changes', function () {
    actAsEgy();
    [$a, $b] = collect(['أ', 'ب'])->map(fn ($n) => City::create(['name' => ['ar' => $n], 'state' => ['ar' => 'تجربة', 'en' => 'Testland'], 'is_active' => true]))->all();
    $form = ['name' => ['ar' => 'بوسطة'], 'is_active' => 1];
    $this->postJson("{$this->t}/shipping-companies", $form + ['absorb_type' => 'percent', 'absorb_value' => 40, 'rates' => [
        ['city_id' => 'state:تجربة', 'cost' => 100, 'min_order' => 250], ['city_id' => $b->id, 'cost' => 100, 'absorb_type' => 'fixed', 'absorb_value' => 10]]])->assertOk();
    $co = ShippingCompany::latest('id')->first();
    $prices = fn () => $co->rates()->pluck('price', 'city_id')->all();
    expect($prices())->toEqual([$a->id => '60.00', $b->id => '90.00'])
        ->and($co->rates()->pluck('min_order', 'city_id')->all())->toEqual([$a->id => '250.00', $b->id => null]);

    // the edit form posts the rows it was given
    $url = "{$this->t}/shipping-companies/{$co->id}";
    $rows = app(ShippingCompanyService::class)->formRows($co);
    $this->putJson($url, $form + ['absorb_type' => 'fixed', 'absorb_value' => 25, 'rates' => $rows])->assertOk();
    expect($prices())->toEqual([$a->id => '75.00', $b->id => '90.00']);
    $this->get("$url/edit")->assertOk()->assertSeeInOrder(['name="absorb_type"', 'value="fixed" selected', 'name="absorb_value"', 'value="25.00"', 'name="rates[0][price]"', 'value="75.00"',
        'name="rates[0][min_order]"', 'value="250.00"', 'name="rates[1][absorb_type]"', 'value="fixed" selected', 'name="rates[1][absorb_value]"', 'value="10.00"'], false);

    // no company share any more: a row without its own takes the typed price again
    $this->putJson($url, $form + ['rates' => $rows])->assertOk();
    expect($prices())->toEqual([$a->id => '60.00', $b->id => '90.00']);
});

it('refuses a store share that is incomplete, above 100% or has no carrier cost to work from', function () {
    actAsEgy();
    $check = fn (array $company, array $row) => $this->postJson("{$this->t}/shipping-companies/validate", $company + ['name' => ['ar' => 'بوسطة'], 'rates' => [$row + ['city_id' => City::first()->id]]]);

    $check(['absorb_type' => 'percent'], ['cost' => 100])->assertJsonValidationErrors(['absorb_value']);
    $check(['absorb_value' => 40], ['cost' => 100, 'price' => 60])->assertJsonValidationErrors(['absorb_type']);
    $check(['absorb_type' => 'half', 'absorb_value' => 40], ['cost' => 100])->assertJsonValidationErrors(['absorb_type']);
    $check(['absorb_type' => 'percent', 'absorb_value' => 100.5], ['cost' => 100])->assertJsonValidationErrors(['absorb_value' => __('orders.flash.percent_max')]);
    $check(['absorb_type' => 'percent', 'absorb_value' => 40], ['price' => 60])->assertJsonValidationErrors(['rates.0.cost' => __('ops.absorb_needs_cost')]);

    $check([], ['cost' => 100, 'absorb_type' => 'fixed'])->assertJsonValidationErrors(['rates.0.absorb_value']);
    $check([], ['cost' => 100, 'price' => 60, 'absorb_value' => 10])->assertJsonValidationErrors(['rates.0.absorb_type']);
    $check([], ['cost' => 100, 'absorb_type' => 'percent', 'absorb_value' => 101])->assertJsonValidationErrors(['rates.0.absorb_value' => __('orders.flash.percent_max')]);
    $check([], ['absorb_type' => 'fixed', 'absorb_value' => 10])->assertJsonValidationErrors(['rates.0.cost' => __('ops.absorb_needs_cost')]);

    $check([], ['cost' => 100])->assertJsonValidationErrors(['rates.0.price']);                              // no share: the price is typed, as before
    $check(['absorb_type' => 'fixed', 'absorb_value' => 150], ['cost' => 100])->assertOk();                  // a fixed amount has no 100 limit, and the price is not needed
});

it('manages cities, branches, suppliers, shipping prices, expenses and banners', function () {
    actAsEgy();
    $this->postJson("{$this->t}/cities/validate", [])->assertJsonValidationErrors(['name.ar']);
    $governorate = Governorate::create(['name' => ['ar' => 'أسوان', 'en' => 'Aswan'], 'is_active' => true]);
    $this->postJson("{$this->t}/cities", ['name' => ['ar' => 'أسوان', 'en' => 'Aswan'], 'is_active' => 1])->assertOk();
    $city = City::where('name->en', 'Aswan')->first();
    expect($city->state)->toBeNull();   // the governorate is optional
    $this->putJson("{$this->t}/cities/{$city->id}", ['name' => ['ar' => 'إدفو', 'en' => 'Edfu'], 'governorate_id' => $governorate->id, 'is_active' => 1])->assertOk();
    expect($city->refresh()->label)->toBe('أسوان - إدفو');
    $this->getJson("{$this->t}/cities/datatable?draw=1&start=0&length=10")->assertOk()->assertJsonFragment(['state_label' => 'أسوان']);
    $this->get("{$this->t}/cities")->assertOk();
    $this->get("{$this->t}/cities/create")->assertOk();
    $this->get("{$this->t}/cities/{$city->id}/edit")->assertOk();

    // shipping company with per-city price list (+ duplicate city rejected)
    $dup = ['name' => ['ar' => 'ش'], 'rates' => [['city_id' => $city->id, 'price' => 30], ['city_id' => $city->id, 'price' => 31]]];
    $this->postJson("{$this->t}/shipping-companies/validate", $dup)->assertJsonValidationErrors(['rates.0.city_id']);
    $this->postJson("{$this->t}/shipping-companies", ['name' => ['ar' => 'بوسطة'], 'is_active' => 1, 'rates' => [['city_id' => $city->id, 'price' => 30, 'cost' => 22, 'free_over' => 500, 'eta_min_days' => 2, 'eta_max_days' => 4, 'supports_cod' => 1]]])->assertOk();
    $co = ShippingCompany::latest('id')->first();
    expect($co->rates)->toHaveCount(1)->and((string) $co->rates[0]->free_over)->toBe('500.00')->and($co->rates[0]->etaLabel())->toBe('2-4');
    $this->get("{$this->t}/shipping-companies/{$co->id}/edit")->assertOk();
    $this->putJson("{$this->t}/shipping-companies/{$co->id}", ['name' => ['ar' => 'بوسطة'], 'rates' => []])->assertOk();
    expect($co->rates()->count())->toBe(0);
    // city still referenced -> cannot delete
    $this->postJson("{$this->t}/shipping-companies/{$co->id}", ['_method' => 'PUT', 'name' => ['ar' => 'بوسطة'], 'rates' => [['city_id' => $city->id, 'price' => 1]]])->assertOk();
    $this->deleteJson("{$this->t}/cities/{$city->id}")->assertStatus(422);
    $this->getJson("{$this->t}/shipping-companies/datatable?draw=1&start=0&length=10")->assertOk()->assertJsonPath('recordsTotal', 2);

    // branches: single default
    $this->postJson("{$this->t}/branches", ['name' => ['ar' => 'فرع جديد'], 'city_id' => $city->id, 'is_default' => 1, 'is_active' => 1])->assertOk();
    expect(Branch::where('is_default', true)->count())->toBe(1)->and(Branch::where('is_default', true)->first()->name)->toBe('فرع جديد');
    $this->deleteJson("{$this->t}/branches/".Branch::where('is_default', true)->first()->id)->assertStatus(422);
    $this->get("{$this->t}/branches/create")->assertOk();

    $this->postJson("{$this->t}/suppliers", ['name' => 'Acme', 'email' => 'bad'])->assertJsonValidationErrors(['email']);
    $this->postJson("{$this->t}/suppliers", ['name' => 'Acme', 'email' => 'a@acme.test'])->assertOk();

    // expenses
    $this->postJson("{$this->t}/expense-categories", ['name' => ['ar' => 'صيانة']])->assertOk();
    $cat = ExpenseCategory::where('name->ar', 'صيانة')->first();
    $this->post("{$this->t}/expenses", ['expense_category_id' => $cat->id, 'amount' => '150.50', 'expense_date' => '2026-10-05', 'attachment' => UploadedFile::fake()->create('r.pdf', 20, 'application/pdf')], ['Accept' => 'application/json'])->assertOk();
    $exp = Expense::first();
    expect((string) $exp->amount)->toBe('150.50');
    Storage::disk('private')->assertExists($exp->attachment);
    $this->deleteJson("{$this->t}/expense-categories/{$cat->id}")->assertStatus(422);
    $this->get("{$this->t}/expenses/{$exp->id}/edit")->assertOk();
    $this->deleteJson("{$this->t}/expenses/{$exp->id}")->assertOk();
    Storage::disk('private')->assertMissing($exp->attachment);

    // banners: per-locale image + schedule validation
    $this->postJson("{$this->t}/banners/validate", ['placement' => 'home_hero'])->assertJsonValidationErrors(['images']);
    $this->post("{$this->t}/banners", ['placement' => 'home_hero', 'title' => ['ar' => 'عرض'], 'images' => ['ar' => UploadedFile::fake()->image('b.jpg', 800, 300)], 'starts_at' => '2026-10-02 10:00', 'ends_at' => '2026-10-01 10:00'], ['Accept' => 'application/json'])->assertJsonValidationErrors(['ends_at']);
    $this->post("{$this->t}/banners", ['placement' => 'home_hero', 'title' => ['ar' => 'عرض'], 'images' => ['ar' => UploadedFile::fake()->image('b.jpg', 800, 300)], 'is_active' => 1], ['Accept' => 'application/json'])->assertOk();
    $banner = Banner::first();
    Storage::disk('media')->assertExists($banner->images['ar']);
    expect(Banner::live()->count())->toBe(1)->and($banner->imageUrl('ar'))->not->toBeNull();
    $this->get("{$this->t}/banners/{$banner->id}/edit")->assertOk();
    $this->get("{$this->t}/banners")->assertOk();

});

it('stores payment gateway credentials encrypted and routes webhooks through the factory', function () {
    actAsEgy();
    $this->postJson("{$this->t}/payment-methods/validate", ['type' => 'online', 'provider' => 'paymob', 'name' => ['ar' => 'x'], 'fee_percent' => 2, 'fee_fixed' => 1, 'fee_bearer' => 'customer'])
        ->assertJsonValidationErrors(['credentials.api_key', 'credentials.hmac_secret']);
    $this->postJson("{$this->t}/payment-methods/validate", ['type' => 'wallet', 'provider' => 'stripe', 'name' => ['ar' => 'x'], 'fee_percent' => 0, 'fee_fixed' => 0, 'fee_bearer' => 'merchant'])
        ->assertJsonValidationErrors(['provider', 'account_number']);

    $payload = ['type' => 'online', 'provider' => 'paymob', 'name' => ['ar' => 'بطاقة'], 'fee_percent' => '2.5', 'fee_fixed' => '1', 'fee_bearer' => 'customer', 'is_active' => 1, 'is_sandbox' => 1,
        'credentials' => ['api_key' => 'KEY-123', 'integration_id' => '77', 'iframe_id' => '5', 'hmac_secret' => 'topsecret']];
    $this->postJson("{$this->t}/payment-methods", $payload)->assertOk();
    $pm = PaymentMethod::where('provider', 'paymob')->latest('id')->first();
    expect($pm->credentials['api_key'])->toBe('KEY-123');
    $raw = DB::table('payment_methods')->where('id', $pm->id)->value('credentials');
    expect($raw)->not->toContain('KEY-123')->and($raw)->not->toContain('topsecret');

    // blank secret on edit keeps stored value
    $this->putJson("{$this->t}/payment-methods/{$pm->id}", ['credentials' => ['api_key' => '', 'integration_id' => '88', 'iframe_id' => '5', 'hmac_secret' => ''], 'fee_percent' => '3'] + $payload)->assertOk();
    $pm->refresh();
    expect($pm->credentials['hmac_secret'])->toBe('topsecret')->and($pm->credentials['integration_id'])->toBe('88')->and((string) $pm->fee_percent)->toBe('3.000');
    $this->get("{$this->t}/payment-methods/{$pm->id}/edit")->assertOk()->assertDontSee('topsecret');

    // fee math (CALCULATIONS.md step 4): 260 * 2.5% + 1 = 7.50
    $pm->forceFill(['fee_percent' => '2.5', 'fee_fixed' => '1'])->save();
    expect($pm->feeFor('260'))->toBe('7.50');

    // factory + webhook signature
    expect(app(PaymentGatewayFactory::class)->make($pm)->key())->toBe('paymob');
    expect(fn () => app(PaymentGatewayFactory::class)->make(PaymentMethod::where('provider', PaymentProvider::COD)->first()))->toThrow(InvalidArgumentException::class);
    $obj = ['id' => 991, 'amount_cents' => 10000, 'currency' => 'EGP', 'success' => true, 'pending' => false, 'order' => ['id' => 5, 'merchant_order_id' => 'ORD-UNKNOWN']];
    $body = json_encode(['type' => 'TRANSACTION', 'obj' => $obj]);
    $url = "/webhooks/payments/{$pm->id}";
    $this->call('POST', $url.'?hmac=bad', [], [], [], ['CONTENT_TYPE' => 'application/json'], $body)->assertStatus(400);
    $good = PaymobGateway::hmac($obj, 'topsecret');
    $this->call('POST', $url.'?hmac='.$good, [], [], [], ['CONTENT_TYPE' => 'application/json'], $body)->assertOk()->assertJson(['ignored' => true]); // unknown order: acked, nothing settled

    $this->get("{$this->t}/payment-methods")->assertOk();
    $this->get("{$this->t}/payment-methods/create")->assertOk();
    $this->deleteJson("{$this->t}/payment-methods/{$pm->id}")->assertOk();
});

it('lists received purchase costs and their quantity-weighted average on the product edit page', function () {
    actAsEgy();
    $supplier = Supplier::first();
    $item = $this->product->id.'-0';
    $po = fn (int $qty, float $cost, bool $receive) => $this->postJson("{$this->t}/purchases", ['supplier_id' => $supplier->id, 'branch_id' => $this->branch->id, 'ordered_at' => '2026-10-01', 'receive' => $receive ? 1 : 0, 'items' => [['item' => $item, 'quantity' => $qty, 'unit_cost' => $cost]]])->assertOk();
    $po(10, 10, true);
    $po(30, 20, true);
    $po(5, 99, false); // draft: not a real purchase yet

    $h = app(PurchaseService::class)->costHistory($this->product->id);
    expect($h['items'])->toHaveCount(2)->and($h['quantity'])->toBe(40)->and($h['total'])->toBe('700.00')->and($h['average'])->toBe('17.50');

    $this->get("{$this->t}/products/{$this->product->id}/edit")->assertOk()
        ->assertSee(__('admin.cost_history.title'))->assertSee('17.50')->assertDontSee('99.00');
});

it('fills a purchase order from the image picker with invoice details, a new selling price and quick-added supplier', function () {
    actAsEgy();
    $supplier = Supplier::first();
    $item = $this->product->id.'-0';
    $other = listProduct(Product::create(['type' => 'simple', 'name' => ['ar' => 'صابون'], 'slug' => 'p2', 'sku' => 'SOAP-9', 'barcode' => '2000000000015']), ['price' => 50, 'cost' => 20, 'is_active' => true]);
    $this->ledger->record($this->branch->id, $other->id, 0, T::PURCHASE_IN, 40, '20.00');

    // photos: the thumbnail for the card, the original for the enlarge pop-up
    $other->images()->create(['path' => 'catalog/products/a.webp', 'thumb_path' => 'catalog/products/a_thumb.webp']);
    $this->getJson("{$this->t}/purchases/picker?q=SOAP")->assertJsonPath('data.0.items.0.image', media_url('catalog/products/a_thumb.webp'))->assertJsonPath('data.0.items.0.image_full', media_url('catalog/products/a.webp'));

    // picker: every stockable product with its pickable item, and the filters
    $this->getJson("{$this->t}/purchases/picker")->assertOk()->assertJsonPath('total', 2)->assertJsonPath('data.0.items.0.key', $other->id.'-0')->assertJsonPath('data.0.items.0.price', '50.00')->assertJsonPath('data.0.stock', 'in');
    $this->getJson("{$this->t}/purchases/picker?q=SOAP")->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $other->id);
    $this->getJson("{$this->t}/purchases/picker?stock=out")->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $this->product->id);
    $this->getJson("{$this->t}/purchases/picker?supplier_id={$supplier->id}")->assertJsonPath('total', 0);

    $body = ['supplier_id' => $supplier->id, 'branch_id' => $this->branch->id, 'ordered_at' => '2026-10-01', 'supplier_invoice_number' => 'INV-77', 'supplier_invoice_date' => '2026-09-30',
        'invoice_file' => UploadedFile::fake()->image('invoice.jpg'), 'items' => [['item' => $item, 'quantity' => 3, 'unit_cost' => 10, 'price' => 130]]];
    $this->post("{$this->t}/purchases", $body, ['Accept' => 'application/json'])->assertOk();
    $po = PurchaseOrder::latest('id')->first();
    expect($po->supplier_invoice_number)->toBe('INV-77')->and($po->supplier_invoice_date->toDateString())->toBe('2026-09-30')
        ->and($this->product->fresh()->price)->toBe('130.00');
    Storage::disk(config('media.private_disk'))->assertExists($po->invoice_file);
    $this->getJson("{$this->t}/purchases/picker?supplier_id={$supplier->id}")->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $this->product->id);
    $this->get("{$this->t}/purchases/{$po->id}")->assertOk()->assertSee('INV-77');
    $this->get("{$this->t}/purchases/{$po->id}/edit")->assertOk()->assertSee('INV-77')->assertSee('data-po-picker', false);

    // a selling price at or below the running sale price is refused, and nothing is saved
    $this->product->update(['sale_price' => 120]);
    $this->postJson("{$this->t}/purchases", ['items' => [['item' => $item, 'quantity' => 1, 'unit_cost' => 10, 'price' => 110]]] + $body)->assertStatus(422)->assertJsonValidationErrors(['items']);
    expect($this->product->fresh()->price)->toBe('130.00')->and(PurchaseOrder::count())->toBe(1);

    // removing the invoice file on edit deletes it
    $file = $po->invoice_file;
    $this->putJson("{$this->t}/purchases/{$po->id}", ['remove_invoice_file' => 1, 'items' => [['item' => $item, 'quantity' => 3, 'unit_cost' => 10]]] + array_diff_key($body, ['invoice_file' => 1]))->assertOk();
    expect($po->fresh()->invoice_file)->toBeNull();
    Storage::disk(config('media.private_disk'))->assertMissing($file);

    // expenses list: the sum is the order's extra cost (other_cost), kept as a breakdown; an empty list clears it
    $this->putJson("{$this->t}/purchases/{$po->id}", ['expenses_list' => 1, 'expenses' => [['label' => 'Shipping', 'amount' => 12.5], ['label' => 'Customs', 'amount' => 7.5]],
        'items' => [['item' => $item, 'quantity' => 3, 'unit_cost' => 10]]] + array_diff_key($body, ['invoice_file' => 1]))->assertOk();
    expect($po->fresh()->only(['shipping_cost', 'other_cost', 'total_cost']))->toBe(['shipping_cost' => '0.00', 'other_cost' => '20.00', 'total_cost' => '50.00'])
        ->and($po->fresh()->expenses)->toBe([['label' => 'Shipping', 'amount' => '12.50'], ['label' => 'Customs', 'amount' => '7.50']]);
    $this->get("{$this->t}/purchases/{$po->id}")->assertOk()->assertSee('Customs');
    $this->get("{$this->t}/purchases/{$po->id}/edit")->assertOk()->assertSee('Customs');
    $this->postJson("{$this->t}/purchases/validate/{$po->id}", ['expenses_list' => 1, 'expenses' => [['label' => '', 'amount' => -1]]] + $body)->assertJsonValidationErrors(['expenses.0.label', 'expenses.0.amount']);
    $this->putJson("{$this->t}/purchases/{$po->id}", ['expenses_list' => 1, 'items' => [['item' => $item, 'quantity' => 3, 'unit_cost' => 10]]] + array_diff_key($body, ['invoice_file' => 1]))->assertOk();
    expect($po->fresh()->total_cost)->toBe('30.00')->and($po->fresh()->expenses)->toBe([]);

    // quick-add modals: the saved supplier comes back with its id and name
    $this->postJson("{$this->t}/suppliers", ['name' => 'Quick supplier', 'is_active' => 1])->assertOk()->assertJsonPath('data.name', 'Quick supplier')->assertJsonPath('data.id', Supplier::latest('id')->value('id'));
});
