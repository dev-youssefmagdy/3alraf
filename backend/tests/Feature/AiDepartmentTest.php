<?php

// AI department, phase 2: agent profiles handed to Claude at the start of a run, the run history and business memory.
// Notes and history only: the API cannot approve, apply or publish, and each write needs its own token scope.

use App\DTOs\Marketing\MarketingTokenData;
use App\Models\MarketingAgentRun;
use App\Models\MarketingMemory;
use App\Services\Marketing\MarketingTokenService;
use Database\Seeders\FoundationSeeder;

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
    ($this->api)('POST', 'memory', ['kind' => 'market_report', 'title' => 'Perfume prices', 'body' => 'Findings…'])->assertCreated();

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
    ($this->api)('POST', 'memory', ['kind' => 'market_report', 'title' => 'Ramadan prices', 'body' => 'Sourced.', 'occurred_on' => '2026-12-01', 'data' => ['sources' => ['https://example.com/a']]])->assertCreated();
    $old = ($this->api)('POST', 'memory', ['kind' => 'market_report', 'title' => 'Old report', 'body' => 'x', 'occurred_on' => '2026-10-01'])->json('data.id');
    ($this->api)('POST', 'memory', ['kind' => 'owner_preference', 'title' => 'No deep discounts', 'body' => 'Max 25%'])->assertCreated();

    expect(array_column(($this->api)('GET', 'memory?kind=market_report&from=2026-11-01')->assertOk()->json('data'), 'title'))->toBe(['Ramadan prices'])
        ->and(array_column(($this->api)('GET', 'memory?search=discount')->json('data'), 'title'))->toBe(['No deep discounts']);

    $this->actingAs($this->owner, 'marketer')->postJson("/marketer/ai/memory/$old/archive")->assertOk();
    expect(array_column(($this->api)('GET', 'memory?kind=market_report')->json('data'), 'title'))->toBe(['Ramadan prices'])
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
