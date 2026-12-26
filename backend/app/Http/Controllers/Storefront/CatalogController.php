<?php

namespace App\Http\Controllers\Storefront;

use App\DTOs\Storefront\CatalogFilter;
use App\Http\Controllers\Controller;
use App\Http\Requests\Storefront\ImageSearchRequest;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Tag;
use App\Services\Storefront\CatalogSearch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Category listing and search results (same view; AJAX requests get the grid fragment as JSON). */
class CatalogController extends Controller
{
    public function __construct(private CatalogSearch $search) {}

    public function category(Request $request, string $locale, string $slug)
    {
        $category = Category::where('slug', $slug)->where('is_active', true)->firstOrFail();

        return $this->render($request, $category, null);
    }

    /** Every sellable product of the shop, with the usual filters. */
    public function all(Request $request)
    {
        return $this->render($request, null, null, ['title' => __('store.all_products'), 'action' => route('storefront.products.index'), 'image' => null, 'description' => __('store.all_products_text')]);
    }

    /** All brands that have at least one sellable product. */
    public function brands()
    {
        $sellable = fn ($p) => $p->where('is_active', true)->whereNotNull('price');
        $brands = Brand::query()->where('is_active', true)
            ->withCount(['products as sellable_count' => $sellable])
            ->whereHas('products', $sellable)
            ->orderBy('sort_order')->orderBy('name')->get();

        return view('storefront.brands', compact('brands'));
    }

    /** Brand landing page: the brand's sellable products with the usual filters. */
    public function brand(Request $request, string $locale, string $slug)
    {
        $brand = Brand::where('slug', $slug)->where('is_active', true)->firstOrFail();

        $categories = Category::where('is_active', true)->whereHas('products', fn ($p) => $p->where('brand_id', $brand->id)->where('is_active', true)->whereNotNull('price'))
            ->orderByDesc('depth')->orderBy('sort_order')->limit(4)->get()->map->name->implode(app()->isLocale('ar') ? '، ' : ', ');
        $description = $categories === '' ? null : __('store.brand_desc', ['brand' => $brand->name, 'store' => setting('name'), 'categories' => $categories]);

        return $this->render($request, null, null, ['title' => $brand->name, 'action' => route('storefront.brand.show', $brand->slug), 'image' => $brand->logo_url, 'description' => $description],
            fn ($p) => $p->where('brand_id', $brand->id));
    }

    public function tag(Request $request, string $locale, string $slug)
    {
        $tag = Tag::where('slug', $slug)->where('is_active', true)->firstOrFail();

        return $this->render($request, null, null, ['title' => $tag->name, 'action' => route('storefront.tag.show', $tag->slug), 'image' => null, 'description' => null],
            fn ($p) => $p->whereHas('tags', fn ($t) => $t->where('tags.id', $tag->id)));
    }

    public function results(Request $request)
    {
        return $this->render($request, null, CatalogFilter::fromRequest($request)->q ?? '');
    }

    /** Search by photo (attached or taken with the camera): answers with the address of its results page. */
    public function image(ImageSearchRequest $request): JsonResponse
    {
        return response()->json(['url' => route('storefront.search', ['image' => $request->token($this->search)])]);
    }

    public function suggest(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q'));

        return response()->json(mb_strlen($q) < 2 ? ['products' => [], 'categories' => []] : $this->search->suggest($q));
    }

    private function render(Request $request, ?Category $category, ?string $q, ?array $listing = null, ?\Closure $narrow = null)
    {
        $filter = CatalogFilter::fromRequest($request);
        $scope = $this->search->scope($category, $q === null ? null : ($filter->q ?: null), $q === null ? null : $filter->image);
        if ($narrow) {
            $narrow($scope);
        }
        if ($q !== null && $filter->q === null && $filter->image === null) {
            $scope->whereRaw('1 = 0');
        }
        $items = $this->search->paginate($scope, $filter);
        if ($request->ajax() || $request->expectsJson()) {
            return response()->json([
                'html' => view('storefront._grid', ['items' => $items])->render(),
                'pagination' => (string) $items->links('storefront._pagination'),
                'count' => $items->total(), 'label' => __('store.results_count', ['n' => $items->total()]),
            ]);
        }
        abort_if($items->isEmpty() && $items->currentPage() > 1, 404);   // a page past the end is not an indexable empty listing

        return view('storefront.catalog', [
            'category' => $category, 'filter' => $filter, 'items' => $items, 'facets' => $this->search->facets($scope),
            'listing' => $listing, 'crumbs' => $category?->breadcrumbs() ?? collect(), 'children' => $category ? $category->children()->where('is_active', true)->get() : collect(),
        ]);
    }
}
