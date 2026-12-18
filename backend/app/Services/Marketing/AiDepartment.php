<?php

namespace App\Services\Marketing;

use App\Models\MarketingAgent;
use App\Models\MarketingAgentRun;
use App\Models\MarketingMemory;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;

/**
 * AI department: agent profiles, the run history and business memory (config/ai_department.php).
 * It only stores notes and history. It changes no store data and cannot approve, apply or publish anything.
 */
class AiDepartment
{
    /** @return list<array<string,mixed>> every agent's profile with today's run count */
    public function agents(): array
    {
        $rows = MarketingAgent::query()->get()->keyBy('key');
        $today = MarketingAgentRun::query()->where('created_at', '>=', today())->selectRaw('agent, count(*) as n')->groupBy('agent')->pluck('n', 'agent');

        return array_map(fn (string $key) => ($rows[$key] ?? new MarketingAgent(['key' => $key, 'is_active' => true]))->profile()
            + ['runs_today' => (int) ($today[$key] ?? 0)], MarketingAgent::keys());
    }

    /**
     * Opens a run and returns what the agent needs to work: its profile and the brand guidelines / owner preferences from memory.
     *
     * @return array{run:MarketingAgentRun,agent:array<string,mixed>,memory:list<array<string,mixed>>}|string an error code when the run may not start
     */
    public function startRun(string $key, string $request, ?int $tokenId): array|string
    {
        $profile = MarketingAgent::for($key)->profile();
        if (! $profile['active']) {
            return 'agent_disabled';
        }
        $limit = $profile['daily_run_limit'];
        if ($limit !== null && MarketingAgentRun::query()->where('agent', $key)->where('created_at', '>=', today())->count() >= $limit) {
            return 'agent_limit_reached';
        }
        $run = MarketingAgentRun::create(['agent' => $key, 'request' => $request, 'status' => 'started', 'token_id' => $tokenId]);
        $memory = MarketingMemory::query()->whereNull('archived_at')->whereIn('kind', (array) config('ai_department.brief_kinds'))
            ->latest('occurred_on')->latest('id')->limit((int) config('ai_department.brief_items'))->get();

        return ['run' => $run, 'agent' => $profile, 'memory' => $memory->map($this->memoryRow(...))->all()];
    }

    /** Closes a run the same token started. Null when it is not that token's open run. */
    public function finishRun(int $id, array $data, ?int $tokenId): ?MarketingAgentRun
    {
        $run = MarketingAgentRun::query()->where(['id' => $id, 'status' => 'started', 'token_id' => $tokenId])->first();
        $run?->update(['status' => $data['status'], 'summary' => $data['summary'] ?? null, 'tools' => $data['tools'] ?? null,
            'error' => $data['error'] ?? null, 'finished_at' => now()]);

        return $run;
    }

    /** @param  array{agent?:?string,status?:?string,from?:?string,to?:?string}  $f */
    public function runs(array $f, int $perPage): LengthAwarePaginator
    {
        return MarketingAgentRun::query()
            ->when($f['agent'] ?? null, fn ($q, $v) => $q->where('agent', $v))
            ->when($f['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->when($f['from'] ?? null, fn ($q, $v) => $q->where('created_at', '>=', Carbon::parse($v)->startOfDay()))
            ->when($f['to'] ?? null, fn ($q, $v) => $q->where('created_at', '<=', Carbon::parse($v)->endOfDay()))
            ->latest('id')->paginate($perPage)->withQueryString();
    }

    /** @param  array{kind?:?string,search?:?string,from?:?string,to?:?string}  $f */
    public function memories(array $f, int $perPage): LengthAwarePaginator
    {
        return MarketingMemory::query()->whereNull('archived_at')
            ->when($f['kind'] ?? null, fn ($q, $v) => $q->where('kind', $v))
            ->when($f['from'] ?? null, fn ($q, $v) => $q->whereDate('occurred_on', '>=', $v))
            ->when($f['to'] ?? null, fn ($q, $v) => $q->whereDate('occurred_on', '<=', $v))
            ->when($f['search'] ?? null, fn ($q, $v) => $q->where(fn ($w) => $w->whereLike('title', "%$v%")->orWhereLike('body', "%$v%")))
            ->latest('occurred_on')->latest('id')->paginate($perPage)->withQueryString();
    }

    /** @param  array{kind:string,title:string,body:string,data?:?array,occurred_on?:?string}  $d */
    public function remember(array $d, string $source, ?int $tokenId = null, ?int $marketerId = null): MarketingMemory
    {
        return MarketingMemory::create(['kind' => $d['kind'], 'title' => $d['title'], 'body' => $d['body'], 'data' => $d['data'] ?? null,
            'occurred_on' => $d['occurred_on'] ?? today(), 'source' => $source, 'token_id' => $tokenId, 'marketer_id' => $marketerId]);
    }

    /** @return array<string,mixed> */
    public function memoryRow(MarketingMemory $m): array
    {
        return ['id' => $m->id, 'kind' => $m->kind, 'title' => $m->title, 'body' => $m->body, 'data' => $m->data,
            'date' => $m->occurred_on->toDateString(), 'source' => $m->source];
    }

    /** @return array<string,mixed> */
    public function runRow(MarketingAgentRun $r): array
    {
        return ['id' => $r->id, 'agent' => $r->agent, 'request' => $r->request, 'status' => $r->status, 'summary' => $r->summary, 'tools' => $r->tools ?? [],
            'error' => $r->error, 'started_at' => $r->created_at->toIso8601String(), 'finished_at' => $r->finished_at?->toIso8601String()];
    }
}
