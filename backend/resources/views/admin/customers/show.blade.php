<x-layouts.admin :title="$customer->name">
    <x-slot:header><x-ui.page-header :title="$customer->name" /></x-slot:header>
    <div class="grid gap-4 lg:grid-cols-3">
        <x-ui.card :title="__('orders.fields.customer')">
            <div class="space-y-1 text-sm"><div>{{ $customer->email }}</div><div><bdi dir="ltr">{{ $customer->phone_display ?: $customer->phone }}</bdi></div><div>{!! $customer->is_active ? '<span class="badge badge-success">'.e(__('admin.active')).'</span>' : '<span class="badge badge-muted">'.e(__('admin.inactive')).'</span>' !!}</div></div>
            <h3 class="mt-4 text-sm font-semibold">{{ __('orders.addresses') }}</h3>
            @forelse ($customer->addresses as $a)
                <div class="mt-2 rounded-lg border border-panel-border p-2 text-sm">{{ $a->name }} - <bdi dir="ltr">{{ $a->phone_display ?: $a->phone }}</bdi><br>{{ $a->city?->label }} - {{ $a->address }}@if ($a->is_default) <span class="badge badge-success">{{ __('admin.default') }}</span>@endif</div>
            @empty
                <p class="mt-2 text-sm text-panel-text-subtle">{{ __('admin.no_data') }}</p>
            @endforelse
        </x-ui.card>
        <x-ui.card class="lg:col-span-2" :title="__('orders.orders')">
            <x-ui.table :mobile="false">
                <tbody>
                    @foreach ($customer->orders as $o)
                        <tr><td><a class="font-semibold text-panel-accent-text" href="{{ route('admin.orders.show', $o->id) }}">{{ $o->number }}</a></td><td>{{ $o->placed_at?->format('Y-m-d') }}</td><td>{{ number_format($o->total, 2) }}</td><td><span class="badge {{ $o->status->color() }}">{{ $o->status->label() }}</span></td></tr>
                    @endforeach
                </tbody>
            </x-ui.table>
        </x-ui.card>
        @isset($activities)<div class="lg:col-span-3">@include('admin._activity', ['activities' => $activities])</div>@endisset
    </div>
</x-layouts.admin>
