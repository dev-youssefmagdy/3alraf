<?php

namespace App\Services;

use App\DTOs\PurchaseOrderData;
use App\Enums\PurchaseStatus;
use App\Enums\StockMovementType;
use App\Events\Erp\PurchaseCancelled;
use App\Events\Erp\PurchaseReceived;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Repositories\Contracts\PurchaseOrderRepositoryInterface;
use App\Services\Erp\Accounting\PeriodGuard;
use App\Services\Erp\Equity\ErpSettings;
use App\Services\Stock\StockLedger;
use App\Support\Money;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/** Purchase orders: draft -> received (stock_in at line cost, weighted avg per CALCULATIONS.md) | cancelled. */
class PurchaseService
{
    public function __construct(private PurchaseOrderRepositoryInterface $orders, private StockLedger $ledger) {}

    public function find(int|string $id): PurchaseOrder
    {
        return $this->orders->query()->with(['items.product', 'items.variant.values', 'supplier', 'branch'])->findOrFail($id);
    }

    /**
     * Purchase cost history of a product (received POs only, line unit cost as entered on the PO).
     * Average = quantity-weighted: Σ(qty × unit_cost) / Σ qty, overall and per variant (key 0 = simple product).
     *
     * @return array{items: Collection, quantity: int, total: string, average: ?string, variants: array<int, array{label: string, quantity: int, total: string, average: string}>}
     */
    public function costHistory(int $productId): array
    {
        $items = $this->orders->receivedItemsForProduct($productId);
        $variants = [];
        foreach ($items as $i) {
            $v = (int) $i->product_variant_id;
            $variants[$v] ??= ['label' => $v ? (string) $i->variant?->label() : '', 'quantity' => 0, 'total' => '0'];
            $variants[$v]['quantity'] += $i->quantity;
            $variants[$v]['total'] = Money::add($variants[$v]['total'], Money::mul((string) $i->unit_cost, $i->quantity));
        }
        foreach ($variants as &$row) {
            $row['average'] = Money::div($row['total'], $row['quantity']);
        }
        unset($row);
        $qty = array_sum(array_column($variants, 'quantity'));
        $total = Money::add('0', ...array_column($variants, 'total'));

        return ['items' => $items, 'quantity' => $qty, 'total' => $total, 'average' => $qty > 0 ? Money::div($total, $qty) : null, 'variants' => $variants];
    }

    public function create(PurchaseOrderData $dto): PurchaseOrder
    {
        return DB::transaction(function () use ($dto) {
            $po = $this->orders->create($this->header($dto) + $this->invoiceFile($dto) + ['status' => PurchaseStatus::DRAFT, 'created_by' => auth('admin')->id()]);
            $po->update(['number' => sprintf('PO-%06d', $po->id)]);
            $this->syncItems($po, $dto);
            if ($dto->receive) {
                $this->receive($po);
            }

            return $po;
        });
    }

    public function update(PurchaseOrder $po, PurchaseOrderData $dto): PurchaseOrder
    {
        $this->ensureDraft($po);

        return DB::transaction(function () use ($po, $dto) {
            $this->orders->update($po, $this->header($dto) + $this->invoiceFile($dto, $po));
            $this->syncItems($po, $dto);
            if ($dto->receive) {
                $this->receive($po);
            }

            return $po;
        });
    }

    public function receive(PurchaseOrder $po): PurchaseOrder
    {
        $this->ensureDraft($po);

        PeriodGuard::assertOpen(now()->toDateString(), 'record');

        return DB::transaction(function () use ($po) {
            $items = $po->items()->get();
            $costs = $this->landedUnitCosts($po, $items);
            foreach ($items as $i) {
                $this->ledger->record($po->branch_id, $i->product_id, $i->product_variant_id, StockMovementType::PURCHASE_IN, $i->quantity, $costs[$i->id], $po, $po->number);
            }

            $po = $this->orders->update($po, ['status' => PurchaseStatus::RECEIVED, 'received_at' => now()]);
            event(new PurchaseReceived($po)); // ERP: Dr Inventory / Cr Payable

            return $po;
        });
    }

    /**
     * Received unit cost per item. ERP setting landed_costs = capitalise (IAS 2): PO shipping + other costs are allocated to the lines by value
     * (last line takes the remainder) and included in the unit cost; default "expense" keeps the item cost (CALCULATIONS.md §Stock).
     *
     * @return array<int,string> item id => unit cost
     */
    private function landedUnitCosts(PurchaseOrder $po, $items): array
    {
        $out = $items->mapWithKeys(fn ($i) => [$i->id => (string) $i->unit_cost])->all();
        $landed = Money::add((string) $po->shipping_cost, (string) $po->other_cost);
        if (app(ErpSettings::class)->get('landed_costs') !== 'capitalise' || Money::cmp($landed, '0') <= 0) {
            return $out;
        }
        $total = $items->reduce(fn ($c, $i) => Money::add($c, Money::mul((string) $i->unit_cost, $i->quantity)), '0');
        if (Money::cmp($total, '0') <= 0) {
            return $out;
        }
        $left = $landed;
        foreach ($items->values() as $n => $i) {
            $value = Money::mul((string) $i->unit_cost, $i->quantity);
            $share = $n === $items->count() - 1 ? $left : Money::round(bcdiv(bcmul($landed, $value, 8), $total, 8));
            $left = Money::sub($left, $share);
            $out[$i->id] = Money::round(bcdiv(Money::add($value, $share), (string) $i->quantity, 8));
        }

        return $out;
    }

    public function cancel(PurchaseOrder $po): PurchaseOrder
    {
        $this->ensureDraft($po);

        $po = $this->orders->update($po, ['status' => PurchaseStatus::CANCELLED]);
        event(new PurchaseCancelled($po));

        return $po;
    }

    public function delete(PurchaseOrder $po): void
    {
        if ($po->status === PurchaseStatus::RECEIVED) {
            throw ValidationException::withMessages(['record' => __('ops.document_locked')]);
        }
        $this->orders->delete($po);
        $po->invoice_file && Storage::disk(config('media.private_disk'))->delete($po->invoice_file);
    }

    /** Supplier invoice file on the private disk (same handling as an expense attachment): the new file is stored before the old one goes. */
    private function invoiceFile(PurchaseOrderData $dto, ?PurchaseOrder $po = null): array
    {
        $disk = Storage::disk(config('media.private_disk'));
        if ($dto->invoiceFile) {
            $path = $dto->invoiceFile->store('purchases', config('media.private_disk'));
            $po?->invoice_file && $disk->delete($po->invoice_file);

            return ['invoice_file' => $path];
        }
        if ($dto->removeInvoiceFile && $po?->invoice_file) {
            $disk->delete($po->invoice_file);

            return ['invoice_file' => null];
        }

        return [];
    }

    private function ensureDraft(PurchaseOrder $po): void
    {
        if (! $po->isDraft()) {
            throw ValidationException::withMessages(['record' => __('ops.document_locked')]);
        }
    }

    private function header(PurchaseOrderData $dto): array
    {
        $items = array_reduce($dto->items, fn ($c, $i) => bcadd($c, Money::mul($i['quantity'], $i['unit_cost']), 2), '0.00');

        return [
            'supplier_id' => $dto->supplierId, 'branch_id' => $dto->branchId, 'ordered_at' => $dto->orderedAt, 'note' => $dto->note,
            'supplier_invoice_number' => $dto->supplierInvoiceNumber, 'supplier_invoice_date' => $dto->supplierInvoiceDate,
            'shipping_cost' => $dto->shippingCost, 'other_cost' => $dto->otherCost, 'expenses' => $dto->expenses,
            'items_total' => $items, 'total_cost' => Money::add($items, $dto->shippingCost, $dto->otherCost),
        ];
    }

    private function syncItems(PurchaseOrder $po, PurchaseOrderData $dto): void
    {
        $po->items()->delete();
        foreach ($dto->items as $i) {
            $po->items()->create([
                'product_id' => $i['product_id'], 'product_variant_id' => $i['variant_id'], 'quantity' => $i['quantity'],
                'unit_cost' => $i['unit_cost'], 'line_total' => Money::mul($i['quantity'], $i['unit_cost']),
            ]);
            if (isset($i['price'])) {
                $this->applySellingPrice($i['product_id'], $i['variant_id'], $i['price']);
            }
        }
    }

    /**
     * New selling price typed on a purchase line: saved on the variant when it is a variant line, else on the product. Unchanged prices are left alone
     * (a variant that follows its product's price stays that way). A running sale price must stay below the new price.
     */
    private function applySellingPrice(int $productId, int $variantId, string $price): void
    {
        $product = Product::findOrFail($productId);
        $target = $variantId ? $product->variants()->findOrFail($variantId) : $product;
        if (Money::cmp((string) ($target->price ?? $product->price), $price) === 0) {
            return;
        }
        $sale = $target->price !== null || ! $variantId ? $target->sale_price : ($target->sale_price ?? $product->sale_price);
        if ($sale !== null && Money::cmp((string) $sale, $price) >= 0) {
            throw ValidationException::withMessages(['items' => __('ops.price_below_sale', ['name' => $product->name, 'sale' => $sale])]);
        }
        $target->update(['price' => $price]);
    }
}
