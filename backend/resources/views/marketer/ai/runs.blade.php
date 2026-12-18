{{-- AI department → Activity: the run history of the agents Claude works as (request, status, tools, error). Read-only. --}}
@php
    $t = fn ($k, $r = []) => __('ai_department.'.$k, $r);
    $tone = ['succeeded' => 'success', 'failed' => 'danger', 'started' => 'info'];
@endphp
<x-layouts.marketer :title="$t('runs_title')">
    <x-slot:header><x-ui.page-header :title="$t('runs_title')" :subtitle="$t('runs_hint')" :count="$runs->total()" /></x-slot:header>
    <x-ui.card flush>
        @if ($runs->isEmpty())
            <x-ui.empty-state :title="$t('runs_empty')" :message="$t('runs_empty_hint')" />
        @else
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead class="bg-panel-surface-sunken text-start text-xs text-panel-text-muted">
                        <tr>
                            @foreach (['agent', 'request', 'status', 'tools', 'started'] as $c)<th class="px-4 py-2.5 text-start">{{ $t('col.'.$c) }}</th>@endforeach
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-panel-border">
                        @foreach ($runs as $run)
                            <tr data-ai-run="{{ $run->id }}">
                                <td class="whitespace-nowrap px-4 py-3"><a href="{{ route('marketer.ai.runs', ['agent' => $run->agent]) }}" class="font-semibold text-panel-accent-text hover:underline">{{ $t('agent.'.$run->agent) }}</a></td>
                                <td class="max-w-xl px-4 py-3">
                                    <p class="font-semibold text-panel-text" dir="auto">{{ $run->request }}</p>
                                    @if ($run->summary)<p class="mt-1 whitespace-pre-line text-xs text-panel-text-muted" dir="auto">{{ \Illuminate\Support\Str::limit($run->summary, 600) }}</p>@endif
                                    @if ($run->error)<p class="mt-1 text-xs text-panel-danger-fg" dir="auto">{{ $run->error }}</p>@endif
                                </td>
                                <td class="px-4 py-3"><x-ui.badge :tone="$tone[$run->status] ?? 'neutral'" dot>{{ $t('status.'.$run->status) }}</x-ui.badge></td>
                                <td class="max-w-xs px-4 py-3 text-xs text-panel-text-muted" dir="ltr">{{ implode(', ', $run->tools ?? []) }}</td>
                                <td class="whitespace-nowrap px-4 py-3 text-xs text-panel-text-muted">{{ $run->created_at->format('Y-m-d H:i') }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <div class="px-4 py-3">{{ $runs->links() }}</div>
        @endif
    </x-ui.card>
</x-layouts.marketer>
