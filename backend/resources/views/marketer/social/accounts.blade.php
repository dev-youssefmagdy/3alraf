@php
    $s = fn ($k, $r = []) => __('marketing.social.'.$k, $r);
    $tone = ['connected' => 'success', 'error' => 'danger', 'disconnected' => 'neutral'];
    $names = ['instagram' => 'Instagram', 'facebook' => 'Facebook', 'tiktok' => 'TikTok'];
@endphp
<x-layouts.marketer :title="$s('accounts_title')">
    <x-slot:header>
        <x-ui.page-header :title="$s('accounts_title')" :subtitle="$s('accounts_hint')">
            @can('ai_suggestions.view')<x-ui.button variant="secondary" :href="route('marketer.suggestions.social')">{{ $s('review_posts') }}</x-ui.button>@endcan
        </x-ui.page-header>
    </x-slot:header>
    <div class="space-y-4">
        @if (session('success'))<x-ui.alert tone="success">{{ session('success') }}</x-ui.alert>@endif
        @if (session('error'))<x-ui.alert tone="danger">{{ session('error') }}</x-ui.alert>@endif
        <x-ui.alert tone="info" :title="$s('flow_title')">{{ $s('flow') }}</x-ui.alert>

        <div class="grid grid-cols-1 gap-4 xl:grid-cols-3">
            @foreach ($accounts as $platform => $acc)
                @php($status = $acc->exists ? $acc->status : 'disconnected')
                <x-ui.card data-social-account="{{ $platform }}">
                    <x-slot:actions>
                        <x-ui.badge :tone="$tone[$status] ?? 'neutral'" dot>{{ $s('status.'.$status) }}</x-ui.badge>
                    </x-slot:actions>
                    <div class="-mt-1 mb-4 flex items-center gap-3">
                        @include('marketer.social._icon', ['platform' => $platform])
                        <div class="min-w-0">
                            <p class="text-panel-h4 font-bold text-panel-text">{{ $names[$platform] }}</p>
                            <p class="truncate text-sm text-panel-text-muted" dir="auto">{{ $acc->account_name ?: $s('not_connected_yet') }}</p>
                        </div>
                    </div>
                    @if ($acc->last_error)<x-ui.alert tone="danger" class="mb-3">{{ $acc->last_error }}</x-ui.alert>@endif
                    @if ($acc->last_checked_at)<p class="mb-3 text-xs text-panel-text-subtle">{{ $s('last_checked', ['t' => $acc->last_checked_at->diffForHumans()]) }}</p>@endif
                    @if ($platform === 'tiktok' && $acc->setting('mode'))
                        <p class="mb-3 text-xs text-panel-text-subtle">{{ $s('tiktok_mode.'.$acc->setting('mode', 'direct')) }} · {{ $s('privacy.'.$acc->setting('privacy_level', 'SELF_ONLY')) }}</p>
                    @endif

                    @can('social.connect')
                        <form data-ajax-form action="{{ route('marketer.social.automatic', $platform) }}" method="POST" onchange="this.requestSubmit()" class="mb-4 border-b border-panel-border pb-4">
                            @csrf
                            <x-ui.switch name="automatic" :label="$s('automatic')" :help="$s('automatic_help')" :checked="! $acc->isManual()" />
                        </form>
                        <form data-ajax-form action="{{ route('marketer.social.'.$platform.'.connect') }}" method="POST" novalidate class="space-y-3">
                            @csrf
                            @if ($platform === 'facebook')
                                <x-ui.input name="page_id" dir="ltr" inputmode="numeric" autocomplete="off" :label="$s('fields.page_id')" :value="$acc->account_id" required />
                                <x-ui.password name="access_token" dir="ltr" autocomplete="off" :label="$s('fields.access_token')" :help="$s('fields.token_hint')" required />
                            @elseif ($platform === 'instagram')
                                <x-ui.input name="ig_user_id" dir="ltr" inputmode="numeric" autocomplete="off" :label="$s('fields.ig_user_id')" :value="$acc->account_id" :help="$s('fields.ig_auto')" />
                                <x-ui.password name="ig_access_token" dir="ltr" autocomplete="off" :label="$s('fields.access_token')" :help="$s('fields.ig_token_hint')" />
                            @else
                                <x-ui.input name="client_key" dir="ltr" autocomplete="off" :label="$s('fields.client_key')" required />
                                <x-ui.password name="client_secret" dir="ltr" autocomplete="off" :label="$s('fields.client_secret')" required />
                                <x-ui.select name="mode" :label="$s('fields.mode')" :value="$acc->setting('mode', 'direct')" :options="['direct' => $s('tiktok_mode.direct'), 'inbox' => $s('tiktok_mode.inbox')]" />
                                <x-ui.select name="privacy_level" :label="$s('fields.privacy_level')" :value="$acc->setting('privacy_level', 'SELF_ONLY')" :help="$s('fields.privacy_hint')"
                                    :options="collect(['SELF_ONLY', 'MUTUAL_FOLLOW_FRIENDS', 'FOLLOWER_OF_CREATOR', 'PUBLIC_TO_EVERYONE'])->mapWithKeys(fn ($p) => [$p => $s('privacy.'.$p)])->all()" />
                                <p class="text-xs text-panel-text-subtle">{{ $s('fields.redirect_uri') }}: <code dir="ltr" class="break-all">{{ $tiktokRedirect }}</code></p>
                            @endif
                            <x-ui.button type="submit" class="w-full">{{ $status === 'disconnected' ? $s('connect', ['platform' => $names[$platform]]) : $s('reconnect') }}</x-ui.button>
                        </form>
                    @endcan

                    <x-slot:footer>
                        <x-ui.link :href="route('marketer.social.guide', $platform)">{{ $s('guide_link') }}</x-ui.link>
                        @can('social.connect')
                            @if ($status !== 'disconnected')
                                <div class="flex gap-2">
                                    <x-ui.button size="sm" variant="secondary" data-post-action="{{ route('marketer.social.test', $platform) }}">{{ $s('test') }}</x-ui.button>
                                    <x-ui.button size="sm" variant="danger" data-post-action="{{ route('marketer.social.disconnect', $platform) }}" data-confirm="{{ $s('disconnect_confirm').($platform === 'facebook' ? ' '.$s('held_by_facebook') : '') }}">{{ $s('disconnect') }}</x-ui.button>
                                </div>
                            @endif
                        @endcan
                    </x-slot:footer>
                </x-ui.card>
            @endforeach
        </div>
    </div>
</x-layouts.marketer>
