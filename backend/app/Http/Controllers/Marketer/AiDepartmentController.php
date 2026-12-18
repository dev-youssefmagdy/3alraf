<?php

namespace App\Http\Controllers\Marketer;

use App\Http\Controllers\Controller;
use App\Models\MarketingAgent;
use App\Models\MarketingMemory;
use App\Services\Marketing\AiDepartment;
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

    public function runs(Request $r)
    {
        $agent = in_array($r->query('agent'), MarketingAgent::keys(), true) ? $r->query('agent') : null;

        return view('marketer.ai.runs', ['runs' => $this->department->runs(['agent' => $agent], 25), 'agent' => $agent]);
    }
}
