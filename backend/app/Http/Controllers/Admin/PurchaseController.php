<?php

namespace App\Http\Controllers\Admin;

use App\DataTables\PurchaseOrderDataTable;
use App\DTOs\PurchaseOrderData;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\PurchaseOrderRequest;
use App\Models\Branch;
use App\Models\Brand;
use App\Models\City;
use App\Models\Language;
use App\Models\MarketingSuggestion;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Repositories\Contracts\CategoryRepositoryInterface;
use App\Services\Marketing\Suggestions\SuggestionImages;
use App\Services\PurchaseService;
use App\Services\Stock\StockItemCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;

class PurchaseController extends Controller implements HasMiddleware
{
    public function __construct(private PurchaseService $service, private StockItemCatalog $catalog) {}

    public static function middleware(): array
    {
        return [
            new Middleware('can:purchases.view', only: ['index', 'datatable', 'show', 'photo', 'picker']),
            new Middleware('can:purchases.create', only: ['create', 'store']),
            new Middleware('can:purchases.edit', only: ['edit', 'update', 'cancel']),
            new Middleware('can:purchases.delete', only: ['destroy']),
            new Middleware('can:purchases.receive', only: ['receive']),
        ];
    }

    public function index()
    {
        return view('admin.crud.index', ['table' => new PurchaseOrderDataTable, 'title' => __('ops.purchases'), 'route' => 'admin.purchases', 'perm' => 'purchases']);
    }

    public function datatable(): JsonResponse
    {
        return (new PurchaseOrderDataTable)->ajax();
    }

    public function create()
    {
        return $this->form(new PurchaseOrder(['ordered_at' => now()]));
    }

    public function edit(int $id)
    {
        $po = $this->service->find($id);
        abort_unless($po->isDraft(), 403);

        return $this->form($po);
    }

    public function show(int $id)
    {
        return view('admin.purchases.show', ['po' => $this->service->find($id), 'photos' => $this->photos($id)]);
    }

    /** One of the product photos the order was counted from (private disk; only photos of THIS order's suggestion). */
    public function photo(int $id, string $sha)
    {
        $image = collect($this->photos($id))->pluck('image')->firstWhere('sha256', $sha);
        $images = app(SuggestionImages::class);
        abort_unless($image && $images->exists($image), 404);

        return response(SuggestionImages::disk()->get($images->path($sha, $image['mime'])), 200, ['Content-Type' => $image['mime'], 'Cache-Control' => 'private, max-age=600',
            'X-Content-Type-Options' => 'nosniff', 'Content-Security-Policy' => "default-src 'none'"]);
    }

    /** Photo captures (with a staged image) of the purchase_order suggestion this order came from; [] for an order typed by hand. */
    private function photos(int $id): array
    {
        $s = MarketingSuggestion::query()->where('result_entity_type', 'purchase_order')->where('result_entity_id', $id)->latest('id')->first();

        return array_values(array_filter((array) ($s?->payload['captures'] ?? []), fn ($c) => isset($c['image']['sha256'])));
    }

    /** Products for the image picker on the form (search + category / brand / stock / supplier filters, paged). */
    public function picker(Request $request): JsonResponse
    {
        return response()->json($this->catalog->picker($request->only(['q', 'category_id', 'brand_id', 'stock', 'supplier_id']), max(1, (int) $request->integer('page', 1))));
    }

    public function store(PurchaseOrderRequest $request): JsonResponse
    {
        $po = $this->service->create(PurchaseOrderData::fromRequest($request));

        return $this->ok(__('admin.saved'), route('admin.purchases.show', $po->id));
    }

    public function update(PurchaseOrderRequest $request, int $id): JsonResponse
    {
        $po = $this->service->update($this->service->find($id), PurchaseOrderData::fromRequest($request));

        return $this->ok(__('admin.saved'), route('admin.purchases.show', $po->id));
    }

    public function validateForm(PurchaseOrderRequest $request, ?int $id = null): JsonResponse
    {
        return $this->ok();
    }

    public function receive(int $id): JsonResponse
    {
        $this->service->receive($this->service->find($id));

        return $this->ok(__('ops.purchase_received'), route('admin.purchases.show', $id));
    }

    public function cancel(int $id): JsonResponse
    {
        $this->service->cancel($this->service->find($id));

        return $this->ok(__('admin.saved'), route('admin.purchases.show', $id));
    }

    public function destroy(int $id): JsonResponse
    {
        $this->service->delete($this->service->find($id));

        return $this->ok(__('admin.deleted'));
    }

    private function form(PurchaseOrder $po)
    {
        $po->loadMissing('items');

        $rows = old('items', $po->items->map(fn ($i) => ['item' => $i->product_id.'-'.$i->product_variant_id, 'quantity' => $i->quantity, 'unit_cost' => $i->unit_cost])->all());
        $described = $this->catalog->describe(array_filter(array_column($rows, 'item')));

        return view('admin.purchases.form', [
            'po' => $po, 'editing' => $po->exists, 'expenses' => array_values((array) old('expenses', $po->expenseLines())),
            'rows' => array_values(array_map(fn ($r) => $r + ($described[$r['item'] ?? ''] ?? ['name' => '', 'label' => '', 'sku' => null, 'image' => null, 'image_full' => null, 'price' => null]), $rows)),
            'categories' => app(CategoryRepositoryInterface::class)->flatTree()->mapWithKeys(fn ($c) => [$c->id => str_repeat('— ', (int) $c->depth).$c->name])->all(),
            'brands' => Brand::orderBy('sort_order')->get()->pluck('name', 'id')->all(),
            'cities' => City::where('is_active', true)->orderBy('sort_order')->get()->mapWithKeys(fn ($c) => [$c->id => $c->label])->all(),
            'languages' => Language::activeList(),
            'suppliers' => Supplier::where('is_active', true)->orderBy('name')->pluck('name', 'id')->all(),
            'branches' => Branch::where('is_active', true)->get()->mapWithKeys(fn ($b) => [$b->id => $b->name])->all(),
        ]);
    }
}
