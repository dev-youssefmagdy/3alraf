{{-- Customer support → Settings: automatic replies on / off, reply templates with a "try it" box, AI provider (Claude or OpenAI) and keys, brand voice + knowledge base, Meta webhook.
     Secrets are write-only: never rendered, an empty field keeps the saved value. --}}
@php
    $t = fn ($k, $r = []) => __('support.set.'.$k, $r);
    $modes = collect(\App\Services\Support\SupportSettings::MODES)->mapWithKeys(fn ($m) => [$m => __('support.mode.'.$m)])->all();
    $saved = fn (string $key) => $s[$key] !== '' ? $t('key_saved') : $t('key_missing');
@endphp
<x-layouts.marketer :title="__('support.settings_title')">
    <x-slot:header>
        <x-ui.page-header :title="__('support.settings_title')" :subtitle="__('support.settings_hint')">
            <x-ui.button variant="secondary" icon="mail" :href="route('marketer.support.inbox')">{{ __('support.inbox_title') }}</x-ui.button>
        </x-ui.page-header>
    </x-slot:header>

    @if (session('success'))<x-ui.alert class="mb-4" tone="success">{{ session('success') }}</x-ui.alert>@endif
    @if (session('error'))<x-ui.alert class="mb-4" tone="danger">{{ session('error') }}</x-ui.alert>@endif
    <form data-ajax-form action="{{ route('marketer.support.settings.save') }}" method="POST" novalidate class="space-y-4">
        @csrf
        <x-ui.form-section :title="$t('agent')" :description="$t('modes_hint')">
            <div class="lg:col-span-2"><x-ui.switch name="enabled" :label="$t('enabled')" :help="$t('enabled_hint')" :checked="$s['enabled']" /></div>
            @foreach ($s['modes'] as $channel => $mode)
                <div class="flex items-end gap-3">
                    @include('marketer.social._icon', ['platform' => \Illuminate\Support\Str::before($channel, '_'), 'size' => 'size-11'])
                    <x-ui.select class="min-w-0 flex-1" name="modes[{{ $channel }}]" :label="__('support.channel.'.$channel)" :value="$mode" :options="$modes" />
                </div>
            @endforeach
            <x-ui.input name="min_confidence" type="number" min="50" max="100" dir="ltr" :label="$t('min_confidence')" :value="$s['min_confidence']" :help="$t('min_confidence_hint')" required />
        </x-ui.form-section>

        <x-ui.form-section :title="$t('templates')" :description="$t('templates_hint')" :cols="1">
            @foreach (\App\Services\Support\SupportReplies::TEMPLATES as $group => $keys)
                <x-ui.accordion :title="$t('templates_'.$group)" data-support-templates="{{ $group }}">
                    <div class="space-y-6">
                        @foreach ($keys as $key => $placeholders)
                            <div class="space-y-1.5">
                                <x-ui.lang-tabs name="templates[{{ $key }}]" type="textarea" :rows="substr_count($templates[$key]['ar'], PHP_EOL) + 2" :label="__('support.tpl.'.$key.'.0')" :languages="$languages" :values="$templates[$key]" />
                                <p class="text-xs text-panel-text-subtle">{{ __('support.tpl.'.$key.'.1') }} @foreach ($placeholders as $p)<code dir="ltr" class="rounded bg-panel-surface-sunken px-1">{{ '{'.$p.'}' }}</code> @endforeach</p>
                            </div>
                        @endforeach
                    </div>
                </x-ui.accordion>
            @endforeach
        </x-ui.form-section>

        <x-ui.form-section :title="$t('provider')" :description="$t('provider_hint')">
            <div class="lg:col-span-2"><x-ui.select name="provider" :label="$t('use')" :value="$s['provider']" :options="['claude' => $t('providers.claude'), 'openai' => $t('providers.openai')] + ($freellm ? ['freellm' => $t('providers.freellm')] : [])" /></div>
            <x-ui.password name="claude_key" autocomplete="off" :label="$t('claude_key')" :help="$saved('claude_key')" />
            <x-ui.password name="openai_key" autocomplete="off" :label="$t('openai_key')" :help="$saved('openai_key')" />
            <x-ui.input name="openai_model" dir="ltr" autocomplete="off" :label="$t('openai_model')" :value="$s['openai_model']" :help="$t('openai_model_hint', ['default' => config('support.openai_model')])" />
        </x-ui.form-section>

        <x-ui.form-section :title="$t('knowledge')" :description="$t('knowledge_hint')" :cols="1">
            <x-ui.textarea name="voice" rows="3" dir="auto" :label="$t('voice')" :value="$s['voice']" :help="$t('voice_hint')" />
            <x-ui.textarea name="knowledge" rows="10" dir="auto" :label="$t('knowledge')" :value="$s['knowledge']" />
        </x-ui.form-section>

        <x-ui.form-section :title="$t('webhook')" :description="$t('webhook_hint')" :cols="1">
            <div>
                <p class="mb-1 text-sm font-semibold text-panel-text">{{ $t('callback') }}</p>
                <code dir="ltr" class="block break-all rounded-lg bg-panel-surface-sunken px-3 py-2 text-xs" data-support-webhook>{{ $webhook }}</code>
            </div>
            <div>
                <p class="mb-1 text-sm font-semibold text-panel-text">{{ $t('verify_token') }}</p>
                <code dir="ltr" class="block break-all rounded-lg bg-panel-surface-sunken px-3 py-2 text-xs">{{ $verifyToken }}</code>
            </div>
            <x-ui.password name="app_secret" autocomplete="off" :label="$t('app_secret')" :help="$t('app_secret_hint').' '.($s['app_secret'] !== '' ? $t('secret_saved') : $t('secret_missing'))" />
            <div class="flex flex-wrap items-center gap-3">
                <x-ui.button variant="secondary" icon="link" data-post-action="{{ route('marketer.support.settings.subscribe') }}">{{ $t('subscribe') }}</x-ui.button>
                <p class="text-xs text-panel-text-subtle">{{ $t('subscribe_hint') }}</p>
            </div>
        </x-ui.form-section>

        <x-ui.form-section :title="$t('tiktok')" :description="$t('tiktok_hint')" :cols="1">
            @php($problem = $tiktok['error'])
            @if ($problem)
                <x-ui.alert tone="warning">{{ in_array($problem, ['no_tools', 'signed_out'], true) ? __('support.tiktok.errors.'.$problem) : $problem }}</x-ui.alert>
            @endif
            <div class="flex flex-wrap items-center gap-3">
                @include('marketer.social._icon', ['platform' => 'tiktok', 'size' => 'size-9'])
                <x-ui.badge :tone="$tiktok['access_token'] === '' ? 'neutral' : ($problem ? 'warning' : 'success')" dot>{{ __('support.tiktok.'.($tiktok['access_token'] === '' ? 'off' : 'on')) }}</x-ui.badge>
                <x-ui.button variant="secondary" icon="link" data-post-action="{{ route('marketer.support.settings.tiktok') }}">{{ __('support.tiktok.connect') }}</x-ui.button>
                @if ($tiktok['access_token'] !== '')<x-ui.button variant="ghost" data-post-action="{{ route('marketer.support.settings.tiktok.disconnect') }}">{{ __('support.tiktok.disconnect') }}</x-ui.button>@endif
            </div>
            <x-ui.switch name="tiktok_bio" :label="__('support.tiktok.bio')" :help="__('support.tiktok.bio_hint')" :checked="$s['tiktok_bio']" />
        </x-ui.form-section>

        <div class="flex justify-end"><x-ui.button type="submit" icon="check">{{ $t('save') }}</x-ui.button></div>
    </form>

    <form data-ajax-form data-no-redirect data-support-try action="{{ route('marketer.support.settings.try') }}" method="POST" novalidate class="mt-4">
        @csrf
        <x-ui.form-section :title="$t('try')" :description="$t('try_hint')">
            <div data-span-all><x-ui.textarea name="message" rows="2" dir="auto" maxlength="1000" :label="$t('try_message')" required /></div>
            <x-ui.select name="kind" :label="$t('try_kind')" :options="__('support.kind') + ['tiktok' => __('support.channel.tiktok_comment')]" />
            <x-ui.select name="post" :label="$t('try_post')" :placeholder="$t('try_no_post')" :options="$posts" />
            <div data-span-all class="flex justify-end"><x-ui.button type="submit" variant="secondary" icon="sparkles">{{ $t('try_button') }}</x-ui.button></div>
            <div data-span-all data-try-result role="status" class="hidden space-y-3 rounded-xl bg-panel-surface-sunken p-4 text-sm text-panel-text">
                @foreach (['templates', 'rule', 'private', 'public', 'silent'] as $part)
                    <div data-try="{{ $part }}">
                        <p class="text-xs font-semibold text-panel-text-muted">{{ $t('try_'.$part) }}</p>
                        <p class="whitespace-pre-line break-words" dir="auto"></p>
                    </div>
                @endforeach
            </div>
        </x-ui.form-section>
    </form>
    <script>
        document.addEventListener('DOMContentLoaded', () => window.jQuery('[data-support-try]').on('ajax-form:success', (e, res) => {
            const d = { ...res.data, templates: res.data.templates.join(' + ') };
            const box = document.querySelector('[data-try-result]');
            box.classList.remove('hidden');
            box.querySelectorAll('[data-try]').forEach((el) => {
                el.classList.toggle('hidden', !d[el.dataset.try]);
                if (typeof d[el.dataset.try] === 'string') el.lastElementChild.textContent = d[el.dataset.try];
            });
        }));
    </script>
</x-layouts.marketer>
