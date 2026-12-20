<?php

use App\Jobs\SendPushChunk;
use App\Models\Admin;
use App\Models\Bundle;
use App\Models\Device;
use App\Models\FlashSale;
use App\Models\Product;
use App\Models\PushCampaign;
use App\Services\BarcodeService;
use App\Services\Push\FcmPushDispatcher;
use App\Services\Push\PushCampaignService;
use App\Services\Push\PushDispatcher;
use Database\Seeders\FoundationSeeder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    $this->seed(FoundationSeeder::class);
    $this->device = fn (string $locale) => Device::create(['token' => str_repeat($locale, 20), 'token_hash' => Device::hash(str_repeat($locale, 20)), 'platform' => 'web', 'locale' => $locale]);
});

it('sends an admin-written notification to each device in its language through FCM and drops dead tokens', function () {
    $key = openssl_pkey_new(['private_key_bits' => 2048]);
    openssl_pkey_export($key, $pem);
    $file = tempnam(sys_get_temp_dir(), 'sa');
    file_put_contents($file, json_encode(['project_id' => 'p1', 'client_email' => 'x@p1.iam', 'private_key' => $pem]));
    config(['mobile.push.driver' => 'fcm', 'services.firebase.credentials' => $file]);
    expect(app(PushDispatcher::class))->toBeInstanceOf(FcmPushDispatcher::class);

    $ar = ($this->device)('ar');
    $en = ($this->device)('en');
    $dead = ($this->device)('xx');
    $junk = ($this->device)('zz');
    Http::fake([
        'oauth2.googleapis.com/*' => Http::response(['access_token' => 'tok']),
        'fcm.googleapis.com/*' => fn ($req) => match ($req['message']['token']) {
            $dead->token => Http::response(['error' => ['details' => [['errorCode' => 'UNREGISTERED']]]], 404),
            $junk->token => Http::response(['error' => ['details' => [['errorCode' => 'INVALID_ARGUMENT']]]], 400),
            default => Http::response(['name' => 'ok']),
        },
    ]);

    $admin = Admin::where('is_super_admin', true)->first() ?? Admin::first();
    $this->actingAs($admin, 'admin')->postJson('/admin/push', ['title' => ['ar' => 'عرض', 'en' => 'Offer'], 'body' => ['ar' => 'خصم', 'en' => 'Sale'], 'url' => 'https://3alraf.com/x'])
        ->assertOk()->assertJsonPath('success', true);
    $this->actingAs($admin, 'admin')->postJson('/admin/push', ['title' => ['en' => 'Only en'], 'body' => ['en' => 'x']])->assertStatus(422);   // main locale required

    $c = PushCampaign::sole();
    expect([$c->sent_count, $c->failed_count])->toBe([2, 2])->and(Device::find($dead->id))->toBeNull()->and(Device::find($junk->id))->toBeNull();
    Http::assertSent(fn ($r) => str_contains($r->url(), 'projects/p1/messages:send') && $r['message']['token'] === $en->token
        && $r['message']['notification'] === ['title' => 'Offer', 'body' => 'Sale'] && $r['message']['webpush']['fcm_options']['link'] === 'https://3alraf.com/x' && $r->hasHeader('Authorization', 'Bearer tok'));
    Http::assertSent(fn ($r) => ($r['message']['token'] ?? null) === $ar->token && $r['message']['notification']['title'] === 'عرض');
    $this->actingAs($admin, 'admin')->get('/admin/push')->assertOk()->assertSee('عرض');
});

it('announces a running flash sale once, and not at all when switched off', function () {
    Queue::fake();
    ($this->device)('ar');
    $push = app(PushCampaignService::class);
    FlashSale::create(['name' => ['ar' => 'عرض الجمعة', 'en' => 'Friday'], 'starts_at' => now()->subHour(), 'ends_at' => now()->addDay(), 'is_active' => true]);
    FlashSale::create(['name' => ['ar' => 'قادم', 'en' => 'Later'], 'starts_at' => now()->addHour(), 'ends_at' => now()->addDay(), 'is_active' => true]);   // not started

    $push->saveAutoFlags(['bundle' => true, 'new_products' => true]);
    expect($push->runAuto())->toBe(0);
    $push->saveAutoFlags(['flash_sale' => true]);
    expect($push->runAuto())->toBe(1)->and($push->runAuto())->toBe(0);   // second run: already announced

    $c = PushCampaign::sole();
    expect($c->source)->toBe('flash_sale')->and($c->url)->toEndWith('/ar')->and($c->getTranslation('body', 'en'))->toContain('Friday')->and($c->getTranslation('body', 'ar'))->toContain('عرض الجمعة');
    Queue::assertPushed(SendPushChunk::class, 1);
});

it('keeps sending the chunk when FCM is unreachable for one device', function () {
    $key = openssl_pkey_new(['private_key_bits' => 2048]);
    openssl_pkey_export($key, $pem);
    $file = tempnam(sys_get_temp_dir(), 'sa');
    file_put_contents($file, json_encode(['project_id' => 'p1', 'client_email' => 'y@p1.iam', 'private_key' => $pem]));
    config(['mobile.push.driver' => 'fcm', 'services.firebase.credentials' => $file]);
    $a = ($this->device)('ar');
    ($this->device)('en');
    Http::fake([
        'oauth2.googleapis.com/*' => Http::response(['access_token' => 'tok']),
        'fcm.googleapis.com/*' => fn ($req) => $req['message']['token'] === $a->token
            ? throw new ConnectionException('timeout') : Http::response(['name' => 'ok']),
    ]);
    $c = app(PushCampaignService::class)->broadcast(['ar' => 'ع', 'en' => 'T'], ['ar' => 'ب', 'en' => 'B']);
    expect([$c->fresh()->sent_count, $c->fresh()->failed_count])->toBe([1, 1])->and(Device::count())->toBe(2);   // network failure keeps the token
});

it('announces a bundle switched on later and sends at most one new-products notice a day', function () {
    Queue::fake();
    ($this->device)('ar');
    $push = app(PushCampaignService::class);
    $old = Bundle::create(['name' => ['ar' => 'باقة', 'en' => 'Box'], 'slug' => 'box', 'price' => 100, 'is_active' => false]);
    $old->forceFill(['created_at' => now()->subWeek()])->saveQuietly();
    $old->update(['is_active' => true]);   // created a week ago, switched on now
    foreach (['a', 'b'] as $sku) {
        Product::create(['type' => 'simple', 'name' => ['ar' => 'منتج '.$sku, 'en' => 'Prod '.$sku], 'slug' => 'p-'.$sku, 'sku' => 'SKU-'.$sku, 'barcode' => app(BarcodeService::class)->generateUnique(), 'is_active' => true]);
    }

    expect($push->runAuto())->toBe(2)->and($push->runAuto())->toBe(0);
    expect(PushCampaign::pluck('source')->sort()->values()->all())->toBe(['bundle', 'new_products'])
        ->and(PushCampaign::where('source', 'new_products')->sole()->getTranslation('body', 'en'))->toContain('1 more');
});
