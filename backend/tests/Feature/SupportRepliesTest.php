<?php

// Automatic replies: rules and templates (no AI), the link instead of a price, private replies to comments, manners, and the templates in the panel.

use App\Jobs\SupportReplyJob;
use App\Models\Bundle;
use App\Models\Category;
use App\Models\MarketingSuggestion;
use App\Models\Product;
use App\Models\SocialAccount;
use App\Models\SocialPost;
use App\Models\SupportConversation;
use App\Models\SupportMessage;
use App\Services\Support\SupportReplies;
use App\Services\Support\SupportSettings;
use Database\Seeders\FoundationSeeder;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $this->seed(FoundationSeeder::class);
    Cache::flush();
    SocialAccount::for('facebook')->fill(['status' => 'connected', 'account_id' => '123456789', 'account_name' => '3alraf', 'credentials' => ['access_token' => 'PAGE-TOKEN']])->save();
    SupportSettings::save(['enabled' => true, 'app_secret' => 'meta-app-secret-xxxxxxxx', 'modes' => ['facebook_dm' => 'auto', 'facebook_comment' => 'auto']]);

    $this->category = Category::create(['name' => ['ar' => 'ساعات رجالي', 'en' => 'Men Watches'], 'slug' => 'mens-watches', 'path' => '', 'depth' => 0]);
    $this->product = function (string $ar, string $en, string $slug): Product {
        $p = listProduct(Product::create(['type' => 'simple', 'name' => ['ar' => $ar, 'en' => $en], 'slug' => $slug, 'sku' => $slug, 'barcode' => (string) random_int(10 ** 12, 10 ** 13 - 1)]), ['price' => '735.00']);
        $p->categories()->attach($this->category);

        return $p;
    };
    $this->watch = ($this->product)('ساعة جنيفا رجالي سوار جلد', 'Geneva Men Watch Leather Band', 'geneva-leather');
    ($this->product)('ساعة كوارتز رجالي سوار معدن', 'Quartz Men Watch Metal Band', 'quartz-metal');
    Bundle::create(['name' => ['ar' => 'باكدج العناية', 'en' => 'Care Bundle'], 'slug' => 'care', 'price' => '500.00', 'is_active' => true]);
    $suggestion = MarketingSuggestion::create(['type' => 'social_content', 'title' => 'post', 'status' => 'applied', 'source' => 'panel', 'priority' => 'normal', 'payload' => [], 'content_hash' => 'h1',
        'target_entity_type' => 'product', 'target_entity_id' => $this->watch->id]);
    $this->post = SocialPost::create(['suggestion_id' => $suggestion->id, 'platform' => 'facebook', 'status' => 'published', 'external_id' => '123456789_777000', 'published_at' => now()]);

    $this->privateReply = Http::response(['recipient_id' => 'PSID-5', 'message_id' => 'm_private']);
    Http::fake(['graph.facebook.com/*/messages' => fn (HttpRequest $r) => str_contains($r['recipient'], 'comment_id') ? $this->privateReply : Http::response(['message_id' => uniqid('m_')]),
        'graph.facebook.com/*/comments' => fn () => Http::response(['id' => uniqid('c_')]), 'graph.facebook.com/*' => Http::response(['name' => 'Mona Ali'])]);

    $event = function (array $entry) {
        $raw = json_encode(['object' => 'page', 'entry' => [['id' => '123456789'] + $entry]]);
        $this->call('POST', '/webhooks/meta', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $raw, 'meta-app-secret-xxxxxxxx')], $raw)->assertOk();
    };
    $this->dm = fn (string $text, array $message = [], array $event2 = []) => $event(['messaging' => [$event2 + ['sender' => ['id' => 'PSID-7'], 'recipient' => ['id' => '123456789'], 'timestamp' => now()->getTimestampMs(),
        'message' => $message + ['mid' => uniqid('mid.'), 'text' => $text]]]]);
    $this->comment = fn (string $text, array $value = []) => $event(['changes' => [['field' => 'feed', 'value' => $value + ['item' => 'comment', 'verb' => 'add', 'comment_id' => uniqid('777000_'), 'post_id' => '123456789_777000',
        'from' => ['id' => 'U5', 'name' => 'Sara'], 'message' => $text, 'created_time' => now()->timestamp]]]]);
    $this->sent = fn (string $end) => Http::recorded(fn (HttpRequest $r) => $r->method() === 'POST' && str_ends_with($r->url(), $end))
        ->map(fn ($pair) => isset($pair[0]['recipient']) ? json_decode($pair[0]['message'], true)['text'] : $pair[0]['message'])->values()->all();
    $this->decide = fn (string $text, string $kind = 'dm', array $refs = [], array $past = []) => app(SupportReplies::class)->decide('facebook', $kind, $text, $refs, $past);
});

it('answers a price question under a post with the link in a private message and a public line without a link', function () {
    ($this->comment)('بكام؟');

    [$private] = ($this->sent)('/123456789/messages');
    [$public] = ($this->sent)('/comments');
    expect($private)->toContain('/product/geneva-leather')->toContain('ساعة جنيفا')->not->toContain('735')
        ->and($public)->not->toContain('http')->not->toContain('735')->toContain('خاصة');
    // the private thread is kept, so that the customer's answer there continues it
    expect(SupportConversation::firstWhere('kind', 'dm')->only(['customer_id', 'status']))->toBe(['customer_id' => 'PSID-5', 'status' => 'closed'])
        ->and(SupportMessage::where('external_id', 'm_private')->sole()->body)->toBe($private);
});

it('does not claim a private message that Facebook refused', function () {
    $this->privateReply = Http::response(['error' => ['message' => 'no permission', 'code' => 10]], 403);
    ($this->comment)('السعر');

    [$public] = ($this->sent)('/comments');
    expect($public)->toContain('موقعنا')->toContain('ساعة جنيفا')->not->toContain('رسالة خاصة')->not->toContain('http')
        ->and(SupportMessage::where('direction', 'out')->sole()->only(['status', 'body']))->toBe(['status' => 'sent', 'body' => $public]);
});

it('chooses the template and the link', function (string $text, array $templates, ?string $link) {
    $r = ($this->decide)($text);
    expect(array_values(array_diff($r['templates'], ['footer'])))->toBe($templates)->and($r['reply'])->not->toContain('735');
    $link === null ? expect($r['link'])->toBeNull() : expect($r['link'])->toContain($link);
})->with([
    'price of a named product' => ['بكام ساعة جنيفا جلد', ['price'], '/product/geneva-leather'],
    'Franco-Arabic' => ['bkam sa3a regali', ['category'], '/mens-watches'],
    'a category' => ['عندكم ساعات رجالي؟', ['category'], '/mens-watches'],
    'English' => ['how much is the Geneva leather watch?', ['price'], '/product/geneva-leather'],
    'a link of ours' => ['https://3alraf.com/ar/product/geneva-leather ده بكام', ['ask'], '/products'],   // another host than this installation
    'an unknown thing' => ['عندكم غسالة؟', ['ask'], '/products'],
    'delivery' => ['التوصيل للمنيا بكام', ['shipping'], null],
    'cash on delivery' => ['ينفع الدفع عند الاستلام؟', ['payment'], null],
    'greeting' => ['السلام عليكم', ['greeting'], '/products'],
    'complaint' => ['المنتج وصل مكسور', ['human'], null],
    'order' => ['فين الاوردر بتاعي', ['human'], null],
    'thanks' => ['شكرا جدا', ['thanks'], null],
    'a code that does not work' => ['الكود مش شغال', ['coupon'], null],
    'two codes' => ['ينفع استخدم كودين؟', ['coupon'], null],
    'bundles' => ['عندكم باكدجات؟', ['category'], '/bundles'],
    'spam' => ['اربح 1000 دولار يوميا', [], null],
    'an emoji' => ['👍', [], null],
]);

it('stays silent under a comment that asks nothing', function (string $text) {
    ($this->comment)($text);
    expect(($this->sent)('/comments'))->toBe([])->and(($this->sent)('/messages'))->toBe([]);
})->with(['a tagged friend' => 'Mona Ahmed', 'a dot' => '.', 'a friend asked' => 'ايه رايك يا منى']);

it('answers several messages in a row once and never repeats a template within 12 hours', function () {
    ($this->dm)('بكام ساعة جنيفا جلد');
    ($this->dm)('السعر كام يعني');
    ($this->dm)('السعر؟');

    $texts = ($this->sent)('/messages');
    expect($texts)->toHaveCount(2)->and($texts[0])->toContain('/product/geneva-leather')->and($texts[1])->toContain('حد من فريق')
        ->and(SupportConversation::sole()->status)->toBe('human');
});

it('waits for the last message of a turn', function () {
    SupportSettings::save(['enabled' => false]);
    ($this->dm)('السلام عليكم');
    ($this->dm)('بكام ساعة جنيفا جلد');
    SupportSettings::save(['enabled' => true]);
    $c = SupportConversation::sole();
    [$first, $last] = $c->messages()->orderBy('id')->pluck('id')->all();

    SupportReplyJob::dispatch($c->id, $first);
    expect(($this->sent)('/messages'))->toBe([]);
    SupportReplyJob::dispatch($c->id, $last);
    expect(($this->sent)('/messages'))->toHaveCount(1);
});

it('uses the post a message was sent from, and gives a photo to a person', function () {
    ($this->dm)('ده بكام', [], ['referral' => ['ads_context_data' => ['post_id' => '777000']]]);
    expect(($this->sent)('/messages')[0])->toContain('/product/geneva-leather');

    ($this->dm)('', ['text' => null, 'attachments' => [['type' => 'image', 'payload' => ['url' => 'https://cdn.example/x.jpg']]]]);
    expect(SupportConversation::sole()->status)->toBe('human')->and(($this->sent)('/messages'))->toHaveCount(2);
});

it('stays quiet after the team wrote in Messenger itself', function () {
    ($this->dm)('', ['text' => 'مع حضرتك أحمد من الفريق', 'is_echo' => true], ['sender' => ['id' => '123456789'], 'recipient' => ['id' => 'PSID-7']]);
    ($this->dm)('بكام ساعة جنيفا جلد');
    expect(($this->sent)('/messages'))->toBe([])->and(SupportConversation::sole()->messages()->pluck('author')->all())->toBe(['human', 'customer']);
});

it('ignores the echo of its own messages', function () {
    ($this->dm)('', ['text' => 'x', 'is_echo' => true, 'metadata' => 'support'], ['sender' => ['id' => '123456789'], 'recipient' => ['id' => 'PSID-7']]);
    expect(SupportMessage::count())->toBe(0);
});

it('has clean default templates in both languages', function () {
    foreach (app(SupportReplies::class)->templates() as $key => $texts) {
        foreach ($texts as $text) {
            expect(SupportReplies::problem($key, $text))->toBeNull()->and($text)->not->toContain('support_replies.')->not->toContain('عند الاستلام')->not->toContain('on delivery');
        }
    }
});

it('recognises a price but not a size', function (string $text, bool $price) {
    expect(SupportReplies::statesPrice($text))->toBe($price);
})->with([['السعر 250 جنيه', true], ['بـ 99', true], ['١٥٠ ج.م', true], ['only 300 EGP', true], ['شامبو 400 مل', false], ['باور بانك 20000 mAh', false], ['التوصيل لكل المحافظات', false]]);

it('saves only changed templates and refuses a price, a missing link or a public link', function () {
    $this->actingAs(marketerOwner(), 'marketer');
    $save = fn (array $templates) => $this->postJson('/marketer/support/settings', ['enabled' => 1, 'provider' => 'claude', 'min_confidence' => 80, 'modes' => ['facebook_dm' => 'auto'], 'templates' => $templates]);

    $save(['thanks' => ['ar' => 'على الرحب والسعة', 'en' => trans('support_replies.thanks', [], 'en')], 'ask' => ['ar' => '']])->assertOk();
    expect(SupportSettings::get('templates'))->toBe(['thanks' => ['ar' => 'على الرحب والسعة']])->and(($this->decide)('شكرا')['reply'])->toBe('على الرحب والسعة');

    $save(['price' => ['ar' => 'السعر 200 جنيه {link}'], 'product' => ['ar' => 'اهلا {product}'], 'comment_sent' => ['ar' => 'https://3alraf.com'], 'human' => ['ar' => '{link}']])
        ->assertUnprocessable()->assertJsonValidationErrors(['templates.price.ar', 'templates.product.ar', 'templates.comment_sent.ar', 'templates.human.ar']);
    $save(['nope' => ['ar' => 'x']])->assertUnprocessable();
    expect(SupportSettings::get('templates'))->toHaveCount(1);
});

it('tries a message in the settings without sending anything', function () {
    $this->actingAs(marketerOwner(), 'marketer');
    $this->get('/marketer/support/settings')->assertOk()->assertSee('data-support-try', false)->assertSee('templates[comment_site][ar]', false);
    $this->postJson('/marketer/support/settings/try', ['message' => 'بكام', 'kind' => 'comment', 'post' => $this->post->id])->assertOk()
        ->assertJsonPath('data.templates.0', __('support.tpl.price.0'))->assertJsonPath('data.link', fn ($link) => str_contains($link, '/product/geneva-leather'))
        ->assertJsonPath('data.public', fn ($text) => $text !== '' && ! str_contains($text, 'http'));
    expect(SupportMessage::count())->toBe(0);
    Http::assertNothingSent();

    $this->actingAs(makeMarketer(['support.view']), 'marketer')->postJson('/marketer/support/settings/try', ['message' => 'x', 'kind' => 'dm'])->assertForbidden();
});
