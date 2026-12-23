<?php

namespace App\Http\Controllers\Api\Marketing;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Services\ImageDiscovery\ImageDiscoveryService;
use App\Support\Marketing\MarketingResponse as R;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * POST products/{id}/image-candidates (scope suggestions:write:product_update): pictures of this exact product that an agent found by
 * reverse image search in a browser (Google Lens, Bing Visual Search). They are queued for the same download + scoring as the admin's own
 * run and shown in Admin > Image discovery. Nothing changes in the store: a person compares and applies there (docs/IMAGE_DISCOVERY.md).
 */
class ImageCandidateController extends Controller
{
    public function store(Request $r, int $id, ImageDiscoveryService $discoveries): JsonResponse
    {
        $v = validator($r->all(), [
            'candidates' => ['required', 'array', 'min:1', 'max:'.(int) config('image_discovery.max_candidates')],
            'candidates.*.image_url' => ['required', 'url:http,https', 'max:2048'],
            'candidates.*.page_url' => ['nullable', 'url:http,https', 'max:2048'],
            'candidates.*.title' => ['nullable', 'string', 'max:300'],
            'candidates.*.origin' => ['nullable', 'in:google_lens,bing_visual,other'],
        ]);
        if ($v->fails()) {
            return R::error(422, 'validation_failed', (string) $v->errors()->first(), $v->errors()->toArray());
        }
        if (! ($product = Product::query()->find($id))) {
            return R::error(404, 'not_found');
        }
        $discovery = $discoveries->start($product, null, $v->validated()['candidates']);

        return R::ok(['discovery_id' => $discovery->id, 'product_id' => $product->id, 'received' => count($v->validated()['candidates']),
            'review_url' => route('admin.products.image-discovery.index', ['product' => $product->id])], [], [], 201);
    }
}
