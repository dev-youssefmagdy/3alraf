{{-- Pictures already uploaded for this product (gallery + variants); a click puts a copy on the variant the dialog was opened for (product-form.js). --}}
<div data-variant-image-grid>
    @if ($pool->isEmpty())
        <p class="py-6 text-center text-sm text-panel-text-subtle">{{ __('admin.variant_image.none') }}</p>
    @else
        <ul class="grid grid-cols-3 gap-3 sm:grid-cols-5">
            @foreach ($pool as $img)
                <li><button type="button" data-variant-image-pick="{{ $img->id }}" aria-label="{{ __('admin.variant_image.use', ['n' => $loop->iteration]) }}" class="block aspect-square w-full overflow-hidden rounded-xl border-2 border-panel-border transition hover:border-panel-accent focus-visible:border-panel-accent disabled:opacity-50"><img src="{{ $img->thumb_url }}" class="size-full object-cover" alt="" loading="lazy"></button></li>
            @endforeach
        </ul>
    @endif
</div>
