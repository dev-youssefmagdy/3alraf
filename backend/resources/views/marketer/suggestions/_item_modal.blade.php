{{-- Purchase order item pop-up: one shared modal, filled on demand from the clicked name's data-item-url (an order can have hundreds of items). --}}
<x-ui.modal id="item-modal" :title="__('marketing.suggestions.purchase.item')" size="lg"><div data-item-body aria-live="polite"></div></x-ui.modal>
<script>
document.addEventListener('click', async (ev) => {
    const b = ev.target.closest('[data-item-url]');
    if (!b) return;
    const body = document.querySelector('[data-item-body]'), url = b.dataset.itemUrl;
    document.getElementById('item-modal-t').textContent = b.textContent.trim();
    body.dataset.current = url;
    body.textContent = @json(__('marketing.suggestions.purchase.loading'));
    let html = null;
    try {
        const res = await fetch(url, {headers: {'X-Requested-With': 'XMLHttpRequest'}});
        if (res.ok && !res.redirected) html = await res.text();
    } catch (e) { /* offline: the message below */ }
    if (body.dataset.current !== url) return;   // another item was opened meanwhile
    if (html === null) body.textContent = @json(__('marketing.suggestions.purchase.load_failed')); else body.innerHTML = html;
});
</script>
