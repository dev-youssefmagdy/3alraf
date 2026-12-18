@php
    $s = fn ($k, $r = []) => __('marketing.social.'.$k, $r);
    $g = trans('marketing.social.guides.'.$platform);
    $names = ['instagram' => 'Instagram', 'facebook' => 'Facebook', 'tiktok' => 'TikTok'];
@endphp
<x-layouts.marketer :title="$g['title']">
    <x-slot:header>
        <x-ui.page-header :title="$g['title']" :subtitle="$g['intro']" :breadcrumbs="[[$s('accounts_title'), route('marketer.social.accounts')], [$names[$platform], null]]">
            <x-ui.button variant="secondary" :href="route('marketer.social.accounts')">{{ $s('back_to_accounts') }}</x-ui.button>
        </x-ui.page-header>
    </x-slot:header>
    <div class="grid grid-cols-1 gap-4 lg:grid-cols-3">
        <div class="space-y-4 lg:col-span-2">
            <x-ui.card :title="$s('steps')">
                <ol class="space-y-5">
                    @foreach ($g['steps'] as $i => $step)
                        <li class="flex gap-4">
                            <span class="grid size-8 shrink-0 place-items-center rounded-full bg-panel-accent-soft text-sm font-bold text-panel-accent-text">{{ $i + 1 }}</span>
                            <div class="min-w-0 pt-1">
                                <p class="font-bold text-panel-text">{{ $step['title'] }}</p>
                                <ul class="mt-1.5 list-disc space-y-1 ps-5 text-sm text-panel-text-muted">
                                    @foreach ($step['items'] as $item)<li>{!! str_replace(':redirect', '<code dir="ltr" class="break-all">'.e($tiktokRedirect).'</code>', e($item)) !!}</li>@endforeach
                                </ul>
                            </div>
                        </li>
                    @endforeach
                </ol>
            </x-ui.card>
        </div>
        <div class="space-y-4">
            <x-ui.card>
                <div class="flex items-center gap-3">
                    @include('marketer.social._icon', ['platform' => $platform])
                    <p class="text-panel-h4 font-bold">{{ $names[$platform] }}</p>
                </div>
                <p class="mt-4 text-sm font-bold">{{ $s('requirements') }}</p>
                <ul class="mt-1.5 list-disc space-y-1 ps-5 text-sm text-panel-text-muted">@foreach ($g['requirements'] as $r)<li>{{ $r }}</li>@endforeach</ul>
                <p class="mt-4 text-sm font-bold">{{ $s('supports') }}</p>
                <ul class="mt-1.5 list-disc space-y-1 ps-5 text-sm text-panel-text-muted">@foreach ($g['supports'] as $r)<li>{{ $r }}</li>@endforeach</ul>
            </x-ui.card>
            <x-ui.alert tone="warning" :title="$s('troubleshooting')">
                <ul class="list-disc space-y-1 ps-5">@foreach ($g['troubleshooting'] as $r)<li>{{ $r }}</li>@endforeach</ul>
            </x-ui.alert>
        </div>
    </div>
</x-layouts.marketer>
