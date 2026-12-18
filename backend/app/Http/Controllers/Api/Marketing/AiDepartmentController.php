<?php

namespace App\Http\Controllers\Api\Marketing;

use App\Http\Controllers\Controller;
use App\Http\Requests\Marketing\Api\AiDepartmentRequest;
use App\Services\Marketing\AiDepartment;
use App\Services\Marketing\AiDepartmentOverview;
use App\Services\Marketing\MarketingInsights;
use App\Support\Marketing\MarketingResponse as R;
use Illuminate\Http\JsonResponse;

/**
 * AI department for the MCP server: agent profiles, run history and business memory.
 * Reads need marketing:read; saving memory needs memory:write; opening / closing a run needs agents:run. Nothing here changes store data.
 */
class AiDepartmentController extends Controller
{
    public function __construct(private AiDepartment $department, private MarketingInsights $insights) {}

    public function agents(): JsonResponse
    {
        return R::ok($this->department->agents());
    }

    public function memories(AiDepartmentRequest $r): JsonResponse
    {
        return R::page($this->department->memories($r->validated(), $this->perPage($r)), $this->department->memoryRow(...));
    }

    public function remember(AiDepartmentRequest $r): JsonResponse
    {
        $memory = $this->department->remember($r->validated(), 'mcp', $this->tokenId($r));

        return R::ok($this->department->memoryRow($memory), status: 201);
    }

    /** A sourced market report, kept in business memory as kind market_report (the structured parts in `data`). */
    public function marketReport(AiDepartmentRequest $r): JsonResponse
    {
        $v = $r->validated();
        $memory = $this->department->remember(['kind' => 'market_report', 'title' => $v['title'], 'body' => $v['summary'], 'occurred_on' => $v['report_date'] ?? null,
            'data' => collect($v)->only(['sources', 'findings', 'implications', 'recommended_actions', 'limitations'])->all()], 'mcp', $this->tokenId($r));

        return R::ok($this->department->memoryRow($memory), status: 201);
    }

    /** A campaign brief, kept in business memory as kind campaign_brief. Its name is the `campaign` label of the social posts drafted for it. */
    public function campaignBrief(AiDepartmentRequest $r): JsonResponse
    {
        $v = $r->validated();
        $memory = $this->department->remember(['kind' => 'campaign_brief', 'title' => $v['name'], 'body' => $v['summary'], 'occurred_on' => $v['starts_on'] ?? null,
            'data' => collect($v)->except(['name', 'summary'])->filter(fn ($x) => $x !== null && $x !== [])->all()], 'mcp', $this->tokenId($r));

        return R::ok($this->department->memoryRow($memory), status: 201);
    }

    public function campaigns(AiDepartmentRequest $r): JsonResponse
    {
        $q = $r->toQuery();
        $result = $this->insights->campaigns($q);

        return R::slice($result['data'], $q->page, $q->perPage, $result['warnings'], ['range' => $q->range()]);
    }

    /** Default window: today and the next 30 days (a calendar looks forward). */
    public function calendar(AiDepartmentRequest $r): JsonResponse
    {
        $from = $r->validated('from') ?? today()->toDateString();
        $to = $r->validated('to') ?? today()->addDays(30)->toDateString();

        return R::ok($this->insights->calendar($from, max($from, $to)), [R::warning('approximate_dates', 'Hijri (lunar) occasions can be 1-2 days off.')], ['range' => compact('from', 'to')]);
    }

    public function customerInsights(AiDepartmentRequest $r): JsonResponse
    {
        $q = $r->toQuery();
        $result = $this->insights->customerInsights($q);

        return R::ok($result['data'], $result['warnings'], ['range' => $q->range()]);
    }

    public function reviews(AiDepartmentRequest $r): JsonResponse
    {
        $q = $r->toQuery();

        return R::page($this->insights->reviews($q, $r->validated()), $this->insights->reviewRow(...), [], ['range' => $q->range()]);
    }

    public function socialAnalytics(AiDepartmentRequest $r): JsonResponse
    {
        $q = $r->toQuery();
        $result = $this->insights->socialAnalytics($q);

        return R::ok($result['data'], $result['warnings'], ['range' => $q->range()]);
    }

    /** The whole department at a glance: approvals waiting, runs, failures, creative worker, next 7 days. */
    public function status(AiDepartmentOverview $overview): JsonResponse
    {
        return R::ok($overview->build());
    }

    public function runs(AiDepartmentRequest $r): JsonResponse
    {
        return R::page($this->department->runs($r->validated(), $this->perPage($r)), $this->department->runRow(...));
    }

    public function startRun(AiDepartmentRequest $r): JsonResponse
    {
        $started = $this->department->startRun($r->validated('agent'), $r->validated('request'), $this->tokenId($r));
        if (is_string($started)) {
            return R::error($started === 'agent_limit_reached' ? 429 : 409, $started);
        }

        return R::ok(['run_id' => $started['run']->id, 'agent' => $started['agent'], 'memory' => $started['memory']], status: 201);
    }

    public function finishRun(AiDepartmentRequest $r, int $id): JsonResponse
    {
        $run = $this->department->finishRun($id, $r->validated(), $this->tokenId($r));

        return $run ? R::ok($this->department->runRow($run)) : R::error(404, 'not_found');
    }

    private function perPage(AiDepartmentRequest $r): int
    {
        return (int) ($r->validated('per_page') ?? config('marketing.per_page_default', 25));
    }

    private function tokenId(AiDepartmentRequest $r): ?int
    {
        return $r->attributes->get('marketing_token')?->id;
    }
}
