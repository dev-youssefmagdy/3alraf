<?php

namespace App\Services\Marketing;

use App\Models\CreativeJob;
use App\Models\MarketingAgentRun;
use App\Models\MarketingMemory;
use App\Models\MarketingSuggestion;
use App\Models\SocialAccount;
use App\Services\Creative\CreativeStudio;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * AI department, phase 6: one picture of the whole department for the dashboard and for Claude (get_department_status):
 * what waits for the owner's approval, what ran, what failed, and whether the creative worker is alive. Counts only, read-only.
 */
class AiDepartmentOverview
{
    /** Suggestion statuses that wait for a person. */
    private const AWAITING = ['pending', 'under_review', 'edited'];

    public function __construct(private AiDepartment $department, private CreativeStudio $studio, private MarketingInsights $insights) {}

    /** @return array<string,mixed> */
    public function build(): array
    {
        $week = now()->subDays(7);
        $agents = $this->department->agents();
        $worker = $this->studio->capabilities();
        $suggestions = MarketingSuggestion::query()->whereIn('status', self::AWAITING);
        $social = Schema::hasTable('social_posts')
            ? ['published' => DB::table('social_posts')->where('status', 'published')->where('published_at', '>=', $week)->count(),
                'failed' => DB::table('social_posts')->where('status', 'failed')   // by its time too: a post can fail weeks before it (Facebook's own schedule)
                    ->where(fn ($q) => $q->where('updated_at', '>=', $week)->orWhere('scheduled_at', '>=', $week))->count(),
                'scheduled' => DB::table('social_posts')->where('status', 'scheduled')   // a queued post of a manual platform goes nowhere until a person uploads it
                    ->orWhere(fn ($q) => $q->where('status', 'queued')->whereNotIn('platform', SocialAccount::manualPlatforms()))->count()]
            : null;
        $data = [
            'approvals' => ['awaiting' => (clone $suggestions)->count(),
                'by_type' => (clone $suggestions)->selectRaw('type, count(*) as n')->groupBy('type')->orderByDesc('n')->pluck('n', 'type')->all(),
                'approved_not_applied' => MarketingSuggestion::query()->where('status', 'approved')->count(),
                'failed_7d' => MarketingSuggestion::query()->where('status', 'failed')->where('updated_at', '>=', $week)->count()],
            'agents' => ['active' => count(array_filter($agents, fn ($a) => $a['active'])), 'total' => count($agents), 'runs_today' => array_sum(array_column($agents, 'runs_today')),
                'runs_7d' => MarketingAgentRun::query()->where('created_at', '>=', $week)->count(),
                'failed_7d' => MarketingAgentRun::query()->where('status', 'failed')->where('created_at', '>=', $week)->count(),
                'unfinished' => MarketingAgentRun::query()->where('status', 'started')->where('created_at', '<', now()->subHours(2))->count(),
                'at_daily_limit' => array_values(array_column(array_filter($agents, fn ($a) => $a['daily_run_limit'] !== null && $a['runs_today'] >= $a['daily_run_limit']), 'key'))],
            'creative' => ['worker_online' => (bool) data_get($worker, 'online'), 'worker_seen_at' => data_get($worker, 'seen_at'),
                'queued' => CreativeJob::query()->where('status', 'queued')->count(), 'running' => CreativeJob::query()->where('status', 'running')->count(),
                'done_7d' => CreativeJob::query()->where('status', 'succeeded')->where('finished_at', '>=', $week)->count(),
                'failed_7d' => CreativeJob::query()->where('status', 'failed')->where('finished_at', '>=', $week)->count()],
            'social' => $social,
            'memory' => ['notes' => MarketingMemory::query()->whereNull('archived_at')->count(),
                'latest_market_report' => MarketingMemory::query()->whereNull('archived_at')->where('kind', 'market_report')->latest('occurred_on')->latest('id')->first(['id', 'title', 'occurred_on'])
                    ?->only(['id', 'title', 'occurred_on'])],
            'calendar_next_7_days' => $this->insights->calendar(today()->toDateString(), today()->addDays(7)->toDateString()),
        ];

        return $data + ['alerts' => $this->alerts($data)];
    }

    /**
     * What needs a person's attention now, most urgent first.
     *
     * @return list<array{code:string,level:string,count:int}>
     */
    private function alerts(array $d): array
    {
        $alert = fn (string $code, string $level, int $count) => compact('code', 'level', 'count');

        return array_values(array_filter([
            $d['creative']['queued'] > 0 && ! $d['creative']['worker_online'] ? $alert('worker_offline', 'danger', $d['creative']['queued']) : null,
            ($d['social']['failed'] ?? 0) > 0 ? $alert('posts_failed', 'danger', $d['social']['failed']) : null,
            $d['approvals']['failed_7d'] > 0 ? $alert('suggestions_failed', 'danger', $d['approvals']['failed_7d']) : null,
            $d['creative']['failed_7d'] > 0 ? $alert('jobs_failed', 'warning', $d['creative']['failed_7d']) : null,
            $d['agents']['failed_7d'] > 0 ? $alert('runs_failed', 'warning', $d['agents']['failed_7d']) : null,
            $d['agents']['unfinished'] > 0 ? $alert('runs_unfinished', 'warning', $d['agents']['unfinished']) : null,
            $d['agents']['at_daily_limit'] ? $alert('agent_limit', 'warning', count($d['agents']['at_daily_limit'])) : null,
            $d['approvals']['awaiting'] > 0 ? $alert('approvals_waiting', 'info', $d['approvals']['awaiting']) : null,
        ]));
    }
}
