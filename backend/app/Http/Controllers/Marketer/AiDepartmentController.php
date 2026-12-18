<?php

namespace App\Http\Controllers\Marketer;

use App\DTOs\Marketing\MarketingQuery;
use App\Http\Controllers\Controller;
use App\Models\CreativeJob;
use App\Models\MarketingAgent;
use App\Models\MarketingMemory;
use App\Models\MarketingSuggestion;
use App\Models\Setting;
use App\Services\Creative\CreativeStudio;
use App\Services\Marketing\AiDepartment;
use App\Services\Marketing\AiDepartmentOverview;
use App\Services\Marketing\CampaignScorer;
use App\Services\Marketing\MarketingAnalyticsService;
use App\Services\Marketing\MarketingInsights;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * AI department → Agents (instructions, tools, provider, limits), Business memory and Activity (run history).
 * Perms: ai_agents.view / ai_agents.manage, ai_memory.view / ai_memory.manage. Notes and history only: nothing here changes store data.
 */
class AiDepartmentController extends Controller
{
    public function __construct(private AiDepartment $department) {}

    public function agents()
    {
        return view('marketer.ai.agents', ['agents' => $this->department->agents()]);
    }

    /** An empty field goes back to the default of config/ai_department.php. */
    public function saveAgent(Request $r, string $key): JsonResponse
    {
        abort_unless(in_array($key, MarketingAgent::keys(), true), 404);
        $v = $r->validate([
            'instructions' => ['nullable', 'string', 'max:10000'],
            'tools' => ['nullable', 'string', 'max:5000'],
            'provider' => ['required', Rule::in((array) config('ai_department.providers'))],
            'model' => ['nullable', 'string', 'max:80'],
            'daily_run_limit' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'is_active' => ['required', 'boolean'],
        ]);
        $tools = preg_split('/[\s,]+/', (string) ($v['tools'] ?? ''), -1, PREG_SPLIT_NO_EMPTY);
        foreach ($tools as $tool) {
            if (! preg_match('/^[a-z][a-z0-9_]{2,79}$/', $tool)) {
                return response()->json(['message' => __('ai_department.bad_tool', ['tool' => mb_substr($tool, 0, 80)]), 'errors' => ['tools' => [__('ai_department.bad_tool', ['tool' => mb_substr($tool, 0, 80)])]]], 422);
            }
        }
        MarketingAgent::for($key)->fill([
            'instructions' => trim((string) ($v['instructions'] ?? '')) ?: null, 'tools' => $tools ?: null, 'provider' => $v['provider'],
            'model' => $v['model'] ?? null, 'daily_run_limit' => $v['daily_run_limit'] ?? null, 'is_active' => (bool) $v['is_active'],
            'updated_by' => $r->user('marketer')->id,
        ])->save();

        return $this->ok(__('ai_department.agent_saved'));
    }

    public function memory(Request $r)
    {
        $kind = in_array($r->query('kind'), (array) config('ai_department.memory_kinds'), true) ? $r->query('kind') : null;

        return view('marketer.ai.memory', ['items' => $this->department->memories(['kind' => $kind], 25), 'kind' => $kind]);
    }

    public function storeMemory(Request $r): JsonResponse
    {
        $v = $r->validate([
            'kind' => ['required', Rule::in((array) config('ai_department.memory_kinds'))],
            'title' => ['required', 'string', 'min:3', 'max:200'],
            'body' => ['required', 'string', 'max:20000'],
            'occurred_on' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $this->department->remember($v, 'panel', marketerId: $r->user('marketer')->id);

        return $this->ok(__('ai_department.memory_saved'), route('marketer.ai.memory'));
    }

    /** Hides the note from the panel and from Claude. The row is kept. */
    public function archiveMemory(int $id): JsonResponse
    {
        MarketingMemory::query()->whereNull('archived_at')->findOrFail($id)->update(['archived_at' => now()]);

        return $this->ok(__('ai_department.memory_archived'));
    }

    /** Product opportunities: the top campaign candidates of the last 30 days with the explained score, and the four weights behind it. */
    public function opportunities(MarketingAnalyticsService $analytics)
    {
        $result = $analytics->campaignCandidates(MarketingQuery::make(null, null));

        return view('marketer.ai.opportunities', ['rows' => array_slice($result['data'], 0, 25), 'weights' => CampaignScorer::weights(),
            'defaults' => (array) config('marketing.campaign.weights')]);
    }

    /** The weights must add up to 100, so a score stays on the 0..100 scale. */
    public function saveWeights(Request $r): JsonResponse
    {
        $v = $r->validate(array_fill_keys(array_keys((array) config('marketing.campaign.weights')), ['required', 'numeric', 'min:0', 'max:100']));
        if (abs(array_sum($v) - 100) > 0.001) {
            return response()->json(['message' => __('ai_department.weights_sum'), 'errors' => ['velocity' => [__('ai_department.weights_sum')]]], 422);
        }
        Setting::put('marketing.campaign_weights', array_map(floatval(...), $v));
        Setting::flush();

        return $this->ok(__('ai_department.weights_saved'), route('marketer.ai.opportunities'));
    }

    /** Content calendar: today and the next 60 days, grouped by day. */
    public function calendar(MarketingInsights $insights)
    {
        $items = $insights->calendar(today()->toDateString(), today()->addDays(60)->toDateString());

        return view('marketer.ai.calendar', ['days' => collect($items)->groupBy('date')]);
    }

    /** Overview: what waits for approval, what ran, what failed, and the next 7 days. */
    public function overview(AiDepartmentOverview $overview)
    {
        return view('marketer.ai.overview', ['o' => $overview->build(), 'runs' => $this->department->runs([], 6),
            'waiting' => MarketingSuggestion::query()->whereIn('status', ['pending', 'under_review', 'edited'])->latest('id')->limit(8)->get(['id', 'type', 'title', 'status', 'created_at'])]);
    }

    /** Creative studio: what the worker on the owner's computer can do, and the jobs with their finished files. */
    public function studio(CreativeStudio $studio)
    {
        return view('marketer.ai.studio', ['worker' => $studio->capabilities(), 'jobs' => $studio->jobs([], 24)]);
    }

    /** Only a job still waiting can be cancelled; a running one belongs to the worker. The row is kept. */
    public function cancelJob(int $id): JsonResponse
    {
        CreativeJob::query()->where('status', 'queued')->findOrFail($id)->update(['status' => 'cancelled', 'finished_at' => now()]);

        return $this->ok(__('ai_department.studio.cancelled'), route('marketer.ai.studio'));
    }

    public function runs(Request $r)
    {
        $agent = in_array($r->query('agent'), MarketingAgent::keys(), true) ? $r->query('agent') : null;

        return view('marketer.ai.runs', ['runs' => $this->department->runs(['agent' => $agent], 25), 'agent' => $agent]);
    }
}
