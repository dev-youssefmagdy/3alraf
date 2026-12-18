{{-- AI department → Business memory: notes Claude reads between conversations, filtered by kind; add a note; archive (hide) a note. --}}
@php
    $t = fn ($k, $r = []) => __('ai_department.'.$k, $r);
    $kinds = collect(config('ai_department.memory_kinds'))->mapWithKeys(fn ($k) => [$k => $t('kind.'.$k)])->all();
    $chip = fn (bool $on) => 'rounded-full px-3.5 py-1.5 text-sm font-semibold '.($on ? 'bg-panel-accent-soft text-panel-accent-text' : 'border border-panel-border bg-panel-surface text-panel-text-muted hover:text-panel-text');
@endphp
<x-layouts.marketer :title="$t('memory_title')">
    <x-slot:header><x-ui.page-header :title="$t('memory_title')" :subtitle="$t('memory_hint')" :count="$items->total()" /></x-slot:header>
    <div class="space-y-4">
        <nav class="flex flex-wrap gap-2">
            <a href="{{ route('marketer.ai.memory') }}" class="{{ $chip($kind === null) }}">{{ $t('all') }}</a>
            @foreach ($kinds as $k => $label)
                <a href="{{ route('marketer.ai.memory', ['kind' => $k]) }}" class="{{ $chip($kind === $k) }}">{{ $label }}</a>
            @endforeach
        </nav>

        @can('ai_memory.manage')
            <form data-ajax-form action="{{ route('marketer.ai.memory.store') }}" method="POST" novalidate>
                @csrf
                <x-ui.form-section :title="$t('add_note')" :description="$t('add_note_hint')">
                    <x-ui.select name="kind" :label="$t('kind_label')" :value="$kind ?? 'owner_preference'" :options="$kinds" required />
                    <x-ui.input name="occurred_on" type="date" dir="ltr" :label="$t('date')" :value="now()->toDateString()" />
                    <div data-span-all><x-ui.input name="title" dir="auto" :label="$t('title')" required /></div>
                    <div data-span-all><x-ui.textarea name="body" rows="4" dir="auto" :label="$t('body')" required /></div>
                    <div data-span-all><x-ui.button type="submit">{{ $t('save') }}</x-ui.button></div>
                </x-ui.form-section>
            </form>
        @endcan

        @if ($items->isEmpty())
            <x-ui.card><x-ui.empty-state :title="$t('memory_empty')" :message="$t('memory_empty_hint')" /></x-ui.card>
        @else
            @foreach ($items as $m)
                <x-ui.card data-ai-memory="{{ $m->id }}">
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <div class="min-w-0">
                            <x-ui.badge :tone="$m->source === 'mcp' ? 'info' : 'neutral'">{{ $t('kind.'.$m->kind) }}</x-ui.badge>
                            <h2 class="mt-2 font-semibold text-panel-text" dir="auto">{{ $m->title }}</h2>
                        </div>
                        <div class="flex shrink-0 items-center gap-3 text-xs text-panel-text-muted">
                            <span>{{ $m->occurred_on->format('Y-m-d') }} · {{ $t('source.'.$m->source) }}</span>
                            @can('ai_memory.manage')
                                <x-ui.button size="sm" variant="secondary" data-post-action="{{ route('marketer.ai.memory.archive', $m->id) }}" data-confirm="{{ $t('archive_confirm') }}">{{ $t('archive') }}</x-ui.button>
                            @endcan
                        </div>
                    </div>
                    <p class="mt-2 whitespace-pre-line text-sm text-panel-text-muted" dir="auto">{{ \Illuminate\Support\Str::limit($m->body, 1200) }}</p>
                    @foreach ((array) data_get($m->data, 'sources', []) as $src)
                        @if (is_string($src) && preg_match('#^https?://#i', $src))
                            <x-ui.link :href="$src" external class="mt-1 block truncate text-xs">{{ $src }}</x-ui.link>
                        @endif
                    @endforeach
                </x-ui.card>
            @endforeach
            <div>{{ $items->links() }}</div>
        @endif
    </div>
</x-layouts.marketer>
