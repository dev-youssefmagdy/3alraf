<x-layouts.admin :title="__('bosta.title')">
    <x-slot:header><x-ui.page-header :title="__('bosta.title')" /></x-slot:header>
    <x-ui.form-section :title="__('bosta.title')" :description="__('bosta.hint')" :cols="1" class="mx-auto max-w-5xl">
        @if (! $hasKey)
            <x-ui.alert tone="warning" :title="__('bosta.no_key_title')">{{ __('bosta.no_key') }}</x-ui.alert>
        @elseif (! $settings['shipping_company_id'])
            <x-ui.alert tone="warning">{{ __('bosta.no_company') }}</x-ui.alert>
        @endif
        <form data-ajax-form data-method="PUT" action="{{ route('admin.bosta.update') }}" method="POST" class="space-y-4" novalidate>
            @csrf
            {{-- new-password: keeps the browser from filling in a saved login password and replacing the key --}}
            <x-ui.password name="api_key" dir="ltr" autocomplete="new-password" :label="__('bosta.fields.api_key')" :help="$hasKey ? __('bosta.key_saved') : __('bosta.key_help')" />
            <x-ui.switch name="auto" :label="__('bosta.fields.auto')" :help="__('bosta.auto_help')" :checked="$settings['auto']" />
            <div class="grid gap-4 sm:grid-cols-2">
                <x-ui.select name="shipping_company_id" :label="__('bosta.fields.shipping_company_id')" :help="__('bosta.company_help')" :options="$companies" :value="$settings['shipping_company_id']" :placeholder="__('bosta.not_linked')" />
                <x-ui.select name="size" :label="__('bosta.fields.size')" :options="__('bosta.sizes')" :value="$settings['size']" />
            </div>
            <x-ui.input name="location_id" dir="ltr" :label="__('bosta.fields.location_id')" :help="__('bosta.location_help')" :value="$settings['location_id']" />
            <x-ui.save-bar :cancel="route('admin.dashboard')" />
        </form>
    </x-ui.form-section>
</x-layouts.admin>
