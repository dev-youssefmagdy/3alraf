<?php

// AI department, phase 5: the creative studio. Claude queues a job, the worker on the owner's computer claims one at a time and uploads
// the file. A job only makes a file: nothing in the store changes.

use App\DTOs\Marketing\MarketingTokenData;
use App\Models\Category;
use App\Models\CreativeJob;
use App\Models\Product;
use App\Models\QrCode;
use App\Services\BarcodeService;
use App\Services\Creative\ComfyUi;
use App\Services\Marketing\MarketingTokenService;
use Database\Seeders\FoundationSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    $this->seed(FoundationSeeder::class);
    Cache::flush();
    Storage::fake('media');
    $this->owner = marketerOwner();
    $this->apiAs = function (array $scopes) {
        $token = app(MarketingTokenService::class)->create(new MarketingTokenData('mcp', $scopes, null, null))[1];

        return fn (string $method, string $path, array $body = []) => $this->flushHeaders()
            ->withHeaders(['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json'])->json($method, '/api/internal/marketing/'.$path, $body);
    };
    $this->token = app(MarketingTokenService::class)->create(new MarketingTokenData('mcp', ['marketing:read', 'creative:write'], null, null))[1];
    $this->claude = ($this->apiAs)(['marketing:read', 'creative:write']);
    $this->worker = ($this->apiAs)(['creative:work']);
    $this->caps = ['comfyui' => ['online' => true, 'workflows' => [['name' => 'product_photo', 'kind' => 'image', 'accepts' => ['prompt']]]]];
});

it('queues only jobs it can do: a known workflow, or store media with a preset', function () {
    $own = Storage::disk('media')->url('products/a.jpg');
    ($this->claude)('POST', 'creative/jobs', ['kind' => 'video', 'title' => 'Reel', 'preset' => 'reel', 'sources' => ['https://evil.example/a.jpg']])->assertStatus(422);
    ($this->claude)('POST', 'creative/jobs', ['kind' => 'video', 'title' => 'Reel', 'preset' => 'cinema', 'sources' => [$own]])->assertStatus(422);
    ($this->claude)('POST', 'creative/jobs', ['kind' => 'image', 'title' => 'Photo', 'workflow' => '../secret', 'prompt' => 'x'])->assertStatus(422);
    ($this->claude)('POST', 'creative/jobs', ['kind' => 'image', 'title' => 'Photo', 'workflow' => 'product_photo'])->assertStatus(422);   // no prompt
    ($this->worker)('POST', 'creative/worker/claim', ['worker' => 'pc', 'capabilities' => $this->caps])->assertOk()->assertJsonPath('data', null);
    ($this->claude)('POST', 'creative/jobs', ['kind' => 'image', 'title' => 'Photo', 'workflow' => 'made_up', 'prompt' => 'x'])->assertStatus(422)->assertJsonStructure(['errors' => ['workflow']]);
    expect(CreativeJob::count())->toBe(0);

    ($this->claude)('POST', 'creative/jobs', ['kind' => 'image', 'title' => 'Photo', 'workflow' => 'product_photo', 'prompt' => 'A perfume bottle'])
        ->assertCreated()->assertJsonPath('data.status', 'queued')->assertJsonPath('data.engine', 'comfyui');
    ($this->claude)('POST', 'creative/jobs', ['kind' => 'video', 'title' => 'Reel', 'preset' => 'reel', 'sources' => [$own], 'texts' => [['text' => 'خصم']]])
        ->assertCreated()->assertJsonPath('data.engine', 'ffmpeg');
    ($this->claude)('GET', 'creative/capabilities')->assertOk()->assertJsonPath('data.queued', 2)->assertJsonPath('data.worker.comfyui.workflows.0.name', 'product_photo');
    ($this->worker)('POST', 'creative/jobs', ['kind' => 'image', 'title' => 'Photo', 'workflow' => 'product_photo', 'prompt' => 'x'])->assertForbidden();
});

it('gives the worker one job at a time and keeps the uploaded file in the asset library', function () {
    ($this->worker)('POST', 'creative/worker/claim', ['worker' => 'pc', 'capabilities' => $this->caps]);
    foreach (['First', 'Second'] as $title) {
        ($this->claude)('POST', 'creative/jobs', ['kind' => 'image', 'title' => $title, 'workflow' => 'product_photo', 'prompt' => 'x'])->assertCreated();
    }
    ($this->claude)('POST', 'creative/worker/claim', ['worker' => 'pc'])->assertForbidden();   // Claude's token is not a worker

    $id = ($this->worker)('POST', 'creative/worker/claim', ['worker' => 'pc', 'capabilities' => $this->caps])->assertOk()->assertJsonPath('data.title', 'First')->json('data.id');
    ($this->worker)('POST', 'creative/worker/claim', ['worker' => 'pc', 'capabilities' => $this->caps])->assertJsonPath('data', null);   // one running: the GPU is busy

    ($this->worker)('POST', "creative/worker/jobs/$id/complete", ['files' => [UploadedFile::fake()->create('x.exe', 10, 'application/x-msdownload')]])->assertStatus(422);
    $done = ($this->worker)('POST', "creative/worker/jobs/$id/complete", ['files' => [UploadedFile::fake()->image('result.png', 64, 64)], 'meta' => '{"seed":7}'])
        ->assertOk()->assertJsonPath('data.status', 'succeeded')->assertJsonPath('data.meta.seed', 7);
    Storage::disk('media')->assertExists($done->json('data.files.0.path'));
    expect($done->json('data.files.0.path'))->toMatch('#^creative/\d{4}/\d{2}/[a-z0-9]{40}\.png$#');
    ($this->worker)('POST', "creative/worker/jobs/$id/complete", ['files' => [UploadedFile::fake()->image('again.png')]])->assertNotFound();   // closed

    $second = ($this->worker)('POST', 'creative/worker/claim', ['worker' => 'pc', 'capabilities' => $this->caps])->assertJsonPath('data.title', 'Second')->json('data.id');
    ($this->worker)('POST', "creative/worker/jobs/$second/fail", ['error' => 'CUDA out of memory'])->assertOk()->assertJsonPath('data.status', 'failed');
    ($this->claude)('GET', 'creative/jobs', ['status' => 'succeeded'])->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.title', 'First');
    ($this->claude)('GET', "creative/jobs/$second")->assertOk()->assertJsonPath('data.error', 'CUDA out of memory');
});

it('closes a job the worker abandoned, and lets the owner cancel a waiting one in the panel', function () {
    $stuck = CreativeJob::create(['kind' => 'image', 'engine' => 'comfyui', 'status' => 'running', 'title' => 'Stuck', 'input' => [], 'claimed_at' => now()->subHour()]);
    $waiting = CreativeJob::create(['kind' => 'image', 'engine' => 'comfyui', 'status' => 'queued', 'title' => 'Waiting', 'input' => ['prompt' => 'x']]);

    $this->actingAs($this->owner, 'marketer');
    $this->get('/marketer/ai/studio')->assertOk()->assertSee('Waiting')->assertSee('php artisan creative:work');
    $this->postJson("/marketer/ai/studio/{$stuck->id}/cancel")->assertNotFound();
    $this->postJson("/marketer/ai/studio/{$waiting->id}/cancel")->assertOk();

    ($this->worker)('POST', 'creative/worker/claim', ['worker' => 'pc'])->assertOk()->assertJsonPath('data', null);
    expect($stuck->refresh()->status)->toBe('failed')->and($waiting->refresh()->status)->toBe('cancelled');
});

it('fills a workflow from its placeholders and downloads what ComfyUI saved', function () {
    $dir = sys_get_temp_dir().'/creative-test-'.bin2hex(random_bytes(4));
    mkdir($dir);
    file_put_contents($dir.'/photo.json', json_encode(['1' => ['class_type' => 'Text', 'inputs' => ['text' => 'photo of {{prompt}}', 'width' => '{{width}}', 'seed' => '{{seed}}']],
        '2' => ['class_type' => 'SaveImage', 'inputs' => ['images' => ['1', 0]]]]));
    Http::fake([
        '*/prompt' => Http::response(['prompt_id' => 'abc']),
        '*/history/abc' => Http::response(['abc' => ['status' => ['status_str' => 'success'], 'outputs' => ['2' => ['images' => [['filename' => 'out.png', 'subfolder' => '', 'type' => 'output']]]]]]),
        '*/view*' => Http::response('PNGDATA'),
    ]);
    $comfy = new ComfyUi('http://comfy.test', $dir);

    expect($comfy->workflows())->toBe([['name' => 'photo', 'kind' => 'image', 'accepts' => ['prompt', 'seed', 'width']]]);
    $made = $comfy->run(['workflow' => 'photo', 'prompt' => 'a "rose"', 'width' => 768, 'seed' => 5], $dir);

    expect(file_get_contents($made['files'][0]))->toBe('PNGDATA')->and($made['seed'])->toBe(5);
    Http::assertSent(fn ($request) => ! str_ends_with($request->url(), '/prompt')
        || $request['prompt']['1']['inputs'] === ['text' => 'photo of a "rose"', 'width' => 768, 'seed' => 5]);
    expect(fn () => $comfy->run(['workflow' => '../../etc/passwd', 'prompt' => 'x'], $dir))->toThrow(RuntimeException::class);
    File::deleteDirectory($dir);
});

it('takes a file made on the owner\'s computer into the asset library and refuses anything that is not an image or video', function () {
    $post = fn (array $body) => $this->flushHeaders()->withHeaders(['Authorization' => 'Bearer '.$this->token, 'Accept' => 'application/json'])
        ->post('/api/internal/marketing/creative/assets', $body);

    $post(['title' => 'Script', 'file' => UploadedFile::fake()->create('x.php', 4, 'application/x-php')])->assertStatus(422);
    $post(['title' => 'Reel', 'file' => UploadedFile::fake()->image('reel.png', 64, 64), 'product_id' => 999999])->assertStatus(422);
    $done = $post(['title' => 'Eid poster', 'file' => UploadedFile::fake()->image('poster.png', 64, 64)])
        ->assertCreated()->assertJsonPath('data.status', 'succeeded')->assertJsonPath('data.engine', 'upload')->assertJsonPath('data.kind', 'image');

    Storage::disk('media')->assertExists($done->json('data.files.0.path'));
    ($this->claude)('GET', 'creative/jobs', ['status' => 'succeeded'])->assertOk()->assertJsonPath('data.0.title', 'Eid poster');
    ($this->worker)('POST', 'creative/assets', ['title' => 'From the worker token'])->assertForbidden();
});

it('hands the worker the QR code of the job\'s product, and none for a job without a product', function () {
    $product = Product::create(['type' => 'simple', 'name' => ['en' => 'Sponge', 'ar' => 'إسفنجة'], 'description' => ['en' => 'x'], 'slug' => 'sponge', 'sku' => 'SPONGE',
        'barcode' => app(BarcodeService::class)->generateUnique()]);
    QrCode::updateOrCreate(['owner_type' => Product::class, 'owner_id' => $product->id, 'affiliate_id' => null], ['url' => 'https://3alraf.test/ar/product/sponge', 'url_hash' => sha1('sponge'), 'path' => 'qr/p.png']);
    $own = Storage::disk('media')->url('products/a.jpg');
    ($this->claude)('POST', 'creative/jobs', ['kind' => 'image', 'title' => 'With product', 'preset' => 'square', 'sources' => [$own], 'product_id' => $product->id])->assertCreated();
    ($this->claude)('POST', 'creative/jobs', ['kind' => 'image', 'title' => 'No product', 'preset' => 'square', 'sources' => [$own]])->assertCreated();

    ($this->worker)('POST', 'creative/worker/claim', ['worker' => 'pc', 'capabilities' => $this->caps])->assertOk()->assertJsonPath('data.qr', media_url('qr/p.png'));
});

it('lays the QR code a job asks for (a category\'s), and refuses one the store did not generate', function () {
    $cat = Category::create(['name' => ['ar' => 'مكياج'], 'slug' => 'makeup', 'path' => '', 'depth' => 0, 'is_active' => true]);
    QrCode::create(['owner_type' => Category::class, 'owner_id' => $cat->id, 'url' => 'https://3alraf.test/ar/category/makeup', 'url_hash' => sha1('makeup'), 'path' => 'qr/c1.png']);
    $own = Storage::disk('media')->url('products/a.jpg');
    $job = ['kind' => 'image', 'title' => 'Category post', 'preset' => 'square', 'sources' => [$own]];

    ($this->claude)('POST', 'creative/jobs', $job + ['qr' => 'https://evil.example/qr.png'])->assertStatus(422);
    ($this->claude)('POST', 'creative/jobs', $job + ['qr' => Storage::disk('media')->url('qr/other.png')])->assertStatus(422);
    ($this->claude)('POST', 'creative/jobs', $job + ['qr' => Storage::disk('media')->url('qr/c1.png')])->assertCreated();

    ($this->worker)('POST', 'creative/worker/claim', ['worker' => 'pc', 'capabilities' => $this->caps])->assertOk()->assertJsonPath('data.qr', media_url('qr/c1.png'));
});
