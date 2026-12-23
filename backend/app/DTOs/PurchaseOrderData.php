<?php

namespace App\DTOs;

use App\Http\Requests\Admin\PurchaseOrderRequest;
use Illuminate\Http\UploadedFile;

final readonly class PurchaseOrderData
{
    public function __construct(public int $supplierId, public int $branchId, public string $orderedAt, public string $shippingCost, public string $otherCost, public ?string $note, public array $items, public bool $receive,
        public ?string $supplierInvoiceNumber = null, public ?string $supplierInvoiceDate = null, public ?UploadedFile $invoiceFile = null, public bool $removeInvoiceFile = false) {}

    public static function fromRequest(PurchaseOrderRequest $r): self
    {
        // a new selling price is a catalog change: only for staff who may edit products
        $items = $r->user('admin')?->can('products.edit') ? $r->stockItems() : array_map(fn ($i) => array_diff_key($i, ['price' => 1]), $r->stockItems());

        return new self((int) $r->input('supplier_id'), (int) $r->input('branch_id'), $r->input('ordered_at'), (string) ($r->input('shipping_cost') ?: 0), (string) ($r->input('other_cost') ?: 0), $r->input('note'), $items, $r->boolean('receive'),
            $r->input('supplier_invoice_number') ?: null, $r->input('supplier_invoice_date') ?: null, $r->file('invoice_file'), $r->boolean('remove_invoice_file'));
    }
}
