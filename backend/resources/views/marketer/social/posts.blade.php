@php
    $s = fn ($k, $r = []) => __('marketing.social.'.$k, $r);
    $tone = ['published' => 'success', 'failed' => 'danger', 'publishing' => 'info', 'scheduled' => 'accent', 'queued' => 'warning'];
    $byHand = fn ($p) => in_array($p->platform, $manual, true) && in_array($p->status, ['queued', 'failed'], true);
    $mayPublish = auth('marketer')->user()->can('social.publish');
@endphp
<x-layouts.marketer :title="$s('posts_title')">
    <x-slot:header><x-ui.page-header :title="$s('posts_title')" :subtitle="$s('posts_hint')" :count="$posts->total()" /></x-slot:header>
    <form method="GET" class="mb-4 flex flex-wrap items-end gap-3">
        <x-ui.select name="platform" :label="$s('col.platform')" :value="$platform" :options="['' => __('marketing.suggestions.filters.all')] + collect(config('social.platforms'))->mapWithKeys(fn ($p) => [$p => ucfirst($p)])->all()" />
        <x-ui.select name="status" :label="$s('col.status')" :value="$status" :options="['' => __('marketing.suggestions.filters.all')] + (array) $s('post_status')" />
        <x-ui.button type="submit">{{ __('marketing.suggestions.filters.apply') }}</x-ui.button>
    </form>
    @if (in_array($platform, $manual, true))<x-ui.alert tone="info" class="mb-4">{{ $s('upload_how') }}</x-ui.alert>@endif
    <div class="md:rounded-2xl md:border md:border-panel-border md:bg-panel-surface md:p-3 md:shadow-panel-xs">
        @if ($posts->isEmpty())
            <x-ui.empty-state :title="$s('posts_empty')" :message="$s('posts_empty_hint')" />
        @else
            <x-ui.table>
                <thead><tr><th>{{ $s('col.platform') }}</th><th>{{ $s('col.post') }}</th><th>{{ $s('col.status') }}</th><th>{{ $s('col.time') }}</th><th></th></tr></thead>
                <tbody>
                    @foreach ($posts as $p)
                        <tr data-social-post="{{ $p->id }}">
                            <td data-label=""><div class="flex items-center gap-2">@include('marketer.social._icon', ['platform' => $p->platform, 'size' => 'size-7'])<span class="font-semibold">{{ ucfirst($p->platform) }}</span></div></td>
                            <td data-label="" class="max-w-md"><div class="text-start">
                                <a href="{{ route('marketer.suggestions.show', $p->suggestion_id) }}" class="font-semibold text-panel-accent-text hover:underline" dir="auto">{{ $p->suggestion?->title ?? '#'.$p->suggestion_id }}</a>
                                @if ($p->error)<p class="mt-1 text-xs text-panel-danger-fg" dir="auto">{{ \Illuminate\Support\Str::limit($p->error, 240) }}</p>@endif
                                @if ($p->platform === 'facebook' && $p->status === 'scheduled')<p class="mt-1 text-xs text-panel-text-muted">{{ $s('held_by_facebook') }}</p>@endif
                            </div></td>
                            <td data-label="{{ $s('col.status') }}"><x-ui.badge :tone="$tone[$p->status] ?? 'neutral'" dot>{{ $s($p->status === 'queued' && $byHand($p) ? 'for_upload' : 'post_status.'.$p->status) }}</x-ui.badge></td>
                            <td data-label="{{ $s('col.time') }}"><span class="whitespace-nowrap text-xs text-panel-text-muted" dir="ltr">{{ ($p->published_at ?? $p->scheduled_at ?? $p->created_at)?->format('Y-m-d H:i') }}</span></td>
                            @if ($p->permalink || $mayPublish && ($byHand($p) || $p->status === 'failed'))
                                <td class="ui-table-actions whitespace-nowrap text-end">
                                    @if ($p->permalink)<x-ui.link :href="$p->permalink" external>{{ $s('open_post') }}</x-ui.link>@endif
                                    @if ($mayPublish && $byHand($p))<x-ui.button size="sm" variant="secondary" data-post-action="{{ route('marketer.social.posts.uploaded', $p->id) }}" data-confirm="{{ $s('uploaded_confirm', ['title' => $p->suggestion?->title ?? '#'.$p->suggestion_id]) }}">{{ $s('uploaded') }}</x-ui.button>@endif
                                    @if ($mayPublish && $p->status === 'failed')<x-ui.button size="sm" variant="secondary" data-post-action="{{ route('marketer.social.posts.retry', $p->id) }}">{{ $s('retry') }}</x-ui.button>@endif
                                </td>
                            @else
                                <td></td>
                            @endif
                        </tr>
                    @endforeach
                </tbody>
            </x-ui.table>
            <div class="px-4 py-3">{{ $posts->links() }}</div>
        @endif
    </div>
</x-layouts.marketer>
