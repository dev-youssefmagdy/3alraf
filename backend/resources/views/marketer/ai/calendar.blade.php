{{-- AI department → Content calendar: the next 60 days grouped by day (occasions, social posts, offers starting / ending, calendar notes). Read-only. --}}
@php
    $t = fn ($k, $r = []) => __('ai_department.'.$k, $r);
    $loc = app()->getLocale();
    $tone = ['occasion' => 'warning', 'social_post' => 'info', 'note' => 'neutral'];
@endphp
<x-layouts.marketer :title="$t('calendar_title')">
    <x-slot:header><x-ui.page-header :title="$t('calendar_title')" :subtitle="$t('calendar_hint')" /></x-slot:header>
    @if ($days->isEmpty())
        <x-ui.card><x-ui.empty-state :title="$t('calendar_empty')" :message="$t('calendar_empty_hint')" /></x-ui.card>
    @else
        <div class="space-y-3">
            @foreach ($days as $date => $items)
                <x-ui.card data-ai-day="{{ $date }}">
                    <h2 class="font-semibold text-panel-text">{{ \Illuminate\Support\Carbon::parse($date)->translatedFormat('l j F Y') }}</h2>
                    <ul class="mt-2 space-y-2">
                        @foreach ($items as $i)
                            <li class="flex flex-wrap items-center gap-2 text-sm">
                                <x-ui.badge size="sm" :tone="$tone[$i['type']] ?? 'success'">{{ $t('cal.'.$i['type']) }}</x-ui.badge>
                                @if ($i['type'] === 'social_post')
                                    <a href="{{ route('marketer.suggestions.show', $i['ref']) }}" class="font-semibold text-panel-accent-text hover:underline" dir="auto">{{ $i['title'] }}</a>
                                @else
                                    <span class="font-semibold text-panel-text" dir="auto">{{ is_array($i['title']) ? ($i['title'][$loc] ?? reset($i['title'])) : $i['title'] }}</span>
                                @endif
                                @if ($i['platform'])<span class="text-xs text-panel-text-muted">{{ ucfirst($i['platform']) }}</span>@endif
                                @if ($i['status'])<span class="text-xs text-panel-text-muted">· {{ $i['status'] }}</span>@endif
                            </li>
                        @endforeach
                    </ul>
                </x-ui.card>
            @endforeach
        </div>
    @endif
</x-layouts.marketer>
