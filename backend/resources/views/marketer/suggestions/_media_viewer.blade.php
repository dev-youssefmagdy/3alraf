{{-- Full-size viewer of a post's own pictures / videos ($media: list of URLs): one modal, the items one under another in its scrolling body.
     A thumbnail ([data-media-open="n"], which also carries data-modal-open) opens it at that item; a click on a picture switches it between
     fit-to-screen and its real size. Every item box has a fixed height, so the place of an item does not depend on what has loaded. --}}
<x-ui.modal id="media-viewer" :title="__('marketing.social.media_title')" size="xl">
    <div class="space-y-5" data-media-viewer>
        <p class="text-xs text-panel-text-muted">{{ __('marketing.social.media_hint') }}</p>
        @foreach ($media as $n => $u)
            <figure data-media-slide="{{ $n }}" tabindex="-1" class="overflow-x-auto overflow-y-hidden outline-none">
                @if (\App\Services\Social\SocialPublisher::isVideo($u))
                    <video src="{{ $u }}" controls preload="metadata" playsinline class="h-[64dvh] w-full rounded-lg bg-black"></video>
                @else
                    <img src="{{ $u }}" alt="{{ $s->title }} ({{ $n + 1 }})" class="mx-auto h-[64dvh] w-full cursor-zoom-in object-contain data-[zoom]:h-auto data-[zoom]:w-auto data-[zoom]:max-w-none data-[zoom]:cursor-zoom-out">
                @endif
                <figcaption class="mt-1 text-center text-xs text-panel-text-muted" dir="ltr">{{ $n + 1 }} / {{ count($media) }}</figcaption>
            </figure>
        @endforeach
    </div>
    {{-- also the last stop of the Tab key: the pictures are not focusable, so without it Tab would leave the modal from the last one --}}
    <x-slot:footer><x-ui.button variant="secondary" data-modal-close>{{ __('ui.close') }}</x-ui.button></x-slot:footer>
</x-ui.modal>
<script>
(() => {
    const viewer = document.getElementById('media-viewer');
    document.addEventListener('click', (ev) => {
        const open = ev.target.closest('[data-media-open]');
        if (open) {
            // ui.js shows the modal on this same click and then focuses its [autofocus] element: the chosen item, so the keyboard scrolls from it
            const slide = viewer.querySelector(`[data-media-slide="${open.dataset.mediaOpen}"]`);
            viewer.querySelectorAll('[autofocus]').forEach((el) => el.removeAttribute('autofocus'));
            slide.setAttribute('autofocus', '');
            // the first item opens with the list at its very top: the hint above it stays in view
            requestAnimationFrame(() => (open.dataset.mediaOpen === '0' ? slide.closest('.overflow-y-auto').scrollTo(0, 0) : slide.scrollIntoView()));
        }
        ev.target.closest('[data-media-viewer] img')?.toggleAttribute('data-zoom');
    });
    // a video must not keep playing behind the closed modal
    new MutationObserver(() => viewer.classList.contains('hidden') && viewer.querySelectorAll('video').forEach((v) => v.pause()))
        .observe(viewer, {attributes: true, attributeFilter: ['class']});
})();
</script>
