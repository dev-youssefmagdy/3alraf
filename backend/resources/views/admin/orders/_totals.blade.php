@php($m = fn ($v) => \App\Support\Money::format((string) $v, $order->currency))
<dl class="mt-4 ms-auto max-w-sm space-y-1 text-sm">
    <div class="flex justify-between"><dt class="text-panel-text-subtle">{{ __('orders.fields.subtotal') }}</dt><dd>{{ $m($order->subtotal) }}</dd></div>
    @if ($order->discount > 0)<div class="flex justify-between"><dt class="text-panel-text-subtle">{{ __('orders.fields.discount') }}@if ($order->discountCode) ({{ $order->discountCode->code }})@endif</dt><dd>- {{ $m($order->discount) }}</dd></div>@endif
    <div class="flex justify-between"><dt class="text-panel-text-subtle">{{ __('orders.fields.shipping') }}</dt><dd>{{ $m($order->shipping_net) }}</dd></div>
    @if ($order->packaging_fee > 0)<div class="flex justify-between"><dt class="text-panel-text-subtle">{{ __('orders.packaging.title') }}: {{ $order->packagingLabel() }}</dt><dd>{{ $m($order->packaging_fee) }}</dd></div>@endif
    @if ($order->taxTotal() > 0)<div class="flex justify-between"><dt class="text-panel-text-subtle">{{ __('orders.fields.tax') }}</dt><dd>{{ $m($order->taxTotal()) }}</dd></div>@endif
    @if ($order->cod_fee > 0)<div class="flex justify-between"><dt class="text-panel-text-subtle">{{ $order->codFeeLabel() }}</dt><dd>{{ $m($order->cod_fee) }}</dd></div>@endif
    @if ($order->payment_fee_charged > 0)<div class="flex justify-between"><dt class="text-panel-text-subtle">{{ __('orders.fields.payment_fee') }}</dt><dd>{{ $m($order->payment_fee_charged) }}</dd></div>@endif
    <div class="flex justify-between border-t border-panel-border pt-1 font-semibold"><dt>{{ __('ops.fields.total') }}</dt><dd>{{ $m($order->total) }}</dd></div>
    <div class="flex justify-between"><dt class="text-panel-text-subtle">{{ __('orders.fields.paid') }}</dt><dd>{{ $m($order->paid_amount) }}</dd></div>
    <div class="flex justify-between"><dt class="text-panel-text-subtle">{{ __('orders.fields.due') }}</dt><dd>{{ $m($order->due()) }}</dd></div>
    @if ($order->refunded_amount > 0)<div class="flex justify-between"><dt class="text-panel-text-subtle">{{ __('orders.fields.refunded') }}</dt><dd>{{ $m($order->refunded_amount) }}</dd></div>@endif
</dl>
@can('orders.payments')
    {{-- internal cost figures (never on the invoice): absorbed = what the carrier charges above what the customer paid; already inside the order profit --}}
    <div class="mt-4 ms-auto max-w-sm rounded-xl border border-panel-border bg-panel-surface-sunken p-3 text-sm">
        <p class="mb-2 text-xs font-semibold text-panel-text-subtle">{{ __('orders.shipping_internal') }}</p>
        <dl class="space-y-1">
            <div class="flex justify-between"><dt class="text-panel-text-subtle">{{ __('ops.shipping_customer_pays') }}</dt><dd>{{ $m($order->shipping_net) }}</dd></div>
            <div class="flex justify-between"><dt class="text-panel-text-subtle">{{ __('ops.shipping_carrier_takes') }}</dt><dd>{{ $m($order->shipping_cost) }}</dd></div>
            <div class="flex justify-between font-semibold"><dt>{{ __('ops.shipping_absorbed') }}</dt><dd>{{ $m(\App\Support\Money::max('0', \App\Support\Money::sub((string) $order->shipping_cost, (string) $order->shipping_net))) }}</dd></div>
        </dl>
        @if ($order->carrier_settled_at)
            <p class="field-help">{{ __('orders.shipping_cost_locked') }}</p>
        @else
            <form data-ajax-form action="{{ route('admin.orders.shipping-cost', $order->id) }}" method="POST" class="mt-3 flex items-end gap-2" novalidate>
                @csrf
                <x-ui.input class="flex-1" name="shipping_cost" type="number" step="0.01" min="0" :label="__('ops.shipping_carrier_takes')" :value="$order->shipping_cost" required />
                <button class="btn btn-primary" type="submit">{{ __('admin.save') }}</button>
            </form>
        @endif
    </div>
@endcan
