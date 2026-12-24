import $ from 'jquery';
import toastr from 'toastr';
import { priceFromProfit, profitFromPrice } from './product-pricing';

/*
 * Purchase order form (admin/purchases/form.blade.php): product / variant picker with photos and filters, and the chosen rows.
 * Rows post as items[n][item|quantity|unit_cost|price]; the server validates and prices everything again.
 * Also: quick-add modals (form[data-quick-add="select id"]) append the saved record to that select.
 */
const esc = (v) => $('<div>').text(v ?? '').html();
const money = (v) => (Number.isFinite(Number(v)) ? Number(v) : 0).toFixed(2);
const fill = (text, vars) => Object.entries(vars).reduce((s, [k, v]) => s.replace(':' + k, v), text);
const IMG_ICON = '<svg viewBox="0 0 24 24" class="size-8 text-panel-border-strong" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="4" width="18" height="16" rx="2"/><circle cx="9" cy="10" r="2"/><path d="M21 16l-5-5-9 9"/></svg>';
const CHECK = '<span class="absolute end-2 top-2 grid size-6 place-items-center rounded-full bg-panel-accent text-panel-on-accent"><svg viewBox="0 0 24 24" class="size-4" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12l5 5 9-10"/></svg></span>';
const photo = (url, cls) => `<span class="grid ${cls} shrink-0 place-items-center overflow-hidden rounded-lg bg-panel-surface-sunken">${url ? `<img src="${esc(url)}" alt="" loading="lazy" class="size-full object-cover">` : IMG_ICON}</span>`;
// laid over a photo (a sibling of the card button, never inside it), so a click enlarges the photo instead of adding the item
const zoom = (url, cls, title, t) => url ? `<button type="button" data-modal-open="po-photo" data-po-zoom="${esc(url)}" data-title="${esc(title)}" class="absolute ${cls} cursor-zoom-in rounded-lg focus-visible:outline-2 focus-visible:outline-panel-accent" aria-label="${esc(t.zoom + ': ' + title)}" title="${esc(t.zoom)}"></button>` : '';

$(() => {
    const $root = $('[data-po-picker]');
    if (!$root.length) return;
    const t = $root.data('t'), canPrice = Number($root.data('canPrice')) === 1;
    const $grid = $root.find('[data-po-grid]'), $rows = $root.find('[data-po-rows]'), $form = $root.closest('form');
    let products = [], page = 1, total = 0, openId = null, counter = 0, request = null;

    const has = (key) => $rows.find('[data-po-row]').filter((_, r) => r.dataset.key === key).length > 0;

    // ---- chosen rows ---------------------------------------------------------------------------------------------------------------
    const field = (label, html) => `<label class="block min-w-0"><span class="mb-1 block text-xs font-semibold text-panel-text-subtle">${esc(label)}</span>${html}</label>`;
    function addRow(r) {
        const i = 'r' + counter++, n = `items[${i}]`;
        const sub = [r.label, r.sku].filter(Boolean).join(' · ');
        $rows.append(`<div data-po-row data-key="${esc(r.item)}" class="space-y-2 py-3">
            <input type="hidden" name="${n}[item]" value="${esc(r.item)}">
            <div class="flex items-start gap-3"><span class="relative shrink-0">${photo(r.image, 'size-14')}${zoom(r.image_full, 'inset-0', [r.name, r.label].filter(Boolean).join(' · '), t)}</span>
                <div class="min-w-0 flex-1"><div class="truncate text-sm font-bold text-panel-text">${esc(r.name)}</div><div class="truncate text-xs text-panel-text-muted">${esc(sub)}</div></div>
                <button type="button" data-po-remove class="ibtn ibtn-sm text-panel-danger-fg" aria-label="${esc(t.remove)}" title="${esc(t.remove)}"><svg viewBox="0 0 24 24" class="size-5" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 7h16M9 7V4h6v3M6 7l1 13h10l1-13"/></svg></button>
            </div>
            <div class="grid grid-cols-2 gap-2">
                <div data-field>${field(t.quantity, `<span class="flex items-center gap-1"><button type="button" data-po-step="-1" class="ibtn ibtn-sm" aria-label="${esc(t.decrease)}">−</button><input type="number" name="${n}[quantity]" value="${esc(r.quantity ?? 1)}" min="1" step="1" inputmode="numeric" data-po-qty class="form-control !px-2 text-center"><button type="button" data-po-step="1" class="ibtn ibtn-sm" aria-label="${esc(t.increase)}">+</button></span>`)}</div>
                <div data-field>${field(t.unit_cost, `<input type="number" name="${n}[unit_cost]" value="${esc(r.unit_cost ?? '')}" min="0" step="0.01" inputmode="decimal" data-po-cost class="form-control">`)}</div>
                ${canPrice ? `<div data-field>${field(t.price, `<input type="number" name="${n}[price]" value="${esc(r.price ?? '')}" min="0" step="0.01" inputmode="decimal" data-po-price class="form-control">`)}</div>
                <div>${field(t.profit, `<input type="number" step="0.01" min="-100" inputmode="decimal" data-po-profit class="form-control">`)}</div>` : ''}
            </div>
            <div class="text-end text-sm font-bold text-panel-text" data-po-line></div>
        </div>`);
        showProfit($rows.children().last());
    }

    const showProfit = ($row) => $row.find('[data-po-profit]').val(profitFromPrice($row.find('[data-po-cost]').val(), $row.find('[data-po-price]').val()) ?? '');

    function recalc() {
        let items = 0;
        const $all = $rows.find('[data-po-row]');
        $all.each(function () {
            const line = (Number($(this).find('[data-po-qty]').val()) || 0) * (Number($(this).find('[data-po-cost]').val()) || 0);
            items += line;
            $(this).find('[data-po-line]').text(money(line));
        });
        let expenses = 0;
        $form.find('[data-po-expense]').each(function () { expenses += Number(this.value) || 0; });
        $root.find('[data-po-sum=items]').text(money(items));
        $root.find('[data-po-sum=expenses]').text(money(expenses));
        $root.find('[data-po-sum=total]').text(money(items + expenses));
        $root.find('[data-po-items-count]').text(fill(t.items_count, { count: $all.length }));
        $root.find('[data-po-none]').prop('hidden', $all.length > 0);
    }

    /** Tap on a product / variant: add it, or one more of it when it is already on the order. */
    function pick(product, item) {
        const $row = $rows.find('[data-po-row]').filter((_, r) => r.dataset.key === item.key);
        if ($row.length) {
            const $q = $row.find('[data-po-qty]');
            $q.val((Number($q.val()) || 0) + 1);
            $row[0].scrollIntoView({ block: 'nearest', behavior: 'smooth' });
        } else {
            addRow({ item: item.key, name: product.name, label: item.label, sku: item.sku, image: item.image, image_full: item.image_full, quantity: 1, unit_cost: item.cost, price: item.price });
        }
        recalc();
        renderGrid();
    }

    // ---- product grid --------------------------------------------------------------------------------------------------------------
    const STOCK = { in: 'text-panel-success-fg', low: 'text-panel-warning-fg', out: 'text-panel-danger-fg' };
    function renderGrid() {
        $grid.html(products.map((p) => {
            const chosen = p.items.filter((i) => has(i.key)).length, open = p.variable && openId === p.id;
            const card = `<div class="relative flex"><button type="button" data-po-product="${p.id}" aria-pressed="${chosen > 0}" ${p.variable ? `aria-expanded="${open}"` : ''}
                class="relative flex w-full min-w-0 flex-col rounded-xl border bg-panel-surface p-2 text-start transition hover:border-panel-accent focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-panel-accent ${chosen || open ? 'border-panel-accent' : 'border-panel-border'}">
                ${photo(p.image, 'aspect-square w-full')}${chosen ? CHECK : ''}
                ${p.variable ? `<span class="badge absolute start-3 top-3 ${open ? 'badge-accent' : 'bg-panel-surface text-panel-text-muted'}">${esc(fill(t.variants, { count: p.items.length }))}</span>` : ''}
                <span class="mt-2 line-clamp-2 min-h-10 text-sm font-semibold text-panel-text">${esc(p.name)}</span>
                <span class="text-xs text-panel-text-subtle">${esc(p.sku || '')}&nbsp;</span>
                <span class="flex items-center justify-between gap-2 text-xs font-semibold"><span class="text-panel-text-muted">${esc(t.cost)} ${money(p.cost)}</span><span class="${STOCK[p.stock]}">${esc(t['stock_' + p.stock])}${p.stock === 'out' ? '' : ' · ' + p.available}</span></span>
            </button>${zoom(p.image_full, 'inset-x-2 top-2 aspect-square', p.name, t)}</div>`;
            if (!open) return card;
            return card + `<div class="col-span-full rounded-xl bg-panel-accent-soft p-3"><div class="mb-2 text-sm font-bold text-panel-accent-text">${esc(p.name)} · ${esc(t.choose_variant)}</div>
                <div class="grid gap-2 sm:grid-cols-2 xl:grid-cols-3">${p.items.map((i) => {
                    const on = has(i.key);
                    return `<div class="relative flex"><button type="button" data-po-variant="${esc(i.key)}" aria-pressed="${on}" class="relative flex w-full min-w-0 items-center gap-3 rounded-xl border bg-panel-surface p-2 text-start transition hover:border-panel-accent focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-panel-accent ${on ? 'border-panel-accent' : 'border-panel-border'}">
                        ${photo(i.image, 'size-16')}${on ? CHECK : ''}
                        <span class="min-w-0"><span class="block truncate pe-7 text-sm font-bold text-panel-text">${esc(i.label)}</span><span class="block truncate text-xs text-panel-text-subtle">${esc(i.sku || '')}</span>
                        <span class="block text-xs font-semibold text-panel-text-muted">${esc(t.cost)} ${money(i.cost)} · ${i.available}</span><span class="block text-xs font-semibold ${on ? 'text-panel-accent-text' : 'text-panel-text-muted'}">${esc(on ? t.added : t.tap_to_add)}</span></span>
                    </button>${zoom(i.image_full, 'start-2 top-1/2 size-16 -translate-y-1/2', p.name + ' · ' + i.label, t)}</div>`;
                }).join('')}</div></div>`;
        }).join(''));
        $root.find('[data-po-empty]').prop('hidden', products.length > 0);
        $root.find('[data-po-count]').text(fill(t.count, { shown: products.length, total }));
    }

    function load(reset = true) {
        if (reset) page = 1;
        const params = { page };
        $root.find('[data-po-filter]').each(function () { if (this.value) params[this.dataset.poFilter] = this.value; });
        if (params.from_supplier) params.supplier_id = $form.find('[name=supplier_id]').val();
        delete params.from_supplier;
        request?.abort();
        request = $.getJSON($root.data('url'), params).done((res) => {
            products = reset ? res.data : products.concat(res.data);
            total = res.total;
            $root.find('[data-po-more]').prop('hidden', !res.next_page);
            renderGrid();
        }).fail((xhr) => { if (xhr.statusText !== 'abort') toastr.error(t.error); });
    }

    $grid.on('click', '[data-po-product]', function () {
        const p = products.find((x) => x.id === Number(this.dataset.poProduct));
        if (!p) return;
        if (!p.variable) return pick(p, p.items[0]);
        openId = openId === p.id ? null : p.id;
        renderGrid();
    });
    $grid.on('click', '[data-po-variant]', function () {
        const p = products.find((x) => x.id === openId), item = p?.items.find((i) => i.key === this.dataset.poVariant);
        if (item) pick(p, item);
    });
    // ui.js opens the modal (data-modal-open); a new <img> each time, so the previous photo never shows while this one loads
    $root.on('click', '[data-po-zoom]', function () {
        $('#po-photo-t').text(this.dataset.title);
        $('[data-po-photo]').html($('<img>', { src: this.dataset.poZoom, alt: this.dataset.title, class: 'mx-auto max-h-[75dvh] w-full rounded-lg object-contain' }));
    });
    $root.on('click', '[data-po-more]', () => { page++; load(false); });

    let timer;
    $root.on('input', 'input[data-po-filter]', () => { clearTimeout(timer); timer = setTimeout(load, 300); });
    $root.on('change', 'select[data-po-filter]', () => load());
    $form.on('change', '[name=supplier_id]', () => { if ($root.find('[data-po-filter=from_supplier]').val()) load(); });
    $root.on('click', '[data-po-clear]', () => {
        $root.find('[data-po-filter]').each(function () { if (this.tomselect) this.tomselect.setValue('', true); else this.value = ''; });
        load();
    });

    $rows.on('click', '[data-po-remove]', function () { $(this).closest('[data-po-row]').remove(); recalc(); renderGrid(); });
    $rows.on('click', '[data-po-step]', function () {
        const $q = $(this).closest('[data-po-row]').find('[data-po-qty]');
        $q.val(Math.max(1, (Number($q.val()) || 0) + Number(this.dataset.poStep))).trigger('input');
    });
    $rows.on('input', '[data-po-qty], [data-po-cost]', function () { if (this.matches('[data-po-cost]')) showProfit($(this).closest('[data-po-row]')); recalc(); });
    $rows.on('input', '[data-po-price]', function () { showProfit($(this).closest('[data-po-row]')); });
    // typing a profit % sets the selling price from the unit cost (same maths as the product form)
    $rows.on('input', '[data-po-profit]', function () {
        const $row = $(this).closest('[data-po-row]'), price = priceFromProfit($row.find('[data-po-cost]').val(), this.value);
        if (price !== null) $row.find('[data-po-price]').val(price);
    });
    // one profit % for every item on the order (rows without a unit cost are skipped by the input handler)
    $root.on('click', '[data-po-profit-apply]', () => {
        const value = $root.find('[data-po-profit-all]').val();
        if (value !== '') $rows.find('[data-po-profit]').val(value).trigger('input');
    });
    $form.on('input', '[data-po-expense]', recalc).on('repeater:changed', '[data-po-expenses]', recalc);

    ($root.data('rows') || []).forEach(addRow);
    recalc();
    load();
});

// quick-add modal saved: put the new record in its select, pick it, close the modal
$(document).on('ajax-form:success', 'form[data-quick-add]', function (e, res) {
    const select = document.getElementById(this.dataset.quickAdd), id = res.data?.id;
    if (!select || !id) return;
    if (select.tomselect) { select.tomselect.addOption({ value: String(id), text: res.data.name }); select.tomselect.setValue(String(id)); } else { select.add(new Option(res.data.name, id, true, true)); $(select).trigger('change'); }
    this.reset();
    $(this).closest('[data-modal]').find('[data-modal-close]').first().trigger('click');
});
