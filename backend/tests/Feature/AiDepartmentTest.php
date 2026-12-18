<?php

// AI department, phase 2: agent profiles handed to Claude at the start of a run, the run history and business memory.
// Notes and history only: the API cannot approve, apply or publish, and each write needs its own token scope.

use App\DTOs\Marketing\MarketingTokenData;
use App\Models\CreativeJob;
use App\Models\Customer;
use App\Models\MarketingAgentRun;
use App\Models\MarketingMemory;
use App\Models\MarketingSuggestion;
use App\Models\Product;
use App\Models\Review;
use App\Models\SocialAccount;
use App\Models\SocialPost;
use App\Services\BarcodeService;
use App\Services\Marketing\CampaignScorer;
use App\Services\Marketing\MarketingInsights;
use App\Services\Marketing\MarketingTokenService;
use App\Services\Social\SocialMetrics;
use Database\Seeders\FoundationSeeder;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $this->seed(FoundationSeeder::class);
    $this->owner = marketerOwner();
    $this->apiAs = function (array $scopes) {
        $token = app(MarketingTokenService::class)->create(new MarketingTokenData('mcp', $scopes, null, null))[1];

        return fn (string $method, string $path, array $body = []) => $this->flushHeaders()
            ->withHeaders(['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json'])->json($method, '/api/internal/marketing/'.$path, $body);
    };
    $this->api = ($this->apiAs)(['marketing:read', 'memory:write', 'agents:run']);
});

it('lists the six agents with their default instructions and tools', function () {
    $agents = collect(($this->api)('GET', 'agents')->assertOk()->json('data'))->keyBy('key');

    expect($agents->keys()->all())->toBe(['orchestrator', 'market_intelligence', 'marketing_strategist', 'creative_director', 'sales_offers', 'customer_insights'])
        ->and($agents['sales_offers']['active'])->toBeTrue()
        ->and($agents['sales_offers']['instructions'])->toContain('never activate')
        ->and($agents['sales_offers']['tools'])->toContain('create_offer_suggestion');
});

it('starts a run with the agent brief and the brand memory, then records how it ended', function () {
    ($this->api)('POST', 'memory', ['kind' => 'brand_guideline', 'title' => 'Voice', 'body' => 'Egyptian Arabic, warm.'])->assertCreated();
    ($this->api)('POST', 'memory', ['kind' => 'market_report', 'title' => 'Perfume prices', 'body' => 'Findings…'])->assertStatus(422);   // a report needs its sources: save_market_report
    ($this->api)('POST', 'memory', ['kind' => 'promotion_history', 'title' => 'Eid offer', 'body' => 'Sold 40 bundles.'])->assertCreated();

    $start = ($this->api)('POST', 'agent-runs', ['agent' => 'marketing_strategist', 'request' => 'Plan next week'])->assertCreated();
    expect($start->json('data.agent.instructions'))->toContain('Marketing Strategist')
        ->and(array_column($start->json('data.memory'), 'title'))->toBe(['Voice']);   // reports are searched, not pushed into every brief

    $id = $start->json('data.run_id');
    ($this->api)('POST', "agent-runs/$id/finish", ['status' => 'failed', 'error' => 'No connected platform', 'tools' => ['get_social_accounts']])
        ->assertOk()->assertJsonPath('data.status', 'failed');
    ($this->api)('POST', "agent-runs/$id/finish", ['status' => 'succeeded'])->assertNotFound();   // a closed run stays closed

    ($this->api)('GET', 'agent-runs?status=failed')->assertOk()->assertJsonPath('data.0.error', 'No connected platform')->assertJsonPath('data.0.tools', ['get_social_accounts']);
});

it('refuses a run for a switched-off agent and past the daily limit', function () {
    $this->actingAs($this->owner, 'marketer')->postJson('/marketer/ai/agents/sales_offers', ['provider' => 'claude', 'is_active' => 0])->assertOk();
    $this->postJson('/marketer/ai/agents/customer_insights', ['provider' => 'openai', 'is_active' => 1, 'daily_run_limit' => 1, 'instructions' => 'Aggregates only.',
        'tools' => "get_orders_summary\nsearch_business_memory"])->assertOk();

    ($this->api)('POST', 'agent-runs', ['agent' => 'sales_offers', 'request' => 'Suggest an offer'])->assertStatus(409)->assertJsonPath('error', 'agent_disabled');
    $first = ($this->api)('POST', 'agent-runs', ['agent' => 'customer_insights', 'request' => 'Review summary'])->assertCreated();
    expect($first->json('data.agent'))->toMatchArray(['instructions' => 'Aggregates only.', 'tools' => ['get_orders_summary', 'search_business_memory'], 'provider' => 'openai']);
    ($this->api)('POST', 'agent-runs', ['agent' => 'customer_insights', 'request' => 'Again'])->assertStatus(429)->assertJsonPath('error', 'agent_limit_reached');
});

it('searches memory by kind, text and date and hides archived notes', function () {
    ($this->api)('POST', 'memory', ['kind' => 'promotion_history', 'title' => 'Ramadan prices', 'body' => 'Sourced.', 'occurred_on' => '2026-12-01', 'data' => ['sources' => ['https://example.com/a']]])->assertCreated();
    $old = ($this->api)('POST', 'memory', ['kind' => 'promotion_history', 'title' => 'Old report', 'body' => 'x', 'occurred_on' => '2026-10-01'])->json('data.id');
    ($this->api)('POST', 'memory', ['kind' => 'owner_preference', 'title' => 'No deep discounts', 'body' => 'Max 25%'])->assertCreated();

    expect(array_column(($this->api)('GET', 'memory?kind=promotion_history&from=2026-11-01')->assertOk()->json('data'), 'title'))->toBe(['Ramadan prices'])
        ->and(array_column(($this->api)('GET', 'memory?search=discount')->json('data'), 'title'))->toBe(['No deep discounts']);

    $this->actingAs($this->owner, 'marketer')->postJson("/marketer/ai/memory/$old/archive")->assertOk();
    expect(array_column(($this->api)('GET', 'memory?kind=promotion_history')->json('data'), 'title'))->toBe(['Ramadan prices'])
        ->and(MarketingMemory::find($old))->not->toBeNull();   // archived, not deleted
});

it('needs the matching scope for each write and rejects unknown fields', function () {
    $readOnly = ($this->apiAs)(['marketing:read']);
    $readOnly('POST', 'memory', ['kind' => 'note', 'title' => 'Hello', 'body' => 'x'])->assertForbidden();
    $readOnly('POST', 'agent-runs', ['agent' => 'orchestrator', 'request' => 'Hello'])->assertForbidden();
    $readOnly('GET', 'memory')->assertOk();

    ($this->api)('POST', 'memory', ['kind' => 'note', 'title' => 'Hello', 'body' => 'x', 'archived_at' => now()->toDateString()])->assertStatus(422);
    ($this->api)('POST', 'agent-runs', ['agent' => 'nobody', 'request' => 'Hello'])->assertStatus(422);
    expect(MarketingMemory::count())->toBe(0)->and(MarketingAgentRun::count())->toBe(0);
});

it('does not let one token close another token\'s run', function () {
    $id = ($this->api)('POST', 'agent-runs', ['agent' => 'orchestrator', 'request' => 'Daily report'])->json('data.run_id');
    $other = ($this->apiAs)(['agents:run']);

    $other('POST', "agent-runs/$id/finish", ['status' => 'succeeded'])->assertNotFound();
    expect(MarketingAgentRun::find($id)->status)->toBe('started');
});

it('shows the panel pages to the owner, saves a note there and keeps a marketer without the permission out', function () {
    ($this->api)('POST', 'agent-runs', ['agent' => 'orchestrator', 'request' => 'Daily report'])->assertCreated();
    $this->flushHeaders()->actingAs($this->owner, 'marketer');

    $this->get('/marketer/ai/agents')->assertOk()->assertSee('data-ai-agent="market_intelligence"', false);
    $this->get('/marketer/ai/runs')->assertOk()->assertSee('Daily report');
    $this->postJson('/marketer/ai/memory', ['kind' => 'brand_guideline', 'title' => 'Pink identity', 'body' => 'Use the existing pink.'])->assertOk();
    $this->get('/marketer/ai/memory')->assertOk()->assertSee('Pink identity');
    $this->postJson('/marketer/ai/agents/orchestrator', ['provider' => 'claude', 'is_active' => 1, 'tools' => 'Not A Tool!'])->assertStatus(422);

    $this->actingAs(makeMarketer(['marketing.view']), 'marketer');
    $this->get('/marketer/ai/agents')->assertForbidden();
    $this->postJson('/marketer/ai/memory', ['kind' => 'note', 'title' => 'Hello', 'body' => 'x'])->assertForbidden();
});

it('saves a market report only with sources, a confidence per finding and its limitations', function () {
    $report = ['title' => 'Perfume prices, Egypt', 'summary' => 'Mid-range perfumes sell at 400-600 EGP.', 'sources' => ['https://example.com/a'],
        'findings' => [['text' => 'Median price 500 EGP', 'confidence' => 'medium', 'source' => 'https://example.com/a']],
        'implications' => 'Our 450 EGP line is competitive.', 'recommended_actions' => ['Promote the 450 EGP line'], 'limitations' => 'Three stores only.'];

    ($this->api)('POST', 'market-reports', ['sources' => []] + $report)->assertStatus(422);
    ($this->api)('POST', 'market-reports', ['findings' => [['text' => 'No confidence']]] + $report)->assertStatus(422);
    ($this->api)('POST', 'market-reports', collect($report)->except('limitations')->all())->assertStatus(422);
    ($this->api)('POST', 'market-reports', ['sources' => ['javascript:alert(1)']] + $report)->assertStatus(422);
    expect(MarketingMemory::count())->toBe(0);

    ($this->api)('POST', 'market-reports', $report)->assertCreated()->assertJsonPath('data.kind', 'market_report')->assertJsonPath('data.data.findings.0.confidence', 'medium');
    $this->flushHeaders()->actingAs($this->owner, 'marketer')->get('/marketer/ai/memory?kind=market_report')->assertOk()
        ->assertSee('Median price 500 EGP')->assertSee('Three stores only.')->assertSee('https://example.com/a');
});

it('lets the owner change the opportunity score weights only when they add up to 100, and the score follows them', function () {
    $this->actingAs($this->owner, 'marketer');
    $this->get('/marketer/ai/opportunities')->assertOk();
    $this->postJson('/marketer/ai/opportunities/weights', ['velocity' => 50, 'margin' => 30, 'stock_cover' => 20, 'recency' => 15])->assertStatus(422);
    expect(CampaignScorer::weights())->toEqual(['velocity' => 35.0, 'margin' => 30.0, 'stock_cover' => 20.0, 'recency' => 15.0]);

    $this->postJson('/marketer/ai/opportunities/weights', ['velocity' => 0, 'margin' => 100, 'stock_cover' => 0, 'recency' => 0])->assertOk();
    $score = app(CampaignScorer::class)->score(['units' => 10, 'price' => '100', 'cost' => '75', 'available' => 5, 'days_since_last_sale' => 1], 10, 30);

    expect($score['score'])->toBe(50.0);   // margin 25% of the 50% that earns the full component, and nothing else counts
    ($this->api)('GET', 'campaign-candidates')->assertOk()->assertJsonPath('meta.weights.margin', 100);
});

it('reports what customers say as counts and review texts, never the customer', function () {
    $product = Product::create(['type' => 'simple', 'name' => ['en' => 'Oud', 'ar' => 'عود'], 'description' => ['en' => 'x'], 'slug' => 'oud-t', 'sku' => 'OUD-T',
        'barcode' => app(BarcodeService::class)->generateUnique()]);
    foreach ([[1, 'Leaked bottle. Call me 01012345678 or me@mail.com'], [2, 'Weak scent'], [5, 'Lovely']] as $i => [$rating, $body]) {
        $customer = Customer::create(['name' => 'Private Person '.$i, 'email' => "private$i@x.test", 'password' => 'password', 'is_active' => true]);
        Review::create(['product_id' => $product->id, 'customer_id' => $customer->id, 'rating' => $rating, 'body' => $body, 'status' => 'approved']);
    }

    $insights = ($this->api)('GET', 'customer-insights')->assertOk();
    $insights->assertJsonPath('data.reviews.total', 3)->assertJsonPath('data.reviews.average_rating', 2.67)->assertJsonPath('data.reviews.by_rating.1', 1)
        ->assertJsonPath('data.reviews.lowest_rated_products.0.product_id', $product->id)->assertJsonPath('data.returns.total', 0);

    $reviews = ($this->api)('GET', 'reviews', ['max_rating' => 3])->assertOk()->assertJsonCount(2, 'data');
    expect($reviews->getContent().$insights->getContent())->not->toContain('Private Person')->not->toContain('@x.test')->not->toContain('01012345678')->not->toContain('me@mail.com')
        ->and(collect($reviews->json('data'))->pluck('text')->all())->toContain('Weak scent');
});

it('keeps a campaign brief, reports its posts and puts dated items on the content calendar', function () {
    $day = today()->addDays(3)->toDateString();
    ($this->api)('POST', 'campaign-briefs', ['name' => 'Eid perfumes', 'summary' => 'Push the oud line before Eid.'])->assertStatus(422);   // no objective
    ($this->api)('POST', 'campaign-briefs', ['name' => 'Eid perfumes', 'summary' => 'Push the oud line before Eid.', 'objective' => 'Sell 100 bottles',
        'platforms' => ['instagram'], 'starts_on' => $day])->assertCreated()->assertJsonPath('data.kind', 'campaign_brief');
    ($this->api)('POST', 'memory', ['kind' => 'content_calendar', 'title' => 'Shoot the reel', 'body' => 'Studio at 10', 'occurred_on' => $day])->assertCreated();
    (new MarketingSuggestion)->forceFill(['type' => 'social_content', 'title' => 'Eid reel', 'status' => 'pending', 'source' => 'mcp', 'version' => 1,
        'content_hash' => str_repeat('a', 64), 'payload' => ['platform' => 'instagram', 'campaign' => 'Eid perfumes', 'suggested_publish_at' => $day.' 18:00:00']])->save();

    ($this->api)('GET', 'campaigns', ['from' => today()->toDateString(), 'to' => $day])->assertOk()
        ->assertJsonPath('data.0.name', 'Eid perfumes')->assertJsonPath('data.0.posts.total', 1)->assertJsonPath('data.0.posts.by_status.pending', 1);

    $calendar = collect(($this->api)('GET', 'content-calendar')->assertOk()->json('data'))->where('date', $day);
    expect($calendar->pluck('type')->all())->toContain('note', 'social_post')
        ->and($calendar->firstWhere('type', 'social_post'))->toMatchArray(['title' => 'Eid reel', 'platform' => 'instagram', 'status' => 'pending']);

    ($this->api)('GET', 'social-analytics')->assertOk()->assertJsonPath('data.posts', 0)->assertJsonPath('data.engagement', null);
    $this->flushHeaders()->actingAs($this->owner, 'marketer')->get('/marketer/ai/calendar')->assertOk()->assertSee('Eid reel')->assertSee('Shoot the reel');
});

it('masks phone numbers and e-mail addresses inside review text', function () {
    expect(MarketingInsights::mask('call +20 101 234 5678 or a.b@x.co, size 42'))->toBe('call [removed] or [removed], size 42');
});

it('shows the department at a glance and raises alerts for what needs the owner', function () {
    ($this->api)('GET', 'department-status')->assertOk()->assertJsonPath('data.alerts', [])->assertJsonPath('data.agents.total', 6);

    CreativeJob::create(['kind' => 'image', 'engine' => 'comfyui', 'status' => 'queued', 'title' => 'Waiting photo', 'input' => []]);
    MarketingAgentRun::create(['agent' => 'sales_offers', 'request' => 'Plan offers', 'status' => 'failed', 'error' => 'boom']);
    (new MarketingSuggestion)->forceFill(['type' => 'social_content', 'title' => 'Eid reel', 'status' => 'pending', 'source' => 'mcp', 'version' => 1,
        'content_hash' => str_repeat('a', 64), 'payload' => ['platform' => 'instagram']])->save();

    $status = ($this->api)('GET', 'department-status')->assertOk();
    expect(array_column($status->json('data.alerts'), 'code'))->toBe(['worker_offline', 'runs_failed', 'approvals_waiting'])
        ->and($status->json('data.approvals.by_type'))->toBe(['social_content' => 1]);

    $this->flushHeaders()->actingAs($this->owner, 'marketer')->get('/marketer/ai')->assertOk()->assertSee('Eid reel')->assertSee('Plan offers')
        ->assertSee('data-ai-alert="worker_offline"', false);
});

it('reads engagement of published posts from Meta and reports it, leaving out what the platform does not give', function () {
    $suggestion = (new MarketingSuggestion)->forceFill(['type' => 'social_content', 'title' => 'Eid post', 'status' => 'applied', 'source' => 'mcp', 'version' => 1,
        'content_hash' => str_repeat('b', 64), 'payload' => ['platform' => 'instagram']]);
    $suggestion->save();
    SocialAccount::create(['platform' => 'instagram', 'status' => 'connected', 'account_id' => '178414', 'account_name' => '@alraf', 'credentials' => ['access_token' => 'TOKEN-xxxxxxxxxxxxxxxx']]);
    $post = SocialPost::create(['suggestion_id' => $suggestion->id, 'platform' => 'instagram', 'status' => 'published', 'external_id' => '9001', 'published_at' => now()->subDay()]);
    Http::fake([
        '*/9001/insights*' => Http::response(['error' => ['message' => 'permission']], 400),
        '*/9001?*' => Http::response(['like_count' => 40, 'comments_count' => 3]),
    ]);

    expect(app(SocialMetrics::class)->refresh())->toBe(['updated' => 1, 'failed' => 0, 'skipped' => 0]);
    ($this->api)('GET', 'social-analytics')->assertOk()->assertJsonPath('data.engagement.likes', 40)->assertJsonPath('data.engagement.comments', 3)
        ->assertJsonPath('data.engagement.reach', 0)->assertJsonPath('data.recent.0.metrics', ['likes' => 40, 'comments' => 3]);
    expect($post->id)->toBeInt();
});
