import $ from 'jquery';
import toastr from 'toastr';

// payment method form: show the fields that belong to the chosen type / provider
function syncPayment() {
    const $f = $('[data-payment-form]');
    if (!$f.length) return;
    const type = $f.find('[name=type]').val();
    const $prov = $f.find('[name=provider]');
    $prov.find('option').each(function () { const ok = $(this).data('type') === type; $(this).prop('hidden', !ok).prop('disabled', !ok); });
    if ($prov.find('option:selected').prop('disabled')) $prov.val($prov.find('option:not(:disabled)').first().val());
    const provider = $prov.val();
    $f.find('[data-for-type]').each(function () { const on = String($(this).data('for-type')).split(' ').includes(type); $(this).toggle(on).find('input,select,textarea').prop('disabled', !on); });
    $f.find('[data-for-provider]').each(function () { const on = $(this).data('for-provider') === provider && type === 'online'; $(this).toggle(on).find('input').prop('disabled', !on); });
}
$(document).on('change', '[data-payment-form] [name=type], [data-payment-form] [name=provider]', syncPayment);
$(syncPayment);

// stock document item rows: pick an item -> prefill suggested cost
$(document).on('change', '[data-item-select]', function () {
    const cost = $(this).find('option:selected').data('cost');
    const $c = $(this).closest('[data-repeater-item]').find('[data-item-cost]');
    if ($c.length && !$c.val() && cost !== undefined) $c.val(cost);
});

// shipping company form. With a store share (the row's own, else the company's) the customer price is calculated, as
// ShippingCompanyService::customerPrice saves it; without one it is typed. Absorbed = carrier cost above the customer price (an empty cost means "same as the price")
function syncRates() {
    const r2 = (v) => Math.round((v * 100).toFixed(4)) / 100; // the server rounds what was typed to 2 decimals before it calculates
    const share = ($box) => {
        const type = $box.find('[data-absorb-type]').val(), $value = $box.find('[data-absorb-value]').prop('disabled', !type);
        return type ? { type, value: r2($value.val()) || 0 } : null;
    };
    const company = share($('[data-absorb-default]'));
    $('[data-rate-price]').each(function () {
        const $row = $(this).closest('[data-repeater-item]'), typed = $row.find('[data-rate-cost]').val(), cost = typed === '' ? '' : r2(typed), rule = share($row) || company;
        if (rule) {
            if (!this.readOnly) $(this).data('typed', this.value); // comes back when the share is switched off again
            const part = rule.type === 'percent' ? Math.round((cost * rule.value).toFixed(4)) / 100 : Math.min(rule.value, cost);
            this.value = cost === '' ? '' : Math.max(0, cost - part).toFixed(2); // a percentage above 100 is refused on its own field
        } else if (this.readOnly) this.value = $(this).data('typed');
        this.readOnly = !!rule;
        const price = parseFloat(this.value) || 0;
        $row.find('[data-rate-absorbed]').text(Math.max(0, (cost === '' ? price : cost) - price).toFixed(2));
    });
}
$(document).on('input', '[data-rate-price], [data-rate-cost], [data-absorb-type], [data-absorb-value]', syncRates);
$(document).on('repeater:added', '[data-repeater-item]', syncRates);
$(syncRates);

// POST action buttons (receive / send / cancel): <button data-post-action="url" data-confirm="msg">
$(document).on('click', '[data-post-action]', function () {
    const $b = $(this);
    if ($b.data('confirm') && !window.confirm($b.data('confirm'))) return;
    $b.prop('disabled', true);
    $.ajax({ url: $b.data('post-action'), method: 'POST' })
        .done((res) => { if (res.message) toastr.success(res.message); setTimeout(() => (res.redirect ? (location.href = res.redirect) : location.reload()), 500); })
        .fail((xhr) => { const e = xhr.responseJSON?.errors; toastr.error(e ? Object.values(e)[0][0] : xhr.responseJSON?.message || 'Error'); $b.prop('disabled', false); });
});

// table filters reload the datatable; the table's data-url keeps its fixed parameters (e.g. drafts=1)
const dtFilterFields = (table) => $('[data-dt-filter="' + table + '"]');
const reloadDtFilters = (table) => {
    const params = {};
    dtFilterFields(table).each(function () { if (this.value.trim()) params[this.name] = this.value.trim(); });
    const base = String($(table).data('url')), query = $.param(params);
    const url = query ? base + (base.includes('?') ? '&' : '?') + query : base;
    const dt = $(table).DataTable();
    if (dt.ajax.url() !== url) dt.ajax.url(url).load();
};
let dtFilterTimer;
$(document).on('change', '[data-dt-filter]', function () { clearTimeout(dtFilterTimer); reloadDtFilters($(this).data('dt-filter')); });
$(document).on('input', 'input[data-dt-filter]:not([type=date])', function () {
    const table = $(this).data('dt-filter');
    clearTimeout(dtFilterTimer);
    dtFilterTimer = setTimeout(() => reloadDtFilters(table), 300);
});
$(document).on('click', '[data-dt-filter-reset]', function () {
    const table = $(this).data('dt-filter-reset');
    clearTimeout(dtFilterTimer);
    dtFilterFields(table).each(function () { if (this.tomselect) this.tomselect.clear(true); else this.value = ''; });
    reloadDtFilters(table);
});
