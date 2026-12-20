<x-layouts.admin :title="__('push.title')">
    <x-slot:header><x-ui.page-header :title="__('push.title')" /></x-slot:header>
    <div class="mx-auto max-w-5xl space-y-6">
        @unless ($live)<x-ui.alert tone="warning">{{ __('push.not_live') }}</x-ui.alert>@endunless

        <x-ui.form-section :title="__('push.compose')" :cols="1">
            <p class="text-sm text-panel-text-muted">{{ __('push.devices', ['android' => $devices['android'] ?? 0, 'ios' => $devices['ios'] ?? 0, 'web' => $devices['web'] ?? 0]) }}</p>
            @can('settings.edit')
                <form data-ajax-form action="{{ route('admin.push.store') }}" method="POST" class="space-y-3" novalidate>
                    @csrf
                    <x-ui.lang-tabs name="title" :label="__('push.fields.title')" :languages="$languages" :requiredLocale="config('app.locale')" />
                    <x-ui.lang-tabs name="body" type="textarea" :rows="3" :label="__('push.fields.body')" :languages="$languages" :requiredLocale="config('app.locale')" />
                    <x-ui.input name="url" type="url" :label="__('push.fields.url')" :help="__('push.fields.url_help')" placeholder="{{ url('/') }}" />
                    <x-ui.button type="submit">{{ __('push.send') }}</x-ui.button>
                </form>
            @endcan
        </x-ui.form-section>

        <x-ui.form-section :title="__('push.auto.heading')" :cols="1">
            <form data-ajax-form data-method="PUT" action="{{ route('admin.push.auto') }}" method="POST" class="space-y-3" novalidate>
                @csrf
                <p class="text-sm text-panel-text-muted">{{ __('push.auto.hint') }}</p>
                @foreach ($flags as $key => $on)
                    <x-ui.checkbox :name="$key" :label="__('push.auto.flags.'.$key)" :checked="$on" />
                @endforeach
                @can('settings.edit')<x-ui.button type="submit" variant="secondary">{{ __('admin.save') }}</x-ui.button>@endcan
            </form>
        </x-ui.form-section>

        <x-ui.form-section :title="__('push.history')" :cols="1">
            @if ($campaigns->isEmpty())
                <p class="text-sm text-panel-text-muted">{{ __('push.none') }}</p>
            @else
                <x-ui.table>
                    <thead><tr><th>{{ __('push.fields.title') }}</th><th>{{ __('push.fields.source') }}</th><th>{{ __('push.fields.sent') }}</th><th>{{ __('push.fields.failed') }}</th><th>{{ __('push.fields.date') }}</th></tr></thead>
                    <tbody>
                        @foreach ($campaigns as $c)
                            <tr>
                                <td data-label=""><div class="font-semibold">{{ $c->title }}</div><div class="text-panel-text-muted">{{ $c->body }}</div></td>
                                <td data-label="{{ __('push.fields.source') }}">{{ __('push.sources.'.$c->source) }}</td>
                                <td data-label="{{ __('push.fields.sent') }}">{{ $c->sent_count }}</td>
                                <td data-label="{{ __('push.fields.failed') }}">{{ $c->failed_count }}</td>
                                <td data-label="{{ __('push.fields.date') }}">{{ $c->created_at->format('Y-m-d H:i') }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </x-ui.table>
            @endif
        </x-ui.form-section>
    </div>
</x-layouts.admin>
