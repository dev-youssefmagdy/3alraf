{{-- AI department → Product opportunities: top campaign candidates (CampaignScorer, last 30 days) with the explanation, and the editable score weights. --}}
@php
    $t = fn ($k, $r = []) => __('ai_department.'.$k, $r);
    $loc = app()->getLocale();
    $num = fn ($v) => rtrim(rtrim(number_format((float) $v, 2, '.', ''), '0'), '.');
@endphp
<x-layouts.marketer :title="$t('opportunities_title')">
    <x-slot:header><x-ui.page-header :title="$t('opportunities_title')" :subtitle="$t('opportunities_hint')" /></x-slot:header>
    <div class="space-y-4">
        <form data-ajax-form action="{{ route('marketer.ai.opportunities.weights') }}" method="POST" novalidate>
            @csrf
            <x-ui.form-section :title="$t('weights_title')" :description="$t('weights_hint', ['default' => implode(' / ', $defaults)])">
                @foreach ($weights as $key => $value)
                    <x-ui.input :name="$key" type="number" min="0" max="100" step="1" dir="ltr" :label="$t('weight.'.$key)" :value="$num($value)" required />
                @endforeach
                @can('ai_agents.manage')
                    <div data-span-all><x-ui.button type="submit">{{ $t('save') }}</x-ui.button></div>
                @endcan
            </x-ui.form-section>
        </form>

        <x-ui.card flush>
            @if ($rows === [])
                <x-ui.empty-state :title="$t('opportunities_empty')" :message="$t('opportunities_empty_hint')" />
            @else
                <div class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead class="bg-panel-surface-sunken text-xs text-panel-text-muted">
                            <tr>@foreach (['rank', 'product', 'score', 'sold', 'margin', 'stock', 'why'] as $c)<th class="px-4 py-2.5 text-start">{{ $t('opp.'.$c) }}</th>@endforeach</tr>
                        </thead>
                        <tbody class="divide-y divide-panel-border">
                            @foreach ($rows as $row)
                                <tr data-ai-opportunity="{{ $row['product_id'] }}">
                                    <td class="px-4 py-3 text-panel-text-muted">{{ $row['rank'] }}</td>
                                    <td class="max-w-xs px-4 py-3"><p class="font-semibold text-panel-text" dir="auto">{{ $row['name'][$loc] ?? reset($row['name']) }}</p><p class="text-xs text-panel-text-muted" dir="ltr">{{ $row['sku'] }}</p></td>
                                    <td class="whitespace-nowrap px-4 py-3 font-semibold text-panel-accent-text">{{ $num($row['score']) }}</td>
                                    <td class="px-4 py-3">{{ $row['units_sold'] }}</td>
                                    <td class="whitespace-nowrap px-4 py-3">
                                        @if ($row['margin_percent'] === null)<x-ui.badge tone="warning" size="sm">{{ $t('no_cost') }}</x-ui.badge>@else{{ $num($row['margin_percent']) }}%@endif
                                    </td>
                                    <td class="px-4 py-3">{{ $row['stock']['available'] }}</td>
                                    <td class="max-w-md px-4 py-3 text-xs text-panel-text-muted" dir="auto">{{ $row['explanation'][$loc] ?? $row['explanation']['en'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </x-ui.card>
    </div>
</x-layouts.marketer>
