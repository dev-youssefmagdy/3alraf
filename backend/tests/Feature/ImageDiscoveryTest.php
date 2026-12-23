<?php

// Admin → Products → Image discovery (docs/IMAGE_DISCOVERY.md): the queued run (identify → search → score → judge), what it drops and flags,
// and that a product only changes through apply (rights confirmed, original kept) and restore. The picker script, every download, the
// embedder and the vision model are faked; the queue is sync, so a run finishes inside the request that starts it.

use App\DTOs\Marketing\MarketingTokenData;
use App\Models\Admin;
use App\Models\ImageDiscovery;
use App\Models\ImageDiscoveryCandidate;
use App\Models\Product;
use App\Services\BarcodeService;
use App\Services\ImageDiscovery\ImageScorer;
use App\Services\Marketing\MarketingTokenService;
use App\Support\Http\SafeImageFetcher;
use App\Support\Marketing\SuggestionScopes;
use Database\Seeders\FoundationSeeder;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Spatie\Activitylog\Models\Activity;

const ID_DIM = 8;

/** A product shot: dark square on a plain background. */
function idPng(int $side, int $bg = 255, int $seed = 0): string
{
    $im = imagecreatetruecolor($side, $side);
    imagefill($im, 0, 0, imagecolorallocate($im, $bg, $bg, $bg));
    imagefilledrectangle($im, intdiv($side, 4), intdiv($side, 4), intdiv($side * 3, 4), intdiv($side * 3, 4), imagecolorallocate($im, 20 + $seed, 30, 60));
    ob_start();
    imagepng($im);

    return (string) ob_get_clean();
}

function idVec(float $cosine): string
{
    return pack('g*', $cosine, sqrt(1 - $cosine ** 2), ...array_fill(0, ID_DIM - 2, 0.0));
}

beforeEach(function () {
    $this->seed(FoundationSeeder::class);
    Cache::flush();
    Storage::fake(config('media.disk'));
    $this->withoutVite();
    $this->actingAs(Admin::query()->where('email', 'owner@egy.test')->first(), 'admin');
    app()->instance(SafeImageFetcher::class, new SafeImageFetcher(fn () => ['93.184.216.34']));
    config(['image_search.embedder.url' => 'http://embedder.test', 'image_search.model' => 'test-model', 'image_search.dim' => ID_DIM,
        'product_ai.base_url' => 'http://llm.test/v1', 'product_ai.api_key' => 'k', 'product_ai.models.vision' => ['auto'],
        'image_discovery.trusted_domains' => ['brand.test']]);

    $this->product = listProduct(Product::create(['type' => 'simple', 'name' => ['en' => 'Silk Scrunchies'], 'description' => ['en' => 'x'], 'slug' => 'scr',
        'sku' => 'SCR', 'barcode' => app(BarcodeService::class)->generateUnique()]), ['price' => '50']);
    $this->current = idPng(300, 200);
    Storage::disk(config('media.disk'))->put('catalog/products/cur.png', $this->current);
    $this->original = $this->product->images()->create(['path' => 'catalog/products/cur.png', 'sort_order' => 0]);

    $this->pictures = ['good' => idPng(1200, 255, 1), 'grey' => idPng(900, 120, 2), 'stock' => idPng(1000, 255, 3), 'tiny' => idPng(200, 255, 4), 'brand' => idPng(1300, 255, 5)];
    $cosines = ['good' => 0.93, 'grey' => 0.70, 'stock' => 0.90, 'brand' => 0.95];
    $this->vectors = [hash('sha256', $this->current) => idVec(1.0)];
    foreach ($cosines as $name => $cosine) {
        $this->vectors[hash('sha256', $this->pictures[$name])] = idVec($cosine);
    }
    $this->llm = Http::response(['choices' => [['message' => ['content' => json_encode(['brand' => 'Glam', 'name' => 'Silk Scrunchies', 'model' => null, 'size' => null,
        'search_queries' => ['Glam silk scrunchies'], 'same_product' => 90, 'color_material' => 80, 'professional' => 70, 'watermark' => false])]]]]);
    Http::fake([
        'http://embedder.test/*' => fn (HttpRequest $r) => Http::response(['model' => 'test-model', 'dim' => ID_DIM,
            'vector' => base64_encode($this->vectors[hash('sha256', (string) collect($r->data())->firstWhere('name', 'image')['contents'])] ?? idVec(0.0))]),
        'llm.test/*' => fn () => $this->llm,
        'https://img.test/good.png' => Http::response($this->pictures['good'], 200, ['Content-Type' => 'image/png']),
        'https://img.test/grey.png' => Http::response($this->pictures['grey'], 200, ['Content-Type' => 'image/png']),
        'https://img.test/tiny.png' => Http::response($this->pictures['tiny'], 200, ['Content-Type' => 'image/png']),
        'https://img.test/page.png' => Http::response('<html>blocked</html>', 200, ['Content-Type' => 'image/png']),
        'https://shutterstock.com/x.png' => Http::response($this->pictures['stock'], 200, ['Content-Type' => 'image/png']),
        'https://cdn.brand.test/hero.png' => Http::response($this->pictures['brand'], 200, ['Content-Type' => 'image/png']),
        '*' => Http::response('', 404),
    ]);
    $result = fn (string $image, string $page) => ['image' => $image, 'thumbnail' => 'https://tse.mm.bing.net/th?id=1', 'title' => '<b>Glam</b> scrunchie', 'page' => $page, 'engine' => 'bing'];
    Process::fake(['*' => Process::result(json_encode(['results' => [
        $result('https://img.test/good.png', 'https://shop.test/p'), $result('https://img.test/grey.png', 'https://other.test/p'),
        $result('https://img.test/tiny.png', 'https://shop.test/t'), $result('https://img.test/page.png', 'https://shop.test/b'),
        $result('https://img.test/gone.png', 'https://shop.test/g'), $result('https://shutterstock.com/x.png', 'https://www.shutterstock.com/photo/1'),
        $result('https://cdn.brand.test/hero.png', 'https://brand.test/scrunchies'),
    ]]))]);
    $this->base = "/admin/products/{$this->product->id}/image-discovery";
    $this->candidate = fn (string $url) => ImageDiscoveryCandidate::query()->where('image_url', $url)->firstOrFail();
});

it('shows the page with the product picker, and links to it from the product form', function () {
    $this->get('/admin/products/image-discovery?product='.$this->product->id)->assertOk()
        ->assertSee(__('image_discovery.title'))->assertSee('value="'.$this->product->id.'" selected', false);
    $this->get("/admin/products/{$this->product->id}/edit")->assertOk()->assertSee('image-discovery?product='.$this->product->id, false);
    $this->getJson($this->base)->assertOk()->assertJsonPath('data.discovery', null)->assertJsonPath('data.candidates', []);
});

it('runs on the queue, scores the usable pictures, flags their rights, and never touches the product', function () {
    $r = $this->postJson($this->base)->assertOk()->assertJsonPath('data.discovery.status', 'done');

    expect($r->json('data.discovery.identification.brand'))->toBe('Glam')
        ->and($r->json('data.discovery.queries'))->toBe(['Glam silk scrunchies', 'Silk Scrunchies'])
        ->and($r->json('data.discovery.notes'))->toBe([]);
    // tiny (below min_side), the bot-check page and the 404 are dropped; the rest are ordered by score
    $rows = collect($r->json('data.candidates'))->keyBy('image');
    expect($rows->keys()->sort()->values()->all())->toBe(['https://cdn.brand.test/hero.png', 'https://img.test/good.png', 'https://img.test/grey.png', 'https://shutterstock.com/x.png'])
        ->and(collect($r->json('data.candidates'))->pluck('score')->all())->toBe(collect($r->json('data.candidates'))->pluck('score')->sortDesc()->values()->all());

    $good = $rows['https://img.test/good.png'];
    $grey = $rows['https://img.test/grey.png'];
    expect($good)->toMatchArray(['width' => 1200, 'height' => 1200, 'license' => 'unknown', 'source' => 'shop.test', 'title' => 'Glam scrunchie', 'live' => false])
        ->and($good['scores'])->toMatchArray(['resolution' => 100, 'background' => 100, 'color' => 80, 'professional' => 70])
        ->and($good['scores']['match'])->toBeGreaterThan($grey['scores']['match'])   // embedder cosine 0.93 vs 0.70, both judged 90
        ->and($grey['scores'])->toMatchArray(['resolution' => 75, 'background' => 0])
        ->and($good['score'])->toBeGreaterThan($grey['score'])
        ->and($rows['https://shutterstock.com/x.png']['license'])->toBe('restricted')
        ->and($rows['https://cdn.brand.test/hero.png']['license'])->toBe('trusted');

    expect($this->product->images()->pluck('id')->all())->toBe([$this->original->id]);
    // a second click while a run is open does not start another one
    ImageDiscovery::query()->update(['status' => 'running']);
    $this->postJson($this->base)->assertOk();
    expect(ImageDiscovery::count())->toBe(1);
});

it('still finds and measures pictures when the vision model and the embedder are down, and says what is missing', function () {
    config(['product_ai.api_key' => '', 'image_search.embedder.url' => 'http://down.test']);

    $r = $this->postJson($this->base)->assertOk()->assertJsonPath('data.discovery.status', 'done');

    $good = collect($r->json('data.candidates'))->firstWhere('image', 'https://img.test/good.png');
    expect($r->json('data.discovery.queries'))->toBe(['Silk Scrunchies'])
        ->and($r->json('data.discovery.notes'))->toBe([__('image_discovery.notes.embedder_down')])
        ->and($good['scores'])->toHaveKeys(['resolution', 'sharpness', 'background'])->not->toHaveKey('match');
});

it('marks a watermarked picture as not usable when the vision model sees the watermark', function () {
    expect(ImageScorer::license('https://img.test/a.png', 'https://shop.test/p', true))->toBe('restricted')
        ->and(ImageScorer::validateJudge(['same_product' => 140, 'color_material' => '55', 'professional' => 0, 'watermark' => 'true']))
        ->toBe(['same_product' => 100, 'color_material' => 55, 'professional' => 0, 'watermark' => true])
        ->and(ImageScorer::validateJudge(['same_product' => 'yes']))->toBeNull();
});

it('applies a picture only with the rights confirmed, keeps the original as a backup, and restores it', function () {
    $this->postJson($this->base)->assertOk();
    $good = ($this->candidate)('https://img.test/good.png');

    $this->postJson("{$this->base}/{$good->id}/apply")->assertStatus(422)->assertJsonValidationErrors('rights_confirmed');
    $this->postJson("{$this->base}/".($this->candidate)('https://shutterstock.com/x.png')->id.'/apply', ['rights_confirmed' => true])
        ->assertStatus(422)->assertJsonValidationErrors('candidate');
    expect($this->product->images()->pluck('id')->all())->toBe([$this->original->id]);

    $this->postJson("{$this->base}/{$good->id}/apply", ['rights_confirmed' => true])->assertOk()->assertJsonPath('message', __('image_discovery.applied'));
    $good->refresh();
    $images = $this->product->images()->get();
    expect($images)->toHaveCount(1)->and($images[0]->id)->toBe($good->applied_image_id)->not->toBe($this->original->id)
        ->and($good->isLive())->toBeTrue()->and($good->backup[0]['path'])->toBe('catalog/products/cur.png')
        ->and(Activity::query()->where('description', 'image_discovery.applied')->latest('id')->first()->properties['rights_confirmed'])->toBeTrue();
    // the replaced file is not an orphan while it is the backup
    $this->artisan('media:prune-orphans', ['--min-age' => 0])->assertSuccessful();
    Storage::disk(config('media.disk'))->assertExists('catalog/products/cur.png');
    $this->postJson("{$this->base}/{$good->id}/apply", ['rights_confirmed' => true])->assertStatus(422);

    $this->postJson("{$this->base}/{$good->id}/restore")->assertOk()->assertJsonPath('data.product.image', media_url('catalog/products/cur.png'));
    expect($this->product->images()->pluck('path')->all())->toBe(['catalog/products/cur.png'])->and($good->refresh()->isLive())->toBeFalse();
    $this->postJson("{$this->base}/{$good->id}/restore")->assertStatus(422);
});

it('applies a picture from a trusted source without the rights checkbox, and refuses a candidate of another product', function () {
    $this->postJson($this->base)->assertOk();
    $brand = ($this->candidate)('https://cdn.brand.test/hero.png');
    $other = Product::create(['type' => 'simple', 'name' => ['en' => 'Other'], 'description' => ['en' => 'x'], 'slug' => 'other', 'sku' => 'OT',
        'barcode' => app(BarcodeService::class)->generateUnique()]);

    $this->postJson("/admin/products/{$other->id}/image-discovery/{$brand->id}/apply")->assertNotFound();
    $this->postJson("{$this->base}/{$brand->id}/apply")->assertOk();
    expect($this->product->images()->value('id'))->toBe($brand->refresh()->applied_image_id);
});

it('needs products.edit', function () {
    $this->actingAs(Admin::create(['name' => 'V', 'email' => 'viewer@egy.test', 'password' => 'password', 'is_active' => true]), 'admin');

    $this->get('/admin/products/image-discovery')->assertForbidden();
    $this->postJson($this->base)->assertForbidden();
});

it('scores pictures an agent found by reverse image search, without a web search and without changing the product', function () {
    $token = fn (array $scopes) => app(MarketingTokenService::class)->create(new MarketingTokenData('t', $scopes, null, null))[1];
    $send = fn (array $body, string $tok) => $this->flushHeaders()->withHeaders(['Accept' => 'application/json', 'Authorization' => 'Bearer '.$tok])
        ->postJson("/api/internal/marketing/products/{$this->product->id}/image-candidates", $body);
    $body = ['candidates' => [['image_url' => 'https://img.test/good.png', 'page_url' => 'https://shop.test/p', 'origin' => 'google_lens'],
        ['image_url' => 'https://img.test/tiny.png']]];

    $send($body, $token(['marketing:read']))->assertForbidden();
    $send(['candidates' => [['image_url' => 'javascript:alert(1)']]], $writer = $token(['marketing:read', SuggestionScopes::for('product_update')]))->assertStatus(422);
    $r = $send($body, $writer)->assertCreated()->assertJsonPath('data.received', 2);

    $discovery = ImageDiscovery::findOrFail($r->json('data.discovery_id'));
    expect($discovery->status)->toBe('done')->and($discovery->queries)->toBeNull()
        ->and($discovery->candidates()->pluck('origin', 'image_url')->all())->toBe(['https://img.test/good.png' => 'google_lens'])
        ->and($r->json('data.review_url'))->toContain('/admin/products/image-discovery?product='.$this->product->id)
        ->and($this->product->images()->pluck('id')->all())->toBe([$this->original->id]);
    Process::assertNothingRan();
});
