{{-- AI department → Overview: alerts, four headline numbers, what waits for approval, latest agent runs, the next 7 days. Read-only. --}}
@php
    $t = fn ($k, $r = []) => __('ai_department.overview.'.$k, $r);
    $d = fn ($k, $r = []) => __('ai_department.'.$k, $r);
    $loc = app()->getLocale();
    $runTone = ['started' => 'info', 'succeeded' => 'success', 'failed' => 'danger'];
@endphp
<x-layouts.marketer :title="$t('title')">
    <x-slot:header><x-ui.page-header :title="$t('title')" :subtitle="$t('hint')" /></x-slot:header>
    <div class="space-y-4">
        <div class="space-y-2" data-ai-alerts>
            @forelse ($o['alerts'] as $alert)
                <x-ui.alert :tone="$alert['level']" data-ai-alert="{{ $alert['code'] }}">{{ $t('alert.'.$alert['code'], ['count' => $alert['count']]) }}</x-ui.alert>
            @empty
                <x-ui.alert tone="success">{{ $t('all_good') }}</x-ui.alert>
            @endforelse
        </div>

        <div class="grid grid-cols-2 gap-4 xl:grid-cols-4">
            <x-ui.stat-card :label="$t('awaiting')" :value="number_format($o['approvals']['awaiting'])" tone="sun" :href="route('marketer.suggestions.index')" data-kpi="awaiting" />
            <x-ui.stat-card :label="$t('runs_today')" :value="number_format($o['agents']['runs_today'])" tone="panel" :href="route('marketer.ai.runs')"
                :hint="$t('agents_active', ['active' => $o['agents']['active'], 'total' => $o['agents']['total']]).' · '.$t('runs_week', ['n' => $o['agents']['runs_7d']])" />
            <x-ui.stat-card :label="$t('creative_queue')" :value="number_format($o['creative']['queued'] + $o['creative']['running'])" tone="violet" :href="route('marketer.ai.studio')"
                :hint="$t('creative_done', ['n' => $o['creative']['done_7d']])" />
            <x-ui.stat-card :label="$t('published')" :value="$o['social'] ? number_format($o['social']['published']) : '—'" tone="mint"
                :hint="$o['social'] ? $t('scheduled', ['n' => $o['social']['scheduled']]) : $t('not_installed')" />
        </div>

        <div class="grid gap-4 lg:grid-cols-2">
            <x-ui.card>
                <div class="flex items-center justify-between gap-2">
                    <h2 class="font-semibold text-panel-text">{{ $t('waiting_title') }}</h2>
                    <x-ui.button size="sm" variant="secondary" :href="route('marketer.suggestions.index')">{{ $t('review_all') }}</x-ui.button>
                </div>
                <ul class="mt-3 divide-y divide-panel-border text-sm">
                    @forelse ($waiting as $s)
                        <li class="flex flex-wrap items-center gap-2 py-2">
                            <x-ui.badge size="sm" tone="neutral">{{ $s->type->label() }}</x-ui.badge>
                            <a href="{{ route('marketer.suggestions.show', $s->id) }}" class="min-w-0 flex-1 truncate font-semibold text-panel-accent-text hover:underline" dir="auto">{{ $s->title }}</a>
                            <span class="text-xs text-panel-text-muted">{{ $s->created_at->diffForHumans() }}</span>
                        </li>
                    @empty
                        <li class="py-2 text-panel-text-muted">{{ $t('waiting_empty') }}</li>
                    @endforelse
                </ul>
            </x-ui.card>

            <x-ui.card>
                <div class="flex items-center justify-between gap-2">
                    <h2 class="font-semibold text-panel-text">{{ $t('runs_title') }}</h2>
                    <x-ui.button size="sm" variant="secondary" :href="route('marketer.ai.runs')">{{ $t('all_runs') }}</x-ui.button>
                </div>
                <ul class="mt-3 divide-y divide-panel-border text-sm">
                    @forelse ($runs as $run)
                        <li class="flex flex-wrap items-center gap-2 py-2">
                            <x-ui.badge size="sm" :tone="$runTone[$run->status] ?? 'neutral'" dot>{{ $d('status.'.$run->status) }}</x-ui.badge>
                            <span class="font-semibold text-panel-text">{{ $d('agent.'.$run->agent) }}</span>
                            <span class="min-w-0 flex-1 truncate text-panel-text-muted" dir="auto">{{ $run->request }}</span>
                            <span class="text-xs text-panel-text-muted">{{ $run->created_at->diffForHumans() }}</span>
                        </li>
                    @empty
                        <li class="py-2 text-panel-text-muted">{{ $t('runs_empty') }}</li>
                    @endforelse
                </ul>
            </x-ui.card>

            <x-ui.card>
                <div class="flex items-center justify-between gap-2">
                    <h2 class="font-semibold text-panel-text">{{ $t('week_title') }}</h2>
                    @can('ai_memory.view')<x-ui.button size="sm" variant="secondary" :href="route('marketer.ai.calendar')">{{ $t('calendar') }}</x-ui.button>@endcan
                </div>
                <ul class="mt-3 divide-y divide-panel-border text-sm">
                    @forelse ($o['calendar_next_7_days'] as $i)
                        <li class="flex flex-wrap items-center gap-2 py-2">
                            <span class="whitespace-nowrap text-xs text-panel-text-muted" dir="ltr">{{ $i['date'] }}</span>
                            <x-ui.badge size="sm" tone="neutral">{{ $d('cal.'.$i['type']) }}</x-ui.badge>
                            <span class="min-w-0 flex-1 truncate font-semibold text-panel-text" dir="auto">{{ is_array($i['title']) ? ($i['title'][$loc] ?? reset($i['title'])) : $i['title'] }}</span>
                        </li>
                    @empty
                        <li class="py-2 text-panel-text-muted">{{ $t('week_empty') }}</li>
                    @endforelse
                </ul>
            </x-ui.card>

            @if ($o['memory']['latest_market_report'])
                <x-ui.card>
                    <h2 class="font-semibold text-panel-text">{{ $t('report') }}</h2>
                    <p class="mt-2 text-sm"><a href="{{ route('marketer.ai.memory', ['kind' => 'market_report']) }}" class="font-semibold text-panel-accent-text hover:underline" dir="auto">{{ $o['memory']['latest_market_report']['title'] }}</a></p>
                    <p class="text-xs text-panel-text-muted" dir="ltr">{{ \Illuminate\Support\Carbon::parse($o['memory']['latest_market_report']['occurred_on'])->toDateString() }}</p>
                </x-ui.card>
            @endif
        </div>
    </div>
</x-layouts.marketer>
