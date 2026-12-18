<?php

// Social publishing (owner decision 2026-12-13): connect Instagram / Facebook / TikTok in the marketer panel, Claude drafts social_content
// suggestions through the marketing API, approving one publishes it. Tokens are verified before saving, stored encrypted, never returned.

use App\DTOs\Marketing\MarketingTokenData;
use App\Models\MarketingSuggestion;
use App\Models\SocialAccount;
use App\Models\SocialPost;
use App\Services\Marketing\MarketingTokenService;
use App\Support\Marketing\SuggestionScopes;
use Database\Seeders\FoundationSeeder;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    $this->seed(FoundationSeeder::class);
    Cache::flush();
    config(['social.poll_seconds' => 0]);
    $this->owner = marketerOwner();
    $tok = app(MarketingTokenService::class)->create(new MarketingTokenData('mcp', ['marketing:read', SuggestionScopes::for('social_content')], null, null))[1];
    $this->api = fn (string $method, string $path, array $body = []) => $this->flushHeaders()->withHeaders(['Authorization' => 'Bearer '.$tok, 'Accept' => 'application/json'])
        ->json($method, '/api/internal/marketing/'.$path, $body);
    $this->draft = function (array $payload) {
        $id = ($this->api)('POST', 'suggestions/social_content', ['title' => 'Eid post', 'payload' => $payload])->assertCreated()->json('data.id');
        $this->flushHeaders()->actingAs($this->owner, 'marketer');   // back to the panel session

        return MarketingSuggestion::findOrFail($id);
    };
    $this->connectMeta = function () {
        Http::fake(['graph.facebook.com/*/123456789?fields=*' => Http::response(['id' => '123456789', 'name' => '3alraf', 'access_token' => 'PAGE-TOKEN-xxxxxxxxxxxxxxxx',
            'instagram_business_account' => ['id' => '178414', 'username' => 'alraf']])]);
        $this->actingAs($this->owner, 'marketer')->postJson('/marketer/social/facebook/connect', ['page_id' => '123456789', 'access_token' => 'SYSTEM-USER-TOKEN-xxxxxxxxxxxx'])->assertOk();
    };
});

it('renders the accounts page, the three setup guides and the posts log', function () {
    $this->actingAs($this->owner, 'marketer');
    $this->get('/marketer/social/accounts')->assertOk()->assertSee('data-social-account="instagram"', false)->assertSee('data-social-account="tiktok"', false)
        ->assertSee(route('marketer.social.tiktok.callback'), false);
    foreach (['facebook', 'instagram', 'tiktok'] as $p) {
        $this->get("/marketer/social/guide/$p")->assertOk()->assertSee(__('marketing.social.guides.'.$p.'.title'));
    }
    $this->get('/marketer/social/posts')->assertOk();
    $this->get('/marketer/social/guide/whatsapp')->assertNotFound();
});

it('verifies a Facebook token with Meta, stores it encrypted, finds the linked Instagram account and connects it without new input', function () {
    ($this->connectMeta)();
    $fb = SocialAccount::for('facebook');
    expect($fb->isConnected())->toBeTrue()->and($fb->credential('access_token'))->toBe('PAGE-TOKEN-xxxxxxxxxxxxxxxx')->and($fb->setting('instagram_user_id'))->toBe('178414')
        ->and(DB::table('social_accounts')->where('platform', 'facebook')->value('credentials'))->not->toContain('PAGE-TOKEN');
    Http::fake(['graph.facebook.com/*/178414?fields=*' => Http::response(['id' => '178414', 'username' => 'alraf'])]);
    $this->postJson('/marketer/social/instagram/connect', [])->assertOk();
    expect(SocialAccount::for('instagram')->account_name)->toBe('@alraf');
    $this->get('/marketer/social/accounts')->assertDontSee('PAGE-TOKEN')->assertDontSee('SYSTEM-USER-TOKEN');
});

it('finds an Instagram account linked to the Page after Facebook was connected', function () {
    Http::fake(['graph.facebook.com/*/123456789?fields=id*' => Http::response(['id' => '123456789', 'name' => '3alraf', 'access_token' => 'PAGE-TOKEN-xxxxxxxxxxxxxxxx'])]);
    $this->actingAs($this->owner, 'marketer')->postJson('/marketer/social/facebook/connect', ['page_id' => '123456789', 'access_token' => 'SYSTEM-USER-TOKEN-xxxxxxxxxxxx'])->assertOk();
    expect(SocialAccount::for('facebook')->setting('instagram_user_id'))->toBeNull();

    Http::fake(['graph.facebook.com/*/123456789?fields=instagram*' => Http::response(['instagram_business_account' => ['id' => '178414', 'username' => 'alraf']]),
        'graph.facebook.com/*/178414?fields=*' => Http::response(['id' => '178414', 'username' => 'alraf'])]);
    $this->postJson('/marketer/social/instagram/connect', [])->assertOk();
    expect(SocialAccount::for('instagram')->account_name)->toBe('@alraf')->and(SocialAccount::for('facebook')->setting('instagram_user_id'))->toBe('178414');
});

it('refuses a token Meta rejects and keeps the account disconnected', function () {
    Http::fake(['*' => Http::response(['error' => ['message' => 'Invalid OAuth access token.']], 400)]);
    $this->actingAs($this->owner, 'marketer')->postJson('/marketer/social/facebook/connect', ['page_id' => '123456789', 'access_token' => str_repeat('x', 30)])
        ->assertStatus(422)->assertJsonPath('message', 'Meta: Invalid OAuth access token.');
    expect(SocialAccount::for('facebook')->isConnected())->toBeFalse();
});

it('connects TikTok through OAuth with a one-time state', function () {
    $this->actingAs($this->owner, 'marketer');
    $url = $this->postJson('/marketer/social/tiktok/connect', ['client_key' => 'ck', 'client_secret' => 'cs', 'privacy_level' => 'SELF_ONLY', 'mode' => 'direct'])->assertOk()->json('redirect');
    parse_str(parse_url($url, PHP_URL_QUERY), $q);
    expect($url)->toStartWith('https://www.tiktok.com/v2/auth/authorize/')->and($q['redirect_uri'])->toBe(route('marketer.social.tiktok.callback'));

    $this->get('/marketer/social/tiktok/callback?code=c&state=wrong')->assertRedirect(route('marketer.social.accounts'))->assertSessionHas('error');
    Http::fake(['open.tiktokapis.com/v2/oauth/token/' => Http::response(['access_token' => 'act', 'refresh_token' => 'rft', 'expires_in' => 86400, 'open_id' => 'oid']),
        'open.tiktokapis.com/v2/user/info/*' => Http::response(['data' => ['user' => ['open_id' => 'oid', 'display_name' => '3alraf']], 'error' => ['code' => 'ok']])]);
    $this->get('/marketer/social/tiktok/callback?code=c&state='.$q['state'])->assertSessionHas('success');
    $tt = SocialAccount::for('tiktok');
    expect($tt->isConnected())->toBeTrue()->and($tt->account_name)->toBe('3alraf')->and($tt->credential('refresh_token'))->toBe('rft')->and($tt->credential('state'))->toBeNull();
    $this->get('/marketer/social/tiktok/callback?code=c&state='.$q['state'])->assertSessionHas('error');   // state is single-use
});

it('publishes an approved Facebook post with photos, and records the post', function () {
    ($this->connectMeta)();
    $s = ($this->draft)(['platform' => 'facebook', 'format' => 'post', 'caption' => ['ar' => 'عيد سعيد', 'en' => 'Happy Eid'], 'hashtags' => ['eid'],
        'media' => ['https://3alraf.test/m/a.jpg', 'https://3alraf.test/m/b.jpg']]);
    Http::fake(['graph.facebook.com/*/123456789/photos' => Http::sequence()->push(['id' => 'p1'])->push(['id' => 'p2']),
        'graph.facebook.com/*/123456789/feed' => Http::response(['id' => '123456789_99']),
        'graph.facebook.com/*/123456789_99*' => Http::response(['permalink_url' => 'https://www.facebook.com/3alraf/posts/99'])]);

    $this->postJson("/marketer/suggestions/{$s->id}/approve")->assertOk()->assertJsonPath('message', __('marketing.social.approved_published'));

    $post = SocialPost::query()->where('suggestion_id', $s->id)->firstOrFail();
    expect($post->status)->toBe('published')->and($post->external_id)->toBe('123456789_99')->and($post->permalink)->toBe('https://www.facebook.com/3alraf/posts/99')
        ->and($s->fresh()->status->value)->toBe('applied');
    Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/feed') && str_contains($r['message'], "عيد سعيد\n\nHappy Eid\n\n#eid")
        && json_decode($r['attached_media'], true) === [['media_fbid' => 'p1'], ['media_fbid' => 'p2']] && $r->hasHeader('Authorization', 'Bearer PAGE-TOKEN-xxxxxxxxxxxxxxxx'));
    $this->get('/marketer/social/posts')->assertSee('https://www.facebook.com/3alraf/posts/99', false);
});

it('publishes an Instagram reel after the container is processed', function () {
    ($this->connectMeta)();
    Http::fake(['graph.facebook.com/*/178414?fields=*' => Http::response(['id' => '178414', 'username' => 'alraf'])]);
    $this->postJson('/marketer/social/instagram/connect', [])->assertOk();
    $s = ($this->draft)(['platform' => 'instagram', 'format' => 'reel', 'caption' => ['ar' => 'ريل'], 'media' => ['https://3alraf.test/m/r.mp4']]);
    Http::fake(['graph.facebook.com/*/178414/media' => Http::response(['id' => 'c1']),
        'graph.facebook.com/*/c1*' => Http::sequence()->push(['status_code' => 'IN_PROGRESS'])->push(['status_code' => 'FINISHED']),
        'graph.facebook.com/*/178414/media_publish' => Http::response(['id' => 'ig1']),
        'graph.facebook.com/*/ig1*' => Http::response(['permalink' => 'https://www.instagram.com/reel/x/'])]);
    $this->postJson("/marketer/suggestions/{$s->id}/approve")->assertOk();
    expect(SocialPost::query()->where('suggestion_id', $s->id)->value('status'))->toBe('published');
    Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/178414/media') && $r['media_type'] === 'REELS' && $r['video_url'] === 'https://3alraf.test/m/r.mp4');
});

it('records a platform failure without throwing and lets a publisher retry it', function () {
    ($this->connectMeta)();
    $s = ($this->draft)(['platform' => 'facebook', 'format' => 'post', 'caption' => ['ar' => 'نص']]);
    Http::fake(['graph.facebook.com/*/feed' => Http::sequence()->push(['error' => ['message' => '(#200) permission']], 403)->push(['id' => '1_2']),
        'graph.facebook.com/*/1_2?*' => Http::response(['permalink_url' => 'https://www.facebook.com/1_2'])]);
    $this->postJson("/marketer/suggestions/{$s->id}/approve")->assertOk();
    $post = SocialPost::query()->where('suggestion_id', $s->id)->firstOrFail();
    expect($post->status)->toBe('failed')->and($post->error)->toContain('(#200) permission');

    $this->postJson("/marketer/social/posts/{$post->id}/retry")->assertOk();
    expect($post->fresh()->status)->toBe('published')->and($post->fresh()->attempts)->toBe(2);
    $this->postJson("/marketer/social/posts/{$post->id}/retry")->assertStatus(409);   // never re-sends a published post
});

it('blocks approval of posts a platform cannot take, and of platforms that are not connected', function () {
    ($this->api)('POST', 'suggestions/social_content', ['title' => 'No media', 'payload' => ['platform' => 'instagram', 'format' => 'post', 'caption' => ['ar' => 'x']]])
        ->assertStatus(422)->assertJsonValidationErrors(['payload.media']);
    ($this->api)('POST', 'suggestions/social_content', ['title' => 'Two videos', 'payload' => ['platform' => 'tiktok', 'format' => 'video', 'caption' => ['ar' => 'x'],
        'media' => ['https://3alraf.test/a.mp4', 'https://3alraf.test/b.mp4']]])->assertStatus(422);
    $tiktok = ($this->draft)(['platform' => 'tiktok', 'format' => 'video', 'caption' => ['ar' => 'x'], 'media' => ['https://3alraf.test/v.mp4']]);
    $this->postJson("/marketer/suggestions/{$tiktok->id}/approve")->assertStatus(422)->assertJsonPath('message', __('marketing.social.errors.not_connected', ['platform' => 'tiktok']));
    expect(SocialPost::count())->toBe(0)->and($tiktok->fresh()->status->value)->toBe('pending');
});

it('keeps connecting and publishing to marketer-owner, and the API never exposes a token', function () {
    ($this->connectMeta)();
    $m = makeMarketer([], 'marketer');
    $s = ($this->draft)(['platform' => 'facebook', 'format' => 'post', 'caption' => ['ar' => 'x']]);
    $this->actingAs($m, 'marketer')->get('/marketer/social/accounts')->assertOk()->assertDontSee('name="access_token"', false);
    $this->postJson('/marketer/social/facebook/connect', ['page_id' => '1', 'access_token' => str_repeat('x', 30)])->assertForbidden();
    $this->postJson("/marketer/suggestions/{$s->id}/approve")->assertForbidden();

    $r = ($this->api)('GET', 'social/accounts')->assertOk();
    expect(collect($r->json('data'))->firstWhere('platform', 'facebook'))->toMatchArray(['connected' => true, 'name' => '3alraf'])->and($r->getContent())->not->toContain('TOKEN');
});

it('follows TikTok Direct Post rules: asks creator_info first, sends the brand toggles, and refuses a privacy the creator cannot use', function () {
    SocialAccount::for('tiktok')->fill(['status' => 'connected', 'account_id' => 'oid', 'account_name' => '3alraf', 'credentials' => ['access_token' => 'act'],
        'settings' => ['mode' => 'direct', 'privacy_level' => 'PUBLIC_TO_EVERYONE'], 'token_expires_at' => now()->addDay()])->save();
    $this->actingAs($this->owner, 'marketer');
    $s = ($this->draft)(['platform' => 'tiktok', 'format' => 'post', 'caption' => ['ar' => 'صور'], 'media' => ['https://3alraf.test/m/a.jpg']]);
    Http::fake(['open.tiktokapis.com/v2/post/publish/creator_info/query/' => Http::response(['data' => ['privacy_level_options' => ['SELF_ONLY']], 'error' => ['code' => 'ok']]),
        'open.tiktokapis.com/v2/post/publish/content/init/' => Http::response(['data' => ['publish_id' => 'pub1'], 'error' => ['code' => 'ok']]),
        'open.tiktokapis.com/v2/post/publish/status/fetch/' => Http::response(['data' => ['status' => 'PUBLISH_COMPLETE'], 'error' => ['code' => 'ok']])]);

    $this->postJson("/marketer/suggestions/{$s->id}/approve")->assertOk();   // PUBLIC_TO_EVERYONE is not offered: refused before any upload
    $post = SocialPost::query()->where('suggestion_id', $s->id)->firstOrFail();
    expect($post->status)->toBe('failed')->and($post->error)->toContain('SELF_ONLY');
    Http::assertNotSent(fn (HttpRequest $r) => str_contains($r->url(), 'content/init'));

    SocialAccount::for('tiktok')->update(['settings' => ['mode' => 'direct', 'privacy_level' => 'SELF_ONLY']]);
    $this->postJson("/marketer/social/posts/{$post->id}/retry")->assertOk();
    expect($post->fresh()->status)->toBe('published');
    Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), 'content/init/') && $r['post_info']['privacy_level'] === 'SELF_ONLY'
        && $r['post_info']['brand_content_toggle'] === false && $r['post_info']['brand_organic_toggle'] === false && $r['post_mode'] === 'DIRECT_POST');
});

it('shows TikTok\'s error code next to its generic guidelines message', function () {
    SocialAccount::for('tiktok')->fill(['status' => 'connected', 'account_id' => 'oid', 'account_name' => '3alraf', 'credentials' => ['access_token' => 'act'],
        'settings' => ['mode' => 'direct', 'privacy_level' => 'SELF_ONLY'], 'token_expires_at' => now()->addDay()])->save();
    $this->actingAs($this->owner, 'marketer');
    $s = ($this->draft)(['platform' => 'tiktok', 'format' => 'post', 'caption' => ['ar' => 'صور'], 'media' => ['https://3alraf.test/m/a.jpg']]);
    Http::fake(['open.tiktokapis.com/v2/post/publish/creator_info/query/' => Http::response(['data' => ['privacy_level_options' => ['SELF_ONLY']], 'error' => ['code' => 'ok']]),
        'open.tiktokapis.com/v2/post/publish/content/init/' => Http::response(['error' => ['code' => 'unaudited_client_can_only_post_to_private_accounts',
            'message' => 'Please review our integration guidelines at https://developers.tiktok.com/doc/content-sharing-guidelines/']], 403)]);

    $this->postJson("/marketer/suggestions/{$s->id}/approve")->assertOk();
    expect(SocialPost::query()->where('suggestion_id', $s->id)->value('error'))->toContain('[unaudited_client_can_only_post_to_private_accounts]');
});

it('deletes creative studio files 3 days after publishing, and keeps catalog images and files a newer or pending post uses', function () {
    Storage::fake('media');
    config(['filesystems.disks.media.url' => 'https://3alraf.test/media']);
    $disk = Storage::disk('media');
    foreach (['creative/old.jpg', 'creative/shared.jpg', 'creative/new.jpg', 'creative/pending.jpg', 'catalog/p.jpg'] as $f) {
        $disk->put($f, 'x');
    }
    $u = fn (string $f) => 'https://3alraf.test/media/'.$f;
    $post = function (array $media, ?int $daysAgo) {
        $s = ($this->draft)(['platform' => 'facebook', 'format' => 'post', 'caption' => ['ar' => 'x'], 'media' => $media]);
        if ($daysAgo !== null) {
            $s->forceFill(['status' => 'applied'])->save();   // a published post's suggestion is applied, no longer open
            SocialPost::create(['suggestion_id' => $s->id, 'platform' => 'facebook', 'status' => 'published', 'published_at' => now()->subDays($daysAgo)]);
        }
    };
    $this->actingAs($this->owner, 'marketer');
    $post([$u('creative/old.jpg'), $u('creative/shared.jpg'), $u('catalog/p.jpg')], 4);
    $post([$u('creative/new.jpg'), $u('creative/shared.jpg')], 1);
    $post([$u('creative/pending.jpg')], null);

    $this->artisan('social:prune-media')->expectsOutput('Removed: 1')->assertSuccessful();

    expect($disk->exists('creative/old.jpg'))->toBeFalse();
    foreach (['creative/shared.jpg', 'creative/new.jpg', 'creative/pending.jpg', 'catalog/p.jpg'] as $f) {
        expect($disk->exists($f))->toBeTrue();
    }
});
