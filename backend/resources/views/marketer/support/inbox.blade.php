{{-- Customer support → Inbox: conversation list + the open thread. automatic reply = sparkles, team = user, customer = platform mark. Refreshes itself every 20 s
     (only while nothing is being typed). --}}
@php
    $t = fn ($k, $r = []) => __('support.'.$k, $r);
    $tone = ['open' => 'info', 'human' => 'warning', 'closed' => 'neutral'];
    $url = fn (array $q) => route('marketer.support.inbox', array_filter([...$filters, ...$q], fn ($v) => $v !== null && $v !== ''));
    $send = 'M21 3L10 14M21 3l-7 18-4-7-7-4z';
    $windowOpen = $current && ($current->kind === 'comment' || ($current->last_customer_at && $current->last_customer_at->gt(now()->subHours((int) config('support.reply_window_hours')))));
    $canReply = auth('marketer')->user()->can('support.reply');
@endphp
<x-layouts.marketer :title="$t('inbox_title')">
    <x-slot:header>
        <x-ui.page-header :title="$t('inbox_title')" :subtitle="$t('inbox_hint')">
            @can('support.manage')<x-ui.button variant="secondary" icon="settings" :href="route('marketer.support.settings')">{{ $t('open_settings') }}</x-ui.button>@endcan
        </x-ui.page-header>
    </x-slot:header>

    <div class="space-y-4" data-support-live>
        @unless ($settings['enabled'])<x-ui.alert tone="warning" :title="$t('off_title')">{{ $t('off') }}</x-ui.alert>@endunless

        <div class="grid grid-cols-2 gap-3 xl:grid-cols-4">
            <x-ui.stat-card size="compact" icon="mail" :label="$t('stats.incoming')" :value="$stats['incoming']" />
            <x-ui.stat-card size="compact" icon="sparkles" tone="violet" :label="$t('stats.ai')" :value="$stats['ai']" />
            <x-ui.stat-card size="compact" icon="user" tone="sun" :label="$t('stats.human')" :value="$stats['human']" :href="$url(['status' => 'human', 'c' => null])" />
            <x-ui.stat-card size="compact" icon="edit" tone="mint" :label="$t('stats.drafts')" :value="$stats['drafts']" />
        </div>

        <div class="grid gap-4 lg:grid-cols-[minmax(0,380px)_minmax(0,1fr)]">
            {{-- list --}}
            <x-ui.card flush>
                <div class="space-y-3 border-b border-panel-border p-3">
                    <div class="flex gap-1.5 overflow-x-auto [scrollbar-width:none]">
                        @foreach (['' => 'all', 'human' => 'human', 'open' => 'open', 'mine' => 'mine', 'closed' => 'closed'] as $k => $label)
                            <x-ui.chip :href="$url(['status' => $k ?: null, 'c' => null, 'page' => null])" :selected="($filters['status'] ?? '') === (string) $k">{{ $t('filters.'.$label) }}</x-ui.chip>
                        @endforeach
                    </div>
                    <form method="GET" action="{{ route('marketer.support.inbox') }}" class="flex gap-2">
                        @if ($filters['status'] ?? null)<input type="hidden" name="status" value="{{ $filters['status'] }}">@endif
                        <select name="platform" class="form-control !w-auto" aria-label="{{ $t('filters.platform') }}" onchange="this.form.submit()">
                            <option value="">{{ $t('filters.any_platform') }}</option>
                            @foreach (['facebook' => 'Facebook', 'instagram' => 'Instagram', 'tiktok' => 'TikTok'] as $k => $v)<option value="{{ $k }}" @selected(($filters['platform'] ?? '') === $k)>{{ $v }}</option>@endforeach
                        </select>
                        <input type="search" name="q" value="{{ $filters['q'] ?? '' }}" class="form-control min-w-0 flex-1" placeholder="{{ $t('filters.search') }}" aria-label="{{ $t('filters.search') }}">
                    </form>
                </div>
                @if ($list->isEmpty())
                    <x-ui.empty-state :title="$t('empty')" :message="$t('empty_hint')" />
                @else
                    <ul class="max-h-[70vh] divide-y divide-panel-border overflow-y-auto">
                        @foreach ($list as $c)
                            <li>
                                <a href="{{ $url(['c' => $c->id]) }}" data-support-conversation="{{ $c->id }}" @class(['flex items-center gap-3 px-3 py-3 transition hover:bg-panel-surface-sunken', 'bg-panel-accent-soft' => $current?->id === $c->id])>
                                    @include('marketer.social._icon', ['platform' => $c->platform, 'size' => 'size-9'])
                                    <span class="min-w-0 flex-1">
                                        <span class="flex items-center justify-between gap-2">
                                            <span class="truncate text-sm font-semibold text-panel-text" dir="auto">{{ $c->displayName() }}</span>
                                            <span class="shrink-0 text-[11px] text-panel-text-subtle">{{ $c->last_message_at?->diffForHumans(short: true) }}</span>
                                        </span>
                                        <span class="mt-1 flex items-center gap-1.5">
                                            <x-ui.badge :tone="$tone[$c->status] ?? 'neutral'" dot>{{ $t('status.'.$c->status) }}</x-ui.badge>
                                            <span class="text-[11px] text-panel-text-subtle">{{ $t('kind.'.$c->kind) }}@if ($c->intent) · {{ $t('intent.'.$c->intent) }}@endif</span>
                                        </span>
                                    </span>
                                    @if ($c->unread)<span class="grid min-w-5 shrink-0 place-items-center rounded-full bg-panel-accent px-1.5 text-[11px] font-bold text-panel-on-accent">{{ $c->unread }}</span>@endif
                                </a>
                            </li>
                        @endforeach
                    </ul>
                    @if ($list->hasPages())<div class="border-t border-panel-border px-3 py-2">{{ $list->links() }}</div>@endif
                @endif
            </x-ui.card>

            {{-- thread --}}
            <x-ui.card flush>
                @if (! $current)
                    <x-ui.empty-state kind="noresults" :title="$t('pick')" :message="$t('pick_hint')" />
                @else
                    <div class="flex flex-wrap items-center justify-between gap-3 border-b border-panel-border p-3">
                        <div class="flex min-w-0 items-center gap-3">
                            @include('marketer.social._icon', ['platform' => $current->platform, 'size' => 'size-10'])
                            <div class="min-w-0">
                                <p class="truncate font-bold text-panel-text" dir="auto">{{ $current->displayName() }}</p>
                                <p class="flex flex-wrap items-center gap-1.5 text-xs text-panel-text-muted">
                                    <x-ui.badge :tone="$tone[$current->status] ?? 'neutral'" dot>{{ $t('status.'.$current->status) }}</x-ui.badge>
                                    <span>{{ $t('kind.'.$current->kind) }}</span>
                                    @if ($current->intent)<span>· {{ $t('intent.'.$current->intent) }}</span>@endif
                                    @if ($current->confidence !== null)<span>· {{ $t('confidence', ['n' => $current->confidence]) }}</span>@endif
                                </p>
                            </div>
                        </div>
                        @if ($canReply)
                            <div class="flex flex-wrap items-center gap-2">
                                <form data-ajax-form action="{{ route('marketer.support.assign', $current->id) }}" method="POST">
                                    @csrf
                                    <select name="marketer_id" class="form-control !min-h-9 !w-auto !py-1 text-sm" aria-label="{{ $t('assigned') }}" onchange="this.form.requestSubmit()">
                                        <option value="">{{ $t('assigned') }}: {{ $t('unassigned') }}</option>
                                        @foreach ($team as $id => $name)<option value="{{ $id }}" @selected($current->assigned_to === $id)>{{ $name }}</option>@endforeach
                                    </select>
                                </form>
                                @if ($current->ai_paused || $current->status !== 'open')
                                    <x-ui.button size="sm" variant="secondary" icon="sparkles" data-post-action="{{ route('marketer.support.release', $current->id) }}">{{ $t('actions.release') }}</x-ui.button>
                                @else
                                    <x-ui.button size="sm" variant="secondary" icon="user" data-post-action="{{ route('marketer.support.takeover', $current->id) }}">{{ $t('actions.takeover') }}</x-ui.button>
                                @endif
                                @if ($current->status !== 'closed')<x-ui.button size="sm" variant="ghost" icon="check" data-post-action="{{ route('marketer.support.close', $current->id) }}">{{ $t('actions.close') }}</x-ui.button>@endif
                            </div>
                        @endif
                    </div>

                    <div class="max-h-[56vh] space-y-3 overflow-y-auto bg-panel-surface-sunken p-4" data-support-thread>
                        @foreach ($current->messages as $m)
                            @continue($m->status === 'discarded')
                            @if ($m->direction === 'note')
                                @php($rule = $m->meta['rule'] ?? null)
                                <div class="mx-auto max-w-lg rounded-xl border border-dashed border-panel-border-strong bg-panel-warning-bg px-3 py-2 text-center text-xs text-panel-warning-fg" data-support-note>
                                    <span class="font-semibold">{{ $m->author === 'ai' ? $t('author.ai') : ($m->sender?->name ?? $t('author.human')) }} · {{ $t('note') }}:</span>
                                    <span dir="auto">{{ $rule && trans()->has('support.rule.'.$rule) ? $t('rule.'.$rule) : '' }} {{ $m->body !== $rule ? $m->body : '' }}</span>
                                </div>
                            @else
                                @php($out = $m->direction === 'out')
                                <div @class(['flex', 'justify-end' => $out])>
                                    <div @class(['max-w-[85%] rounded-2xl px-3.5 py-2.5 text-sm shadow-panel-xs', 'bg-panel-surface text-panel-text' => ! $out,
                                        'bg-panel-accent text-panel-on-accent' => $out && $m->status === 'sent', 'border border-dashed border-panel-accent bg-panel-accent-soft text-panel-text' => $m->status === 'suggested',
                                        'border border-panel-danger-fg bg-panel-danger-bg text-panel-danger-fg' => $m->status === 'failed']) data-support-message="{{ $m->status }}">
                                        <p class="mb-1 flex items-center gap-1.5 text-[11px] font-semibold opacity-80">
                                            <x-ui.icon :name="$m->author === 'ai' ? 'sparkles' : 'user'" class="size-3.5" />
                                            {{ $m->author === 'human' ? ($m->sender?->name ?? $t('author.human')) : $t('author.'.$m->author) }}
                                            @if ($m->status === 'suggested') · {{ $t('draft') }}@elseif ($m->status === 'failed') · {{ $t('failed') }}@endif
                                            <span class="font-normal">· {{ $m->created_at->format('m-d H:i') }}</span>
                                        </p>
                                        @if ($m->status === 'suggested' && $canReply)
                                            <form data-ajax-form action="{{ route('marketer.support.messages.approve', $m->id) }}" method="POST" class="space-y-2">
                                                @csrf
                                                <textarea name="text" rows="3" class="form-control" dir="auto" aria-label="{{ $t('actions.edit_draft') }}">{{ $m->body }}</textarea>
                                                @if ($current->kind === 'comment' && str_contains($m->body, '://'))<p class="text-xs">{{ $t('private.draft') }}</p>@endif
                                                <div class="flex justify-end gap-2">
                                                    <x-ui.button size="sm" variant="ghost" data-post-action="{{ route('marketer.support.messages.discard', $m->id) }}">{{ $t('actions.discard') }}</x-ui.button>
                                                    <x-ui.button size="sm" type="submit" :icon="$send">{{ $t('actions.approve') }}</x-ui.button>
                                                </div>
                                            </form>
                                        @else
                                            <p class="whitespace-pre-line break-words" dir="auto">{{ $m->body }}</p>
                                        @endif
                                        @if ($private = $m->meta['private'] ?? null)<p class="mt-1 text-xs opacity-80" dir="auto">{{ $private === 'sent' ? $t('private.sent') : $t('private.failed', ['error' => \Illuminate\Support\Str::limit($private, 200)]) }}</p>@endif
                                        @if ($m->error)<p class="mt-1 text-xs" dir="auto">{{ \Illuminate\Support\Str::limit($m->error, 200) }}</p>@endif
                                    </div>
                                </div>
                            @endif
                        @endforeach
                    </div>

                    @if ($canReply)
                        <div class="space-y-3 border-t border-panel-border p-3">
                            @unless ($windowOpen)<x-ui.alert tone="warning">{{ $t('window_closed') }}</x-ui.alert>@endunless
                            <form data-ajax-form action="{{ route('marketer.support.reply', $current->id) }}" method="POST" class="flex items-end gap-2">
                                @csrf
                                <textarea name="text" rows="2" required maxlength="2000" class="form-control min-w-0 flex-1" dir="auto" placeholder="{{ $t('actions.reply_placeholder') }}" aria-label="{{ $t('actions.reply_placeholder') }}"></textarea>
                                <x-ui.button type="submit" :icon="$send">{{ $t('actions.send') }}</x-ui.button>
                            </form>
                            <form data-ajax-form action="{{ route('marketer.support.note', $current->id) }}" method="POST" class="flex items-center gap-2">
                                @csrf
                                <input name="note" required maxlength="2000" class="form-control min-w-0 flex-1" dir="auto" placeholder="{{ $t('actions.note_placeholder') }}" aria-label="{{ $t('actions.note_placeholder') }}">
                                <x-ui.button type="submit" variant="secondary" icon="edit">{{ $t('actions.add_note') }}</x-ui.button>
                            </form>
                        </div>
                    @endif
                @endif
            </x-ui.card>
        </div>
    </div>

    <script>
        // shortcut: refetches the page every 20 s instead of a websocket channel; move to Reverb (as the WhatsApp chat does) if agents need instant updates
        (() => {
            const root = () => document.querySelector('[data-support-live]');
            const bottom = () => { const t = document.querySelector('[data-support-thread]'); if (t) t.scrollTop = t.scrollHeight; };
            const typing = () => [...root().querySelectorAll('textarea, input[name=note]')].some((f) => f === document.activeElement || f.value !== f.defaultValue);
            bottom();
            setInterval(async () => {
                if (document.hidden || typing()) return;
                const html = await fetch(location.href, { headers: { 'X-Requested-With': 'XMLHttpRequest' } }).then((r) => (r.ok ? r.text() : null)).catch(() => null);
                const next = html && new DOMParser().parseFromString(html, 'text/html').querySelector('[data-support-live]');
                if (next && !typing()) { root().replaceWith(next); bottom(); }
            }, 20000);
        })();
    </script>
</x-layouts.marketer>
