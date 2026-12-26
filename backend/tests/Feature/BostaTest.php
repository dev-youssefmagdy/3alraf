<?php

use App\DTOs\Orders\CheckoutData;
use App\Enums\BostaStatus;
use App\Enums\OrderStatus;
use App\Enums\StockMovementType;
use App\Events\OrderStatusChanged;
use App\Listeners\SendConfirmedOrderToBosta;
use App\Models\Admin;
use App\Models\BostaShipment;
use App\Models\Branch;
use App\Models\City;
use App\Models\Customer;
use App\Models\Order;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Setting;
use App\Models\ShippingCompany;
use App\Services\Bosta\BostaAreas;
use App\Services\Bosta\BostaSettings;
use App\Services\Orders\OrderPlacementService;
use App\Services\Orders\OrderStatusService;
use App\Services\Stock\StockLedger;
use Database\Seeders\FoundationSeeder;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Spatie\Activitylog\Models\Activity;

const BOSTA_KEY = 'bosta-test-key-123';
const BOSTA_CREATE = 'https://app.bosta.co/api/v2/deliveries?apiVersion=1';
const BOSTA_SEARCH = 'https://app.bosta.co/api/v2/deliveries/search';
const MAADI = 'u4U-TSA_cG';   // Bosta's district المعادي in tests/Fixtures/bosta-districts.json (a trimmed copy of Bosta's public list)

beforeEach(function () {
    $this->seed(FoundationSeeder::class);
    Storage::fake('media');
    Storage::fake('private');
    Http::preventStrayRequests();
    codUpfront(false);
    BostaSettings::save(['api_key' => BOSTA_KEY, 'shipping_company_id' => ShippingCompany::first()->id]);

    /** Bosta with its real list of areas; $answers adds or replaces endpoints. */
    $this->bosta = fn (array $answers = []) => Http::fake($answers + [
        'https://app.bosta.co/api/v2/cities/getAllDistricts*' => Http::response(file_get_contents(base_path('tests/Fixtures/bosta-districts.json'))),
        BOSTA_CREATE => Http::response(['success' => true, 'message' => 'Done', 'data' => ['_id' => 'bosta-1', 'trackingNumber' => '5108002', 'state' => ['code' => 10, 'value' => 'Pickup requested']]]),
    ]);
    $this->created = fn () => Http::recorded(fn (Request $r) => $r->url() === BOSTA_CREATE)->map(fn (array $pair) => $pair[0])->values();

    $this->city = City::first();
    $this->city->update(['name' => ['ar' => 'المعادي', 'en' => 'Maadi'], 'state' => ['ar' => 'القاهرة', 'en' => 'Cairo']]);
    $product = Product::create(['type' => 'simple', 'name' => ['ar' => 'منتج'], 'slug' => 'p1', 'sku' => 'P1', 'barcode' => '2000000000008']);
    listProduct($product, ['price' => 100, 'cost' => 60, 'is_active' => true]);
    app(StockLedger::class)->record(Branch::first()->id, $product->id, 0, StockMovementType::PURCHASE_IN, 10, '60.00');
    /** An order of the linked company: 2 pieces, 200 + 40 delivery = 240 to collect. */
    $this->pending = fn (): Order => app(OrderPlacementService::class)->place(new CheckoutData(name: 'علي حسن عمر', phone: '01001234567', cityId: $this->city->id, address: 'شارع 9 عمارة 12',
        notes: 'اتصل قبل الوصول', shippingCompanyId: ShippingCompany::first()->id, paymentMethodId: PaymentMethod::where('type', 'cod')->first()->id, phoneCode: '+20'),
        [['product_id' => $product->id, 'variant_id' => 0, 'qty' => 2]])['order'];
    $this->confirmed = fn (): Order => app(OrderStatusService::class)->change(($this->pending)(), OrderStatus::CONFIRMED);

    $this->owner = Admin::query()->where('email', 'owner@egy.test')->first();
    $this->approve = fn (Order $order, array $form = []) => $this->actingAs($this->owner, 'admin')
        ->postJson(route('admin.orders.bosta.store', $order->id), $form + ['district_id' => MAADI, 'size' => 'MEDIUM']);
    /** The tick "I checked Bosta", about the try the page shows now. */
    $this->tick = fn (Order $order): array => ['checked' => BostaShipment::query()->firstWhere('order_id', $order->id)->sent_at->timestamp];
    $this->orderPage = fn (Order $order) => $this->actingAs($this->owner, 'admin')->get(route('admin.orders.show', $order->id))->assertOk();
});

describe('approval', function () {
    it('shows everything that will be sent, with the best district chosen', function () {
        ($this->bosta)();

        ($this->orderPage)(($this->confirmed)())->assertSee(__('bosta.send'))
            ->assertSeeInOrder(['علي حسن عمر', '01001234567', 'المعادي - شارع 9 عمارة 12', 'القاهره', '240.00', __('bosta.pieces'), '2'])
            ->assertSee('<option value="'.MAADI.'" selected', false)->assertSee('اتصل قبل الوصول');
        expect(($this->created)())->toBeEmpty();
    });

    it('sends the order to Bosta once, with the data of the order', function () {
        ($this->bosta)();
        $order = ($this->confirmed)();

        $answer = ($this->approve)($order, ['size' => 'LARGE', 'courier_note' => 'الدور الثالث'])->assertOk()->assertJsonPath('data.status', 'sent');

        expect($answer->json('redirect'))->toStartWith(route('admin.orders.show', $order->id).'?t=')->toEndWith('#bosta-card');   // a new address, so the browser loads the page again

        expect(($this->created)())->toHaveCount(1);
        $request = ($this->created)()[0];
        expect($request->hasHeader('Authorization', BOSTA_KEY))->toBeTrue()
            ->and($request->data())->toEqual([
                'type' => 10, 'cod' => 240, 'specs' => ['packageType' => 'Parcel', 'size' => 'LARGE', 'packageDetails' => ['itemsCount' => 2]],
                'receiver' => ['firstName' => 'علي', 'lastName' => 'حسن عمر', 'phone' => '01001234567'],
                'dropOffAddress' => ['city' => 'Cairo', 'districtId' => MAADI, 'firstLine' => 'المعادي - شارع 9 عمارة 12'],
                'businessReference' => $order->number, 'uniqueBusinessReference' => $order->number, 'notes' => 'الدور الثالث',
                'webhookUrl' => route('webhooks.bosta'), 'webhookCustomHeaders' => ['X-Bosta-Secret' => BostaSettings::get('webhook_secret')],
            ]);
        $this->assertDatabaseHas('bosta_shipments', ['order_id' => $order->id, 'status' => 'sent', 'bosta_id' => 'bosta-1', 'tracking_number' => '5108002', 'state' => 10,
            'cod_amount' => '240.00', 'size' => 'LARGE', 'city' => 'القاهره', 'district' => 'المعادي - المعادي', 'approved_by' => $this->owner->id, 'automatic' => false]);
        ($this->orderPage)($order)->assertSee('https://bosta.co/ar-eg/tracking-shipments?shipment-number=5108002')->assertSee('id="bosta-card"', false)
            ->assertSee(__('bosta.states.10'))->assertSee(__('bosta.pickup_there'))->assertSee($this->owner->name)->assertDontSee(__('bosta.send'));
    });

    it('collects nothing from a customer who already paid', function () {
        ($this->bosta)();
        $order = ($this->confirmed)();
        $order->update(['cod_amount' => 0, 'paid_amount' => $order->total]);

        ($this->orderPage)($order)->assertDontSee(__('bosta.unpaid'));
        ($this->approve)($order)->assertOk();

        expect(($this->created)()[0]->data()['cod'])->toEqual(0);
    });

    it('warns when nobody paid and Bosta will collect nothing, without blocking', function () {
        ($this->bosta)();
        $order = ($this->confirmed)();
        ($this->orderPage)($order)->assertDontSee(__('bosta.unpaid'));
        $order->update(['cod_amount' => 0]);

        ($this->orderPage)($order)->assertSee(__('bosta.unpaid'));
        ($this->approve)($order)->assertOk()->assertJsonPath('data.status', 'sent');
    });

    it('warns about a city Bosta does not deliver to, and chooses no other place for it', function () {
        ($this->bosta)();
        $this->city->update(['name' => ['ar' => 'سيوة'], 'state' => ['ar' => 'مطروح']]);
        $order = ($this->confirmed)();
        $order->update(['address' => 'شارع المحطة بجوار البنك']);   // "شارع المحطه" is a district of another town there

        ($this->orderPage)($order)->assertSee(__('bosta.district_closed', ['city' => $this->city->label]))->assertSee('value="LRXLVYhFK-"', false)->assertDontSee('value="LRXLVYhFK-" selected', false);
    });

    it('lets an admin who works in English search the English names too', function () {
        ($this->bosta)();
        $order = ($this->confirmed)();

        ($this->orderPage)($order)->assertDontSee('ElMaadi - ElMaadi');
        $this->withSession(['admin_locale' => 'en']);
        ($this->orderPage)($order)->assertSee('المعادي - المعادي (ElMaadi - ElMaadi)');
    });

    it('sends a bulky parcel by its type, without a normal size', function () {
        ($this->bosta)();

        ($this->approve)(($this->confirmed)(), ['size' => 'Light Bulky'])->assertOk();

        expect(($this->created)()[0]->data()['specs'])->toEqual(['packageType' => 'Light Bulky', 'packageDetails' => ['itemsCount' => 2]]);
    });

    it('does not create a second delivery on a second click', function () {
        ($this->bosta)();
        $order = ($this->confirmed)();
        ($this->approve)($order)->assertOk();

        ($this->approve)($order)->assertUnprocessable()->assertJsonValidationErrors(['bosta' => __('bosta.errors.already')]);

        expect(($this->created)())->toHaveCount(1);
    });

    it('lets only one of two requests at the same moment send', function (bool $repeat) {
        ($this->bosta)();
        $order = ($this->confirmed)();
        $row = ['order_id' => $order->id, 'cod_amount' => 240, 'size' => 'MEDIUM', 'city' => 'x', 'district' => 'x'];
        // the other request claims the order between our read and our write
        if ($repeat) {
            DB::table('bosta_shipments')->insert($row + ['status' => 'failed', 'sent_at' => now()->subDay()]);
            BostaShipment::retrieved(fn () => DB::table('bosta_shipments')->update(['status' => 'sending', 'sent_at' => now()]));
        } else {
            BostaShipment::creating(fn () => DB::table('bosta_shipments')->insert($row + ['status' => 'sending', 'sent_at' => now()]));
        }

        ($this->approve)($order)->assertUnprocessable()->assertJsonValidationErrors(['bosta' => __('bosta.errors.already')]);

        expect(($this->created)())->toBeEmpty();
    })->with(['first send' => false, 'repeat after a refusal' => true]);

    it('sends nothing when the order cannot go to Bosta, and says why', function (string $reason, Closure $change) {
        ($this->bosta)();
        $order = $reason === 'not_confirmed' ? ($this->pending)() : ($this->confirmed)();
        $change->call($this, $order);

        ($this->approve)($order)->assertUnprocessable()->assertJsonValidationErrors(['bosta' => __('bosta.blocked.'.$reason)]);
        expect(($this->created)())->toBeEmpty()->and(BostaShipment::count())->toBe(0);
        if ($reason !== 'other_company') {
            ($this->orderPage)($order)->assertSee(__('bosta.blocked.'.$reason))->assertDontSee('id="bosta-send"', false);
        }
    })->with([
        'no key' => ['no_key', fn () => BostaSettings::save(['api_key' => ''])],
        'order not confirmed' => ['not_confirmed', fn () => null],
        'another shipping company' => ['other_company', fn (Order $o) => $o->update(['shipping_company_id' => ShippingCompany::create(['name' => ['ar' => 'أخرى'], 'is_active' => true])->id])],
        'sale at the counter' => ['counter_sale', fn (Order $o) => $o->update(['counter_sale' => true])],
        'short address' => ['address', fn (Order $o) => $o->update(['address' => 'ش 9  '])],
        'landline' => ['phone', fn (Order $o) => $o->update(['customer_phone' => '0223456789'])],
        'number of another country' => ['phone', fn (Order $o) => $o->update(['phone_country_code' => '+44'])],
        'too much cash' => ['cod', fn (Order $o) => $o->update(['cod_amount' => '30000.01'])],
        'unknown governorate' => ['city', fn () => $this->city->update(['state' => ['ar' => 'مكان آخر']])],
        'governorate Bosta does not serve' => ['city_closed', fn () => $this->city->update(['state' => ['ar' => 'شمال سيناء']])],
    ]);

    it('sends nothing while the list of areas cannot be read', function () {
        ($this->bosta)(['https://app.bosta.co/api/v2/cities/getAllDistricts*' => Http::failedConnection()]);
        $order = ($this->confirmed)();

        ($this->approve)($order)->assertUnprocessable()->assertJsonValidationErrors(['bosta' => __('bosta.blocked.no_list')]);
        ($this->orderPage)($order)->assertSee(__('bosta.blocked.no_list'));

        expect(($this->created)())->toBeEmpty();
    });

    it('accepts only a district Bosta delivers to in that governorate', function (string $district) {
        ($this->bosta)();

        ($this->approve)(($this->confirmed)(), ['district_id' => $district])->assertUnprocessable()->assertJsonValidationErrors('district_id');

        expect(($this->created)())->toBeEmpty();
    })->with(['another governorate' => 'GR9gktcF5n', 'closed district' => 'EUotG4coqE', 'made up' => 'nope', 'none' => '']);

    it('needs the permission to edit orders', function () {
        ($this->bosta)();
        $order = ($this->confirmed)();
        $clerk = Admin::query()->create(['name' => 'Clerk', 'email' => 'clerk@egy.test', 'password' => 'secret-123', 'is_active' => true]);
        $clerk->givePermissionTo('orders.view');

        $this->actingAs($clerk, 'admin')->postJson(route('admin.orders.bosta.store', $order->id), ['district_id' => MAADI, 'size' => 'MEDIUM'])->assertForbidden();
        $this->get(route('admin.orders.show', $order->id))->assertOk()->assertSee(__('bosta.card'))->assertSee(__('bosta.not_sent_yet'))->assertDontSee(__('bosta.send'));

        expect(($this->created)())->toBeEmpty();
    });

    it('has no Bosta card on an order of another company', function () {
        BostaSettings::save(['shipping_company_id' => 0]);

        ($this->orderPage)(($this->confirmed)())->assertDontSee(__('bosta.card'));
    });
});

describe('answers of Bosta', function () {
    it('shows a refusal and lets the admin correct it and send again', function () {
        ($this->bosta)([BOSTA_CREATE => Http::sequence()
            ->push(['success' => false, 'message' => 'District Not Found', 'errorCode' => 3003, 'data' => null], 400)
            ->push(['success' => true, 'data' => ['_id' => 'bosta-1', 'trackingNumber' => '5108002', 'state' => ['code' => 10]]])]);
        $order = ($this->confirmed)();

        ($this->approve)($order)->assertOk()->assertJsonPath('data.status', 'failed');
        ($this->orderPage)($order)->assertSee('District Not Found')->assertSee(__('bosta.resend'));
        ($this->approve)($order, ['size' => 'SMALL'])->assertOk()->assertJsonPath('data.status', 'sent');

        expect(($this->created)())->toHaveCount(2);
        $this->assertDatabaseHas('bosta_shipments', ['order_id' => $order->id, 'status' => 'sent', 'size' => 'SMALL', 'last_error' => null]);
    });

    it('names the key when Bosta refuses the key and not the order', function (int $status) {
        ($this->bosta)([BOSTA_CREATE => Http::response(['success' => false, 'message' => 'User is not authorized! '.str_repeat('x', 500)], $status)]);
        $order = ($this->confirmed)();

        ($this->approve)($order)->assertOk()->assertJsonPath('data.status', 'failed');

        ($this->orderPage)($order)->assertSee(__('bosta.errors.key').' User is not authorized!');
    })->with([401, 403]);

    it('never sends again by itself after an unclear answer', function (Closure $answer) {
        ($this->bosta)([BOSTA_CREATE => $answer()]);
        $order = ($this->confirmed)();

        ($this->approve)($order)->assertOk()->assertJsonPath('data.status', 'unknown');
        ($this->orderPage)($order)->assertSee(__('bosta.unknown_title'))
            ->assertSeeInOrder([__('bosta.confirm_note'), 'name="checked" value="'.($this->tick)($order)['checked'].'"', __('bosta.checked', ['number' => $order->number]), __('bosta.name')], false);
        ($this->approve)($order)->assertUnprocessable()->assertJsonValidationErrors(['checked' => __('bosta.errors.check_first')]);

        expect(($this->created)()->count())->toBeLessThanOrEqual(1);
        Http::assertNotSent(fn (Request $r) => $r->url() === BOSTA_SEARCH);
    })->with([
        'timeout' => [fn () => Http::failedConnection()],
        'server error' => [fn () => Http::response(['success' => false, 'message' => 'Internal Server Error', 'errorCode' => 1000], 500)],
        'no tracking number' => [fn () => Http::response(['success' => true, 'data' => []])],
    ]);

    it('takes over the delivery Bosta already has instead of creating a second one, and keeps who sent it and when', function () {
        ($this->bosta)([BOSTA_CREATE => Http::response(null, 504), BOSTA_SEARCH => fn (Request $r) => Http::response(['success' => true, 'data' => ['deliveries' => [
            ['_id' => 'bosta-9', 'trackingNumber' => 7700, 'businessReference' => $r['businessReference'], 'state' => ['code' => 21]]]]])]);
        BostaSettings::save(['auto' => true]);
        $order = ($this->confirmed)();   // sent by the job, without a clear answer
        $first = BostaShipment::first();
        $this->travel(2)->days();

        ($this->approve)($order, ['size' => 'LARGE'] + ($this->tick)($order))->assertOk()->assertJsonPath('data.status', 'sent');

        expect(($this->created)())->toHaveCount(1);
        $this->assertDatabaseHas('bosta_shipments', ['order_id' => $order->id, 'bosta_id' => 'bosta-9', 'tracking_number' => '7700', 'state' => 21, 'size' => 'MEDIUM',
            'automatic' => true, 'approved_by' => null, 'sent_at' => $first->sent_at]);
    });

    it('sends again after the admin checked and Bosta has nothing under the order number', function () {
        ($this->bosta)([BOSTA_CREATE => Http::sequence()->push(null, 504)->push(['success' => true, 'data' => ['_id' => 'bosta-1', 'trackingNumber' => '5108002', 'state' => ['code' => 10]]]),
            BOSTA_SEARCH => Http::response(['success' => true, 'data' => ['deliveries' => []]])]);
        $order = ($this->confirmed)();
        ($this->approve)($order);

        ($this->approve)($order, ($this->tick)($order))->assertOk()->assertJsonPath('data.status', 'sent');

        expect(($this->created)())->toHaveCount(2);
    });

    it('does not accept a tick about an earlier try', function () {
        ($this->bosta)([BOSTA_CREATE => Http::response(null, 504), BOSTA_SEARCH => Http::response(['success' => true, 'data' => ['deliveries' => []]])]);
        $order = ($this->confirmed)();
        ($this->approve)($order);
        $tick = ($this->tick)($order);   // two windows are open, both ticked
        $this->travel(1)->minutes();
        ($this->approve)($order, $tick)->assertOk()->assertJsonPath('data.status', 'unknown');

        ($this->approve)($order, $tick)->assertUnprocessable()->assertJsonValidationErrors(['bosta' => __('bosta.errors.already')]);

        expect(($this->created)())->toHaveCount(2);
    });

    it('stays in doubt when Bosta does not answer the search', function () {
        ($this->bosta)([BOSTA_CREATE => Http::response(null, 504), BOSTA_SEARCH => Http::failedConnection()]);
        $order = ($this->confirmed)();
        ($this->approve)($order);

        ($this->approve)($order, ($this->tick)($order))->assertOk()->assertJsonPath('data.status', 'unknown');

        expect(($this->created)())->toHaveCount(1);
    });

    it('does not call a refused repeat a clean failure while the first try is in doubt', function (Closure $search) {
        ($this->bosta)([BOSTA_CREATE => Http::sequence()->push(null, 504)->push(['success' => false, 'message' => 'Duplicate reference'], 400), BOSTA_SEARCH => $search()]);
        $order = ($this->confirmed)();
        ($this->approve)($order);

        ($this->approve)($order, ($this->tick)($order))->assertOk()->assertJsonPath('data.status', 'unknown');

        ($this->orderPage)($order)->assertSee('Duplicate reference')->assertSee(__('bosta.unknown_title'));
        ($this->approve)($order)->assertUnprocessable()->assertJsonValidationErrors('checked');
        expect(($this->created)())->toHaveCount(2);
    })->with([
        'the key may not search' => [fn () => Http::response(['success' => false, 'message' => 'Unauthorized'], 401)],
        'the search finds nothing yet' => [fn () => Http::response(['success' => true, 'data' => ['deliveries' => []]])],
    ]);

    it('treats a send that never finished as in doubt', function () {
        ($this->bosta)();
        $order = ($this->confirmed)();
        BostaShipment::create(['order_id' => $order->id, 'status' => BostaStatus::SENDING, 'cod_amount' => 240, 'size' => 'MEDIUM', 'city' => 'x', 'district' => 'x', 'sent_at' => now()]);

        ($this->orderPage)($order)->assertSee(__('bosta.sending'));
        ($this->approve)($order, ['checked' => 1])->assertUnprocessable()->assertJsonValidationErrors('bosta');
        $this->travel(3)->minutes();
        ($this->orderPage)($order)->assertSee(__('bosta.unknown_title'));

        expect(($this->created)())->toBeEmpty();
    });

    it('opens the airway bill', function (Closure $answer) {
        ($this->bosta)(['https://app.bosta.co/api/v2/deliveries/mass-awb' => $answer()]);
        $order = ($this->confirmed)();
        ($this->approve)($order);

        $this->get(route('admin.orders.bosta.label', $order->id))->assertOk()->assertHeader('Content-Type', 'application/pdf')->assertContent('%PDF-1.4 test');
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/mass-awb') && $r['trackingNumbers'] === '5108002');
    })->with([
        'inside JSON' => [fn () => Http::response(['success' => true, 'data' => base64_encode('%PDF-1.4 test')])],
        'plain base64' => [fn () => Http::response(base64_encode('%PDF-1.4 test'))],
    ]);

    it('says on the order page why the airway bill did not open', function () {
        ($this->bosta)(['https://app.bosta.co/api/v2/deliveries/mass-awb' => Http::response(['success' => false, 'message' => 'Not printable'], 400)]);
        $order = ($this->confirmed)();
        ($this->approve)($order);

        $this->followingRedirects()->get(route('admin.orders.bosta.label', $order->id))->assertOk()->assertSee('Not printable');
    });

    it('reminds the admin to cancel in Bosta when the order was cancelled here', function () {
        ($this->bosta)();
        $order = ($this->confirmed)();
        ($this->approve)($order);
        app(OrderStatusService::class)->change($order, OrderStatus::CANCELLED);

        ($this->orderPage)($order)->assertSee(__('bosta.cancel_there'))->assertDontSee(__('bosta.pickup_there'));
        BostaShipment::query()->update(['state' => 49]);
        ($this->orderPage)($order)->assertDontSee(__('bosta.cancel_there'))->assertDontSee(__('bosta.ended_there'));
    });

    it('says how to send an order again whose shipment ended at Bosta', function (int $state) {
        ($this->bosta)();
        $order = ($this->confirmed)();
        ($this->approve)($order);
        BostaShipment::query()->update(['state' => $state]);

        ($this->orderPage)($order)->assertSee(__("bosta.states.$state"))->assertSee(__('bosta.ended_there'));
    })->with([48, 49]);
});

describe('automatic shipping', function () {
    it('is off until someone turns it on, and then nothing goes without the button', function () {
        ($this->bosta)();

        ($this->confirmed)();

        expect(BostaSettings::get('auto'))->toBeFalse()->and(BostaShipment::count())->toBe(0);
        Http::assertNothingSent();
    });

    it('sends a confirmed order once when it is on', function () {
        ($this->bosta)();
        BostaSettings::save(['auto' => true]);

        $order = ($this->confirmed)();
        app(OrderStatusService::class)->change($order, OrderStatus::PROCESSING);
        app(SendConfirmedOrderToBosta::class)->handle(new OrderStatusChanged($order, OrderStatus::PENDING, OrderStatus::CONFIRMED));   // the same event again

        expect(($this->created)())->toHaveCount(1)->and(($this->created)()[0]->data()['dropOffAddress']['districtId'])->toBe(MAADI);
        $this->assertDatabaseHas('bosta_shipments', ['order_id' => $order->id, 'status' => 'sent', 'automatic' => true, 'approved_by' => null]);
        ($this->orderPage)($order)->assertSee(__('bosta.automatic'));
    });

    it('waits for the admin when something is not certain, and says what', function (Closure $change, string $why) {
        ($this->bosta)();
        BostaSettings::save(['auto' => true]);
        $order = ($this->pending)();
        $change->call($this, $order);

        app(OrderStatusService::class)->change($order, OrderStatus::CONFIRMED);

        expect(($this->created)())->toBeEmpty()->and(BostaShipment::count())->toBe(0);
        ($this->orderPage)($order)->assertSee(__('bosta.waits'))->assertSee(__($why, ['city' => $this->city->label]));
    })->with([
        'city Bosta does not deliver to' => [fn () => $this->city->update(['name' => ['ar' => 'سيوة'], 'state' => ['ar' => 'مطروح']]), 'bosta.district_closed'],
        'district not certain' => [fn () => $this->city->update(['name' => ['ar' => 'مدينة نصر']]), 'bosta.district_unsure'],
        'bad phone' => [fn (Order $o) => $o->update(['customer_phone' => '123']), 'bosta.blocked.phone'],
    ]);

    it('says what to do when sending was impossible only at the moment the order was confirmed', function () {
        ($this->bosta)(['https://app.bosta.co/api/v2/cities/getAllDistricts*' => Http::sequence()->pushFailedConnection()->push(file_get_contents(base_path('tests/Fixtures/bosta-districts.json')))]);
        BostaSettings::save(['auto' => true]);

        $order = ($this->confirmed)();
        $this->travel(2)->minutes();   // the list can be read again

        // the same words must be right for an order whose job has not run yet, so they do not say that it waits for a person
        ($this->orderPage)($order)->assertSee(__('bosta.not_sent'))->assertSee(__('bosta.send'))->assertDontSee(__('bosta.waits'));
        expect(($this->created)())->toBeEmpty();
    });

    it('leaves an order alone that Bosta does not carry', function (Closure $change) {
        ($this->bosta)();
        BostaSettings::save(['auto' => true]);
        $order = ($this->pending)();
        $order->update($change());

        app(OrderStatusService::class)->change($order, OrderStatus::CONFIRMED);

        Http::assertNothingSent();
    })->with([
        'another company' => [fn () => ['shipping_company_id' => ShippingCompany::create(['name' => ['ar' => 'أخرى'], 'is_active' => true])->id]],
        'sale at the counter' => [fn () => ['counter_sale' => true]],
    ]);

    it('obeys a switch turned off while the job was waiting, and never repeats a refused send', function () {
        ($this->bosta)([BOSTA_CREATE => Http::response(['success' => false, 'message' => 'No'], 400)]);
        $order = ($this->confirmed)();
        $job = fn () => app(SendConfirmedOrderToBosta::class)->handle(new OrderStatusChanged($order, OrderStatus::PENDING, OrderStatus::CONFIRMED));
        BostaSettings::save(['auto' => true]);
        $worker = Setting::map();   // what a long-running worker still has in memory
        BostaSettings::save(['auto' => false]);
        app()->instance('settings.all', $worker);

        $job();
        expect(($this->created)())->toBeEmpty();

        BostaSettings::save(['auto' => true]);
        $job();
        $job();
        expect(($this->created)())->toHaveCount(1);
    });
});

describe('status updates', function () {
    beforeEach(function () {
        ($this->bosta)();
        $this->order = ($this->confirmed)();
        ($this->approve)($this->order)->assertOk();
        $this->update = fn (array $event = [], ?string $secret = null) => $this->postJson('/webhooks/bosta', $event + ['_id' => 'bosta-1', 'trackingNumber' => 5108002, 'state' => 24, 'type' => 'SEND', 'timeStamp' => 1689252908261],
            ['X-Bosta-Secret' => $secret ?? BostaSettings::get('webhook_secret')]);
    });

    it('refuses a call without the right secret', function (string $secret) {
        ($this->update)([], $secret)->assertUnauthorized();

        expect(BostaShipment::first()->state)->toBe(10);
    })->with(['wrong' => 'wrong', 'empty' => '']);

    it('refuses every call while no secret exists', function () {
        Setting::put('bosta', [], true);

        ($this->update)([], '')->assertUnauthorized();
    });

    it('stores the state on the shipment and leaves the order alone', function () {
        $before = $this->order->fresh()->getAttributes();

        ($this->update)(['state' => 47, 'exceptionReason' => 'Customer is not answering.', 'exceptionCode' => 7])->assertOk();

        $this->assertDatabaseHas('bosta_shipments', ['order_id' => $this->order->id, 'state' => 47, 'type' => 'SEND', 'exception_code' => 7, 'last_error' => 'Customer is not answering.', 'last_event_ms' => 1689252908261]);
        expect($this->order->fresh()->getAttributes())->toBe($before);
        config(['app.timezone' => 'Africa/Cairo']);   // the shop's timezone, not the UTC of Bosta's clock
        ($this->orderPage)($this->order)->assertSee(__('bosta.states.47'))->assertSee(__('bosta.exceptions.7'))->assertDontSee('Customer is not answering.')->assertSee('2023-07-13 15:55');
    });

    it('shows the sentence of Bosta for a reason it did not document', function () {
        ($this->update)(['state' => 47, 'exceptionReason' => 'A new reason.', 'exceptionCode' => 77])->assertOk();

        ($this->orderPage)($this->order)->assertSee('A new reason.');
    });

    it('says that a refused parcel comes back to the store, in every state on the way', function () {
        ($this->update)(['state' => 47, 'exceptionReason' => 'Cancellation', 'exceptionCode' => 8]);
        foreach ([24 => 'bosta.states.24', 41 => 'bosta.return_states.41', 47 => 'bosta.return_states.47'] as $state => $label) {
            ($this->update)(['state' => $state, 'type' => 'RTO'])->assertOk();

            ($this->orderPage)($this->order)->assertSee(__('bosta.returning', ['state' => __($label)]))->assertDontSee(__('bosta.states.41'));
        }
        ($this->update)(['state' => 46, 'type' => 'RTO'])->assertOk();

        expect(BostaShipment::first()->stateLabel())->toBe(__('bosta.states.46'));
    });

    it('keeps the newest state when an older update arrives late', function () {
        ($this->update)(['state' => 45, 'timeStamp' => 1689253131024])->assertOk();

        ($this->update)(['state' => 41, 'timeStamp' => 1689253131023])->assertOk();

        expect(BostaShipment::first()->state)->toBe(45);
    });

    it('keeps an update that arrives before the answer to the send', function () {
        $order = ($this->confirmed)();
        Http::swap((new Factory)->preventStrayRequests());   // replaces the fake answer of the first order
        ($this->bosta)([BOSTA_CREATE => function () use ($order) {
            ($this->update)(['_id' => 'bosta-2', 'trackingNumber' => 5108003, 'businessReference' => $order->number, 'state' => 21])->assertOk();

            return Http::response(['success' => true, 'data' => ['_id' => 'bosta-2', 'trackingNumber' => '5108003', 'state' => ['code' => 10]]]);
        }]);

        ($this->approve)($order)->assertOk()->assertJsonPath('data.status', 'sent');

        $this->assertDatabaseHas('bosta_shipments', ['order_id' => $order->id, 'bosta_id' => 'bosta-2', 'state' => 21]);
    });

    it('ignores a shipment it does not know', function () {
        ($this->update)(['_id' => 'someone-else', 'businessReference' => 'ORD-999999'])->assertOk();

        expect(BostaShipment::count())->toBe(1)->and(BostaShipment::first()->state)->toBe(10);
    });

    it('answers a malformed update with an error, not a redirect', function (array $event) {
        $this->post('/webhooks/bosta', $event + ['_id' => 'bosta-1', 'trackingNumber' => '5108002', 'state' => 24, 'timeStamp' => 1689252908261], ['X-Bosta-Secret' => BostaSettings::get('webhook_secret')])->assertUnprocessable();
    })->with(['state' => [['state' => 'delivered']], 'time' => [['timeStamp' => null]], 'id' => [['_id' => ['x']]]]);

    it('learns from the first update that an unclear send did create the delivery', function () {
        BostaShipment::query()->update(['status' => 'unknown', 'bosta_id' => null, 'tracking_number' => null, 'state' => null]);

        ($this->update)(['businessReference' => $this->order->number, 'state' => 21])->assertOk();

        $this->assertDatabaseHas('bosta_shipments', ['order_id' => $this->order->id, 'status' => 'sent', 'bosta_id' => 'bosta-1', 'tracking_number' => '5108002', 'state' => 21]);
    });
});

describe('cancelling by the customer', function () {
    beforeEach(function () {
        ($this->bosta)();
        Setting::put('customer_cancel', ['enabled' => true]);
        $this->customer = Customer::query()->firstWhere('email', 'customer@egy.test');
        $this->order = ($this->confirmed)();
        $this->order->update(['customer_id' => $this->customer->id]);
        $this->shipment = fn (string $status) => BostaShipment::create(['order_id' => $this->order->id, 'status' => $status, 'cod_amount' => 240, 'size' => 'MEDIUM', 'city' => 'x', 'district' => 'x', 'sent_at' => now()]);
        $this->web = fn () => $this->actingAs($this->customer, 'web')->postJson(route('storefront.orders.cancel', ['locale' => 'ar', 'token' => $this->order->public_token]), ['reason_code' => 'changed_mind']);
        $this->api = fn () => $this->postJson("/api/v1/orders/{$this->order->public_token}/cancel", ['reason_code' => 'changed_mind'], ['Authorization' => 'Bearer '.$this->customer->createToken('t', ['customer'])->plainTextToken]);
        $this->button = fn () => $this->actingAs($this->customer, 'web')->get(route('storefront.orders.show', ['locale' => 'ar', 'token' => $this->order->public_token]))->assertOk();
    });

    it('is refused while a delivery exists or may exist', function (string $status) {
        ($this->shipment)($status);

        ($this->button)()->assertDontSee(__('orders.customer_cancel.title'));
        ($this->web)()->assertUnprocessable()->assertJsonValidationErrors(['status' => __('orders.customer_cancel.not_allowed')]);
        ($this->api)()->assertUnprocessable();

        expect($this->order->fresh()->status)->toBe(OrderStatus::CONFIRMED);
    })->with(['sent', 'unknown', 'sending']);

    it('stays possible when nothing went to Bosta', function (bool $refused, string $way) {
        $refused && ($this->shipment)('failed');

        ($this->button)()->assertSee(__('orders.customer_cancel.title'));
        ($this->{$way})()->assertOk();

        expect($this->order->fresh()->status)->toBe(OrderStatus::CANCELLED);
    })->with(['never sent' => false, 'refused by Bosta' => true])->with(['web', 'api']);
});

describe('settings page', function () {
    beforeEach(function () {
        $this->form = ['auto' => 0, 'shipping_company_id' => ShippingCompany::first()->id, 'size' => 'MEDIUM', 'location_id' => ''];
        $this->saveSettings = fn (array $form) => $this->actingAs($this->owner, 'admin')->putJson(route('admin.bosta.update'), $form + $this->form);
    });

    it('starts with automatic shipping off and says that no key is saved', function () {
        Setting::query()->where('key', 'bosta')->delete();
        Setting::flush();

        $page = fn () => $this->actingAs($this->owner, 'admin')->get(route('admin.bosta.edit'))->assertOk();
        $switchOn = 'name="auto" value="1" role="switch" class="peer sr-only" checked';

        $page()->assertSee(__('bosta.no_key_title'))->assertDontSee($switchOn, false);
        expect(BostaSettings::get('auto'))->toBeFalse()->and(BostaSettings::get('size'))->toBe('MEDIUM');

        BostaSettings::save(['api_key' => BOSTA_KEY, 'auto' => true]);
        $page()->assertDontSee(__('bosta.no_key_title'))->assertSee($switchOn, false)->assertSee(__('bosta.no_company'));
        BostaSettings::save(['shipping_company_id' => ShippingCompany::first()->id]);
        $page()->assertDontSee(__('bosta.no_company'));
    });

    it('saves the settings, and an empty key field keeps the saved key', function () {
        ($this->saveSettings)(['api_key' => 'new-key', 'auto' => 1, 'size' => 'SMALL', 'location_id' => 'LN1'])->assertOk();
        $secret = BostaSettings::get('webhook_secret');
        ($this->saveSettings)(['api_key' => '', 'auto' => 0])->assertOk();

        expect(BostaSettings::all())->toBe(['api_key' => 'new-key', 'auto' => false, 'shipping_company_id' => ShippingCompany::first()->id, 'size' => 'MEDIUM', 'location_id' => '', 'webhook_secret' => $secret])
            ->and(strlen($secret))->toBe(40);
    });

    it('records who changed what, but never the key', function () {
        ($this->saveSettings)(['api_key' => 'new-key', 'auto' => 1])->assertOk();
        ($this->saveSettings)(['api_key' => '', 'auto' => 1])->assertOk();   // nothing changed

        $log = Activity::query()->where('description', 'bosta_settings.updated')->where('causer_id', $this->owner->id)->get();
        expect($log)->toHaveCount(1)->and($log[0]->properties->all())->toEqual(['keys' => ['api_key', 'auto'], 'auto' => true]);
    });

    it('never gives the key or the webhook secret away', function () {
        ($this->bosta)();
        $order = ($this->confirmed)();
        $pages = [$this->actingAs($this->owner, 'admin')->get(route('admin.bosta.edit')), ($this->orderPage)($order), ($this->approve)($order), ($this->orderPage)($order), ($this->saveSettings)([])];

        foreach ($pages as $page) {
            $page->assertOk()->assertDontSee(BOSTA_KEY)->assertDontSee(BostaSettings::get('webhook_secret'));
        }
        expect(DB::table('settings')->where('key', 'bosta')->value('value'))->not->toContain(BOSTA_KEY);
    });

    it('refuses values that make no sense', function (array $form, string $field) {
        ($this->saveSettings)($form)->assertUnprocessable()->assertJsonValidationErrors($field);
    })->with([
        'key with a line break' => [['api_key' => "abc\ndef"], 'api_key'],
        'company that does not exist' => [['shipping_company_id' => 999999], 'shipping_company_id'],
        'size' => [['size' => 'HUGE'], 'size'],
    ]);

    it('needs the settings permissions', function () {
        $clerk = Admin::query()->create(['name' => 'Clerk', 'email' => 'clerk@egy.test', 'password' => 'secret-123', 'is_active' => true]);
        $clerk->givePermissionTo('orders.view', 'orders.edit', 'settings.view', 'settings.edit');

        $this->actingAs($clerk, 'admin')->get(route('admin.bosta.edit'))->assertForbidden();
        $this->putJson(route('admin.bosta.update'), $this->form)->assertForbidden();
        $this->get(route('admin.orders.index'))->assertOk()->assertDontSee(route('admin.bosta.edit'));
        $clerk->givePermissionTo('general_settings.view');
        $this->get(route('admin.orders.index'))->assertOk()->assertSee(route('admin.bosta.edit'));
        $this->get(route('admin.bosta.edit'))->assertOk();
        $this->putJson(route('admin.bosta.update'), $this->form)->assertForbidden();
    });
});

describe('areas', function () {
    it('finds the Bosta city of each of our 27 governorates', function () {
        ($this->bosta)();
        $states = collect(json_decode(file_get_contents(database_path('data/cities/EG.json')), true))->pluck('state');

        $found = $states->mapWithKeys(fn (array $state) => [$state['ar'] => app(BostaAreas::class)->forCity(new City(['name' => ['ar' => 'x'], 'state' => $state]))['name'] ?? null])->all();

        expect($found)->toBe(['القاهرة' => 'Cairo', 'الجيزة' => 'Giza', 'الإسكندرية' => 'Alexandria', 'القليوبية' => 'El Kalioubia', 'الشرقية' => 'Sharqia', 'الدقهلية' => 'Dakahlia', 'البحيرة' => 'Behira',
            'كفر الشيخ' => 'Kafr Alsheikh', 'الغربية' => 'Gharbia', 'المنوفية' => 'Monufia', 'دمياط' => 'Damietta', 'بورسعيد' => 'Port Said', 'الإسماعيلية' => 'Ismailia', 'السويس' => 'Suez', 'شمال سيناء' => 'North Sinai',
            'جنوب سيناء' => 'South Sinai', 'الفيوم' => 'Fayoum', 'بني سويف' => 'Bani Suif', 'المنيا' => 'Menya', 'أسيوط' => 'Assuit', 'سوهاج' => 'Sohag', 'قنا' => 'Qena', 'الأقصر' => 'Luxor', 'أسوان' => 'Aswan',
            'البحر الأحمر' => 'Red Sea', 'الوادي الجديد' => 'New Valley', 'مطروح' => 'Matrouh']);
    });

    it('finds the cities that Bosta files under another governorate', function (string $state, string $name, string $bosta) {
        ($this->bosta)();

        expect(app(BostaAreas::class)->forCity(new City(['name' => ['ar' => $name], 'state' => ['ar' => $state]]))['name'])->toBe($bosta);
    })->with([['الجيزة', 'المهندسين', 'Cairo'], ['الجيزة', 'العجوزة', 'Cairo'], ['القليوبية', 'العبور', 'Cairo'], ['الأقصر', 'إسنا', 'Qena'], ['القاهرة', 'عزبة النخل', 'El Kalioubia'],
        ['مطروح', 'مارينا', 'North Coast'], ['مطروح', 'الساحل الشمالي', 'North Coast'], ['الإسكندرية', 'سيدي كرير', 'North Coast']]);

    it('is certain of a district only when exactly one carries the name of the city', function (string $state, string $name, string $address, ?string $id, bool $certain, bool $closed = false) {
        ($this->bosta)();
        $city = new City(['name' => ['ar' => $name], 'state' => ['ar' => $state]]);
        $areas = app(BostaAreas::class);

        expect($areas->district($areas->forCity($city), $city, $address))->toBe(['id' => $id, 'certain' => $certain, 'closed' => $closed]);
    })->with([
        'one district of that name' => ['القاهرة', 'المعادى', 'شارع 9', MAADI, true],
        'a zone of many districts, one written in the address' => ['القاهرة', 'مدينة نصر', '5 شارع حسن المأمون، الحي السابع', '6U3Ol__xtQ4', false],
        'a zone of many districts, none in the address' => ['القاهرة', 'مدينة نصر', 'شارع عباس العقاد', null, false],
        'two districts of that name' => ['الأقصر', 'أرمنت', 'شارع البحر', null, false],
        'only a closed district' => ['الجيزة', 'أطفيح', 'شارع المدرسة', null, false, true],
        'a city under another governorate' => ['الجيزة', 'المهندسين', 'شارع لبنان', 'pOnxWrFk4', true],
        'a name Bosta spells in its own way' => ['قنا', 'أبو تشت', 'شارع المحطة', '_P8vklgO4a', true],
        'the whole North Coast' => ['مطروح', 'الساحل الشمالي', 'قرية الياسمين', 'S-lcbGq2mZ0', false],
        'a town whose street is named after another town' => ['المنوفية', 'سرس الليان', 'شارع أشمون', null, false],
        'only the governorate, with a district in the address' => ['الجيزة', 'الجيزة', 'أبو رواش، شارع 5', 'mXyCN4PKukF', false],
    ]);

    it('reads the list of Bosta once a day, without the key', function () {
        ($this->bosta)();
        $order = ($this->confirmed)();
        ($this->orderPage)($order);
        ($this->orderPage)($order);

        $lists = Http::recorded(fn (Request $r) => str_contains($r->url(), 'getAllDistricts'));
        expect($lists)->toHaveCount(1)->and($lists->first()[0]->hasHeader('Authorization'))->toBeFalse();
    });
});
