<?php

namespace App\Services\Marketing\Suggestions\Types;

use App\DTOs\PurchaseOrderData;
use App\Enums\Marketing\SuggestionTypeKey;
use App\Models\Branch;
use App\Models\MarketingSuggestion;
use App\Models\MarketingSuggestionExecution;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\PurchaseOrder;
use App\Models\StockLevel;
use App\Models\Supplier;
use App\Services\Marketing\Suggestions\ApplyResult;
use App\Services\Marketing\Suggestions\SuggestionException;
use App\Services\Marketing\Suggestions\SuggestionImages;
use App\Services\PurchaseService;
use App\Services\Stock\StockItemCatalog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;

/**
 * Purchase order counted from product photos. Payload = `captures`: one entry per photo, each with the staged image (SuggestionImages, private disk)
 * and the items counted in it [{product_id, variant_id, quantity, unit_cost?}]. A capture without items is a photo still waiting to be counted.
 * The order lines are the captures summed per product / variant (lines()). Applying creates a DRAFT purchase order through PurchaseService
 * (no stock moves, no accounting): the owner edits supplier, branch, quantities and costs in the admin purchase form, then receives it.
 * Unit cost = the one sent, else the variant's cost, else the product's cost. Rollback deletes the purchase order while it is still a draft.
 */
class PurchaseOrderSuggestionType extends AbstractSuggestionType
{
    public const MAX_CAPTURES = 60;

    public function __construct(private SuggestionImages $images, private StockItemCatalog $catalog, private PurchaseService $purchases) {}

    public function key(): SuggestionTypeKey
    {
        return SuggestionTypeKey::PURCHASE_ORDER;
    }

    public function rules(?string $targetType = null): array
    {
        return [
            'payload' => ['required', 'array'],
            'payload.note' => ['nullable', 'string', 'max:2000'],
            'payload.captures' => ['required', 'array', 'min:1', 'max:'.self::MAX_CAPTURES],
            'payload.captures.*' => ['array'],
            'payload.captures.*.id' => ['nullable', 'string', 'regex:/^[a-z0-9]{6,16}$/'],
            'payload.captures.*.at' => ['nullable', 'date'],
            'payload.captures.*.note' => ['nullable', 'string', 'max:1000'],
            'payload.captures.*.image' => ['nullable', 'array'],
            'payload.captures.*.image.url' => ['required_with:payload.captures.*.image', 'string', 'max:2048', 'regex:#^(https?://|upload://[a-f0-9]{64}$)#i'],
            // read-only details the store adds after staging the file; accepted (and ignored) so an edited payload can be sent back as is
            'payload.captures.*.image.sha256' => ['nullable', 'string'], 'payload.captures.*.image.mime' => ['nullable', 'string'], 'payload.captures.*.image.width' => ['nullable', 'integer'],
            'payload.captures.*.image.height' => ['nullable', 'integer'], 'payload.captures.*.image.bytes' => ['nullable', 'integer'], 'payload.captures.*.image.error' => ['nullable', 'string'],
            'payload.captures.*.items' => ['nullable', 'array', 'max:200'],
            'payload.captures.*.items.*' => ['array'],
            'payload.captures.*.items.*.product_id' => ['required', 'integer', Rule::exists('products', 'id')->whereNull('deleted_at')],
            'payload.captures.*.items.*.variant_id' => ['nullable', 'integer', 'min:0'],
            'payload.captures.*.items.*.quantity' => ['required', 'integer', 'min:1', 'max:100000'],
            'payload.captures.*.items.*.unit_cost' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
        ];
    }

    public function normalize(array $payload, ?string $targetType = null): array
    {
        $captures = [];
        foreach (array_slice(array_values((array) ($payload['captures'] ?? [])), 0, self::MAX_CAPTURES) as $c) {
            $c = (array) $c;
            $items = [];
            foreach ((array) ($c['items'] ?? []) as $i) {
                $i = (array) $i;
                $pid = (int) ($i['product_id'] ?? 0);
                $qty = (int) ($i['quantity'] ?? 0);
                if ($pid < 1 || $qty < 1) {
                    continue;
                }
                $key = $pid.'-'.max(0, (int) ($i['variant_id'] ?? 0));
                $cost = $this->money($i['unit_cost'] ?? null) ?? ($items[$key]['unit_cost'] ?? null);
                $items[$key] = array_filter(['product_id' => $pid, 'variant_id' => max(0, (int) ($i['variant_id'] ?? 0)), 'quantity' => ($items[$key]['quantity'] ?? 0) + $qty, 'unit_cost' => $cost], fn ($v) => $v !== null);
            }
            ksort($items);
            $url = is_string($c['image']['url'] ?? null) ? trim($c['image']['url']) : '';
            if (! $items && $url === '') {
                continue;   // neither a photo nor a count
            }
            $row = array_filter(['at' => $this->dt($c['at'] ?? null), 'note' => $this->plain($c['note'] ?? null, 1000), 'image' => $url !== '' ? $this->images->stage($url) : null,
                'items' => array_values($items)], fn ($v) => $v !== null && $v !== []);
            // a capture keeps its id for life (Claude counts a photo by id); one made without an id gets a stable one from its content
            $captures[] = ['id' => preg_match('/^[a-z0-9]{6,16}$/', (string) ($c['id'] ?? '')) ? (string) $c['id'] : substr(sha1((string) json_encode($row)), 0, 10)] + $row;
        }

        return array_filter(['captures' => $captures, 'note' => $this->plain($payload['note'] ?? null, 2000)], fn ($v) => $v !== null);
    }

    /**
     * Order lines = captures summed per product / variant; the last unit cost sent for a line wins.
     *
     * @return array<string, array{product_id:int, variant_id:int, quantity:int, unit_cost:?string}> keyed "productId-variantId"
     */
    public static function lines(array $payload): array
    {
        $lines = [];
        foreach ((array) ($payload['captures'] ?? []) as $c) {
            foreach ((array) ($c['items'] ?? []) as $i) {
                $key = $i['product_id'].'-'.$i['variant_id'];
                $lines[$key] = ['product_id' => (int) $i['product_id'], 'variant_id' => (int) $i['variant_id'], 'quantity' => ($lines[$key]['quantity'] ?? 0) + (int) $i['quantity'],
                    'unit_cost' => $i['unit_cost'] ?? ($lines[$key]['unit_cost'] ?? null)];
            }
        }

        return $lines;
    }

    /**
     * Lines with the product name and the cost that will be used (sent cost, else variant cost, else product cost).
     *
     * @return list<array{product_id:int, variant_id:int, quantity:int, unit_cost:string, cost_known:bool, name:string, sku:?string}>
     */
    public function describe(array $payload): array
    {
        $lines = self::lines($payload);
        $products = Product::withTrashed()->with('variants.values')->whereIn('id', array_unique(array_column($lines, 'product_id')))->get()->keyBy('id');
        $out = [];
        foreach ($lines as $l) {
            $p = $products->get($l['product_id']);
            $v = $l['variant_id'] ? $p?->variants->firstWhere('id', $l['variant_id']) : null;
            $cost = $l['unit_cost'] ?? $this->money($v?->cost ?? $p?->cost);
            $out[] = ['product_id' => $l['product_id'], 'variant_id' => $l['variant_id'], 'quantity' => $l['quantity'], 'unit_cost' => $cost ?? '0.00', 'cost_known' => $cost !== null && (float) $cost > 0,
                'name' => $p ? $p->name.($v ? ' - '.$v->label() : '') : '#'.$l['product_id'], 'sku' => $v?->sku ?? $p?->sku];
        }

        return $out;
    }

    /**
     * describe() lines plus what the review page pop-up shows: the product, the counted variant (with their photos) and the available stock (active branches).
     * Lines whose product no longer exists are left out.
     *
     * @return array<string, array{quantity:int, unit_cost:string, name:string, product:Product, variant:?ProductVariant, product_stock:int, variant_stock:int}> keyed "productId-variantId"
     */
    public function details(array $payload): array
    {
        $lines = $this->describe($payload);
        $ids = array_unique(array_column($lines, 'product_id'));
        $products = Product::withTrashed()->with(['images', 'brand', 'categories', 'variants.values', 'variants.images'])->findMany($ids)->keyBy('id');
        $stock = StockLevel::query()->whereHas('branch', fn ($b) => $b->where('is_active', true))->whereIn('product_id', $ids)->get();
        $out = [];
        foreach ($lines as $l) {
            if (! $product = $products->get($l['product_id'])) {
                continue;
            }
            $levels = $stock->where('product_id', $product->id);
            $out[$l['product_id'].'-'.$l['variant_id']] = $l + ['product' => $product, 'variant' => $l['variant_id'] ? $product->variants->firstWhere('id', $l['variant_id']) : null,
                'product_stock' => (int) $levels->sum('available'), 'variant_stock' => (int) $levels->where('product_variant_id', $l['variant_id'])->sum('available')];
        }

        return $out;
    }

    public function check(array $payload, ?Model $target, ?MarketingSuggestion $s = null): array
    {
        $errors = [];
        $warnings = [];
        $captures = (array) ($payload['captures'] ?? []);
        if (! $captures) {
            $errors['payload.captures'] = __('validation.required', ['attribute' => $this->label('captures')]);
        }
        foreach ($captures as $n => $c) {
            if (isset($c['image']['error'])) {
                $errors["payload.captures.$n.image"] = __('marketing.suggestions.image_errors.'.$c['image']['error']);
            }
        }
        foreach (self::lines($payload) as $key => $l) {
            if (! $this->catalog->exists($key)) {
                $errors['payload.captures.items.'.$key] = __('marketing.suggestions.errors.po_bad_item', ['item' => $key]);
            }
        }
        if ($errors) {
            return ['errors' => $errors, 'warnings' => $warnings];
        }
        if ($n = count(array_filter($captures, fn ($c) => empty($c['items'])))) {
            $warnings[] = __('marketing.suggestions.warnings.po_uncounted', ['n' => $n]);
        }
        if ($n = count(array_filter($this->describe($payload), fn ($l) => ! $l['cost_known']))) {
            $warnings[] = __('marketing.suggestions.warnings.po_no_cost', ['n' => $n]);
        }

        return ['errors' => [], 'warnings' => $warnings];
    }

    public function snapshot(?Model $target, array $payload): ?array
    {
        return null;
    }

    public function compare(MarketingSuggestion $s, ?Model $target): array
    {
        return array_map(fn ($l) => $this->row('items.'.$l['product_id'].'-'.$l['variant_id'], null, $l['quantity'].' × '.$l['unit_cost'], $l['name']), $this->describe((array) $s->payload));
    }

    public function apply(MarketingSuggestion $s, ?Model $target, array $options, ?int $adminId): ApplyResult
    {
        $p = (array) $s->payload;
        $this->ensure($check = $this->check($p, null, $s));
        $lines = $this->describe($p);
        if (! $lines) {
            throw SuggestionException::validation(['payload.captures' => __('marketing.suggestions.errors.po_no_items')]);
        }
        // Defaults only: the draft is edited in the admin purchase form before it is received.
        $supplier = Supplier::query()->where('is_active', true)->whereKey(PurchaseOrder::query()->latest('id')->value('supplier_id'))->value('id')
            ?? Supplier::query()->where('is_active', true)->orderBy('id')->value('id');
        $branch = Branch::query()->where('is_active', true)->orderByDesc('is_default')->orderBy('id')->value('id');
        if (! $supplier || ! $branch) {
            throw SuggestionException::validation(['payload' => __('marketing.suggestions.errors.po_no_supplier')]);
        }
        $note = trim(__('marketing.suggestions.purchase.po_note', ['id' => $s->id, 'n' => count((array) $p['captures'])])."\n".($p['note'] ?? ''));
        $po = $this->purchases->create(new PurchaseOrderData((int) $supplier, (int) $branch, now()->toDateString(), '0', '0', mb_substr($note, 0, 2000),
            array_map(fn ($l) => ['product_id' => $l['product_id'], 'variant_id' => $l['variant_id'], 'quantity' => $l['quantity'], 'unit_cost' => $l['unit_cost']], $lines), false));

        return new ApplyResult(['created' => false], ['created' => true, 'purchase_order_id' => $po->id, 'number' => $po->number, 'lines' => count($lines), 'total_cost' => (string) $po->total_cost],
            'purchase_order', $po->id, $check['warnings']);
    }

    public function supportsRollback(): bool
    {
        return true;
    }

    public function rollback(MarketingSuggestion $s, MarketingSuggestionExecution $exec, ?int $adminId): array
    {
        $po = PurchaseOrder::query()->find($exec->after['purchase_order_id'] ?? 0);
        if (! $po) {
            return ['deleted_purchase_order_id' => null];
        }
        if (! $po->isDraft()) {
            throw SuggestionException::validation(['record' => __('ops.document_locked')]);   // received or cancelled: stock / accounting already moved
        }
        $this->purchases->delete($po);

        return ['deleted_purchase_order_id' => $po->id];
    }

    public function editFields(?string $targetType = null): array
    {
        return [$this->field('payload.note', 'text'), $this->field('payload.captures', 'json')];
    }
}
