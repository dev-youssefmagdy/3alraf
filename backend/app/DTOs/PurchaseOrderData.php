<?php

namespace App\DTOs;

use App\Http\Requests\Admin\PurchaseOrderRequest;
use App\Support\Money;
use Illuminate\Http\UploadedFile;

final readonly class PurchaseOrderData
{
    public function __construct(public int $supplierId, public int $branchId, public string $orderedAt, public string $shippingCost, public string $otherCost, public ?string $note, public array $items, public bool $receive,
        public ?string $supplierInvoiceNumber = null, public ?string $supplierInvoiceDate = null, public ?UploadedFile $invoiceFile = null, public bool $removeInvoiceFile = false,
        /** @var array<int,array{label:string,amount:string}>|null extra costs list (null = the two plain amounts were sent) */
        public ?array $expenses = null) {}

    public static function fromRequest(PurchaseOrderRequest $r): self
    {
        // a new selling price is a catalog change: only for staff who may edit products
        $items = $r->user('admin')?->can('products.edit') ? $r->stockItems() : array_map(fn ($i) => array_diff_key($i, ['price' => 1]), $r->stockItems());

        // expenses list (form): its sum is the order's extra cost; kept in other_cost so costing and the ledger read it as before
        $expenses = $r->boolean('expenses_list') ? array_values(array_map(fn ($e) => ['label' => trim((string) $e['label']), 'amount' => Money::round((string) $e['amount'])], (array) $r->input('expenses', []))) : null;
        if ($expenses !== null) {
            $r->merge(['shipping_cost' => 0, 'other_cost' => Money::add('0', ...array_column($expenses, 'amount'))]);
        }

        return new self((int) $r->input('supplier_id'), (int) $r->input('branch_id'), $r->input('ordered_at'), (string) ($r->input('shipping_cost') ?: 0), (string) ($r->input('other_cost') ?: 0), $r->input('note'), $items, $r->boolean('receive'),
            $r->input('supplier_invoice_number') ?: null, $r->input('supplier_invoice_date') ?: null, $r->file('invoice_file'), $r->boolean('remove_invoice_file'), $expenses);
    }
}
