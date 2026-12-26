@php
    $s = fn ($k, $r = []) => __('marketing.social.'.$k, $r);
    $tone = ['published' => 'success', 'failed' => 'danger', 'publishing' => 'info', 'scheduled' => 'accent', 'queued' => 'warning'];
    $byHand = fn ($p) => in_array($p->platform, $manual, true) && in_array($p->status, ['queued', 'failed'], true);
@endphp
<x-layouts.marketer :title="$s('posts_title')">
    <x-slot:header><x-ui.page-header :title="$s('posts_title')" :subtitle="$s('posts_hint')" :count="$posts->total()" /></x-slot:header>
    <form method="GET" class="mb-4 flex flex-wrap items-end gap-3">
        <x-ui.select name="platform" :label="$s('col.platform')" :value="$platform" :options="['' => __('marketing.suggestions.filters.all')] + collect(config('social.platforms'))->mapWithKeys(fn ($p) => [$p => ucfirst($p)])->all()" />
        <x-ui.select name="status" :label="$s('col.status')" :value="$status" :options="['' => __('marketing.suggestions.filters.all')] + (array) $s('post_status')" />
        <x-ui.button type="submit">{{ __('marketing.suggestions.filters.apply') }}</x-ui.button>
    </form>
    @if (in_array($platform, $manual, true))<x-ui.alert tone="info" class="mb-4">{{ $s('upload_how') }}</x-ui.alert>@endif
    <x-ui.card flush>
        @if ($posts->isEmpty())
            <x-ui.empty-state :title="$s('posts_empty')" :message="$s('posts_empty_hint')" />
        @else
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead class="bg-panel-surface-sunken text-start text-xs text-panel-text-muted">
                        <tr><th class="px-4 py-2.5 text-start">{{ $s('col.platform') }}</th><th class="px-4 py-2.5 text-start">{{ $s('col.post') }}</th><th class="px-4 py-2.5 text-start">{{ $s('col.status') }}</th><th class="px-4 py-2.5 text-start">{{ $s('col.time') }}</th><th class="px-4 py-2.5"></th></tr>
                    </thead>
                    <tbody class="divide-y divide-panel-border">
                        @foreach ($posts as $p)
                            <tr data-social-post="{{ $p->id }}">
                                <td class="px-4 py-3"><div class="flex items-center gap-2">@include('marketer.social._icon', ['platform' => $p->platform, 'size' => 'size-7'])<span class="font-semibold">{{ ucfirst($p->platform) }}</span></div></td>
                                <td class="max-w-md px-4 py-3">
                                    <a href="{{ route('marketer.suggestions.show', $p->suggestion_id) }}" class="font-semibold text-panel-accent-text hover:underline" dir="auto">{{ $p->suggestion?->title ?? '#'.$p->suggestion_id }}</a>
                                    @if ($p->error)<p class="mt-1 text-xs text-panel-danger-fg" dir="auto">{{ \Illuminate\Support\Str::limit($p->error, 240) }}</p>@endif
                                </td>
                                <td class="px-4 py-3"><x-ui.badge :tone="$tone[$p->status] ?? 'neutral'" dot>{{ $s($p->status === 'queued' && $byHand($p) ? 'for_upload' : 'post_status.'.$p->status) }}</x-ui.badge></td>
                                <td class="whitespace-nowrap px-4 py-3 text-xs text-panel-text-muted">{{ ($p->published_at ?? $p->scheduled_at ?? $p->created_at)?->format('Y-m-d H:i') }}</td>
                                <td class="whitespace-nowrap px-4 py-3 text-end">
                                    @if ($p->permalink)<x-ui.link :href="$p->permalink" external>{{ $s('open_post') }}</x-ui.link>@endif
                                    @can('social.publish')
                                        @if ($byHand($p))<x-ui.button size="sm" variant="secondary" data-post-action="{{ route('marketer.social.posts.uploaded', $p->id) }}">{{ $s('uploaded') }}</x-ui.button>@endif
                                        @if ($p->status === 'failed')<x-ui.button size="sm" variant="secondary" data-post-action="{{ route('marketer.social.posts.retry', $p->id) }}">{{ $s('retry') }}</x-ui.button>@endif
                                    @endcan
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <div class="px-4 py-3">{{ $posts->links() }}</div>
        @endif
    </x-ui.card>
</x-layouts.marketer>
