{{--
    Admin → Products → Image discovery (docs/IMAGE_DISCOVERY.md). Pick a product, start a queued run, then compare the scored web pictures with
    the current photo. A picture is applied only from the preview dialog, after the rights checkbox; the replaced photo can be restored.
    Titles / sources come from the web: the script inserts them as text, never as HTML.
--}}
@php $t = fn (string $k) => __('image_discovery.'.$k); @endphp
<x-layouts.admin :title="$t('title')">
    <x-slot:header><x-ui.page-header :title="$t('title')" :subtitle="$t('subtitle')" /></x-slot:header>

    <div id="idisc" class="space-y-5" data-base="{{ url('admin/products') }}" data-selected="{{ $selected }}">
        <x-ui.card>
            <div class="flex flex-wrap items-end gap-3">
                <label class="min-w-64 flex-1 text-sm font-bold text-panel-text-muted">
                    <span class="mb-1 block">{{ $t('product') }}</span>
                    <select data-product data-search class="form-control">
                        <option value="">{{ __('admin.select') }}</option>
                        @foreach ($options as $id => $label)<option value="{{ $id }}" @selected($selected === $id)>{{ $label }}</option>@endforeach
                    </select>
                </label>
                <button type="button" data-start class="btn btn-primary" disabled>{{ $t('start') }}</button>
            </div>
        </x-ui.card>

        <p data-empty class="py-10 text-center text-sm text-panel-text-subtle">{{ $t('pick_product') }}</p>

        <div data-body class="hidden gap-5 lg:grid lg:grid-cols-[18rem_1fr]">
            <x-ui.card :title="$t('current')">
                <div class="aspect-square overflow-hidden rounded-xl border border-panel-border bg-panel-surface">
                    <img data-current alt="" class="size-full object-contain">
                </div>
                <p data-current-size class="mt-2 text-xs tabular-nums text-panel-text-subtle" dir="ltr"></p>
                <p data-no-image class="mt-2 hidden text-xs text-panel-warning-fg">{{ $t('no_image') }}</p>
                <p class="mt-2 text-sm font-bold text-panel-text" data-name></p>
                <a data-edit class="text-xs text-panel-accent-text underline">{{ $t('edit_product') }}</a>
            </x-ui.card>

            <div class="mt-5 min-w-0 space-y-3 lg:mt-0" aria-live="polite">
                <div class="flex flex-wrap items-center gap-2 text-sm">
                    <span data-status class="badge badge-muted"></span>
                    <span data-when class="text-xs text-panel-text-subtle"></span>
                </div>
                <p data-identified class="hidden text-xs text-panel-text-muted"></p>
                <p data-queries class="hidden text-xs text-panel-text-muted"></p>
                <ul data-notes class="hidden list-inside list-disc rounded-lg border border-panel-warning-solid bg-panel-warning-bg p-3 text-xs text-panel-warning-fg"></ul>
                <p data-message class="py-8 text-center text-sm text-panel-text-subtle"></p>
                <ul data-grid class="grid grid-cols-2 gap-3 sm:grid-cols-3 xl:grid-cols-4"></ul>
            </div>
        </div>

        <template data-card>
            <li class="flex flex-col overflow-hidden rounded-xl border border-panel-border bg-panel-surface">
                <div class="relative aspect-square bg-panel-surface">
                    <img data-img alt="" loading="lazy" decoding="async" referrerpolicy="no-referrer" class="size-full object-contain p-1.5">
                    <span data-score class="badge badge-accent absolute start-2 top-2 tabular-nums"></span>
                    <span data-live class="badge badge-success absolute end-2 top-2 hidden">{{ $t('live') }}</span>
                </div>
                <div class="flex flex-1 flex-col gap-1.5 border-t border-panel-border p-2.5 text-xs">
                    <p data-title class="line-clamp-2 font-bold text-panel-text"></p>
                    <p data-match class="text-panel-text-muted"></p>
                    <p class="truncate text-panel-text-subtle"><span data-size class="tabular-nums" dir="ltr"></span> · <span data-source></span></p>
                    <span data-license class="badge w-fit"></span>
                    <button type="button" data-compare data-modal-open="idisc-modal" class="btn-sm btn-secondary mt-auto">{{ $t('compare') }}</button>
                </div>
            </li>
        </template>
    </div>

    <x-ui.modal id="idisc-modal" :title="$t('preview_title')" size="lg" class="md:!max-w-5xl">
        <div class="grid gap-4 md:grid-cols-2">
            <figure>
                <figcaption class="mb-1 text-xs font-bold text-panel-text-muted">{{ $t('current') }} <span data-m-current-size class="font-normal tabular-nums" dir="ltr"></span></figcaption>
                <div class="aspect-square overflow-hidden rounded-xl border border-panel-border bg-panel-surface"><img data-m-current alt="" class="size-full object-contain"></div>
            </figure>
            <figure>
                <figcaption class="mb-1 text-xs font-bold text-panel-text-muted">{{ $t('candidate') }} <span data-m-size class="font-normal tabular-nums" dir="ltr"></span></figcaption>
                <div class="aspect-square overflow-hidden rounded-xl border border-panel-border bg-panel-surface"><img data-m-img alt="" referrerpolicy="no-referrer" class="size-full object-contain"></div>
            </figure>
        </div>
        <div class="mt-4 grid gap-4 md:grid-cols-2">
            <dl data-m-parts class="space-y-1.5 text-xs"></dl>
            <div class="space-y-2 text-xs">
                <p><span class="font-bold text-panel-text-muted">{{ $t('source') }}:</span> <span data-m-source></span>
                    <a data-m-page target="_blank" rel="noopener noreferrer nofollow" referrerpolicy="no-referrer" class="ms-1 text-panel-accent-text underline">{{ $t('open_page') }}</a></p>
                <p data-m-title class="text-panel-text-muted"></p>
                <p data-m-license class="rounded-lg border p-2.5"></p>
                <label data-m-rights class="flex items-start gap-2 font-bold text-panel-text">
                    <input type="checkbox" data-m-rights-box class="mt-0.5 size-4 rounded border-panel-border-strong text-panel-accent-text"> <span>{{ $t('rights_confirm') }}</span>
                </label>
                <p data-m-hint class="text-panel-text-subtle">{{ $t('apply_hint') }}</p>
            </div>
        </div>
        <x-slot:footer>
            <button type="button" data-modal-close class="btn btn-secondary">{{ $t('close') }}</button>
            <button type="button" data-m-restore class="btn btn-secondary hidden">{{ $t('restore') }}</button>
            <button type="button" data-m-apply class="btn btn-primary" disabled>{{ $t('apply') }}</button>
        </x-slot:footer>
    </x-ui.modal>

    <script>
        document.addEventListener('DOMContentLoaded', function () {
            var L = {{ \Illuminate\Support\Js::from(__('image_discovery')) }};
            var root = document.getElementById('idisc'), modal = document.getElementById('idisc-modal');
            var q = function (s, el) { return (el || root).querySelector(s); };
            var csrf = (document.querySelector('meta[name=csrf-token]') || {}).content || '';
            var select = q('[data-product]'), startBtn = q('[data-start]'), timer = null, state = null, picked = null;
            var BADGE = {unknown: 'badge-warn', restricted: 'badge-danger', trusted: 'badge-success'};
            var STATUS = {pending: 'badge-info', running: 'badge-info', done: 'badge-success', failed: 'badge-danger'};

            function call(url, method, body) {
                return fetch(url, {method: method || 'GET', credentials: 'same-origin', body: body ? JSON.stringify(body) : undefined,
                    headers: {Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf, 'X-Requested-With': 'XMLHttpRequest'}})
                    .then(function (r) { return r.json().then(function (d) { if (!r.ok || !d.success) { throw new Error(firstError(d)); } return d; }); });
            }
            function firstError(d) { var e = d && d.errors ? Object.values(d.errors)[0] : null; return (e && e[0]) || (d && d.message) || L.failed; }
            function fail(e) { window.toastr && toastr.error(e.message || L.failed); }
            function show(el, on) { el.classList.toggle('hidden', !on); }
            function size(c) { return c.width && c.height ? c.width + ' × ' + c.height : ''; }
            // the original picture; when its site refuses hotlinking, the search engine's copy
            function picture(img, c) { img.onerror = function () { img.onerror = null; img.src = c.thumbnail; }; img.src = c.image; }

            function load(id) {
                clearTimeout(timer);
                if (!id) { show(q('[data-body]'), false); show(q('[data-empty]'), true); startBtn.disabled = true; return; }
                call(root.dataset.base + '/' + id + '/image-discovery').then(function (d) { render(d.data); }).catch(fail);
            }

            function render(s) {
                state = s;
                var d = s.discovery, open = !!(d && d.open);
                show(q('[data-empty]'), false); show(q('[data-body]'), true);
                startBtn.disabled = open; startBtn.textContent = d ? L.restart : L.start;
                var cur = q('[data-current]');
                show(cur, !!s.product.image); show(q('[data-no-image]'), !s.product.image);
                if (s.product.image && cur.getAttribute('src') !== s.product.image) {
                    cur.onload = function () { q('[data-current-size]').textContent = cur.naturalWidth + ' × ' + cur.naturalHeight; };
                    cur.src = s.product.image;
                }
                q('[data-name]').textContent = s.product.name; q('[data-edit]').href = s.product.edit_url;

                var st = q('[data-status]'); show(st, !!d);
                if (d) { st.className = 'badge ' + STATUS[d.status]; st.textContent = L.status[d.status]; }
                q('[data-when]').textContent = d ? d.created_at : '';
                var idn = d && d.identification ? [d.identification.brand, d.identification.name, d.identification.model, d.identification.size].filter(Boolean).join(' · ') : '';
                show(q('[data-identified]'), !!idn); q('[data-identified]').textContent = L.identified + ': ' + idn;
                show(q('[data-queries]'), !!(d && d.queries.length)); q('[data-queries]').textContent = L.searched + ': ' + (d ? d.queries.join(' | ') : '');
                var notes = q('[data-notes]'); notes.replaceChildren(); show(notes, !!(d && d.notes.length));
                (d ? d.notes : []).forEach(function (n) { var li = document.createElement('li'); li.textContent = n; notes.appendChild(li); });

                var msg = q('[data-message]');
                msg.textContent = !d ? L.none_yet : (s.candidates.length ? '' : (open ? L.status[d.status] : L.no_candidates));
                show(msg, !!msg.textContent);
                var grid = q('[data-grid]'); grid.replaceChildren();
                s.candidates.forEach(function (c) { grid.appendChild(card(c)); });
                if (open) { timer = setTimeout(function () { load(s.product.id); }, 3000); }
            }

            function card(c) {
                var li = q('[data-card]').content.firstElementChild.cloneNode(true);
                picture(q('[data-img]', li), c);
                q('[data-img]', li).alt = c.title || '';
                q('[data-score]', li).textContent = L.score + ' ' + c.score;
                show(q('[data-live]', li), c.live);
                q('[data-title]', li).textContent = c.title || c.source || '';
                q('[data-match]', li).textContent = c.scores.match == null ? L.match_unknown : L.parts.match + ': ' + c.scores.match + '%';
                q('[data-size]', li).textContent = size(c); q('[data-source]', li).textContent = c.source || '';
                var lic = q('[data-license]', li); lic.classList.add(BADGE[c.license]); lic.textContent = L.license[c.license];
                q('[data-compare]', li).addEventListener('click', function () { preview(c); }); // fills the dialog; ui.js opens it
                return li;
            }

            function preview(c) {
                picked = c;
                var m = function (s) { return q(s, modal); };
                show(m('[data-m-current]'), !!state.product.image);
                if (state.product.image) { m('[data-m-current]').src = state.product.image; }
                m('[data-m-current-size]').textContent = q('[data-current-size]').textContent;
                picture(m('[data-m-img]'), c); m('[data-m-size]').textContent = size(c);
                var parts = m('[data-m-parts]'); parts.replaceChildren();
                Object.keys(L.parts).forEach(function (k) {
                    var v = c.scores[k], row = document.createElement('div'), dt = document.createElement('dt'), dd = document.createElement('dd');
                    row.className = 'flex items-center gap-2'; dt.className = 'w-32 shrink-0 text-panel-text-muted'; dt.textContent = L.parts[k];
                    dd.className = 'flex flex-1 items-center gap-2 tabular-nums';
                    if (v == null) { dd.textContent = '—'; } else {
                        var bar = document.createElement('span'), fill = document.createElement('span'), num = document.createElement('span');
                        bar.className = 'h-1.5 flex-1 overflow-hidden rounded-full bg-panel-surface-sunken'; fill.className = 'block h-full rounded-full bg-panel-accent';
                        fill.style.width = v + '%'; num.textContent = v; bar.appendChild(fill); dd.appendChild(bar); dd.appendChild(num);
                    }
                    row.appendChild(dt); row.appendChild(dd); parts.appendChild(row);
                });
                m('[data-m-source]').textContent = c.source || ''; m('[data-m-title]').textContent = c.title || '';
                show(m('[data-m-page]'), !!c.page); if (c.page) { m('[data-m-page]').href = c.page; }
                var lic = m('[data-m-license]');
                lic.className = 'rounded-lg border p-2.5 ' + (c.license === 'trusted' ? 'border-panel-success-solid bg-panel-success-bg text-panel-success-fg'
                    : c.license === 'restricted' ? 'border-panel-danger-solid bg-panel-danger-bg text-panel-danger-fg' : 'border-panel-warning-solid bg-panel-warning-bg text-panel-warning-fg');
                lic.textContent = L.license[c.license] + '. ' + L.license_help[c.license];
                var box = m('[data-m-rights-box]'), canApply = !c.live && c.license !== 'restricted';
                box.checked = false;
                show(m('[data-m-rights]'), canApply && c.license !== 'trusted'); show(m('[data-m-hint]'), canApply);
                show(m('[data-m-apply]'), canApply); show(m('[data-m-restore]'), c.live);
                m('[data-m-apply]').disabled = c.license !== 'trusted';
            }

            function act(url, body, btn) {
                btn.disabled = true;
                call(url, 'POST', body).then(function (d) { window.toastr && toastr.success(d.message); window.panelModal.close('idisc-modal'); render(d.data); })
                    .catch(fail).finally(function () { btn.disabled = false; });
            }
            q('[data-m-rights-box]', modal).addEventListener('change', function () { q('[data-m-apply]', modal).disabled = !this.checked; });
            q('[data-m-apply]', modal).addEventListener('click', function () { act(picked.apply_url, {rights_confirmed: q('[data-m-rights-box]', modal).checked}, this); });
            q('[data-m-restore]', modal).addEventListener('click', function () { act(picked.restore_url, null, this); });
            startBtn.addEventListener('click', function () {
                startBtn.disabled = true;
                call(root.dataset.base + '/' + select.value + '/image-discovery', 'POST').then(function (d) { window.toastr && toastr.info(d.message); render(d.data); })
                    .catch(function (e) { startBtn.disabled = false; fail(e); });
            });
            select.addEventListener('change', function () { load(select.value); });
            load(select.value);
        });
    </script>
</x-layouts.admin>
