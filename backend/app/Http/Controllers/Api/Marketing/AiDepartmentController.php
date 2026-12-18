<?php

namespace App\Http\Controllers\Api\Marketing;

use App\Http\Controllers\Controller;
use App\Http\Requests\Marketing\Api\AiDepartmentRequest;
use App\Services\Marketing\AiDepartment;
use App\Support\Marketing\MarketingResponse as R;
use Illuminate\Http\JsonResponse;

/**
 * AI department for the MCP server: agent profiles, run history and business memory.
 * Reads need marketing:read; saving memory needs memory:write; opening / closing a run needs agents:run. Nothing here changes store data.
 */
class AiDepartmentController extends Controller
{
    public function __construct(private AiDepartment $department) {}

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
