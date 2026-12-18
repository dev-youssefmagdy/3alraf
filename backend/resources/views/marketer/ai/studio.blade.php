{{-- AI department → Creative studio: the worker on the owner's computer (ComfyUI / FFmpeg) and the creative jobs with their finished files. --}}
@php
    $t = fn ($k, $r = []) => __('ai_department.studio.'.$k, $r);
    $tone = ['queued' => 'neutral', 'running' => 'info', 'succeeded' => 'success', 'failed' => 'danger', 'cancelled' => 'neutral'];
    $comfy = (array) data_get($worker, 'comfyui', []);
    $ffmpeg = (array) data_get($worker, 'ffmpeg', []);
@endphp
<x-layouts.marketer :title="$t('title')">
    <x-slot:header><x-ui.page-header :title="$t('title')" :subtitle="$t('hint')" /></x-slot:header>
    <div class="space-y-4">
        <x-ui.card data-ai-worker>
            <div class="flex flex-wrap items-center gap-2">
                <h2 class="font-semibold text-panel-text">{{ $t('worker') }}</h2>
                @if ($worker)
                    <x-ui.badge size="sm" :tone="$worker['online'] ? 'success' : 'warning'">{{ $worker['online'] ? $t('online') : $t('offline') }}</x-ui.badge>
                    <span class="text-xs text-panel-text-muted" dir="auto">{{ $worker['worker'] ?? '' }} · {{ $t('seen', ['time' => \Illuminate\Support\Carbon::parse($worker['seen_at'])->diffForHumans()]) }}</span>
                @endif
            </div>
            @if (! $worker)
                <p class="mt-2 text-sm text-panel-text-muted">{{ $t('never') }}</p>
            @else
                <dl class="mt-3 grid gap-x-6 gap-y-2 text-sm sm:grid-cols-3">
                    <div><dt class="font-semibold text-panel-text">{{ $t('comfyui') }}</dt>
                        <dd class="text-panel-text-muted">
                            @if (! empty($comfy['online'])){{ $comfy['version'] ?? '' }} @isset($comfy['vram_total_mb'])· {{ $t('vram', ['free' => $comfy['vram_free_mb'] ?? '?', 'total' => $comfy['vram_total_mb']]) }}@endisset
                            @else{{ $t('not_running') }}@endif
                        </dd></div>
                    <div><dt class="font-semibold text-panel-text">{{ $t('workflows') }}</dt>
                        <dd class="text-panel-text-muted" dir="ltr">{{ implode(', ', array_column((array) ($comfy['workflows'] ?? []), 'name')) ?: $t('none') }}</dd></div>
                    <div><dt class="font-semibold text-panel-text">{{ $t('ffmpeg') }}</dt>
                        <dd class="text-panel-text-muted">{{ ! empty($ffmpeg['available']) ? ($ffmpeg['version'] ?? '') : $t('not_running') }}</dd></div>
                </dl>
            @endif
        </x-ui.card>

        @if ($jobs->isEmpty())
            <x-ui.card><x-ui.empty-state :title="$t('empty')" :message="$t('empty_hint')" /></x-ui.card>
        @else
            <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
                @foreach ($jobs as $job)
                    @php($file = data_get($job->result, 'files.0'))
                    <x-ui.card flush data-ai-job="{{ $job->id }}">
                        <div class="flex aspect-square items-center justify-center overflow-hidden rounded-t-xl bg-panel-surface-sunken">
                            @if ($file && str_starts_with((string) ($file['mime'] ?? ''), 'video/'))
                                <video src="{{ $file['url'] }}" controls preload="metadata" class="h-full w-full object-contain"></video>
                            @elseif ($file)
                                <img src="{{ $file['url'] }}" alt="{{ $job->title }}" loading="lazy" class="h-full w-full object-contain">
                            @else
                                <x-ui.badge :tone="$tone[$job->status] ?? 'neutral'">{{ $t('status.'.$job->status) }}</x-ui.badge>
                            @endif
                        </div>
                        <div class="space-y-2 p-4 text-sm">
                            <div class="flex flex-wrap items-center gap-2">
                                <x-ui.badge size="sm" :tone="$tone[$job->status] ?? 'neutral'">{{ $t('status.'.$job->status) }}</x-ui.badge>
                                <span class="text-xs text-panel-text-muted">{{ $t('kind.'.$job->kind) }} · {{ ['comfyui' => 'ComfyUI', 'ffmpeg' => 'FFmpeg', 'upload' => $t('uploaded')][$job->engine] ?? $job->engine }} · {{ $job->created_at->diffForHumans() }}</span>
                            </div>
                            <p class="font-semibold text-panel-text" dir="auto">{{ $job->title }}</p>
                            @if ($job->error)<p class="text-xs text-panel-danger-fg" dir="auto">{{ $job->error }}</p>@endif
                            @if (data_get($job->input, 'prompt'))<p class="line-clamp-3 text-xs text-panel-text-muted" dir="auto">{{ $job->input['prompt'] }}</p>@endif
                            <div class="flex flex-wrap gap-2">
                                @foreach ((array) data_get($job->result, 'files', []) as $i => $f)
                                    <x-ui.button size="sm" variant="secondary" :href="$f['url']" target="_blank" rel="noopener">{{ $t('open') }}@if ($i) {{ $i + 1 }}@endif</x-ui.button>
                                @endforeach
                                @if ($job->status === 'queued')
                                    @can('ai_agents.manage')
                                        <x-ui.button size="sm" variant="secondary" data-post-action="{{ route('marketer.ai.studio.cancel', $job->id) }}">{{ $t('cancel') }}</x-ui.button>
                                    @endcan
                                @endif
                            </div>
                        </div>
                    </x-ui.card>
                @endforeach
            </div>
            <div>{{ $jobs->links() }}</div>
        @endif
    </div>
</x-layouts.marketer>
