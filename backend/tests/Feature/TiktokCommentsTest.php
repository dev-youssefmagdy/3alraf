<?php

// TikTok comments: sign-in at TikTok, polling, replies without a link or a price, slow limits, and a clear stop when TikTok has no comment tools for us.

use App\Jobs\SupportReplyJob;
use App\Models\Category;
use App\Models\MarketingSuggestion;
use App\Models\Product;
use App\Models\Setting;
use App\Models\SocialPost;
use App\Models\SupportConversation;
use App\Models\SupportMessage;
use App\Services\Support\SupportSettings;
use App\Services\Support\TiktokComments;
use Database\Seeders\FoundationSeeder;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    $this->seed(FoundationSeeder::class);
    Cache::flush();
    config(['support.tiktok.pause_seconds' => 0]);
    SupportSettings::save(['enabled' => true, 'modes' => ['tiktok_comment' => 'auto']]);
    $this->tools = ['account_user_post_list_get', 'account_user_comment_list_get', 'account_user_comment_reply_create'];
    $this->comments = [];
    $this->refresh = Http::response(['access_token' => 'at-2', 'refresh_token' => 'rt-2', 'expires_in' => 86400]);
    Http::fake(function (HttpRequest $r) {
        $url = $r->url();
        $base = 'https://business-api.tiktok.com/open_mcp/tt-ads-mcp-organic-social';
        $tool = fn (array $data) => Http::response(['jsonrpc' => '2.0', 'id' => 1, 'result' => ['content' => [['type' => 'text', 'text' => json_encode(['code' => 0, 'message' => 'OK', 'data' => $data])]]]]);

        return match (true) {
            str_contains($url, '.well-known') => Http::response(collect(['authorization' => 'authorize', 'registration' => 'register', 'token' => 'token', 'revocation' => 'revoke'])->mapWithKeys(fn ($path, $n) => [$n.'_endpoint' => "$base/oauth/tiktok/$path"])->all()),
            str_ends_with($url, '/register') => Http::response(['client_id' => 'client-1'], 201),
            str_ends_with($url, '/token') => $r['grant_type'] === 'refresh_token' ? $this->refresh : Http::response(['access_token' => 'at-1', 'refresh_token' => 'rt-1', 'expires_in' => 86400]),
            str_ends_with($url, '/revoke') => Http::response([]),
            $r['method'] === 'tools/list' => Http::response(['result' => ['tools' => array_map(fn ($n) => ['name' => $n], $this->tools)]]),
            $r['params']['name'] === 'account_user_post_list_get' => $tool(['videos' => [['item_id' => '7001', 'caption' => 'ساعة شيك لكل يوم ⌚ #ساعات']]]),
            $r['params']['name'] === 'account_user_comment_list_get' => $tool(['comments' => $this->comments]),
            default => $tool(['comment_id' => uniqid('r')]),
        };
    });
    $this->on = fn (array $state = []) => TiktokComments::save($state + ['client_id' => 'client-1', 'access_token' => 'at-1', 'refresh_token' => 'rt-1', 'expires_at' => now()->addDay()->timestamp, 'since' => now()->subHour()->timestamp]);
    $this->says = fn (string $text, string $from = 'user-1', array $more = []) => $more + ['comment_id' => uniqid('c'), 'unique_identifier' => $from, 'display_name' => 'Sara', 'text' => $text, 'create_time' => (string) now()->timestamp, 'owner' => false];
    $this->replies = fn () => Http::recorded(fn (HttpRequest $r) => ($r['params']['name'] ?? '') === 'account_user_comment_reply_create')->map(fn ($p) => $p[0]['params']['arguments'])->values();
});

it('signs in at TikTok with a one-time state and keeps the tokens encrypted', function () {
    $this->actingAs(marketerOwner(), 'marketer');
    $url = $this->postJson('/marketer/support/settings/tiktok')->assertOk()->json('redirect');
    parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
    expect($q)->toMatchArray(['client_id' => 'client-1', 'code_challenge_method' => 'S256'])->and($q['redirect_uri'])->toBe(route('marketer.support.settings.tiktok.callback'));

    $this->get('/marketer/support/settings/tiktok/callback?code=abc&state=forged')->assertSessionHas('error');
    expect(TiktokComments::state()['access_token'])->toBe('');

    $url = $this->postJson('/marketer/support/settings/tiktok')->json('redirect');
    parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
    $this->get('/marketer/support/settings/tiktok/callback?code=abc&state='.$q['state'])->assertSessionHas('success');
    expect(TiktokComments::state()['access_token'])->toBe('at-1')->and((string) Setting::where('key', 'support_tiktok')->first()->getRawOriginal('value'))->not->toContain('at-1');
    Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/token') && rtrim(strtr(base64_encode(hash('sha256', $r['code_verifier'], true)), '+/', '-_'), '=') === $q['code_challenge']);
    $this->get('/marketer/support/settings')->assertOk()->assertDontSee('at-1')->assertDontSee('rt-1');

    $this->postJson('/marketer/support/settings/tiktok/disconnect')->assertOk();
    expect(TiktokComments::state()['refresh_token'])->toBe('');
    Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/revoke') && $r['token'] === 'rt-1');

    $this->actingAs(makeMarketer(['support.view']), 'marketer')->postJson('/marketer/support/settings/tiktok')->assertForbidden();
});

it('says so and stops asking when TikTok has no comment tools for this account', function () {
    $this->tools = ['account_user_get'];
    app(TiktokComments::class)->authorizeUrl('https://x.test/cb', 's', 'v');
    app(TiktokComments::class)->connect('code', 'v');
    expect(TiktokComments::state()['error'])->toBe('no_tools');
    $this->actingAs(marketerOwner(), 'marketer')->get('/marketer/support/settings')->assertSee(__('support.tiktok.errors.no_tools'));

    $before = Http::recorded()->count();
    $this->artisan('support:tiktok-comments')->assertSuccessful();
    expect(Http::recorded()->count())->toBe($before);
});

it('answers a new question once, without a link or a price, and leaves the rest alone', function () {
    ($this->on)();
    $category = Category::create(['name' => ['ar' => 'ساعات', 'en' => 'Watches'], 'slug' => 'watches', 'path' => '', 'depth' => 0]);
    $p = listProduct(Product::create(['type' => 'simple', 'name' => ['ar' => 'ساعة جنيفا', 'en' => 'Geneva Watch'], 'slug' => 'geneva', 'sku' => 'g', 'barcode' => '2000000000991']), ['price' => '735.00']);
    $p->categories()->attach($category);
    $s = MarketingSuggestion::create(['type' => 'social_content', 'title' => 'v', 'status' => 'applied', 'source' => 'panel', 'priority' => 'normal', 'content_hash' => 'h', 'payload' => ['caption' => ['ar' => 'ساعة شيك لكل يوم ⌚']],
        'target_entity_type' => 'product', 'target_entity_id' => $p->id]);
    SocialPost::create(['suggestion_id' => $s->id, 'platform' => 'tiktok', 'status' => 'published', 'published_at' => now()]);
    // the caption on TikTok also has the hashtags
    $this->comments = [($this->says)('بكام؟', 'a'), ($this->says)('بكام', 'owner', ['owner' => true]), ($this->says)('السعر', 'old', ['create_time' => (string) now()->subHours(3)->timestamp]),
        ($this->says)('السعر', 'answered', ['reply_list' => [['owner' => true, 'text' => 'رد']]])];

    $this->artisan('support:tiktok-comments')->assertSuccessful();
    $this->artisan('support:tiktok-comments')->assertSuccessful();

    $sent = ($this->replies)();
    expect($sent)->toHaveCount(1)->and($sent[0]['video_id'])->toBe('7001')->and($sent[0]['text'])->not->toContain('http')->not->toContain('735')->not->toContain('البايو')->toContain('ساعة جنيفا')
        ->and(SupportConversation::sole()->customer_id)->toBe('a');
});

it('understands an answer that comes as an event stream', function () {
    ($this->on)();
    Http::swap(new Factory);
    $json = json_encode(['jsonrpc' => '2.0', 'id' => 1, 'result' => ['content' => [['type' => 'text', 'text' => json_encode(['code' => 0, 'data' => ['videos' => [['item_id' => '7001']]]])]]]]);
    Http::fake(['*' => Http::response("event: message\ndata: $json\n\n", 200, ['Content-Type' => 'text/event-stream'])]);
    expect(app(TiktokComments::class)->videos())->toBe([['item_id' => '7001']]);
});

it('says that the link is in the bio only when the setting is on', function () {
    ($this->on)();
    SupportSettings::save(['tiktok_bio' => true]);
    $this->comments = [($this->says)('السعر')];
    $this->artisan('support:tiktok-comments');
    expect(($this->replies)()[0]['text'])->toContain('البايو')->toContain('منتجاتنا');
});

it('starts with the comments written after it was switched on', function () {
    ($this->on)(['since' => null]);
    $this->comments = [($this->says)('السعر')];
    $this->artisan('support:tiktok-comments');
    expect(SupportMessage::count())->toBe(0)->and(TiktokComments::state()['since'])->not->toBeNull();

    SupportSettings::save(['modes' => ['tiktok_comment' => 'manual']]);
    $this->artisan('support:tiktok-comments');
    expect(TiktokComments::state()['since'])->toBeNull();
    Http::assertNothingSent();
});

it('leaves what is over the hourly limit to a person', function () {
    ($this->on)();
    config(['support.tiktok.per_hour' => 1]);
    $this->comments = [($this->says)('السعر', 'a'), ($this->says)('السعر', 'b')];
    $this->artisan('support:tiktok-comments');
    expect(($this->replies)())->toHaveCount(1)->and(SupportConversation::where('status', 'human')->sole()->messages()->where('status', 'suggested')->count())->toBe(1);
});

it('waits between two replies', function () {
    ($this->on)();
    $this->comments = [($this->says)('السعر', 'a')];
    $this->artisan('support:tiktok-comments');
    config(['support.tiktok.pause_seconds' => 90]);
    $c = SupportConversation::sole()->replicate()->fill(['thread_key' => 'x', 'customer_id' => 'b', 'status' => 'open']);
    $c->save();
    $c->messages()->create(['platform' => 'tiktok', 'external_id' => 'c-b', 'direction' => 'in', 'author' => 'customer', 'body' => 'السعر', 'status' => 'received']);

    Queue::fake();
    app()->call([new SupportReplyJob($c->id), 'handle']);
    Queue::assertPushed(SupportReplyJob::class, fn ($job) => $job->delay >= 60);
    expect(($this->replies)())->toHaveCount(1);
});

it('refreshes an old token, and stops when the sign-in has ended', function () {
    ($this->on)(['expires_at' => now()->timestamp]);
    $this->artisan('support:tiktok-comments')->assertSuccessful();
    expect(TiktokComments::state())->toMatchArray(['access_token' => 'at-2', 'refresh_token' => 'rt-2', 'error' => null]);

    ($this->on)(['expires_at' => now()->timestamp]);
    $this->refresh = Http::response(['error' => 'invalid_grant'], 400);
    $this->artisan('support:tiktok-comments')->assertFailed();
    expect(TiktokComments::state()['error'])->toBe('signed_out');
});

it('refuses a link that a person types into a TikTok comment', function () {
    ($this->on)();
    SupportSettings::save(['modes' => ['tiktok_comment' => 'suggest']]);
    $this->comments = [($this->says)('السعر')];
    $this->artisan('support:tiktok-comments');
    $c = SupportConversation::sole();
    $this->actingAs(marketerOwner(), 'marketer')->postJson("/marketer/support/{$c->id}/reply", ['text' => 'https://3alraf.com/ar'])->assertStatus(422)->assertJsonPath('message', __('support.tiktok.errors.link'));
    expect(($this->replies)())->toHaveCount(0);
});
