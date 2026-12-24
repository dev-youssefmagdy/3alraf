<?php

// Purchase order from product photos: photos + counts fill the ACTIVE purchase_order suggestion; approving it makes a DRAFT purchase order
// (no stock change); the next photo then starts a new suggestion.

use App\DTOs\Marketing\MarketingTokenData;
use App\Enums\PurchaseStatus;
use App\Models\Admin;
use App\Models\MarketingSuggestion;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Services\BarcodeService;
use App\Services\Marketing\MarketingTokenService;
use App\Support\Marketing\SuggestionScopes;
use Database\Seeders\FoundationSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->seed(FoundationSeeder::class);
    Cache::flush();
    Storage::fake(config('media.private_disk'));
    config(['app.url' => 'http://3alraf.test', 'app.host' => '3alraf.test']);
    $this->owner = marketerOwner();
    $token = fn (array $scopes) => app(MarketingTokenService::class)->create(new MarketingTokenData('t', $scopes, null, null))[1];
    $this->writer = $token(['marketing:read', SuggestionScopes::for('purchase_order')]);
    $this->reader = $token(['marketing:read']);
    Supplier::create(['name' => 'Main supplier', 'is_active' => true]);
    $this->soap = listProduct(Product::create(['type' => 'simple', 'name' => ['en' => 'Soap'], 'description' => ['en' => 'x'], 'slug' => 'soap', 'sku' => 'SP-1',
        'barcode' => app(BarcodeService::class)->generateUnique()]), ['price' => '30', 'cost' => '12.50', 'is_active' => true]);
    $this->liner = listProduct(Product::create(['type' => 'variable', 'name' => ['en' => 'Liner'], 'description' => ['en' => 'x'], 'slug' => 'liner', 'sku' => 'LN-1',
        'barcode' => app(BarcodeService::class)->generateUnique()]), ['price' => '75', 'cost' => '40', 'is_active' => true]);
    $this->gold = $this->liner->variants()->create(['combination_hash' => 'g', 'sku' => 'LN-1-G', 'barcode' => app(BarcodeService::class)->generateUnique(), 'is_active' => true, 'price' => 75, 'cost' => 42]);
    $this->api = fn (?string $tok = null) => $this->flushHeaders()->withHeaders(['Accept' => 'application/json', 'Authorization' => 'Bearer '.($tok ?? $this->writer)]);
    $this->send = fn (array $body, ?string $tok = null) => ($this->api)($tok)->post('/api/internal/marketing/purchase-photos', $body);
    $this->img = fn (string $name = 'a.jpg', int $w = 600) => UploadedFile::fake()->image($name, $w, $w);
});

it('puts every photo and count into the same active suggestion and sums the lines', function () {
    $first = ($this->send)(['photo' => ($this->img)('shelf1.jpg'), 'items' => json_encode([['product_id' => $this->soap->id, 'quantity' => 6]])])
        ->assertCreated()->assertJsonPath('data.photos', 1)->assertJsonPath('data.uncounted', 0);
    $second = ($this->send)(['photo' => ($this->img)('shelf2.jpg', 700), 'items' => json_encode([['product_id' => $this->soap->id, 'quantity' => 4],
        ['product_id' => $this->liner->id, 'variant_id' => $this->gold->id, 'quantity' => 3, 'unit_cost' => 45]])])->assertCreated();

    expect($second->json('data.id'))->toBe($first->json('data.id'))->and(MarketingSuggestion::count())->toBe(1)
        ->and(collect($second->json('data.lines'))->map(fn ($l) => [$l['product_id'], $l['variant_id'], $l['quantity'], $l['unit_cost']])->all())
        ->toBe([[$this->soap->id, 0, 10, '12.50'], [$this->liner->id, $this->gold->id, 3, '45.00']])
        ->and($second->json('data.review_url'))->toContain('/marketer/suggestions/'.$first->json('data.id'));
    expect(PurchaseOrder::count())->toBe(0);
});

it('lets Claude fetch an uncounted panel photo and save its count by capture id', function () {
    $this->actingAs($this->owner, 'marketer')->post(route('marketer.suggestions.purchases.photos'), ['photos' => [($this->img)('cam.jpg')]], ['Accept' => 'application/json'])->assertOk();
    $active = ($this->api)($this->reader)->get('/api/internal/marketing/purchase-photos')->assertOk()->assertJsonPath('data.uncounted', 1);
    $capture = $active->json('data.captures.0.id');

    $photo = ($this->api)($this->reader)->get('/api/internal/marketing/purchase-photos/'.$capture)->assertOk()->assertJsonPath('data.mime', 'image/jpeg');
    expect(getimagesizefromstring(base64_decode($photo->json('data.data_base64')))['mime'])->toBe('image/jpeg');

    ($this->send)(['capture_id' => $capture, 'items' => json_encode([['product_id' => $this->soap->id, 'quantity' => 8]])])
        ->assertCreated()->assertJsonPath('data.photos', 1)->assertJsonPath('data.uncounted', 0)->assertJsonPath('data.lines.0.quantity', 8);
    // counting the same photo again replaces its count, never doubles it
    ($this->send)(['capture_id' => $capture, 'items' => json_encode([['product_id' => $this->soap->id, 'quantity' => 9]])])->assertJsonPath('data.lines.0.quantity', 9);
});

it('approving makes a draft purchase order without stock moves, and the next photo starts a new suggestion', function () {
    $id = ($this->send)(['photo' => ($this->img)(), 'items' => json_encode([['product_id' => $this->soap->id, 'quantity' => 5],
        ['product_id' => $this->liner->id, 'variant_id' => $this->gold->id, 'quantity' => 2]])])->json('data.id');

    $this->actingAs($this->owner, 'marketer')->postJson(route('marketer.suggestions.approve', $id))->assertOk();

    $po = PurchaseOrder::with('items')->sole();
    expect($po->status)->toBe(PurchaseStatus::DRAFT)->and((string) $po->total_cost)->toBe('146.50')
        ->and($po->items->map(fn ($i) => [$i->product_id, $i->product_variant_id, $i->quantity, (string) $i->unit_cost])->all())
        ->toBe([[$this->soap->id, 0, 5, '12.50'], [$this->liner->id, $this->gold->id, 2, '42.00']])
        ->and(StockMovement::count())->toBe(0);
    $s = MarketingSuggestion::findOrFail($id);
    expect($s->status->value)->toBe('applied')->and($s->result_entity_id)->toBe($po->id);

    // the review page shows the photo and its count; the purchase order page shows (and serves) the photos it was counted from
    $sha = $s->payload['captures'][0]['image']['sha256'];
    $this->get(route('marketer.suggestions.purchases'))->assertOk()->assertSee('data-photo-input', false);
    $this->get(route('marketer.suggestions.show', $id))->assertOk()->assertSee('data-captures', false)->assertSee($sha)->assertSee($po->number);
    $this->actingAs(Admin::query()->where('email', 'owner@egy.test')->first(), 'admin');
    $this->get(route('admin.purchases.show', $po->id))->assertOk()->assertSee('data-po-photos', false);
    $this->get(route('admin.purchases.photo', [$po->id, $sha]))->assertOk()->assertHeader('Content-Type', 'image/jpeg');
    $this->get(route('admin.purchases.photo', [$po->id, str_repeat('a', 64)]))->assertNotFound();

    $next = ($this->send)(['photo' => ($this->img)('later.jpg', 640), 'items' => json_encode([['product_id' => $this->soap->id, 'quantity' => 1]])])->assertCreated();
    expect($next->json('data.id'))->not->toBe($id)->and($next->json('data.photos'))->toBe(1);
});

it('refuses an unknown product, a variable product without its variant, a token without the scope, and approving with nothing counted', function () {
    ($this->send)(['items' => json_encode([['product_id' => 999999, 'quantity' => 1]])])->assertStatus(422);
    ($this->send)(['items' => json_encode([['product_id' => $this->liner->id, 'quantity' => 1]])])->assertStatus(422)->assertJsonPath('error', 'validation_failed');
    ($this->send)(['photo' => ($this->img)()], $this->reader)->assertForbidden();
    expect(MarketingSuggestion::count())->toBe(0);

    $id = ($this->send)(['photo' => ($this->img)()])->assertCreated()->assertJsonPath('data.uncounted', 1)->json('data.id');
    $this->actingAs($this->owner, 'marketer')->postJson(route('marketer.suggestions.approve', $id))->assertStatus(422);
    expect(PurchaseOrder::count())->toBe(0)->and(MarketingSuggestion::findOrFail($id)->status->value)->toBe('pending');
});

it('opens each compared item in a pop-up with the variant, its product and the photos of both', function () {
    $this->liner->images()->create(['path' => 'products/liner-main.avif', 'sort_order' => 0]);
    $this->gold->images()->create(['path' => 'products/liner-gold.avif', 'sort_order' => 0]);
    $id = ($this->send)(['items' => json_encode([['product_id' => $this->soap->id, 'quantity' => 5],
        ['product_id' => $this->liner->id, 'variant_id' => $this->gold->id, 'quantity' => 2]])])->assertCreated()->json('data.id');

    $item = fn (Product $p, int $variant = 0) => route('marketer.suggestions.item', [$id, $p->id, $variant]);
    $this->actingAs($this->owner, 'marketer')->get(route('marketer.suggestions.show', $id))->assertOk()
        ->assertSee('data-item-url="'.$item($this->liner, $this->gold->id).'"', false)->assertSee('data-item-url="'.$item($this->soap).'"', false);

    $html = $this->get($item($this->liner, $this->gold->id))->assertOk()->getContent();
    [$variant, $product] = explode('data-item-product', Str::after($html, 'data-item-variant'), 2);
    expect($variant)->toContain('liner-gold.avif')->toContain('LN-1-G')->toContain('42.00')->not->toContain('liner-main.avif')
        ->and($product)->toContain('liner-main.avif')->toContain('40.00')->not->toContain('liner-gold.avif');
    // a simple product has no variant section; a product that is not on the order is not served
    $this->get($item($this->soap))->assertOk()->assertSee('data-item-product', false)->assertDontSee('data-item-variant', false);
    $this->get($item($this->liner))->assertNotFound();
});
