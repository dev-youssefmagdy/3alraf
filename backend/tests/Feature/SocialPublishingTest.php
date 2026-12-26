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
use App\Services\Social\SocialPublisher;
use App\Support\Marketing\SuggestionScopes;
use Database\Seeders\FoundationSeeder;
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
    [$fb, $ig, $igDone, $fbFailed] = [$post('facebook', 'published'), $post('instagram', 'failed'), $post('instagram', 'published'), $post('facebook', 'failed')];
    $this->get('/marketer/social/posts')->assertOk()->assertSee("data-social-post=\"{$fb->id}\"", false)->assertSee("data-social-post=\"{$ig->id}\"", false);
    $this->get('/marketer/social/posts?platform=instagram&status=failed')->assertOk()->assertSee("data-social-post=\"{$ig->id}\"", false)
        ->assertDontSee("data-social-post=\"{$fb->id}\"", false)->assertDontSee("data-social-post=\"{$igDone->id}\"", false)->assertDontSee("data-social-post=\"{$fbFailed->id}\"", false);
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

    expect($post->fresh())->status->toBe('failed')->attempts->toBe(1)->and(($this->feedCalls)())->toBe(1);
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

it('updates a waiting post on a second import of the same key instead of adding one, and leaves a sent post alone', function () {
    $this->travelTo('2026-12-26 09:00:00');
    $rows = [($this->row)('a'), ($this->row)('b')];
    $this->artisan('social:import-campaign', ['file' => ($this->campaignFile)($rows)])->assertSuccessful();
    $a = SocialPost::query()->orderBy('id')->firstOrFail();
    $b = SocialPost::query()->orderByDesc('id')->firstOrFail();
    $b->update(['status' => 'published']);

    $rows[0] = ['caption' => ['ar' => 'نص مصحح'], 'scheduled_at' => '2027-01-06 12:30'] + $rows[0];
    $rows[1] = ['caption' => ['ar' => 'تغيير بعد النشر']] + $rows[1];
    $this->artisan('social:import-campaign', ['file' => ($this->campaignFile)($rows)])
        ->expectsOutputToContain('already sent (left alone): 1')->expectsOutputToContain('Created: 0, updated: 1, unchanged: 0')->assertSuccessful();

    expect(SocialPost::count())->toBe(2)
        ->and(MarketingSuggestion::count())->toBe(2)
        ->and($a->fresh()->scheduled_at->utc()->format('Y-m-d H:i:s'))->toBe('2027-01-06 10:30:00')   // 12:30 in Cairo
        ->and($a->suggestion->fresh()->payload['caption'])->toBe(['ar' => 'نص مصحح'])
        ->and($a->suggestion->fresh()->status->value)->toBe('applied')
        ->and($b->suggestion->fresh()->payload['caption'])->toBe(['ar' => 'كل سنة وأنتم طيبين']);

    $this->artisan('social:import-campaign', ['file' => ($this->campaignFile)($rows)])->expectsOutputToContain('updated: 0, unchanged: 1')->assertSuccessful();
    expect(SocialPost::count())->toBe(2);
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
