<?php

// Social publishing (owner decision 2026-12-13): connect Instagram / Facebook / TikTok in the marketer panel, Claude drafts social_content
// suggestions through the marketing API, approving one publishes it. Tokens are verified before saving, stored encrypted, never returned.

use App\DTOs\Marketing\MarketingTokenData;
use App\Jobs\PublishSocialPostJob;
use App\Models\Category;
use App\Models\MarketingSuggestion;
use App\Models\Product;
use App\Models\SocialAccount;
use App\Models\SocialPost;
use App\Services\Marketing\MarketingTokenService;
use App\Services\Social\SocialConnections;
use App\Services\Social\SocialPublisher;
use App\Support\Marketing\SuggestionScopes;
use Carbon\CarbonInterface;
use Database\Seeders\FoundationSeeder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Arr;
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
    // a Facebook text post approved in the panel; $payload / $body add e.g. a publish time or a target. Returns its SocialPost.
    $this->approved = function (array $payload = [], array $body = []) {
        ($this->connectMeta)();
        Http::preventStrayRequests();
        $id = ($this->api)('POST', 'suggestions/social_content', $body + ['title' => 'Campaign post',
            'payload' => $payload + ['platform' => 'facebook', 'format' => 'post', 'caption' => ['ar' => 'نص']]])->assertCreated()->json('data.id');
        $this->flushHeaders()->actingAs($this->owner, 'marketer')->postJson("/marketer/suggestions/{$id}/approve")->assertOk();

        return SocialPost::query()->where('suggestion_id', $id)->firstOrFail();
    };
    $this->feedCalls = fn () => Http::recorded(fn (HttpRequest $r) => str_ends_with($r->url(), '/feed'))->count();
    // social:hand-over-facebook: Facebook's side (an id for whatever it is given, and its lists: $this->held = scheduled posts, $this->out = published
    // posts; $answers go first) ...
    $this->held = $this->out = [];
    $this->facebook = function (array $answers = []) {
        ($this->connectMeta)();
        Http::preventStrayRequests();
        Http::fake($answers + ['graph.facebook.com/*/123456789/photos' => Http::response(['id' => 'photo1']), 'rupload.facebook.com/*' => Http::response(['success' => true]),
            'graph.facebook.com/*/123456789/video_reels' => fn (HttpRequest $r) => Http::response($r['upload_phase'] === 'start' ? ['video_id' => '777'] : ['success' => true, 'post_id' => '888']),
            'graph.facebook.com/*/123456789/feed' => Http::response(['id' => '123456789_1']), 'graph.facebook.com/*/123456789/scheduled_posts?*' => fn () => Http::response(['data' => $this->held]),
            'graph.facebook.com/*/123456789/published_posts?*' => fn () => Http::response(['data' => $this->out])]);
    };
    // ... and a Facebook post for later, written straight to its table: $payload is its content, $row its other columns
    $this->later = fn (CarbonInterface $at, array $payload = [], array $row = []) => SocialPost::create($row + ['platform' => 'facebook', 'status' => 'queued', 'scheduled_at' => $at,
        'suggestion_id' => ($this->draft)($payload + ['platform' => 'facebook', 'format' => 'post', 'caption' => ['ar' => 'نص '.$at->toDateTimeString()]])->id]);
    $this->listCalls = fn (string $list = 'scheduled_posts') => Http::recorded(fn (HttpRequest $r) => str_contains($r->url(), "/{$list}?"))->map(fn (array $call) => $call[0]->url())->values();
    // automatic posting switched off (a manual platform), and a post with a picture for such a platform
    $this->manual = fn (string $platform, bool $on = true) => app(SocialConnections::class)->setAutomatic(SocialAccount::for($platform), ! $on);
    $this->byHand = fn (string $platform, ?CarbonInterface $at, array $row = []) => ($this->later)(now(), ['platform' => $platform, 'caption' => ['ar' => 'نص '.uniqid()],
        'media' => ['https://3alraf.test/m/a.jpg']], $row + ['platform' => $platform, 'scheduled_at' => $at]);
    // social:import-campaign: one valid row (a Facebook text post on 5 Jan 2027, 10:00 Cairo) and the JSON file of a list of rows
    $this->row = fn (string $key, array $over = []) => $over + ['key' => $key, 'title' => 'New year '.$key, 'platform' => 'facebook', 'format' => 'post',
        'caption' => ['ar' => 'كل سنة وأنتم طيبين'], 'hashtags' => ['ع_الرف'], 'scheduled_at' => '2027-01-05 10:00', 'campaign' => 'q1-2027'];
    $this->campaignFile = function (array $rows) {
        file_put_contents($file = tempnam(sys_get_temp_dir(), 'campaign'), json_encode($rows));

        return $file;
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

it('keeps the switch of Facebook as it was set while Meta was asked for the Instagram account', function () {
    SocialAccount::for('facebook')->fill(['status' => 'connected', 'account_id' => '123456789', 'credentials' => ['access_token' => 'PAGE-TOKEN-xxxxxxxxxxxxxxxx']])->save();
    Http::fake(['graph.facebook.com/*/123456789?fields=instagram*' => function () {
        ($this->manual)('facebook');   // in another tab, at that moment

        return Http::response(['instagram_business_account' => ['id' => '178414', 'username' => 'alraf']]);
    }, 'graph.facebook.com/*/178414?fields=*' => Http::response(['id' => '178414', 'username' => 'alraf'])]);

    $this->actingAs($this->owner, 'marketer')->postJson('/marketer/social/instagram/connect', [])->assertOk();

    expect(SocialAccount::for('facebook'))->isManual()->toBeTrue()->setting('instagram_user_id')->toBe('178414');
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

    $this->postJson("/marketer/social/posts/{$post->id}/retry")->assertOk()->assertJsonMissingPath('redirect');   // the log reloads where it is: its filter stays
    expect($post->fresh()->status)->toBe('published')->and($post->fresh()->attempts)->toBe(2);
    $this->postJson("/marketer/social/posts/{$post->id}/retry")->assertStatus(409);   // never re-sends a published post
});

it('narrows the posts log to one platform and one status', function () {
    $post = fn (string $platform, string $status) => SocialPost::create(['platform' => $platform, 'status' => $status,   // one post per suggestion
        'suggestion_id' => ($this->draft)(['platform' => $platform, 'format' => 'post', 'caption' => ['ar' => "نص {$status}"], 'media' => ['https://3alraf.test/m/a.jpg']])->id]);
    [$fb, $ig, $igDone, $fbFailed, $fbHeld] = [$post('facebook', 'published'), $post('instagram', 'failed'), $post('instagram', 'published'), $post('facebook', 'failed'), $post('facebook', 'scheduled')];
    $this->get('/marketer/social/posts')->assertOk()->assertSee("data-social-post=\"{$fb->id}\"", false)->assertSee("data-social-post=\"{$ig->id}\"", false);
    $this->get('/marketer/social/posts?platform=instagram&status=failed')->assertOk()->assertSee("data-social-post=\"{$ig->id}\"", false)
        ->assertDontSee("data-social-post=\"{$fb->id}\"", false)->assertDontSee("data-social-post=\"{$igDone->id}\"", false)->assertDontSee("data-social-post=\"{$fbFailed->id}\"", false);
    $this->get('/marketer/social/posts?status=scheduled')->assertOk()->assertSee("data-social-post=\"{$fbHeld->id}\"", false)->assertDontSee("data-social-post=\"{$fb->id}\"", false);
    $this->get('/marketer/social/posts?platform=x&status[]=y')->assertOk()->assertSee("data-social-post=\"{$fb->id}\"", false);   // unknown values = no filter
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

it('deletes creative studio files 3 days after publishing, and keeps catalog images and files a newer, pending or not yet published post uses', function () {
    Storage::fake('media');
    config(['filesystems.disks.media.url' => 'https://3alraf.test/media']);
    $disk = Storage::disk('media');
    foreach (['creative/old.jpg', 'creative/shared.jpg', 'creative/new.jpg', 'creative/pending.jpg', 'creative/held.jpg', 'creative/hand.jpg', 'catalog/p.jpg'] as $f) {
        $disk->put($f, 'x');
    }
    $u = fn (string $f) => 'https://3alraf.test/media/'.$f;
    $post = function (array $media, ?int $daysAgo, array $row = []) {
        $s = ($this->draft)(['platform' => 'facebook', 'format' => 'post', 'caption' => ['ar' => 'x'], 'media' => $media]);
        if ($daysAgo !== null) {
            $s->forceFill(['status' => 'applied'])->save();   // a published post's suggestion is applied, no longer open
            SocialPost::create($row + ['suggestion_id' => $s->id, 'platform' => 'facebook', 'status' => 'published', 'published_at' => now()->subDays($daysAgo)]);
        }
    };
    $this->actingAs($this->owner, 'marketer');
    $post([$u('creative/old.jpg'), $u('creative/shared.jpg'), $u('creative/hand.jpg'), $u('catalog/p.jpg')], 4);
    $post([$u('creative/new.jpg'), $u('creative/shared.jpg')], 1);
    $post([$u('creative/pending.jpg')], null);
    $post([$u('creative/held.jpg')], 4, ['status' => 'scheduled', 'scheduled_at' => now()->subDays(4), 'published_at' => null]);   // Facebook has it, but nobody knows yet that it is out

    ($this->manual)('tiktok');
    $post([$u('creative/hand.jpg')], 4, ['platform' => 'tiktok', 'status' => 'queued', 'scheduled_at' => now()->subDays(4), 'published_at' => null]);   // its day has passed, but nobody has uploaded it yet

    $this->artisan('social:prune-media')->expectsOutput('Removed: 1')->assertSuccessful();

    expect($disk->exists('creative/old.jpg'))->toBeFalse();
    foreach (['creative/shared.jpg', 'creative/new.jpg', 'creative/pending.jpg', 'creative/held.jpg', 'creative/hand.jpg', 'catalog/p.jpg'] as $f) {
        expect($disk->exists($f))->toBeTrue();
    }
});

// ---------------------------------------------------------------- scheduled publishing (social:publish-due, every 5 minutes)

it('sends a scheduled post when its time has come, never before and never twice', function () {
    Http::fake(['graph.facebook.com/*/feed' => Http::response(['id' => '1_2'])]);
    $post = ($this->approved)(['suggested_publish_at' => now()->addHour()->format('Y-m-d H:i:s')]);

    $this->artisan('social:publish-due')->assertSuccessful();
    expect($post->fresh())->status->toBe('queued')->scheduled_at->not->toBeNull()->and(($this->feedCalls)())->toBe(0);

    $this->travel(61)->minutes();
    $this->artisan('social:publish-due')->assertSuccessful();
    expect($post->fresh())->status->toBe('published')->external_id->toBe('1_2')->attempts->toBe(1);

    $this->artisan('social:publish-due')->assertSuccessful();
    PublishSocialPostJob::dispatchSync($post->id);   // a delayed job queued before this command existed fires for the same post
    expect(($this->feedCalls)())->toBe(1);
});

it('does not send a post that another run is already sending', function () {
    Http::fake(['graph.facebook.com/*/feed' => Http::response(['id' => '1_2'])]);
    $post = ($this->approved)(['suggested_publish_at' => now()->addHour()->format('Y-m-d H:i:s')]);
    $this->travel(61)->minutes();
    $post->update(['status' => 'publishing']);

    $this->artisan('social:publish-due')->assertSuccessful();
    PublishSocialPostJob::dispatchSync($post->id);

    expect($post->fresh()->status)->toBe('publishing')->and(($this->feedCalls)())->toBe(0);
});

it('tries a refused scheduled post 3 times, 15 minutes apart, then marks it failed', function () {
    Http::fake(['graph.facebook.com/*/feed' => Http::response(['error' => ['message' => '(#368) temporarily blocked']], 400)]);
    $post = ($this->approved)(['suggested_publish_at' => now()->addHour()->format('Y-m-d H:i:s')]);
    $this->travel(61)->minutes();

    $this->artisan('social:publish-due');
    expect($post->fresh())->status->toBe('queued')->attempts->toBe(1)->error->toContain('(#368)');
    $this->artisan('social:publish-due');
    expect($post->fresh()->attempts)->toBe(1);   // too soon for the second try

    $this->travel(16)->minutes();
    $this->artisan('social:publish-due');
    expect($post->fresh())->status->toBe('queued')->attempts->toBe(2);

    $this->travel(16)->minutes();
    $this->artisan('social:publish-due');
    expect($post->fresh())->status->toBe('failed')->attempts->toBe(3)->error->toContain('(#368)');

    $this->travel(16)->minutes();
    $this->artisan('social:publish-due');
    expect(($this->feedCalls)())->toBe(3);
});

it('fails a scheduled post at once, without another try, when the call may have posted', function (?int $status) {
    Http::fake(['graph.facebook.com/*/feed' => $status ? Http::response(['error' => ['message' => 'An unknown error occurred']], $status) : Http::failedConnection()]);
    $post = ($this->approved)(['suggested_publish_at' => now()->addHour()->format('Y-m-d H:i:s')]);
    $this->travel(61)->minutes();

    $this->artisan('social:publish-due');
    $this->travel(16)->minutes();
    $this->artisan('social:publish-due');

    expect($post->fresh())->status->toBe('failed')->attempts->toBe(1)->error->not->toContain('123456789')   // the text of a dropped connection ends with the address
        ->and(($this->feedCalls)())->toBe(1);
})->with(['the connection dropped' => [null], 'the platform answered with a server error' => [500]]);

it('keeps a post published when only the permalink lookup fails', function () {
    Http::fake(['graph.facebook.com/*/feed' => Http::response(['id' => '1_2']), 'graph.facebook.com/*/1_2?*' => Http::failedConnection()]);

    $post = ($this->approved)();

    expect($post->fresh())->status->toBe('published')->permalink->toBe('https://www.facebook.com/1_2');
});

it('marks a post left publishing by a killed run as failed instead of sending it again', function () {
    Http::fake(['graph.facebook.com/*/feed' => Http::response(['id' => '1_2'])]);
    $post = ($this->approved)(['suggested_publish_at' => now()->addHour()->format('Y-m-d H:i:s')]);
    $post->update(['status' => 'publishing']);
    $this->travel(91)->minutes();

    $this->artisan('social:publish-due')->assertSuccessful();

    expect($post->fresh())->status->toBe('failed')->error->toBe(__('marketing.social.errors.interrupted'))->and(($this->feedCalls)())->toBe(0);
});

it('holds a post back while its product is not active, shows why in the posts list, and sends it once the product is active', function () {
    Http::fake(['graph.facebook.com/*/feed' => Http::response(['id' => '1_2'])]);
    $product = Product::create(['type' => 'simple', 'name' => ['ar' => 'ساعة'], 'slug' => 'watch', 'sku' => 'W1', 'price' => 100, 'is_active' => false]);

    $post = ($this->approved)([], ['target_entity_type' => 'product', 'target_entity_id' => $product->id]);   // approved to go out now
    $this->artisan('social:publish-due')->assertSuccessful();

    $why = __('marketing.social.errors.product_inactive');
    expect($post->fresh())->status->toBe('queued')->attempts->toBe(0)->error->toBe($why)->and(($this->feedCalls)())->toBe(0);
    $this->get('/marketer/social/posts')->assertOk()->assertSee($why);

    $product->update(['is_active' => true]);
    $this->artisan('social:publish-due')->assertSuccessful();

    expect($post->fresh())->status->toBe('published')->error->toBeNull()->and(($this->feedCalls)())->toBe(1);
});

it('holds a scheduled post back while its category is not active', function () {
    Http::fake(['graph.facebook.com/*/feed' => Http::response(['id' => '1_2'])]);
    $category = Category::create(['name' => ['ar' => 'ساعات'], 'slug' => 'watches', 'path' => '', 'depth' => 0, 'is_active' => false]);
    $post = ($this->approved)(['suggested_publish_at' => now()->addHour()->format('Y-m-d H:i:s')], ['target_entity_type' => 'category', 'target_entity_id' => $category->id]);
    $this->travel(61)->minutes();

    $this->artisan('social:publish-due')->assertSuccessful();
    expect($post->fresh())->status->toBe('queued')->error->toBe(__('marketing.social.errors.category_inactive'));

    $category->update(['is_active' => true]);
    $this->artisan('social:publish-due')->assertSuccessful();
    expect($post->fresh()->status)->toBe('published');
});

it('puts a failed post back in the queue when Retry finds its product not active, and sends it once the product is active', function () {
    Http::fake(['graph.facebook.com/*/feed' => Http::response(['id' => '1_2'])]);
    $product = Product::create(['type' => 'simple', 'name' => ['ar' => 'ساعة'], 'slug' => 'watch', 'sku' => 'W1', 'price' => 100, 'is_active' => false]);
    $post = ($this->approved)([], ['target_entity_type' => 'product', 'target_entity_id' => $product->id]);
    $post->update(['status' => 'failed']);   // an earlier try failed, and the product is off when a person presses Retry

    $this->postJson("/marketer/social/posts/{$post->id}/retry")->assertOk();
    expect($post->fresh())->status->toBe('queued')->error->toBe(__('marketing.social.errors.product_inactive'))->and(($this->feedCalls)())->toBe(0);

    $product->update(['is_active' => true]);
    $this->artisan('social:publish-due')->assertSuccessful();
    expect($post->fresh()->status)->toBe('published');
});

it('leaves a scheduled post alone when it was moved to a later time after the run listed it', function () {
    Http::fake(['graph.facebook.com/*/feed' => Http::response(['id' => '1_2'])]);
    $post = ($this->approved)(['suggested_publish_at' => now()->addHour()->format('Y-m-d H:i:s')]);

    // social:publish-due had the post in its list of due posts, then a campaign re-import gave it a later time
    expect(app(SocialPublisher::class)->attempt($post->id, true))->toBeFalse()
        ->and($post->fresh())->status->toBe('queued')->attempts->toBe(0)->and(($this->feedCalls)())->toBe(0);
});

// ---------------------------------------------------------------- Facebook's own scheduled posts (social:hand-over-facebook, every 5 minutes)

it('gives a queued Facebook post to Facebook as a scheduled post, and nothing sends it again', function () {
    $this->travelTo('2026-12-26 09:00:00');
    ($this->facebook)(['graph.facebook.com/*/photos' => Http::sequence()->push(['id' => 'p1'])->push(['id' => 'p2'])]);
    $post = ($this->later)(now()->addHours(3), ['caption' => ['ar' => 'عيد سعيد'], 'hashtags' => ['eid'], 'media' => ['https://3alraf.test/m/a.jpg', 'https://3alraf.test/m/b.jpg']]);

    $this->artisan('social:hand-over-facebook')->assertSuccessful();

    expect($post->fresh())->status->toBe('scheduled')->external_id->toBe('123456789_1')->permalink->toBeNull()->published_at->toBeNull()->attempts->toBe(0)
        ->and($post->fresh()->scheduled_at->toDateTimeString())->toBe('2026-12-26 12:00:00');
    foreach (['https://3alraf.test/m/a.jpg', 'https://3alraf.test/m/b.jpg'] as $url) {
        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/photos') && $r->data() == ['url' => $url, 'published' => 'false', 'temporary' => 'true']);
    }
    Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/feed') && $r->hasHeader('Authorization', 'Bearer PAGE-TOKEN-xxxxxxxxxxxxxxxx') && $r->data() == [
        'message' => "عيد سعيد\n\n#eid", 'attached_media' => '[{"media_fbid":"p1"},{"media_fbid":"p2"}]',
        'published' => 'false', 'scheduled_publish_time' => strtotime('2026-12-26 12:00:00'), 'unpublished_content_type' => 'SCHEDULED']);

    $this->artisan('social:hand-over-facebook');
    $this->travelTo('2026-12-26 12:01:00');
    $this->artisan('social:publish-due')->assertSuccessful();
    PublishSocialPostJob::dispatchSync($post->id);
    $this->postJson("/marketer/social/posts/{$post->id}/retry")->assertStatus(409);
    expect(($this->feedCalls)())->toBe(1)->and($post->fresh()->status)->toBe('scheduled');
});

it('schedules every kind of Facebook post with the call it needs', function (array $payload, string $endpoint, array $content, string $id) {
    $this->travelTo('2026-12-26 09:00:00');
    ($this->facebook)();
    $post = ($this->later)(now()->addHours(3), $payload + ['caption' => ['ar' => 'نص']]);

    $this->artisan('social:hand-over-facebook')->assertSuccessful();

    $call = Http::recorded(fn (HttpRequest $r) => str_ends_with($r->url(), '/123456789/'.$endpoint))->sole()[0];
    expect($call->data())->toEqual($content + ['published' => 'false', 'scheduled_publish_time' => strtotime('2026-12-26 12:00:00'), 'unpublished_content_type' => 'SCHEDULED'])
        ->and($post->fresh())->status->toBe('scheduled')->external_id->toBe($id);
})->with([
    'one picture' => [['media' => ['https://3alraf.test/m/a.jpg']], 'feed', ['message' => 'نص', 'attached_media' => '[{"media_fbid":"photo1"}]'], '123456789_1'],
    'a link' => [['link' => 'https://3alraf.test/offers'], 'feed', ['message' => 'نص', 'link' => 'https://3alraf.test/offers'], '123456789_1'],
]);

it('schedules a Facebook video as a reel: a draft, its file, then its text and time', function () {
    $this->travelTo('2026-12-26 09:00:00');
    ($this->facebook)();
    $post = ($this->later)(now()->addHours(3), ['format' => 'video', 'caption' => ['ar' => 'نص'], 'media' => ['https://3alraf.test/m/v.mp4']]);

    $this->artisan('social:hand-over-facebook')->assertSuccessful();

    [$start, $upload, $finish] = Http::recorded(fn (HttpRequest $r) => str_contains($r->url(), 'rupload') || str_ends_with($r->url(), '/123456789/video_reels'))->pluck(0)->all();
    expect($start->data())->toBe(['upload_phase' => 'start'])
        ->and($upload->url())->toBe('https://rupload.facebook.com/video-upload/v24.0/777')
        ->and($upload->header('file_url'))->toBe(['https://3alraf.test/m/v.mp4'])->and($upload->header('Authorization'))->toBe(['OAuth PAGE-TOKEN-xxxxxxxxxxxxxxxx'])
        ->and($finish->data())->toEqual(['upload_phase' => 'finish', 'video_id' => '777', 'description' => 'نص', 'video_state' => 'SCHEDULED', 'scheduled_publish_time' => strtotime('2026-12-26 12:00:00')])
        ->and($post->fresh())->status->toBe('scheduled')->external_id->toBe('123456789_888');
});

it('publishes a Facebook video at its time as a reel when Facebook was not given it before', function () {
    ($this->facebook)();
    $post = ($this->later)(now(), ['format' => 'video', 'media' => ['https://3alraf.test/m/v.mp4']]);

    $this->artisan('social:publish-due')->assertSuccessful();

    Http::assertSent(fn (HttpRequest $r) => ($r['upload_phase'] ?? null) === 'finish' && $r['video_state'] === 'PUBLISHED' && ! isset($r['scheduled_publish_time']));
    expect($post->fresh())->status->toBe('published')->external_id->toBe('123456789_888')->permalink->toBe('https://www.facebook.com/123456789_888');
});

it('takes Facebook posts and videos from 20 minutes to 28 days ahead, the nearest first, 3 per run', function () {
    $this->travelTo('2026-12-26 09:00:00');
    ($this->facebook)();
    $video = ['format' => 'video', 'media' => ['https://3alraf.test/m/v.mp4']];
    $posts = collect([
        'too far' => ($this->later)(now()->addDays(28)->addMinute()), 'video too far' => ($this->later)(now()->addDays(28)->addMinute(), $video),
        '4th, a video' => ($this->later)(now()->addDays(28), $video), '3rd' => ($this->later)(now()->addDays(2)),
        '2nd' => ($this->later)(now()->addDay()), '1st' => ($this->later)(now()->addMinutes(20)), 'too close' => ($this->later)(now()->addMinutes(19)),
        'instagram' => ($this->later)(now()->addDay(), ['platform' => 'instagram', 'media' => ['https://3alraf.test/m/a.jpg']], ['platform' => 'instagram']),
    ]);
    $given = fn () => $posts->filter(fn (SocialPost $p) => $p->fresh()->status === 'scheduled')->keys()->sort()->values()->all();

    $this->artisan('social:hand-over-facebook');
    expect($given())->toBe(['1st', '2nd', '3rd']);

    $this->artisan('social:hand-over-facebook');
    expect($given())->toBe(['1st', '2nd', '3rd', '4th, a video']);
});

it('leaves posts of a product that is not active as they are, gives Facebook the post behind them, and gives them once the product is active', function () {
    $this->travelTo('2026-12-26 09:00:00');
    ($this->facebook)();
    $product = Product::create(['type' => 'simple', 'name' => ['ar' => 'ساعة'], 'slug' => 'watch', 'sku' => 'W1', 'price' => 100, 'is_active' => false]);
    $waiting = collect([1, 2, 3])->map(fn (int $hours) => ($this->later)(now()->addHours($hours)));   // as many as one run takes
    MarketingSuggestion::query()->update(['target_entity_type' => 'product', 'target_entity_id' => $product->id]);
    $behind = ($this->later)(now()->addHours(4));

    $this->artisan('social:hand-over-facebook');
    expect($behind->fresh()->status)->toBe('scheduled');
    foreach ($waiting as $post) {
        expect($post->fresh())->status->toBe('queued')->error->toBeNull()->attempts->toBe(0);
    }

    $product->update(['is_active' => true]);
    $this->artisan('social:hand-over-facebook');
    expect($waiting->map(fn (SocialPost $p) => $p->fresh()->status)->all())->toBe(['scheduled', 'scheduled', 'scheduled']);
});

it('does not give Facebook a post that changed after the run listed it', function (array $change) {
    $this->travelTo('2026-12-26 09:00:00');
    ($this->facebook)();
    $listed = ($this->later)(now()->addHours(3));
    SocialPost::query()->whereKey($listed->id)->update($change);

    expect(app(SocialPublisher::class)->handOver($listed))->toBeFalse()
        ->and(DB::table('social_posts')->where('id', $listed->id)->value(array_key_first($change)))->toBe(reset($change))->and(($this->feedCalls)())->toBe(0);
})->with(['a re-import moved it' => [['scheduled_at' => '2027-01-10 10:00:00']], 'another run is sending it' => [['status' => 'publishing']], 'Facebook has it already' => [['status' => 'scheduled']]]);

it('keeps a post Facebook refuses in the queue, offers it again 6 hours later, and leaves this server its 3 tries', function () {
    $this->travelTo('2026-12-26 09:00:00');
    ($this->facebook)(['graph.facebook.com/*/feed' => Http::response(['error' => ['message' => '(#100) Invalid parameter', 'code' => 100]], 400)]);
    $post = ($this->later)(now()->addHours(8));
    ($this->later)(now()->addDay());   // a refusal is about one post: the next one is tried in the same run

    $this->artisan('social:hand-over-facebook')->assertSuccessful();
    expect($post->fresh())->status->toBe('queued')->attempts->toBe(0)->error->toContain('(#100)')->and(($this->feedCalls)())->toBe(2);

    $this->travel(359)->minutes();
    $this->artisan('social:hand-over-facebook');
    expect(($this->feedCalls)())->toBe(2);

    $this->travel(1)->minutes();
    $this->artisan('social:hand-over-facebook');
    expect($post->fresh())->status->toBe('queued')->attempts->toBe(0)->and(($this->feedCalls)())->toBe(4);

    $this->travelTo('2026-12-26 17:00:00');   // its time, and Facebook never took it
    foreach ([1 => 'queued', 2 => 'queued', 3 => 'failed'] as $try => $status) {
        $this->artisan('social:publish-due');
        expect($post->fresh())->attempts->toBe($try)->status->toBe($status);
        $this->travel(16)->minutes();
    }
});

it('stops for an hour when Meta answers that there were too many calls', function (int $code) {
    $this->travelTo('2026-12-26 09:00:00');
    ($this->facebook)(['graph.facebook.com/*/feed' => Http::sequence()->push(['error' => ['message' => "(#{$code}) request limit reached", 'code' => $code]], 400)->whenEmpty(Http::response(['id' => '123456789_1']))]);
    [$first, $second] = [($this->later)(now()->addHours(3)), ($this->later)(now()->addHours(4))];
    $out = ($this->later)(now()->addMinutes(30), [], ['status' => 'scheduled', 'external_id' => '123456789_7']);

    $this->artisan('social:hand-over-facebook')->assertSuccessful();
    $this->travel(59)->minutes();
    $this->artisan('social:hand-over-facebook')->assertSuccessful();
    expect(($this->feedCalls)())->toBe(1)->and($first->fresh())->status->toBe('queued')->error->toContain("(#{$code})")->and($second->fresh()->status)->toBe('queued')
        ->and(($this->listCalls)())->toHaveCount(0);

    $this->travel(1)->minutes();
    $this->artisan('social:hand-over-facebook');
    expect($second->fresh()->status)->toBe('scheduled')->and($out->fresh()->status)->toBe('published');
})->with([4, 17, 32, 341, 368, 613, 80001]);

it('asks a person to check, and never sends the post again, when Facebook may have taken it', function (array $payload, ?int $status, array $code = []) {
    $this->travelTo('2026-12-26 09:00:00');
    $answer = $status ? Http::response(['error' => $code + ['message' => 'An unknown error occurred']], $status) : Http::failedConnection();
    ($this->facebook)(['graph.facebook.com/*/feed' => $answer,
        'graph.facebook.com/*/video_reels' => fn (HttpRequest $r, array $o) => $r['upload_phase'] === 'start' ? Http::response(['video_id' => '777']) : value($answer, $r, $o)]);
    $post = ($this->later)(now()->addHours(3), $payload);
    $behind = ($this->later)(now()->addDay());
    $calls = fn () => Http::recorded(fn (HttpRequest $r) => str_ends_with($r->url(), '/feed') || ($r['upload_phase'] ?? null) === 'finish')->count();

    $this->artisan('social:hand-over-facebook')->assertSuccessful();
    expect($post->fresh())->status->toBe('failed')->error->toBe(__('marketing.social.errors.hand_over_unclear'));

    $this->travel(359)->minutes();   // past the time of the post
    $this->artisan('social:publish-due');
    $this->artisan('social:hand-over-facebook');
    expect($calls())->toBe(1)->and($behind->fresh()->status)->toBe('queued');   // an outage must not fail one post after the other

    $this->travel(1)->minutes();
    $this->artisan('social:hand-over-facebook');
    expect($calls())->toBe(2)->and($post->fresh()->status)->toBe('failed');
})->with([
    'the connection dropped' => [[], null], 'a server error' => [[], 500],
    'an unknown error with HTTP 400' => [[], 400, ['code' => 1]], 'a temporary error with HTTP 200' => [[], 200, ['code' => 2]],
    'the connection dropped on a video' => [['format' => 'video', 'media' => ['https://3alraf.test/m/v.mp4']], null],
]);

it('keeps a post in the queue when only a picture upload broke, because nothing was posted', function (?int $status, array $code = []) {
    $this->travelTo('2026-12-26 09:00:00');
    ($this->facebook)(['graph.facebook.com/*/photos' => $status ? Http::response(['error' => $code + ['message' => 'An unknown error occurred']], $status) : Http::failedConnection()]);
    $post = ($this->later)(now()->addHours(3), ['media' => ['https://3alraf.test/m/a.jpg']]);

    $this->artisan('social:hand-over-facebook')->assertSuccessful();

    expect($post->fresh())->status->toBe('queued')->error->not->toBeNull()->attempts->toBe(0)->and(($this->feedCalls)())->toBe(0);
})->with(['the connection dropped' => [null], 'a server error' => [500], 'an unknown error with HTTP 400' => [400, ['code' => 1]]]);

it('keeps a video in the queue when its file did not get to Facebook, because nothing was posted', function () {
    $this->travelTo('2026-12-26 09:00:00');
    ($this->facebook)(['rupload.facebook.com/*' => Http::response(['debug_info' => ['retriable' => false, 'message' => 'The file could not be fetched']], 400)]);
    $post = ($this->later)(now()->addHours(3), ['format' => 'video', 'media' => ['https://3alraf.test/m/v.mp4']]);

    $this->artisan('social:hand-over-facebook')->assertSuccessful();

    expect($post->fresh())->status->toBe('queued')->error->toContain('The file could not be fetched')->attempts->toBe(0);
    Http::assertNotSent(fn (HttpRequest $r) => ($r['upload_phase'] ?? null) === 'finish');
});

it('marks a post published at its own time once it is among the published posts of the Page, and asks Facebook only when a time has passed', function () {
    $this->travelTo('2026-12-26 09:00:00');
    ($this->facebook)();
    $post = ($this->later)(now()->addHour(), [], ['status' => 'scheduled', 'external_id' => '123456789_1']);
    $next = ($this->later)(now()->addDay(), [], ['status' => 'scheduled', 'external_id' => '123456789_2']);
    $this->held = [['id' => '123456789_2', 'scheduled_publish_time' => $next->scheduled_at->timestamp]];

    $this->out = [['id' => '123456789_1', 'created_time' => '2026-12-26T10:00:04+0000'], ['id' => '123456789_0', 'created_time' => '2026-12-25T10:00:00+0000']];

    $this->artisan('social:hand-over-facebook')->assertSuccessful();
    expect(($this->listCalls)('published_posts'))->toHaveCount(0)->and(($this->listCalls)())->toHaveCount(0);

    $this->travel(63)->minutes();
    $this->artisan('social:hand-over-facebook')->assertSuccessful();
    expect($post->fresh())->status->toBe('published')->permalink->toBe('https://www.facebook.com/123456789_1')
        ->and($post->fresh()->published_at->toDateTimeString())->toBe('2026-12-26 10:00:00')
        ->and($next->fresh()->status)->toBe('scheduled')
        ->and(($this->listCalls)('published_posts'))->toHaveCount(1)->and(($this->listCalls)())->toHaveCount(0);   // found: no need for the other list
});

it('takes a post that Facebook published at its time under another id as the same post, and keeps that id', function () {
    $this->travelTo('2026-12-26 09:00:00');
    ($this->facebook)();
    $given = fn (int $minutes, string $id) => ($this->later)(now()->addMinutes($minutes), [], ['status' => 'scheduled', 'external_id' => $id]);
    [$changed, $same, $video, $gone] = [$given(60, '123456789_1'), $given(105, '123456789_2'), $given(150, '777'), $given(195, '123456789_4')];
    $listed = fn (string $id, SocialPost $post, int $minutes) => ['id' => '123456789_'.$id, 'created_time' => $post->scheduled_at->copy()->addMinutes($minutes)->toIso8601String()];
    $this->out = [$listed('84', $gone, 11), $listed('83', $video, 1), $listed('9', $same, 2), $listed('2', $same, 3), $listed('81', $changed, 9)];

    $this->travel(5)->hours();
    $this->artisan('social:hand-over-facebook')->assertSuccessful();

    expect($changed->fresh())->status->toBe('published')->external_id->toBe('123456789_81')->permalink->toBe('https://www.facebook.com/123456789_81')
        ->and($same->fresh())->status->toBe('published')->external_id->toBe('123456789_2')
        ->and($video->fresh())->status->toBe('published')->external_id->toBe('123456789_83')
        ->and($gone->fresh())->status->toBe('failed')->external_id->toBe('123456789_4');
});

it('asks a person to check a post that is neither scheduled nor published on Facebook an hour after its time', function () {
    $this->travelTo('2026-12-26 09:00:00');
    ($this->facebook)();
    $post = ($this->later)(now()->addHour(), [], ['status' => 'scheduled', 'external_id' => '123456789_1']);
    $this->out = [['id' => '123456789_9', 'created_time' => '2026-12-26T09:30:00+0000']];

    $this->travel(119)->minutes();   // a new post can be missing from the list for minutes
    $this->artisan('social:hand-over-facebook')->assertSuccessful();
    expect($post->fresh())->status->toBe('scheduled')->error->toBeNull();

    $this->travel(1)->minutes();
    $this->artisan('social:hand-over-facebook')->assertSuccessful();
    expect($post->fresh())->status->toBe('failed')->error->toBe(__('marketing.social.errors.not_on_facebook'))->permalink->toBeNull()->and(($this->feedCalls)())->toBe(0);
});

it('takes a post that has left the scheduled list as published where the published posts cannot tell', function (string $id, array $out, array $answers = []) {
    $this->travelTo('2026-12-26 09:00:00');
    ($this->facebook)(array_map(fn (array $error) => Http::response(['error' => $error], 400), $answers));
    $post = ($this->later)(now()->addHour(), [], ['status' => 'scheduled', 'external_id' => $id]);
    $failed = ($this->later)(now()->addMinutes(5), [], ['status' => 'failed', 'external_id' => $id.'9', 'error' => 'x']);
    $this->out = $out;

    $this->travel(63)->minutes();
    $this->artisan('social:hand-over-facebook')->assertSuccessful();

    expect($post->fresh())->status->toBe('published')->permalink->toBe('https://www.facebook.com/'.$id)
        ->and($failed->fresh())->status->toBe('failed')->error->toBe('x');   // a person may have deleted that one there, to send it again
})->with([
    'the list is empty: the token may not see it' => ['123456789_1', []],
    'the list is refused' => ['123456789_1', [], ['graph.facebook.com/*/published_posts?*' => ['message' => '(#10) This endpoint requires the pages_read_engagement permission', 'code' => 10]]],
]);

it('marks a failed post published when Facebook has published it after all, within a week', function () {
    $this->travelTo('2026-12-26 09:00:00');
    ($this->facebook)();
    $failed = fn (string $id, int $days) => ($this->later)(now()->subDays($days), [], ['status' => 'failed', 'external_id' => $id, 'error' => __('marketing.social.errors.still_scheduled')]);
    [$late, $deleted, $old] = [$failed('123456789_1', 7), $failed('123456789_2', 1), $failed('123456789_3', 8)];
    ($this->later)(now()->subDays(2), [], ['status' => 'failed', 'error' => 'x']);   // never given to Facebook
    $this->out = [['id' => '123456789_1', 'created_time' => '2026-12-26T08:50:00+0000'], ['id' => '123456789_3', 'created_time' => '2026-12-20T08:50:00+0000']];

    $this->artisan('social:hand-over-facebook')->assertSuccessful();

    expect($late->fresh())->status->toBe('published')->error->toBeNull()->permalink->toBe('https://www.facebook.com/123456789_1')
        ->and($deleted->fresh())->status->toBe('failed')->error->toBe(__('marketing.social.errors.still_scheduled'))
        ->and($old->fresh()->status)->toBe('failed')->and(($this->listCalls)())->toHaveCount(0);
});

it('reads the published posts back to the day the post was made, and no further', function (string $id, string $status, int $pages) {
    $this->travelTo('2026-12-26 09:00:00');
    $page = fn (array $posts, string $after) => ['data' => collect($posts)->map(fn (string $time, string $n) => ['id' => '123456789_'.$n, 'created_time' => gmdate(DATE_ATOM, strtotime('2026-12-26 '.$time))])->values()->all(),
        'paging' => ['next' => "https://graph.facebook.com/v24.0/123456789/published_posts?access_token=PAGE-TOKEN-xxxxxxxxxxxxxxxx&fields=id%2Ccreated_time&limit=100&after={$after}"]];
    ($this->facebook)(['graph.facebook.com/*/published_posts?*' => Http::sequence()->push($page(['4' => '11:30', '3' => '11:00'], 'A'))->push($page(['2' => '10:30', '1' => '10:15'], 'B'))->push($page(['0' => '08:59'], 'C'))]);
    $post = ($this->later)(now()->addHour(), [], ['status' => 'scheduled', 'external_id' => $id]);

    $this->travel(3)->hours();
    $this->artisan('social:hand-over-facebook')->assertSuccessful();

    expect($post->fresh()->status)->toBe($status)->and($urls = ($this->listCalls)('published_posts'))->toHaveCount($pages)->and($urls[1])->toContain('after=A')->not->toContain('PAGE-TOKEN');
})->with(['found on the second page' => ['123456789_1', 'published', 2], 'not there' => ['123456789_7', 'failed', 3]]);

it('leaves a post Facebook still lists after its time, and asks a person to check it an hour later', function (string $id, string $listedId, int $seconds) {
    $this->travelTo('2026-12-26 09:00:00');
    ($this->facebook)();
    $post = ($this->later)(now()->addHour(), [], ['status' => 'scheduled', 'external_id' => $id]);
    $this->held = [['id' => $listedId, 'scheduled_publish_time' => $post->scheduled_at->timestamp + $seconds]];

    $this->travel(119)->minutes();
    $this->artisan('social:publish-due');   // only Facebook's list says whether a post it was given is out
    $this->artisan('social:hand-over-facebook')->assertSuccessful();
    expect($post->fresh())->status->toBe('scheduled')->error->toBeNull();

    $this->travel(1)->minutes();
    $this->artisan('social:hand-over-facebook')->assertSuccessful();
    expect($post->fresh())->status->toBe('failed')->error->toBe(__('marketing.social.errors.still_scheduled'))->and(($this->feedCalls)())->toBe(0);
})->with([
    'under its id' => ['123456789_1', '123456789_1', -60],
    'a video, under its id after the id of the Page' => ['777', '123456789_777', -60],
    'a video, under another id at the same time' => ['777', '123456789_888', 0],
]);

it('follows a post that a person moved to a later time in Meta Business Suite', function () {
    $this->travelTo('2026-12-26 09:00:00');
    ($this->facebook)();
    $post = ($this->later)(now()->addHour(), [], ['status' => 'scheduled', 'external_id' => '123456789_1']);
    $this->held = [['id' => '123456789_1', 'scheduled_publish_time' => strtotime('2026-12-27 18:30:00')]];

    $this->travelTo('2026-12-26 11:30:00');
    $this->artisan('social:hand-over-facebook')->assertSuccessful();
    expect($post->fresh()->status)->toBe('scheduled')->and($post->fresh()->scheduled_at->toDateTimeString())->toBe('2026-12-27 18:30:00');

    $this->held = [];
    $this->travelTo('2026-12-27 18:33:00');
    $this->artisan('social:hand-over-facebook')->assertSuccessful();
    expect($post->fresh()->status)->toBe('published')->and($post->fresh()->published_at->toDateTimeString())->toBe('2026-12-27 18:30:00');
});

it('reads every page of the list, without a token in the address', function () {
    $this->travelTo('2026-12-26 09:00:00');
    $row = fn (string $id, string $at) => ['id' => $id, 'scheduled_publish_time' => strtotime($at)];
    ($this->facebook)(['graph.facebook.com/*/scheduled_posts?*' => Http::sequence()
        ->push(['data' => [$row('123456789_2', '2026-12-28 10:00')], 'paging' => ['next' => 'https://graph.facebook.com/v24.0/123456789/scheduled_posts?access_token=PAGE-TOKEN-xxxxxxxxxxxxxxxx&fields=id%2Cscheduled_publish_time&limit=100&after=CURSOR']])
        ->push(['data' => [], 'paging' => ['next' => 'https://graph.facebook.com/v24.0/123456789/scheduled_posts?fields=id%2Cscheduled_publish_time&limit=100&after=SECOND']])   // Meta can send an empty page before the last one
        ->push(['data' => [$row('123456789_1', '2026-12-26 10:00')], 'paging' => ['cursors' => ['before' => 'x', 'after' => 'y']]])]);
    $post = ($this->later)(now()->addHour(), [], ['status' => 'scheduled', 'external_id' => '123456789_1']);

    $this->travel(63)->minutes();
    $this->artisan('social:hand-over-facebook')->assertSuccessful();

    expect($post->fresh()->status)->toBe('scheduled')->and($urls = ($this->listCalls)())->toHaveCount(3)
        ->and($urls[1])->toContain('after=CURSOR')->toContain('fields=id%2Cscheduled_publish_time')->not->toContain('PAGE-TOKEN');
});

it('concludes nothing when Facebook gives no usable list, and still gives it the next posts', function (?array $body, int $status, string $list = 'scheduled_posts', string $next = 'scheduled') {
    $this->travelTo('2026-12-26 09:00:00');
    ($this->facebook)(["graph.facebook.com/*/{$list}?*" => $body === null ? Http::failedConnection() : Http::response($body, $status)]);
    $due = ($this->later)(now()->addHour(), [], ['status' => 'scheduled', 'external_id' => '123456789_5']);
    ($this->later)(now()->addDays(2), [], ['status' => 'scheduled', 'external_id' => '123456789_6']);
    $this->held = [['id' => '123456789_6', 'scheduled_publish_time' => now()->addDays(2)->timestamp]];   // the due one has left this list
    $queued = ($this->later)(now()->addDays(3));

    $this->travel(3)->hours();
    $this->artisan('social:hand-over-facebook')->assertSuccessful();

    expect($due->fresh())->status->toBe('scheduled')->error->toBeNull()->and($queued->fresh()->status)->toBe($next);
})->with([
    'the connection dropped' => [null, 0], 'a server error' => [['error' => ['message' => 'An unknown error occurred']], 500],
    'an answer that is not a list' => [['success' => true], 200], 'an empty list, although a later post must be on it' => [['data' => []], 200],
    'a temporary error on the published posts' => [['error' => ['message' => 'An unexpected error has occurred', 'code' => 2]], 400, 'published_posts'],
    'too many calls for the published posts' => [['error' => ['message' => '(#80001) There have been too many calls', 'code' => 80001]], 400, 'published_posts', 'queued'],   // and asks for nothing more
]);

it('gives Facebook nothing while it is not connected', function () {
    Http::preventStrayRequests();
    $post = ($this->later)(now()->addHours(3));

    $this->artisan('social:hand-over-facebook')->assertSuccessful();

    expect($post->fresh())->status->toBe('queued')->error->toBeNull();
});

it('looks after the posts on Facebook every five minutes, one run at a time', function () {
    expect(collect(app(Schedule::class)->events())->contains(fn ($e) => str_contains($e->command, 'social:hand-over-facebook') && $e->expression === '*/5 * * * *' && $e->withoutOverlapping))->toBeTrue();
});

it('sends a failed Instagram or TikTok post at once when Retry is pressed before its time', function (string $platform) {
    SocialAccount::for($platform)->fill(['status' => 'connected', 'account_id' => '178414', 'credentials' => ['access_token' => 'act'], 'settings' => ['mode' => 'direct', 'privacy_level' => 'SELF_ONLY'],
        'token_expires_at' => now()->addDay()])->save();
    Http::preventStrayRequests();
    Http::fake(['graph.facebook.com/*/178414/media' => Http::response(['id' => 'c1']), 'graph.facebook.com/*/c1*' => Http::response(['status_code' => 'FINISHED']),
        'graph.facebook.com/*/178414/media_publish' => Http::response(['id' => 'ig1']), 'graph.facebook.com/*/ig1*' => Http::response(['permalink' => 'https://www.instagram.com/p/x/']),
        'open.tiktokapis.com/v2/post/publish/creator_info/query/' => Http::response(['data' => ['privacy_level_options' => ['SELF_ONLY']], 'error' => ['code' => 'ok']]),
        'open.tiktokapis.com/v2/post/publish/content/init/' => Http::response(['data' => ['publish_id' => 'p1'], 'error' => ['code' => 'ok']])]);
    $post = ($this->byHand)($platform, now()->addHours(3), ['status' => 'failed', 'error' => 'x']);

    $this->postJson("/marketer/social/posts/{$post->id}/retry")->assertOk();

    expect($post->fresh())->status->toBe('published')->error->toBeNull();
})->with(['instagram', 'tiktok']);

it('puts a failed Facebook post back in the queue when Retry is pressed before its time', function () {
    $this->travelTo('2026-12-26 09:00:00');
    ($this->facebook)();
    $post = ($this->later)(now()->addHours(3), [], ['status' => 'failed', 'error' => 'The connection broke', 'attempts' => 3]);

    $this->postJson("/marketer/social/posts/{$post->id}/retry")->assertOk();
    PublishSocialPostJob::dispatchSync($post->id);   // the job of a second click
    expect($post->fresh())->status->toBe('queued')->error->toBeNull()->attempts->toBe(0)->and(($this->feedCalls)())->toBe(0);

    $this->artisan('social:hand-over-facebook');
    expect($post->fresh()->status)->toBe('scheduled');
});

it('fails the posts the first Page still holds when another Page is connected, and keeps the others', function () {
    ($this->facebook)();
    $held = ($this->later)(now()->addDay(), [], ['status' => 'scheduled', 'external_id' => '123456789_1']);
    $past = ($this->later)(now()->subMinute(), [], ['status' => 'scheduled', 'external_id' => '123456789_2']);
    $queued = ($this->later)(now()->addDays(2));

    ($this->connectMeta)();   // the same Page again
    expect($held->fresh()->status)->toBe('scheduled');

    Http::fake(['graph.facebook.com/*/987654321?fields=*' => Http::response(['id' => '987654321', 'name' => 'Another Page', 'access_token' => 'PAGE-TOKEN-yyyyyyyyyyyyyyyy'])]);
    $this->postJson('/marketer/social/facebook/disconnect')->assertOk();
    $this->postJson('/marketer/social/facebook/connect', ['page_id' => '987654321', 'access_token' => 'SYSTEM-USER-TOKEN-xxxxxxxxxxxx'])->assertOk();

    expect($held->fresh())->status->toBe('failed')->error->toBe(__('marketing.social.errors.on_previous_page'))->external_id->toBe('123456789_1')
        ->and($past->fresh()->status)->toBe('scheduled')->and($queued->fresh())->status->toBe('queued')->error->toBeNull();
});

it('warns about a post Facebook holds whose product or category was switched off, until it is active again', function () {
    Http::preventStrayRequests();   // Facebook is not even connected: this needs no call
    $product = Product::create(['type' => 'simple', 'name' => ['ar' => 'ساعة'], 'slug' => 'watch', 'sku' => 'W1', 'price' => 100, 'is_active' => true]);
    $category = Category::create(['name' => ['ar' => 'ساعات'], 'slug' => 'watches', 'path' => '', 'depth' => 0, 'is_active' => true]);
    $held = fn (string $id, ?string $type, ?int $target) => tap(($this->later)(now()->addDays((int) $id), [], ['status' => 'scheduled', 'external_id' => '123456789_'.$id]),
        fn (SocialPost $post) => $post->suggestion->forceFill(['target_entity_type' => $type, 'target_entity_id' => $target])->save());
    $posts = collect([$held('1', 'product', $product->id), $held('2', 'product', $product->id), $held('3', 'category', $category->id), $held('4', null, null)]);
    $errors = function () use ($posts) {
        $this->artisan('social:hand-over-facebook')->assertSuccessful();

        return $posts->map(fn (SocialPost $post) => $post->fresh()->error)->all();
    };
    expect($errors())->toBe([null, null, null, null]);

    $product->update(['is_active' => false]);
    $category->update(['is_active' => false]);
    $warning = __('marketing.social.errors.held_inactive');
    expect($errors())->toBe([$warning, $warning, $warning, null])->and($posts->map(fn (SocialPost $post) => $post->fresh()->status)->unique()->all())->toBe(['scheduled']);

    $product->update(['is_active' => true]);
    expect($errors())->toBe([null, null, $warning, null]);
});

it('says at Disconnect, under a held post and at Archive that Facebook publishes what it holds', function () {
    ($this->connectMeta)();
    $held = ($this->later)(now()->addDay(), [], ['status' => 'scheduled', 'external_id' => '123456789_1']);
    $queued = ($this->later)(now()->addDays(2));
    MarketingSuggestion::query()->update(['status' => 'applied']);
    $times = fn (string $page) => substr_count($this->get($page)->assertOk()->getContent(), __('marketing.social.held_by_facebook'));

    expect($times('/marketer/social/accounts'))->toBe(1)->and($times('/marketer/social/posts'))->toBe(1)
        ->and($times("/marketer/suggestions/{$held->suggestion_id}"))->toBe(1)->and($times("/marketer/suggestions/{$queued->suggestion_id}"))->toBe(0);
});

it('counts what will go out by itself as scheduled in the AI department status: waiting here or held by the platform', function () {
    ($this->later)(now()->addHours(3));
    ($this->later)(now()->addHours(4), [], ['status' => 'scheduled']);
    ($this->later)(now()->addHours(5), [], ['status' => 'failed']);
    foreach ([20, -6, -20] as $days) {   // failed 10 days ago: still counted while its time is ahead or less than a week ago
        ($this->later)(now()->addDays($days), [], ['status' => 'failed'])->forceFill(['updated_at' => now()->subDays(10)])->saveQuietly();
    }
    ($this->manual)('tiktok');
    ($this->byHand)('tiktok', now()->addHours(3));   // nobody has uploaded it yet
    ($this->byHand)('tiktok', now()->addHours(4), ['status' => 'scheduled']);

    ($this->api)('GET', 'department-status')->assertOk()->assertJsonPath('data.social.scheduled', 3)->assertJsonPath('data.social.failed', 3);
});

// ---------------------------------------------------------------- manual platforms (automatic posting off, social:mark-uploaded)

it('switches automatic posting off and on for a platform that is not connected, only for a person who may change accounts', function () {
    $this->actingAs($this->owner, 'marketer')->postJson('/marketer/social/instagram/automatic', ['automatic' => 0])->assertOk()->assertJsonPath('message', __('marketing.social.automatic_off'));
    expect(SocialAccount::for('instagram'))->isManual()->toBeTrue()->isConnected()->toBeFalse()->and(SocialAccount::manualPlatforms())->toBe(['instagram']);
    $this->get('/marketer/social/accounts')->assertOk()->assertSee(route('marketer.social.automatic', 'tiktok'), false);

    $this->postJson('/marketer/social/instagram/automatic', ['automatic' => 1])->assertOk();
    expect(SocialAccount::manualPlatforms())->toBe([]);
    $this->postJson('/marketer/social/instagram/automatic', [])->assertStatus(422);
    $this->postJson('/marketer/social/whatsapp/automatic', ['automatic' => 0])->assertNotFound();
    $this->actingAs(makeMarketer([], 'marketer'), 'marketer')->postJson('/marketer/social/instagram/automatic', ['automatic' => 0])->assertForbidden();
    expect(SocialAccount::manualPlatforms())->toBe([]);
});

it('keeps automatic posting off when the account, or a new one, is connected', function () {
    foreach (['facebook', 'instagram', 'tiktok'] as $platform) {
        ($this->manual)($platform);
    }

    ($this->connectMeta)();
    Http::fake(['graph.facebook.com/*/178414?fields=*' => Http::response(['id' => '178414', 'username' => 'alraf'])]);
    $this->postJson('/marketer/social/instagram/connect', [])->assertOk();
    $this->postJson('/marketer/social/tiktok/connect', ['client_key' => 'ck', 'client_secret' => 'cs', 'privacy_level' => 'SELF_ONLY', 'mode' => 'inbox'])->assertOk();

    expect(SocialAccount::manualPlatforms())->toEqualCanonicalizing(['facebook', 'instagram', 'tiktok'])
        ->and(SocialAccount::for('instagram')->isConnected())->toBeTrue()
        ->and(SocialAccount::for('facebook')->setting('instagram_user_id'))->toBe('178414');

    $this->postJson('/marketer/social/tiktok/automatic', ['automatic' => 1])->assertOk();
    expect(SocialAccount::for('tiktok')->only('settings'))->toEqual(['settings' => ['privacy_level' => 'SELF_ONLY', 'mode' => 'inbox', 'manual' => false]]);   // the switch leaves the account's other settings
});

it('takes a post for a manual platform without a connection or a time, and leaves it for a person to upload', function (?string $at, string $scheduledAt) {
    $this->travelTo('2026-12-26 09:00:00');
    Http::preventStrayRequests();
    ($this->manual)('tiktok');
    $id = ($this->api)('POST', 'suggestions/social_content', ['title' => 'Eid video', 'payload' => ['platform' => 'tiktok', 'format' => 'video', 'caption' => ['ar' => 'x'],
        'media' => ['https://3alraf.test/v.mp4']] + ($at ? ['suggested_publish_at' => $at] : [])])->assertCreated()->assertJsonPath('warnings', [])->json('data.id');

    $this->flushHeaders()->actingAs($this->owner, 'marketer')->postJson("/marketer/suggestions/{$id}/approve")->assertOk()
        ->assertJsonPath('message', __('marketing.social.approved_for_upload'));

    expect(SocialPost::sole())->status->toBe('queued')->attempts->toBe(0)->error->toBeNull()
        ->and(SocialPost::sole()->scheduled_at->toDateTimeString())->toBe($scheduledAt)->and(MarketingSuggestion::find($id)->status->value)->toBe('applied');
})->with(['with a time' => ['2026-12-28 19:30:00', '2026-12-28 19:30:00'], 'with a time that has passed' => ['2026-12-20 19:30:00', '2026-12-20 19:30:00'], 'without a time' => [null, '2026-12-26 09:00:00']]);

it('leaves the posts of a manual platform alone at their time, and sends the others', function () {
    ($this->facebook)();
    SocialAccount::for('tiktok')->fill(['status' => 'connected', 'account_id' => 'oid', 'credentials' => ['access_token' => 'act'], 'token_expires_at' => now()->addDay()])->save();
    ($this->manual)('tiktok');
    ($this->manual)('instagram');
    $facebook = ($this->later)(now()->subMinute());
    $byHand = [($this->byHand)('tiktok', now()->subMinutes(2)), ($this->byHand)('instagram', now()->subMinutes(3))];

    $this->artisan('social:publish-due')->expectsOutputToContain('Due: 1, sent now: 1')->assertSuccessful();

    expect($facebook->fresh()->status)->toBe('published');
    foreach ($byHand as $post) {
        expect($post->fresh())->status->toBe('queued')->error->toBeNull()->attempts->toBe(0);
    }
});

it('gives Facebook nothing for later while Facebook is on manual', function () {
    ($this->facebook)();
    ($this->manual)('facebook');
    $post = ($this->later)(now()->addHours(3));

    $this->artisan('social:hand-over-facebook')->expectsOutputToContain('Nothing given to Facebook')->assertSuccessful();

    expect($post->fresh()->status)->toBe('queued')->and(($this->feedCalls)())->toBe(0);
});

it('sends no further post of a run once automatic posting is switched off', function (string $command, int $minutes, string $sent) {
    ($this->facebook)(['graph.facebook.com/*/123456789/feed' => function () {
        ($this->manual)('facebook');   // the owner switches it off while the first post is being sent

        return Http::response(['id' => '123456789_1']);
    }]);
    [$first, $second] = [($this->later)(now()->addMinutes($minutes)), ($this->later)(now()->addMinutes($minutes + 1))];

    $this->artisan($command)->assertSuccessful();

    expect($first->fresh()->status)->toBe($sent)->and($second->fresh()->status)->toBe('queued')->and(($this->feedCalls)())->toBe(1);
})->with(['at its time' => ['social:publish-due', -5, 'published'], 'ahead of its time' => ['social:hand-over-facebook', 180, 'scheduled']]);

it('still sends a post of a manual platform when a person presses Retry', function () {
    ($this->facebook)();
    ($this->manual)('facebook');
    $post = ($this->later)(now()->subHour(), [], ['status' => 'failed', 'error' => 'x']);

    $this->postJson("/marketer/social/posts/{$post->id}/retry")->assertOk();

    expect($post->fresh()->status)->toBe('published')->and(($this->feedCalls)())->toBe(1);
});

it('sends no backlog when automatic posting is switched on again: what is past waits for Retry, what is ahead stays in the queue', function () {
    Http::preventStrayRequests();
    ($this->manual)('tiktok');
    $past = ($this->byHand)('tiktok', now()->subDays(2));
    $ahead = ($this->byHand)('tiktok', now()->addMinutes(10));
    $other = ($this->byHand)('instagram', now()->subDays(2));   // another platform, on automatic

    $this->postJson('/marketer/social/tiktok/automatic', ['automatic' => 1])->assertOk();
    expect($past->fresh())->status->toBe('failed')->error->toBe(__('marketing.social.errors.passed_while_manual'))
        ->and($ahead->fresh())->status->toBe('queued')->error->toBeNull()
        ->and($other->fresh()->status)->toBe('queued');

    $this->travel(11)->minutes();
    $this->postJson('/marketer/social/tiktok/automatic', ['automatic' => 1])->assertOk();   // it was already on: a post that is due now is the server's to send
    expect($ahead->fresh()->status)->toBe('queued');
});

it('puts back what the switch failed when automatic posting is switched off again, whatever the language was, and no other failed post', function () {
    ($this->manual)('tiktok');
    $past = [($this->byHand)('tiktok', now()->subDays(2)), ($this->byHand)('tiktok', now()->subDay())];
    ($this->manual)('tiktok', false);
    $past[1]->update(['error' => __('marketing.social.errors.passed_while_manual', locale: 'en')]);
    $refused = ($this->byHand)('tiktok', now()->subDay(), ['status' => 'failed', 'error' => 'TikTok: refused']);
    expect($past[0]->fresh())->status->toBe('failed')->error->toBe(__('marketing.social.errors.passed_while_manual', locale: 'ar'))->not->toBe($past[1]->error);

    ($this->manual)('tiktok');

    foreach ($past as $post) {
        expect($post->fresh())->status->toBe('queued')->error->toBeNull();
    }
    expect($refused->fresh())->status->toBe('failed')->error->toBe('TikTok: refused');
});

it('records a post that a person uploaded by hand, and calls it published once its time has passed', function (string $from, ?int $minutes, string $status) {
    Http::preventStrayRequests();
    $this->travelTo('2026-12-27 09:00:00');
    ($this->manual)('tiktok');
    $at = $minutes === null ? null : now()->addMinutes($minutes);
    $post = ($this->byHand)('tiktok', $at, ['status' => $from, 'error' => $from === 'failed' ? 'x' : null, 'external_id' => $from === 'failed' ? '123456789_1' : null]);

    $this->postJson("/marketer/social/posts/{$post->id}/uploaded")->assertOk()->assertJsonMissingPath('redirect');
    expect($post->fresh())->status->toBe($status)->error->toBeNull()->external_id->toBeNull()   // the id of an earlier try is not this upload
        ->and($post->fresh()->published_at?->toDateTimeString())->toBe($status === 'scheduled' ? null : ($at ?? now())->toDateTimeString());

    $this->travel(1)->hours();
    $this->artisan('social:publish-due')->assertSuccessful();
    expect($post->fresh()->status)->toBe('published')->and($post->fresh()->published_at->toDateTimeString())->toBe(($at ?? now()->subHour())->toDateTimeString());
})->with([
    'its time is ahead' => ['queued', 30, 'scheduled'], 'its time has passed' => ['queued', -30, 'published'],
    'it had failed' => ['failed', 30, 'scheduled'], 'it had no time' => ['failed', null, 'published'],
]);

it('records no upload for a post of an automatic platform, a post that is already out, or a person who may not publish', function () {
    ($this->manual)('tiktok');
    $refused = [($this->byHand)('instagram', now()->addHour()), ($this->byHand)('tiktok', now()->subHour(), ['status' => 'scheduled']),
        ($this->byHand)('tiktok', now()->subHour(), ['status' => 'publishing']), ($this->byHand)('tiktok', now()->subHour(), ['status' => 'published', 'published_at' => now()])];
    foreach ($refused as $post) {
        $this->postJson("/marketer/social/posts/{$post->id}/uploaded")->assertStatus(409)->assertJsonPath('message', __('marketing.social.errors.not_for_upload'));
        expect($post->fresh()->only('status', 'published_at'))->toEqual($post->only('status', 'published_at'));
    }

    $waiting = ($this->byHand)('tiktok', now()->addHour());
    $this->actingAs(makeMarketer([], 'marketer'), 'marketer')->postJson("/marketer/social/posts/{$waiting->id}/uploaded")->assertForbidden();
    expect($waiting->fresh()->status)->toBe('queued');
});

it('follows the posts Facebook holds while it is on manual, and asks about none of those a person put there', function () {
    ($this->facebook)();
    ($this->manual)('facebook');
    $given = ($this->later)(now()->addMinutes(30), [], ['status' => 'scheduled', 'external_id' => '123456789_5']);   // handed over before the switch
    $byHand = ($this->later)(now()->addMinutes(90));
    $this->postJson("/marketer/social/posts/{$byHand->id}/uploaded")->assertOk();

    $this->travel(31)->minutes();
    $this->artisan('social:publish-due');
    expect($given->fresh()->status)->toBe('scheduled');   // only Facebook knows whether it is out
    $this->out = [['id' => '123456789_5', 'created_time' => now()->toIso8601String()]];
    $this->artisan('social:hand-over-facebook');
    expect($given->fresh())->status->toBe('published')->permalink->toBe('https://www.facebook.com/123456789_5')->and($byHand->fresh()->status)->toBe('scheduled');

    $this->travel(60)->minutes();
    $this->artisan('social:hand-over-facebook');   // without an id there is nothing to look for in Facebook's lists
    expect($byHand->fresh()->status)->toBe('scheduled')->and(($this->listCalls)('published_posts'))->toHaveCount(1)->and(($this->listCalls)())->toHaveCount(0);
    $this->artisan('social:publish-due');
    expect($byHand->fresh())->status->toBe('published')->permalink->toBeNull();
});

it('shows a manual platform\'s posts as waiting for a person, the nearest first, with how to upload them', function () {
    ($this->manual)('tiktok');
    $near = ($this->byHand)('tiktok', now()->addDay());
    $far = ($this->byHand)('tiktok', now()->addDays(5));
    $facebook = ($this->later)(now()->addDay());
    $button = fn (SocialPost $post) => route('marketer.social.posts.uploaded', $post->id);

    $this->get('/marketer/social/posts?platform=tiktok&status=queued')->assertOk()->assertSee(__('marketing.social.upload_how'))
        ->assertSeeInOrder(['data-mobile-card', "data-social-post=\"{$near->id}\"", __('marketing.social.for_upload'), $button($near).'" data-confirm="'.__('marketing.social.uploaded_confirm', ['title' => 'Eid post']), "data-social-post=\"{$far->id}\""], false);
    $this->get('/marketer/social/posts?platform=facebook')->assertOk()->assertSee(__('marketing.social.post_status.queued'))
        ->assertDontSee(__('marketing.social.for_upload'))->assertDontSee(__('marketing.social.upload_how'))->assertDontSee($button($facebook), false);
    expect($this->get("/marketer/suggestions/{$near->suggestion_id}")->assertOk()->getContent())->toMatch('~<a href="https://3alraf\.test/m/a\.jpg" [^>]*download="01-a\.jpg"~');   // each picture can be saved from the post, numbered in posting order
    $this->actingAs(makeMarketer([], 'marketer'), 'marketer')->get('/marketer/social/posts?platform=tiktok')->assertOk()->assertSee(__('marketing.social.for_upload'))->assertDontSee($button($near), false);
});

it('calls no platform for a post uploaded by hand: not for its figures, not when its suggestion is archived', function () {
    ($this->facebook)();
    ($this->manual)('facebook');
    $post = ($this->later)(now()->subDay());
    $post->suggestion->forceFill(['status' => 'applied'])->save();
    $this->postJson("/marketer/social/posts/{$post->id}/uploaded")->assertOk();
    $calls = count(Http::recorded());

    $this->artisan('social:refresh-metrics')->assertSuccessful();
    $this->postJson("/marketer/suggestions/{$post->suggestion_id}/archive")->assertOk();
    $this->postJson("/marketer/suggestions/{$post->suggestion_id}/rollback")->assertStatus(422);

    expect(count(Http::recorded()))->toBe($calls)->and($post->fresh()->status)->toBe('published');
});

// ---------------------------------------------------------------- campaign import (social:import-campaign)

it('imports campaign rows as approved posts scheduled at their Cairo time, sends nothing, and the scheduler sends them when due', function () {
    $this->travelTo('2026-12-26 09:00:00');
    Http::fake(['graph.facebook.com/*/feed' => Http::response(['id' => '1_2'])]);
    ($this->connectMeta)();
    Http::preventStrayRequests();
    $category = Category::create(['name' => ['ar' => 'ساعات'], 'slug' => 'watches', 'path' => '', 'depth' => 0, 'is_active' => true]);
    $file = ($this->campaignFile)([
        ($this->row)('ny-fb', ['category_id' => $category->id]),
        ($this->row)('ny-ig', ['platform' => 'instagram', 'media' => ['https://3alraf.test/m/a.jpg'], 'scheduled_at' => '2027-01-05 12:30']),
    ]);

    $this->artisan('social:import-campaign', ['file' => $file])->expectsOutputToContain('Created: 2')->assertSuccessful();

    $fb = SocialPost::query()->where('platform', 'facebook')->sole();
    expect($fb->status)->toBe('queued')
        ->and($fb->scheduled_at->utc()->format('Y-m-d H:i:s'))->toBe('2027-01-05 08:00:00')   // 10:00 in Cairo
        ->and($fb->suggestion->status->value)->toBe('applied')
        ->and($fb->suggestion->approved_by)->toBe($this->owner->id)
        ->and([$fb->suggestion->target_entity_type, $fb->suggestion->target_entity_id])->toBe(['category', $category->id])
        ->and(SocialPost::query()->where('platform', 'instagram')->sole()->status)->toBe('queued')   // Instagram is not connected: recorded all the same
        ->and(($this->feedCalls)())->toBe(0);
    $this->get('/marketer/social/posts')->assertOk()->assertSee('New year ny-fb');

    $this->travelTo($fb->scheduled_at->addMinute());
    $this->artisan('social:publish-due')->assertSuccessful();
    expect($fb->fresh()->status)->toBe('published');
});

it('updates a waiting post on a second import of the same key instead of adding one, and leaves a sent post alone', function (string $sent, int $onFacebook) {
    $this->travelTo('2026-12-26 09:00:00');
    $rows = [($this->row)('a'), ($this->row)('b')];
    $this->artisan('social:import-campaign', ['file' => ($this->campaignFile)($rows)])->assertSuccessful();
    $a = SocialPost::query()->orderBy('id')->firstOrFail();
    $b = SocialPost::query()->orderByDesc('id')->firstOrFail();
    $b->update(['status' => $sent]);

    $rows[0] = ['caption' => ['ar' => 'نص مصحح'], 'scheduled_at' => '2027-01-06 12:30'] + $rows[0];
    $rows[1] = ['caption' => ['ar' => 'تغيير بعد النشر']] + $rows[1];
    $run = $this->artisan('social:import-campaign', ['file' => ($this->campaignFile)($rows)])->expectsOutputToContain('already sent (left alone): 1');
    foreach (['1 of the posts left alone are only scheduled on Facebook', 'something else than what Facebook was given in rows: b'] as $warning) {
        $onFacebook ? $run->expectsOutputToContain($warning) : $run->doesntExpectOutputToContain($warning);
    }
    $run->expectsOutputToContain('Created: 0, updated: 1, unchanged: 0')->assertSuccessful()->execute();

    expect(SocialPost::count())->toBe(2)
        ->and(MarketingSuggestion::count())->toBe(2)
        ->and($a->fresh()->scheduled_at->utc()->format('Y-m-d H:i:s'))->toBe('2027-01-06 10:30:00')   // 12:30 in Cairo
        ->and($a->suggestion->fresh()->payload['caption'])->toBe(['ar' => 'نص مصحح'])
        ->and($a->suggestion->fresh()->status->value)->toBe('applied')
        ->and($b->suggestion->fresh()->payload['caption'])->toBe(['ar' => 'كل سنة وأنتم طيبين']);

    $rows[1] = ($this->row)('b');   // as it was sent
    $this->artisan('social:import-campaign', ['file' => ($this->campaignFile)($rows)])->doesntExpectOutputToContain('something else than')->expectsOutputToContain('updated: 0, unchanged: 1')->assertSuccessful();
    expect(SocialPost::count())->toBe(2)->and($b->fresh()->status)->toBe($sent);
})->with(['published' => ['published', 0], 'given to Facebook for later' => ['scheduled', 1]]);

it('puts a post whose time passed on a manual platform back in the queue when the file gives it a new time', function () {
    $this->travelTo('2026-12-26 09:00:00');
    $file = fn (string $at) => ($this->campaignFile)([($this->row)('a', ['scheduled_at' => $at]), ($this->row)('b', ['scheduled_at' => $at])]);
    $this->artisan('social:import-campaign', ['file' => $file('2026-12-27 10:00')])->assertSuccessful();
    [$passed, $refused] = SocialPost::query()->orderBy('id')->get()->all();
    $passed->update(['status' => 'failed', 'error' => __('marketing.social.errors.passed_while_manual', locale: 'en')]);
    $refused->update(['status' => 'failed', 'error' => 'Meta: refused']);
    $this->travelTo('2026-12-28 09:00:00');

    $this->artisan('social:import-campaign', ['file' => $file('2026-12-27 10:30')])->assertSuccessful();   // still in the past
    expect($passed->fresh()->status)->toBe('failed');

    $this->artisan('social:import-campaign', ['file' => $file('2026-12-29 10:00')])->assertSuccessful();
    expect($passed->fresh())->status->toBe('queued')->error->toBeNull()->and($passed->fresh()->scheduled_at->toDateTimeString())->toBe('2026-12-29 10:00:00')
        ->and($refused->fresh())->status->toBe('failed')->error->toBe('Meta: refused');
});

it('reports every invalid row and writes nothing, with or without --dry-run', function () {
    $this->travelTo('2026-12-26 09:00:00');
    $file = ($this->campaignFile)([
        ($this->row)('ok'),
        ($this->row)('ig', ['platform' => 'instagram']),
        ($this->row)('story', ['format' => 'story']),
        ($this->row)('link', ['media' => ['https://3alraf.test/m/a.jpg'], 'link' => 'https://3alraf.test/offers']),
        ($this->row)('past', ['scheduled_at' => '2026-12-01 10:00']),
        ($this->row)('gone', ['product_id' => 999999]),
        ($this->row)('ok'),
        ($this->row)('typo', ['hashtag' => ['x']]),
        Arr::except(($this->row)('x'), 'key'),
    ]);

    $this->artisan('social:import-campaign', ['file' => $file, '--dry-run' => true])
        ->expectsOutputToContain('Row 2 [ig]: Instagram needs at least one image or video.')
        ->expectsOutputToContain('Row 3 [story]: facebook does not take the format story')
        ->expectsOutputToContain('Row 4 [link]: Facebook shows `link` only on a post without media')
        ->expectsOutputToContain('Row 5 [past]: scheduled_at is in the past')
        ->expectsOutputToContain('Row 6 [gone]: product #999999 does not exist')
        ->expectsOutputToContain('Row 7 [ok]: the same key is used by an earlier row')
        ->expectsOutputToContain('Row 8 [typo]: unknown field(s): hashtag')
        ->expectsOutputToContain('Row 9: The key field is required.')
        ->expectsOutputToContain('8 error(s): nothing was imported.')
        ->assertFailed();
    $this->artisan('social:import-campaign', ['file' => $file])->assertFailed();

    expect(MarketingSuggestion::count())->toBe(0)->and(SocialPost::count())->toBe(0);
});

it('passes a valid file on a dry run, says what the import would do, and writes nothing', function () {
    $this->travelTo('2026-12-26 09:00:00');
    $product = Product::create(['type' => 'simple', 'name' => ['ar' => 'ساعة'], 'slug' => 'watch', 'sku' => 'W1', 'price' => 100, 'is_active' => false]);
    $file = ($this->campaignFile)([($this->row)('p1', ['product_id' => $product->id, 'caption' => ['ar' => 'ساعة حريمي بـ 250 جنيه']]),
        ($this->row)('p2', ['caption' => ['ar' => 'اطلبي دلوقتي والدفع عند الاستلام']])]);

    $this->artisan('social:import-campaign', ['file' => $file, '--dry-run' => true])
        ->expectsOutputToContain('Rows: 2 (facebook 2), 2027-01-05 10:00 to 2027-01-05 10:00 Africa/Cairo')
        ->expectsOutputToContain('New: 2, already imported (updated if the row changed): 0, already sent (left alone): 0')
        ->expectsOutputToContain('The facebook account is not connected')
        ->expectsOutputToContain('1 post(s) are for a product / category that is not active')
        ->expectsOutputToContain('mention a price (owner rule: no prices in posts) in rows: 1')
        ->expectsOutputToContain('mentions cash on delivery (owner rule: not offered for now) in rows: 2')
        ->expectsOutputToContain('Dry run: the file is valid, nothing was written.')
        ->assertSuccessful();

    expect(MarketingSuggestion::count())->toBe(0)->and(SocialPost::count())->toBe(0);
});

it('shows a post\'s own pictures and videos on its page with a full-size viewer, and only links to a file kept elsewhere', function () {
    Storage::fake('media');
    config(['filesystems.disks.media.url' => 'https://3alraf.test/media']);
    foreach (['a.jpg', 'c.jpg', 'v.mp4'] as $file) {
        Storage::disk('media')->put('creative/'.$file, 'x');
    }
    $own = fn (string $f) => 'https://3alraf.test/media/creative/'.$f;
    $elsewhere = ['https://cdn.example.com/b.jpg', 'https://3alraf.test/media/../marketer/x.jpg'];
    $post = ($this->draft)(['platform' => 'facebook', 'format' => 'post', 'caption' => ['ar' => 'x'], 'media' => [$own('a.jpg'), ...$elsewhere, $own('gone.jpg'), $own('%00.jpg'), $own('c.jpg')]]);
    $page = $this->get(route('marketer.suggestions.show', $post->id))->assertOk()
        ->assertSee('id="media-viewer"', false)->assertSee('data-modal-open="media-viewer" data-media-open="1"', false)
        ->assertDontSee('data-media-open="2"', false)   // the two own files that exist, numbered as the viewer shows them
        ->assertSee(__('marketing.social.media_removed'))->assertDontSee('gone.jpg"', false)
        ->assertSee('<img src="'.$own('c.jpg').'" alt="Eid post (2)"', false);
    foreach ($elsewhere as $url) {
        $page->assertSee('href="'.$url.'"', false)->assertDontSee('src="'.$url, false);
    }

    $video = ($this->draft)(['platform' => 'facebook', 'format' => 'video', 'caption' => ['ar' => 'x'], 'media' => [$own('v.mp4')]]);
    $this->get(route('marketer.suggestions.show', $video->id))->assertOk()->assertSee('<video src="'.$own('v.mp4').'" controls', false);

    $text = ($this->draft)(['platform' => 'facebook', 'format' => 'post', 'caption' => ['ar' => 'x']]);
    $this->get(route('marketer.suggestions.show', $text->id))->assertOk()->assertDontSee('id="media-viewer"', false);
});

it('records TikTok campaign rows while TikTok is on manual, sends none of them, and marks the uploaded ones from a file of their keys', function () {
    Http::preventStrayRequests();
    SocialAccount::for('tiktok')->fill(['status' => 'connected', 'account_id' => 'oid', 'credentials' => ['access_token' => 'act'], 'token_expires_at' => now()->addYear()])->save();
    ($this->manual)('tiktok');
    ($this->manual)('instagram');
    $this->travelTo('2026-12-27 10:15:00');   // the time of the first row has passed: recorded all the same, and not sent
    $row = fn (string $key, string $at, string $platform = 'tiktok') => ($this->row)($key, ['platform' => $platform, 'media' => ['https://3alraf.test/m/a.jpg'], 'scheduled_at' => $at]);
    $file = ($this->campaignFile)([$row('p-1-tt', '2026-12-27 10:00'), $row('p-2-tt', '2026-12-27 19:30'), $row('p-3-tt', '2026-12-27 10:30'), $row('p-1-ig', '2026-12-27 10:00', 'instagram')]);
    $this->artisan('social:import-campaign', ['file' => $file])->expectsOutputToContain('Automatic posting is off for tiktok')->doesntExpectOutputToContain('is not connected')
        ->expectsOutputToContain('Created: 4')->assertSuccessful();
    $status = fn () => SocialPost::query()->with('suggestion')->get()->mapWithKeys(fn (SocialPost $p) => [$p->suggestion->source_meta['import_key'] => $p->status])->sortKeys()->all();

    $this->travelTo('2026-12-27 11:00:00');
    $this->artisan('social:publish-due')->assertSuccessful();
    expect($status())->toBe(['p-1-ig' => 'queued', 'p-1-tt' => 'queued', 'p-2-tt' => 'queued', 'p-3-tt' => 'queued']);

    file_put_contents($keys = tempnam(sys_get_temp_dir(), 'keys'), "p-1-tt\r\n\n  p-2-tt \nno-such-key\np-1-tt\np-1-ig\n");
    $this->artisan('social:mark-uploaded', ['platform' => 'tiktok', 'file' => $keys])
        ->expectsOutputToContain('Keys: 4, now scheduled: 1, now published: 1, unchanged: 0, not found: 2')->expectsOutputToContain('no-such-key, p-1-ig')->assertSuccessful();
    expect($status())->toBe($recorded = ['p-1-ig' => 'queued', 'p-1-tt' => 'published', 'p-2-tt' => 'scheduled', 'p-3-tt' => 'queued']);

    $this->artisan('social:mark-uploaded', ['platform' => 'tiktok', 'file' => $keys])->expectsOutputToContain('now scheduled: 0, now published: 0, unchanged: 2, not found: 2')->assertSuccessful();
    $this->artisan('social:import-campaign', ['file' => $file])->expectsOutputToContain('already sent (left alone): 2')->assertSuccessful();
    expect($status())->toBe($recorded);
});

it('marks nothing as uploaded on an automatic platform or without keys', function () {
    $this->travelTo('2026-12-26 09:00:00');
    $this->artisan('social:import-campaign', ['file' => ($this->campaignFile)([($this->row)('a')])])->assertSuccessful();
    file_put_contents($keys = tempnam(sys_get_temp_dir(), 'keys'), 'a');

    $this->artisan('social:mark-uploaded', ['platform' => 'facebook', 'file' => $keys])->expectsOutputToContain('Automatic posting is on for facebook')->assertFailed();
    $this->artisan('social:mark-uploaded', ['platform' => 'facebook', 'file' => $keys.'-missing'])->expectsOutputToContain('one import key per line')->assertFailed();

    expect(SocialPost::sole()->status)->toBe('queued');
});
