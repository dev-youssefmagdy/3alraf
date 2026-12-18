{{-- AI department → Agents: one form per agent (instructions, tools, provider, model, daily limit, on / off). Empty fields fall back to config/ai_department.php. --}}
@php
    $t = fn ($k, $r = []) => __('ai_department.'.$k, $r);
    $providers = collect(config('ai_department.providers'))->mapWithKeys(fn ($p) => [$p => $t('providers.'.$p)])->all();
@endphp
<x-layouts.marketer :title="$t('agents_title')">
    <x-slot:header><x-ui.page-header :title="$t('agents_title')" :subtitle="$t('agents_hint')" /></x-slot:header>
    <div class="space-y-4">
        @foreach ($agents as $a)
            <form data-ajax-form data-ai-agent="{{ $a['key'] }}" action="{{ route('marketer.ai.agents.save', $a['key']) }}" method="POST" novalidate>
                @csrf
                <x-ui.form-section :title="$t('agent.'.$a['key'])"
                    :description="$a['daily_run_limit'] ? $t('runs_today_of', ['n' => $a['runs_today'], 'limit' => $a['daily_run_limit']]) : $t('runs_today', ['n' => $a['runs_today']])">
                    <x-slot:actions><x-ui.badge :tone="$a['active'] ? 'success' : 'neutral'" dot>{{ $t($a['active'] ? 'on' : 'off') }}</x-ui.badge></x-slot:actions>
                    <div data-span-all><x-ui.textarea name="instructions" rows="6" dir="auto" :label="$t('instructions')" :value="$a['instructions']" :help="$t('instructions_hint')" /></div>
                    <div data-span-all><x-ui.textarea name="tools" rows="4" dir="ltr" :label="$t('tools')" :value="implode(PHP_EOL, $a['tools'])" :help="$t('tools_hint')" /></div>
                    <x-ui.select name="provider" :label="$t('provider')" :value="$a['provider']" :options="$providers" :help="$t('provider_hint')" />
                    <x-ui.input name="model" dir="ltr" autocomplete="off" :label="$t('model')" :value="$a['model']" :help="$t('model_hint')" />
                    <x-ui.input name="daily_run_limit" type="number" min="1" max="1000" dir="ltr" :label="$t('daily_run_limit')" :value="$a['daily_run_limit']" :help="$t('daily_run_limit_hint')" />
                    <x-ui.switch name="is_active" :label="$t('is_active')" :help="$t('is_active_hint')" :checked="$a['active']" />
                    @can('ai_agents.manage')
                        <div data-span-all><x-ui.button type="submit">{{ $t('save') }}</x-ui.button></div>
                    @endcan
                </x-ui.form-section>
            </form>
        @endforeach
    </div>
</x-layouts.marketer>
