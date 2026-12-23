<?php

namespace App\Http\Requests\Admin;

use App\Http\Requests\Admin\Concerns\HasStockItems;

class PurchaseOrderRequest extends BaseRequest
{
    use HasStockItems;

    public function rules(): array
    {
        return [
            'supplier_id' => ['required', $this->existsRule('suppliers', true)],
            'branch_id' => ['required', $this->existsRule('branches', true)],
            'ordered_at' => ['required', 'date'],
            'shipping_cost' => ['nullable', 'numeric', 'min:0', 'max:999999999999'],
            'other_cost' => ['nullable', 'numeric', 'min:0', 'max:999999999999'],
            'expenses_list' => ['nullable', 'boolean'],
            'expenses' => ['nullable', 'array', 'max:30'],
            'expenses.*.label' => ['required', 'string', 'max:100'],
            'expenses.*.amount' => ['required', 'numeric', 'min:0', 'max:999999999999'],
            'supplier_invoice_number' => ['nullable', 'string', 'max:100'],
            'supplier_invoice_date' => ['nullable', 'date'],
            'invoice_file' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:4096'],
            'remove_invoice_file' => ['nullable', 'boolean'],
            'note' => ['nullable', 'string', 'max:2000'],
            'receive' => ['nullable', 'boolean'],
            'items.*.price' => ['nullable', 'numeric', 'gt:0', 'max:999999999999'],
        ] + $this->itemRules(true, true);
    }

    public function attributes(): array
    {
        return parent::attributes() + $this->itemAttributes() + ['supplier_invoice_number' => __('ops.fields.supplier_invoice_number'), 'supplier_invoice_date' => __('ops.fields.supplier_invoice_date'), 'invoice_file' => __('ops.fields.invoice_file'), 'items.*.price' => __('ops.fields.selling_price'),
            'expenses.*.label' => __('ops.fields.expense_label'), 'expenses.*.amount' => __('ops.fields.amount')];
    }
}
