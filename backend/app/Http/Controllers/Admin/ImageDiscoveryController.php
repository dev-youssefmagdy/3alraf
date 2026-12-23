<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ImageDiscoveryApplyRequest;
use App\Models\ImageDiscovery;
use App\Models\ImageDiscoveryCandidate;
use App\Models\Product;
use App\Services\ImageDiscovery\ImageDiscoveryService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Admin → Products → Image discovery (docs/IMAGE_DISCOVERY.md): pick a product, start a run on the queue, compare the scored pictures with
 * the current photo, and apply / restore one. Routes need products.edit. Nothing here changes a product except apply and restore.
 */
class ImageDiscoveryController extends Controller
{
    public function __construct(private ImageDiscoveryService $discoveries) {}

    public function index(Request $request): View
    {
        return view('admin.products.image-discovery', [
            'options' => Product::query()->orderByDesc('id')->get(['id', 'name', 'sku'])->mapWithKeys(fn (Product $p) => [$p->id => trim($p->name.' · '.$p->sku, ' ·')]),
            'selected' => $request->integer('product') ?: null,
        ]);
    }

    /** The product's current photo and its latest run with the scored pictures (polled while the run is open). */
    public function show(Product $product): JsonResponse
    {
        return $this->ok(null, null, $this->state($product));
    }

    public function start(Request $request, Product $product): JsonResponse
    {
        $this->discoveries->start($product, $request->user('admin')?->id);

        return $this->ok(__('image_discovery.started'), null, $this->state($product));
    }

    public function apply(ImageDiscoveryApplyRequest $request, Product $product, ImageDiscoveryCandidate $candidate): JsonResponse
    {
        abort_unless($candidate->discovery->product_id === $product->id, 404);
        $this->discoveries->apply($candidate, $request->user('admin')?->id, $request->boolean('rights_confirmed'));

        return $this->ok(__('image_discovery.applied'), null, $this->state($product));
    }

    public function restore(Request $request, Product $product, ImageDiscoveryCandidate $candidate): JsonResponse
    {
        abort_unless($candidate->discovery->product_id === $product->id, 404);
        $this->discoveries->restore($candidate, $request->user('admin')?->id);

        return $this->ok(__('image_discovery.restored'), null, $this->state($product));
    }

    private function state(Product $product): array
    {
        $discovery = ImageDiscovery::query()->where('product_id', $product->id)->latest('id')->first();
        $main = $product->images()->first();

        return [
            'product' => ['id' => $product->id, 'name' => (string) $product->name, 'sku' => $product->sku, 'image' => $main?->url,
                'edit_url' => route('admin.products.edit', $product)],
            'discovery' => $discovery ? ['id' => $discovery->id, 'status' => $discovery->status, 'open' => in_array($discovery->status, ImageDiscovery::OPEN, true),
                'identification' => $discovery->identification, 'queries' => $discovery->queries ?? [],
                'notes' => array_map(fn (string $n) => __('image_discovery.notes.'.$n), (array) $discovery->notes),
                'created_at' => $discovery->created_at?->diffForHumans()] : null,
            'candidates' => $discovery ? $discovery->candidates()->whereNotNull('scores')->orderByDesc('score')->orderByDesc('id')->get()
                ->map(fn (ImageDiscoveryCandidate $c) => ['id' => $c->id, 'image' => $c->image_url, 'thumbnail' => $c->thumbnail_url ?: $c->image_url,
                    'page' => $c->page_url, 'title' => $c->title, 'source' => $c->source, 'origin' => $c->origin, 'width' => $c->width, 'height' => $c->height,
                    'score' => $c->score, 'scores' => $c->scores, 'license' => $c->license, 'live' => $c->isLive(),
                    'apply_url' => route('admin.products.image-discovery.apply', [$product, $c]),
                    'restore_url' => route('admin.products.image-discovery.restore', [$product, $c])])->all() : [],
        ];
    }
}
