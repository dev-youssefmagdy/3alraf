<?php

// AI customer support: Meta webhook → conversations → AI draft / auto reply / human handover, and the marketer panel inbox + settings.

use App\Models\Product;
use App\Models\SocialAccount;
use App\Models\SupportConversation;
use App\Services\Support\SupportBrain;
use App\Services\Support\SupportKnowledge;
use App\Services\Support\SupportSettings;
use Database\Seeders\FoundationSeeder;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $this->seed(FoundationSeeder::class);
    Cache::flush();
    $this->owner = marketerOwner();
    SocialAccount::for('facebook')->fill(['status' => 'connected', 'account_id' => '123456789', 'account_name' => '3alraf', 'credentials' => ['access_token' => 'PAGE-TOKEN']])->save();
    SupportSettings::save(['enabled' => true, 'app_secret' => 'meta-app-secret-xxxxxxxx', 'verify_token' => 'verify-me']);
    Http::fake(['graph.facebook.com/*/messages' => fn () => Http::response(['message_id' => uniqid('m_out_')]), 'graph.facebook.com/*/comments' => Http::response(['id' => 'c_out_1']),
        'graph.facebook.com/*' => Http::response(['name' => 'Mona Ali'])]);

    // a signed Meta event, exactly as the Page webhook sends it
    $this->meta = function (array $body) {
        $raw = json_encode($body);

        return $this->call('POST', '/webhooks/meta', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $raw, 'meta-app-secret-xxxxxxxx')], $raw);
    };
    $this->dm = fn (string $text, string $mid = 'mid.1', ?int $ms = null) => ($this->meta)(['object' => 'page', 'entry' => [['id' => '123456789', 'messaging' => [
        ['sender' => ['id' => 'PSID-7'], 'recipient' => ['id' => '123456789'], 'timestamp' => $ms ?? now()->getTimestampMs(), 'message' => ['mid' => $mid, 'text' => $text]]]]]]);
    $this->ai = fn (array $answer) => $this->mock(SupportBrain::class, fn ($m) => $m->shouldReceive('ask')->andReturn(['provider' => 'test', 'tokens' => ['in' => 1, 'out' => 1],
        'data' => $answer + ['intent' => 'general', 'confidence' => 95, 'reply' => 'أهلاً بيكي! تحت أمرك.', 'needs_human' => false, 'reason' => '']]));
    $this->sentToCustomer = fn () => Http::recorded(fn (HttpRequest $r) => str_contains($r->url(), '/messages') || str_contains($r->url(), '/comments'))->count();
});

it('answers Meta\'s URL verification only with the right token and rejects unsigned events', function () {
    $this->get('/webhooks/meta?hub.mode=subscribe&hub.verify_token=verify-me&hub.challenge=4242')->assertOk()->assertSee('4242');
    $this->get('/webhooks/meta?hub.mode=subscribe&hub.verify_token=wrong&hub.challenge=4242')->assertForbidden();
    $this->postJson('/webhooks/meta', ['object' => 'page', 'entry' => []], ['X-Hub-Signature-256' => 'sha256=bad'])->assertUnauthorized();
    expect(SupportConversation::count())->toBe(0);
});

it('stores a message once and, in supervised mode, keeps the answer as a draft until a person sends it', function () {
    ($this->dm)('عندكم كريم مرطب؟')->assertOk();
    ($this->dm)('عندكم كريم مرطب؟')->assertOk();   // Meta redelivers the same event

    $c = SupportConversation::sole();
    expect($c->messages()->where('direction', 'in')->count())->toBe(1)->and($c->customer_name)->toBe('Mona Ali')->and($c->status)->toBe('open');
    $draft = $c->messages()->where('status', 'suggested')->sole();
    expect(($this->sentToCustomer)())->toBe(0);

    $this->actingAs($this->owner, 'marketer')->postJson("/marketer/support/messages/{$draft->id}/approve", ['text' => 'أهلاً! أيوه متوفر.'])->assertOk();
    expect($draft->fresh()->status)->toBe('sent')->and($draft->fresh()->body)->toBe('أهلاً! أيوه متوفر.');
    Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/123456789/messages') && str_contains($r['recipient'], 'PSID-7') && str_contains($r['message'], 'متوفر'));
});

it('lets the AI answer alone what no template does, but hands over a price, a complaint and low confidence', function (array $answer, string $status, int $sent, ?string $rule) {
    SupportSettings::save(['modes' => ['facebook_dm' => 'auto'], 'claude_key' => 'test-key']);
    ($this->ai)($answer);
    ($this->dm)('هل الموقع امن؟');

    $c = SupportConversation::sole();
    expect($c->status)->toBe($status)->and(($this->sentToCustomer)())->toBe($sent)
        ->and($c->messages()->where('direction', 'note')->first()?->meta['rule'] ?? null)->toBe($rule);
})->with([
    'safe answer is sent' => [[], 'open', 1, null],
    'a price' => [['reply' => 'سعره 999 جنيه', 'intent' => 'price'], 'human', 0, 'price'],
    'cash on delivery' => [['reply' => 'الدفع عند الاستلام متاح', 'intent' => 'payment'], 'human', 0, 'cash_on_delivery'],
    'a number not in the store data' => [['reply' => 'بيوصل خلال 72 ساعة'], 'human', 0, 'unverified_number'],
    'complaint' => [['intent' => 'complaint'], 'human', 0, 'sensitive_intent'],
    'not sure enough' => [['confidence' => 40], 'human', 0, 'low_confidence'],
    'link outside the store' => [['reply' => 'شوفي https://evil.example/x'], 'human', 0, 'foreign_link'],
]);

it('stops the AI once a person takes over and resumes it when the conversation is given back', function () {
    SupportSettings::save(['modes' => ['facebook_dm' => 'auto']]);
    ($this->dm)('مرحبا', 'mid.1');
    $c = SupportConversation::sole();
    $this->actingAs($this->owner, 'marketer')->postJson("/marketer/support/{$c->id}/reply", ['text' => 'معاكي من الفريق'])->assertOk();
    expect($c->fresh()->ai_paused)->toBeTrue()->and($c->fresh()->assigned_to)->toBe($this->owner->id);

    ($this->dm)('طيب شكراً', 'mid.2');
    expect(($this->sentToCustomer)())->toBe(2);   // the first automatic answer + the person's reply, nothing after the takeover

    $this->postJson("/marketer/support/{$c->id}/release")->assertOk();
    expect(($this->sentToCustomer)())->toBe(3)->and($c->fresh()->status)->toBe('open');
});

it('refuses a reply after the 24-hour messaging window', function () {
    ($this->dm)('مرحبا', 'mid.old', now()->subHours(30)->getTimestampMs());
    $c = SupportConversation::sole();
    $this->actingAs($this->owner, 'marketer')->postJson("/marketer/support/{$c->id}/reply", ['text' => 'أهلاً'])->assertStatus(422)->assertJsonPath('message', __('support.errors.window'));
    expect(($this->sentToCustomer)())->toBe(0)->and($c->messages()->where('status', 'failed')->count())->toBe(1);
});

it('stores a Facebook comment with its post and ignores the Page\'s own comments', function () {
    SupportSettings::save(['modes' => ['facebook_comment' => 'auto']]);
    ($this->meta)(['object' => 'page', 'entry' => [['id' => '123456789', 'changes' => [['field' => 'feed', 'value' => ['item' => 'comment', 'verb' => 'add', 'comment_id' => 'POST1_C9',
        'post_id' => 'POST1', 'from' => ['id' => 'U5', 'name' => 'Sara'], 'message' => 'بكام؟', 'created_time' => now()->timestamp]],
        ['field' => 'feed', 'value' => ['item' => 'comment', 'verb' => 'add', 'comment_id' => 'POST1_C10', 'post_id' => 'POST1', 'from' => ['id' => '123456789', 'name' => '3alraf'], 'message' => 'our own reply']]]]]])->assertOk();

    expect(SupportConversation::where('kind', 'comment')->sole()->only(['kind', 'customer_name', 'post_id']))->toBe(['kind' => 'comment', 'customer_name' => 'Sara', 'post_id' => 'POST1']);
    Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/POST1_C9/comments'));
});

it('gives the AI the stock and link of matching products, never a price or the cost', function () {
    $p = listProduct(Product::create(['type' => 'simple', 'name' => ['ar' => 'كريم مرطب', 'en' => 'Moisturizer'], 'slug' => 'moist-1', 'sku' => 'MOIST1', 'barcode' => '2000000000991']),
        ['price' => '450.00', 'sale_price' => null, 'cost' => '123.45']);
    $facts = app(SupportKnowledge::class)->facts('محتاجة '.$p->name_ar);
    expect($facts)->toContain('/product/moist-1')->toContain('OUT OF STOCK')->not->toContain('450')->not->toContain('123.45');
});

it('uses OpenAI when it is the chosen provider', function () {
    SupportSettings::save(['provider' => 'openai', 'openai_key' => 'sk-test-xxxxxxxxxxxxxxxx', 'openai_model' => 'my-model']);
    Http::fake(['api.openai.com/*' => Http::response(['choices' => [['message' => ['content' => json_encode(['intent' => 'general', 'reply' => 'hi'])]]], 'usage' => ['prompt_tokens' => 9, 'completion_tokens' => 2]])]);
    $out = app(SupportBrain::class)->ask('system', 'user', ['type' => 'object', 'properties' => ['intent' => [], 'reply' => []]]);
    expect($out['provider'])->toBe('openai:my-model')->and($out['data']['reply'])->toBe('hi');
    Http::assertSent(fn (HttpRequest $r) => $r->url() === 'https://api.openai.com/v1/chat/completions' && $r['model'] === 'my-model' && $r->hasHeader('Authorization', 'Bearer sk-test-xxxxxxxxxxxxxxxx'));
});

it('shows the inbox and settings to the right people and never renders a saved secret', function () {
    ($this->dm)('مرحبا');
    $c = SupportConversation::sole();

    $this->actingAs($this->owner, 'marketer');
    $this->get('/marketer/support?c='.$c->id)->assertOk()->assertSee('data-support-conversation="'.$c->id.'"', false)->assertSee('data-support-message="suggested"', false);
    expect($c->fresh()->unread)->toBe(0);
    $this->get('/marketer/support/settings')->assertOk()->assertSee(route('webhooks.meta'), false)->assertDontSee('meta-app-secret-xxxxxxxx');
    $this->postJson('/marketer/support/settings', ['enabled' => 1, 'provider' => 'claude', 'min_confidence' => 85, 'app_secret' => '', 'modes' => ['facebook_dm' => 'auto']])->assertOk();
    expect(SupportSettings::all())->toMatchArray(['app_secret' => 'meta-app-secret-xxxxxxxx', 'min_confidence' => 85])->and(SupportSettings::get('modes.facebook_dm'))->toBe('auto');

    $reader = makeMarketer(['marketing.view', 'support.view']);
    $this->actingAs($reader, 'marketer')->get('/marketer/support')->assertOk();
    $this->get('/marketer/support/settings')->assertForbidden();
    $this->postJson("/marketer/support/{$c->id}/reply", ['text' => 'x'])->assertForbidden();
});
