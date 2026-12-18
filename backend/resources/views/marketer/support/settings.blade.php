{{-- Customer support → Settings: agent on / off + reply policy, AI provider (Claude or OpenAI) and keys, brand voice + knowledge base, Meta webhook.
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
            <div class="flex items-start gap-3 rounded-xl bg-panel-surface-sunken p-3">
                @include('marketer.social._icon', ['platform' => 'tiktok', 'size' => 'size-9'])
                <p class="text-xs text-panel-text-muted"><span class="font-semibold text-panel-text">{{ $t('tiktok') }}:</span> {{ $t('tiktok_hint') }}</p>
            </div>
        </x-ui.form-section>

        <div class="flex justify-end"><x-ui.button type="submit" icon="check">{{ $t('save') }}</x-ui.button></div>
    </form>
</x-layouts.marketer>
