{{-- Rich preview per type. Every text is escaped; HTML only through RichText (allowlist, internal links only); no external resource is loaded. --}}
@php
    $type = $s->type->value;
    $locales = \App\Support\Marketing\StoreText::locales();
@endphp
<div data-preview="{{ $type }}">
@switch($type)
    @case('blog')
        <div class="grid gap-4 md:grid-cols-2">
            @foreach ($locales as $l)
                @if (! empty($p['title'][$l]) || ! empty($p['content'][$l]))
                    <article class="rounded-lg border border-panel-border p-4" dir="{{ $l === 'ar' ? 'rtl' : 'ltr' }}" lang="{{ $l }}" data-article="{{ $l }}">
                        <h2 class="text-lg font-bold text-panel-text">{{ $p['title'][$l] ?? '' }}</h2>
                        @if (! empty($p['excerpt'][$l]))<p class="mt-1 text-sm text-panel-text-muted">{{ $p['excerpt'][$l] }}</p>@endif
                        <div class="mt-3 space-y-2 text-sm leading-7 text-panel-text [&_a]:text-panel-accent-text [&_a]:underline [&_h2]:font-bold [&_h3]:font-semibold [&_li]:ms-5 [&_ul]:list-disc">{!! \App\Support\Marketing\RichText::render($p['content'][$l] ?? '') !!}</div>
                    </article>
                @endif
            @endforeach
        </div>
        <div class="mt-3 grid gap-3 text-sm md:grid-cols-3">
            @if (! empty($p['outline']))<div><b>{{ $t('blog.outline') }}</b><ol class="ms-5 list-decimal">@foreach ($p['outline'] as $o)<li>{{ $o }}</li>@endforeach</ol></div>@endif
            @if (! empty($p['keywords']))<div><b>{{ $t('blog.keywords') }}</b><p>{{ implode('، ', $p['keywords']) }}</p></div>@endif
            @if (! empty($p['internal_links']))<div><b>{{ $t('blog.links') }}</b><ul>@foreach ($p['internal_links'] as $lnk)<li><code dir="ltr">{{ $lnk['url'] }}</code> {{ $lnk['anchor'] ?? '' }}</li>@endforeach</ul></div>@endif
        </div>
        @break
    @case('seasonal_theme')
        <div class="grid gap-4 lg:grid-cols-2">
            <div>
                <p class="mb-2 text-sm font-semibold text-panel-text">{{ $t('themes.swatches') }}</p>
                <div class="grid grid-cols-4 gap-2 sm:grid-cols-6" data-swatches>
                    @foreach ($palette as $k => $hex)
                        <div class="text-center text-[10px] {{ isset($p['tokens'][$k]) ? 'font-bold' : 'opacity-70' }}">
                            <div class="h-8 rounded border border-panel-border" style="background: {{ $hex }}"></div>
                            <span dir="ltr" class="block truncate">{{ str_replace('color-', '', $k) }}</span>
                        </div>
                    @endforeach
                </div>
                <div class="mt-3 flex flex-wrap items-center gap-2 rounded-lg p-3" style="background: {{ $palette['color-slate-50'] ?? '#fff' }}">
                    <span class="rounded-lg px-4 py-2 text-sm font-semibold text-white" style="background: {{ $palette['color-brand-600'] ?? '#000' }}">{{ $t('btn.apply') }}</span>
                    <span class="rounded-full px-2 py-0.5 text-xs" style="background: {{ $palette['color-brand-50'] ?? '#eee' }}; color: {{ $palette['color-brand-700'] ?? '#000' }}">badge</span>
                    <span class="text-sm" style="color: {{ $palette['color-slate-800'] ?? '#000' }}">Aa نص</span>
                    <span class="rounded px-2 py-1 text-xs text-white" style="background: {{ $palette['color-brand-800'] ?? '#000' }}">promo</span>
                </div>
                @foreach (['design_direction', 'decorations', 'typography', 'header_footer', 'product_cards', 'slider'] as $k)
                    @if (! empty($p[$k]))<p class="mt-2 text-sm"><b>{{ $t('fields.'.$k) }}:</b> {{ $p[$k] }}</p>@endif
                @endforeach
            </div>
            <div>
                <p class="mb-2 text-sm font-semibold text-panel-text">{{ $t('themes.contrast') }}</p>
                <x-ui.table data-contrast-wrap>
                    <thead><tr><th>{{ $t('themes.pair') }}</th><th>{{ $t('themes.ratio') }}</th><th>{{ $t('themes.min') }}</th><th></th></tr></thead>
                    <tbody data-contrast>
                    @foreach ($contrast as $c)
                        <tr data-pair="{{ $c['pair'] }}" data-ok="{{ $c['ok'] ? 1 : 0 }}">
                            <td data-label=""><span class="me-1 inline-block rounded px-1.5 text-xs" style="background: {{ $c['background'] }}; color: {{ $c['foreground'] }}">Aa</span>{{ $t('contrast_pairs.'.$c['pair']) }}</td>
                            <td data-label="{{ $t('themes.ratio') }}">{{ $c['ratio'] }}</td><td data-label="{{ $t('themes.min') }}">{{ $c['min'] }}</td>
                            <td data-label=""><x-ui.badge :tone="$c['ok'] ? 'success' : 'danger'" size="sm">{{ $c['ok'] ? $t('themes.ok') : $t('themes.low') }}</x-ui.badge></td>
                        </tr>
                    @endforeach
                    </tbody>
                </x-ui.table>
            </div>
        </div>
        @break
    @case('seo')
        <div class="grid gap-3 md:grid-cols-2">
            @foreach ($locales as $l)
                @if (! empty($p['meta_title'][$l]) || ! empty($p['meta_description'][$l]))
                    <div class="rounded-lg border border-panel-border p-3" dir="{{ $l === 'ar' ? 'rtl' : 'ltr' }}" data-serp="{{ $l }}">
                        <p class="truncate text-xs text-panel-success-fg" dir="ltr">{{ url('/'.$l) }}/… {{ $p['slug'] ?? '' }}</p>
                        <p class="text-base text-panel-info-fg">{{ $p['meta_title'][$l] ?? '—' }}</p>
                        <p class="text-sm text-panel-text-muted">{{ $p['meta_description'][$l] ?? '—' }}</p>
                    </div>
                @endif
            @endforeach
        </div>
        @if (! empty($p['notes']))
            <dl class="mt-3 grid gap-2 text-sm md:grid-cols-2">
                @foreach ($p['notes'] as $k => $v)
                    <div><dt class="font-semibold text-panel-text-muted">{{ $t('fields.'.$k) }}</dt><dd>@include('marketer.suggestions._value', ['value' => $v])</dd></div>
                @endforeach
            </dl>
        @endif
        @break
    @case('slider')
        <div class="rounded-xl bg-gradient-to-l from-panel-accent-deep to-panel-accent p-6 text-white" data-banner>
            <p class="text-lg font-bold">{{ $loc($p['title'] ?? null) ?: '—' }}</p>
            <p class="mt-1 text-xs opacity-80" dir="ltr">{{ $p['link_url'] ?? '' }}</p>
            @if (! empty($p['design_notes']))<p class="mt-2 text-sm opacity-90">{{ $p['design_notes'] }}</p>@endif
        </div>
        @break
    @case('product')
        <div class="rounded-lg border border-panel-border p-3">
            <p class="font-semibold">{{ $loc($p['name'] ?? null) ?: ($target?->name ?? '') }}</p>
            @if (! empty($p['description']))<div class="mt-2 text-sm text-panel-text">{!! \App\Support\Marketing\RichText::render($loc($p['description'])) !!}</div>@endif
        </div>
        @break
    @case('social_content')
        @php
            // only files at the store's own media address are loaded in the page (this preview loads no external resource): any other URL is a link
            $own = rtrim((string) config('filesystems.disks.media.url'), '/').'/';
            $media = array_values(array_filter((array) ($p['media'] ?? []), 'is_string'));
            $isOwn = fn (string $u): bool => str_starts_with($u, $own) && ! preg_match('~\.\.|%2e|\\\\~i', $u);
            // a post's files are removed some days after it is published (social:prune-media): those have nothing to show (rescue: nor has an address the disk refuses)
            $shown = array_values(array_filter($media, fn (string $u): bool => $isOwn($u) && rescue(fn () => \Illuminate\Support\Facades\Storage::disk('media')->fileExists(rawurldecode((string) strtok(substr($u, strlen($own)), '?#'))), false, false)));
        @endphp
        <div class="max-w-md rounded-xl border border-panel-border p-3" data-social>
            <p class="text-xs text-panel-text-muted">{{ $p['platform'] ?? '' }} · {{ $p['format'] ?? '' }}</p>
            @if ($media)
                <div class="mt-2 grid grid-cols-3 gap-2" data-social-media>
                    @foreach ($media as $u)
                        @php $n = array_search($u, $shown, true); @endphp
                        @if ($n === false && $isOwn($u))
                            <span class="flex aspect-square items-center justify-center rounded-lg border border-dashed border-panel-border p-2 text-center text-xs text-panel-text-muted">{{ __('marketing.social.media_removed') }}</span>
                        @elseif ($n === false)
                            <a href="{{ $u }}" target="_blank" rel="noopener noreferrer" title="{{ __('marketing.social.media_external') }}" class="flex aspect-square items-center justify-center rounded-lg border border-dashed border-panel-border text-panel-text-muted hover:text-panel-accent-text"><x-ui.icon name="external" /><span class="sr-only">{{ __('marketing.social.media_external') }}</span></a>
                        @else
                            <button type="button" data-modal-open="media-viewer" data-media-open="{{ $n }}" aria-label="{{ __('marketing.social.media_open', ['n' => $n + 1, 'total' => count($shown)]) }}" class="relative aspect-square cursor-zoom-in overflow-hidden rounded-lg border border-panel-border bg-panel-surface-sunken">
                                @if (\App\Services\Social\SocialPublisher::isVideo($u))
                                    <video src="{{ $u }}#t=0.1" preload="metadata" muted playsinline class="size-full object-cover"></video>
                                    <span class="absolute inset-0 flex items-center justify-center bg-black/25 text-white"><x-ui.icon name="play" class="size-8" /></span>
                                @else
                                    <img src="{{ $u }}" alt="" loading="lazy" class="size-full object-cover">
                                @endif
                            </button>
                        @endif
                    @endforeach
                </div>
            @endif
            <p class="mt-1 whitespace-pre-line text-sm">{{ $loc($p['caption'] ?? null) }}</p>
            <p class="mt-1 text-sm text-panel-accent-text">{{ implode(' ', $p['hashtags'] ?? []) }}</p>
            {{-- one link per file that is still there, to save the pictures of a post that is uploaded by hand --}}
            @if ($files = array_filter($media, fn (string $u): bool => ! $isOwn($u) || in_array($u, $shown, true)))
                <p class="mt-2 flex flex-wrap items-center gap-3 text-sm">{{ __('ui.sections.media') }}:
                    {{-- numbered, so the saved files of a carousel sort in posting order --}}
                    @foreach ($files as $i => $url)<x-ui.link :href="$url" external :download="sprintf('%02d-%s', $i + 1, basename($url))">{{ $i + 1 }}</x-ui.link>@endforeach
                </p>
            @endif
        </div>
        @if ($shown)
            @include('marketer.suggestions._media_viewer', ['media' => $shown])
        @endif
        @break
    @case('purchase_order')
        @php
            $lines = $handler->describe($p);
            $names = collect($lines)->mapWithKeys(fn ($l) => [$l['product_id'].'-'.$l['variant_id'] => $l['name']]);
        @endphp
        <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3" data-captures>
            @foreach ($p['captures'] ?? [] as $n => $c)
                <figure class="rounded-lg border border-panel-border p-2 text-sm" data-capture="{{ $c['id'] }}">
                    @if (isset($c['image']['sha256']))
                        <a href="{{ route('marketer.suggestions.image', $c['image']['sha256']) }}" target="_blank" rel="noopener"><img src="{{ route('marketer.suggestions.image', $c['image']['sha256']) }}" alt="{{ $t('purchase.photo') }} {{ $n + 1 }}" class="aspect-[4/3] w-full rounded object-cover" loading="lazy"></a>
                    @else
                        <div class="flex aspect-[4/3] w-full items-center justify-center gap-2 rounded border border-dashed border-panel-border text-panel-text-subtle"><x-ui.icon name="camera" /> {{ $t('purchase.no_photo') }}</div>
                    @endif
                    <figcaption class="mt-2 space-y-1">
                        <div class="flex items-center justify-between gap-2"><b>{{ $t('purchase.photo') }} {{ $n + 1 }}</b><span class="text-xs text-panel-text-muted" dir="ltr">{{ $c['at'] ?? '' }}</span></div>
                        @forelse ($c['items'] ?? [] as $i)
                            <div class="flex justify-between gap-2"><span class="min-w-0 truncate">{{ $names[$i['product_id'].'-'.$i['variant_id']] ?? '#'.$i['product_id'] }}</span><b dir="ltr">× {{ $i['quantity'] }}</b></div>
                        @empty
                            <x-ui.badge tone="warning" size="sm">{{ $t('purchase.uncounted') }}</x-ui.badge>
                        @endforelse
                        @if (! empty($c['note']))<p class="text-xs text-panel-text-muted">{{ $c['note'] }}</p>@endif
                    </figcaption>
                </figure>
            @endforeach
        </div>
        @if ($lines)
            <p class="mb-1 mt-4 text-sm font-semibold text-panel-text">{{ $t('purchase.lines') }}</p>
            <x-ui.table data-po-lines>
                <thead><tr><th>{{ $t('purchase.item') }}</th><th>{{ $t('purchase.quantity') }}</th><th>{{ $t('purchase.unit_cost') }}</th><th>{{ $t('purchase.total') }}</th></tr></thead>
                <tbody>
                @foreach ($lines as $l)
                    <tr><td data-label="">{{ $l['name'] }} @if ($l['sku'])<span class="text-xs text-panel-text-subtle" dir="ltr">{{ $l['sku'] }}</span>@endif</td><td data-label="{{ $t('purchase.quantity') }}">{{ $l['quantity'] }}</td>
                        <td data-label="{{ $t('purchase.unit_cost') }}">{{ number_format((float) $l['unit_cost'], 2) }}</td><td data-label="{{ $t('purchase.total') }}">{{ number_format($l['quantity'] * (float) $l['unit_cost'], 2) }}</td></tr>
                @endforeach
                </tbody>
                <tfoot class="border-t border-panel-border font-semibold"><tr><td>{{ $t('purchase.total') }}</td><td>{{ array_sum(array_column($lines, 'quantity')) }}</td><td></td><td>{{ number_format(collect($lines)->sum(fn ($l) => $l['quantity'] * (float) $l['unit_cost']), 2) }}</td></tr></tfoot>
            </x-ui.table>
        @endif
        @break
    @default
        @include('marketer.suggestions._value', ['value' => $p])
@endswitch
</div>
