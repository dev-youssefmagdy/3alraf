<?php

namespace App\Models;

use App\Enums\PurchaseStatus;
use App\Models\Concerns\Audited;
use Illuminate\Database\Eloquent\Model;

class PurchaseOrder extends Model
{
    use Audited;

    protected $fillable = ['number', 'supplier_id', 'branch_id', 'status', 'items_total', 'shipping_cost', 'other_cost', 'expenses', 'total_cost', 'ordered_at', 'supplier_invoice_number', 'supplier_invoice_date', 'invoice_file', 'received_at', 'note', 'created_by'];

    protected function casts(): array
    {
        return ['status' => PurchaseStatus::class, 'ordered_at' => 'date', 'supplier_invoice_date' => 'date', 'expenses' => 'array', 'received_at' => 'datetime',
            'items_total' => 'decimal:2', 'shipping_cost' => 'decimal:2', 'other_cost' => 'decimal:2', 'total_cost' => 'decimal:2'];
    }

    public function items()
    {
        return $this->hasMany(PurchaseOrderItem::class);
    }

    public function supplier()
    {
        return $this->belongsTo(Supplier::class)->withTrashed();
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class)->withTrashed();
    }

    /** Signed link to the supplier's invoice (image or PDF) on the private disk. */
    public function getInvoiceUrlAttribute(): ?string
    {
        return $this->invoice_file ? private_url($this->invoice_file) : null;
    }

    /**
     * Extra costs as a list: the saved breakdown, or (orders saved before the list existed) the two old amounts.
     *
     * @return array<int,array{label:string,amount:string}>
     */
    public function expenseLines(): array
    {
        if ($this->expenses !== null) {
            return $this->expenses;
        }

        return array_values(array_filter([
            ['label' => __('ops.fields.shipping_cost'), 'amount' => (string) ($this->shipping_cost ?? '0.00')],
            ['label' => __('ops.fields.other_cost'), 'amount' => (string) ($this->other_cost ?? '0.00')],
        ], fn ($e) => (float) $e['amount'] > 0));
    }

    public function isDraft(): bool
    {
        return $this->status === PurchaseStatus::DRAFT;
    }
}
