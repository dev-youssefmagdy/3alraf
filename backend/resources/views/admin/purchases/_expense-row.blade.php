{{-- $i index|__INDEX__, $e = ['label','amount']|null --}}
<div data-repeater-item class="grid items-start gap-2 sm:grid-cols-[minmax(0,1fr)_10rem_auto]">
    <div data-field><input type="text" name="expenses[{{ $i }}][label]" value="{{ $e['label'] ?? '' }}" maxlength="100" list="po-expense-labels" class="form-control" placeholder="{{ __('ops.picker.expense_placeholder') }}" aria-label="{{ __('ops.fields.expense_label') }}"></div>
    <div data-field><input type="number" name="expenses[{{ $i }}][amount]" value="{{ $e['amount'] ?? '' }}" min="0" step="0.01" inputmode="decimal" data-po-expense class="form-control" placeholder="0.00" aria-label="{{ __('ops.fields.amount') }}"></div>
    <button type="button" data-repeater-remove class="ibtn text-panel-danger-fg" aria-label="{{ __('admin.delete') }}" title="{{ __('admin.delete') }}"><x-ui.icon name="trash" /></button>
</div>
