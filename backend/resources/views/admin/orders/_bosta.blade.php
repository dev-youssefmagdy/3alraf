{{-- Bosta card of the order page ($bosta = BostaShipments::card). Before sending: why it cannot go, or the window where a person checks everything and approves.
     After sending: where the delivery is. --}}
@php
    use App\Enums\{BostaStatus, OrderStatus};
    ['shipment' => $s, 'blocked' => $blocked, 'area' => $area, 'district' => $district] = $bosta;
    $inDoubt = (bool) $s?->inDoubt();
    $why = match (true) { $blocked !== null => 'bosta.blocked.'.$blocked, $bosta['waits'] && $district['closed'] => 'bosta.district_closed', $bosta['waits'] && ! $district['certain'] => 'bosta.district_unsure', default => 'bosta.not_sent' };
    $cancelThere = $s && $order->status === OrderStatus::CANCELLED && $s->status !== BostaStatus::FAILED && ! $s->isClosed();
@endphp
<x-ui.card id="bosta-card" class="scroll-mt-24" :title="__('bosta.card')">
    <div class="space-y-3">
        @if (session('bosta_error'))<x-ui.alert tone="danger"><bdi>{{ session('bosta_error') }}</bdi></x-ui.alert>@endif
        @if ($cancelThere)<x-ui.alert tone="danger">{{ __('bosta.cancel_there') }}</x-ui.alert>@endif

        @if ($s?->status === BostaStatus::SENT)
            <dl class="divide-y divide-panel-border">
                <x-ui.kv :label="__('bosta.tracking')"><a href="{{ $s->trackingUrl() }}" target="_blank" rel="noopener" class="text-panel-accent-text underline"><bdi dir="ltr">{{ $s->tracking_number }}</bdi></a></x-ui.kv>
                <x-ui.kv :label="__('bosta.state')">{{ $s->stateLabel() }}@if ($reason = $s->reason())<span class="block text-xs font-normal text-panel-text-muted"><bdi>{{ $reason }}</bdi></span>@endif</x-ui.kv>
                @if ($at = $s->lastEventAt())<x-ui.kv :label="__('bosta.updated')"><bdi dir="ltr">{{ $at->format('Y-m-d H:i') }}</bdi></x-ui.kv>@endif
                <x-ui.kv :label="__('bosta.area')" :value="$s->city.' - '.$s->district" />
                <x-ui.kv :label="__('bosta.fields.size')" :value="__('bosta.sizes')[$s->size] ?? $s->size" />
                <x-ui.kv kind="money" :label="__('bosta.cod')" :value="$money($s->cod_amount)" />
                <x-ui.kv :label="$s->automatic ? __('bosta.automatic') : __('bosta.approved_by')">{{ $s->approver?->name }} <bdi dir="ltr" class="font-normal">{{ $s->sent_at->format('Y-m-d H:i') }}</bdi></x-ui.kv>
            </dl>
            @if ($s->state === 10 && ! $cancelThere)<p class="text-xs text-panel-text-muted">{{ __('bosta.pickup_there') }}</p>@endif
            @if (in_array($s->state, [48, 49], true) && $order->status !== OrderStatus::CANCELLED)<x-ui.alert>{{ __('bosta.ended_there') }}</x-ui.alert>@endif
            @unless ($s->isClosed())
                <x-ui.button variant="secondary" icon="doc" class="w-full" target="_blank" :href="route('admin.orders.bosta.label', $order->id)">{{ __('bosta.label') }}</x-ui.button>
            @endunless
        @elseif ($s?->status === BostaStatus::SENDING && ! $inDoubt)
            <x-ui.alert>{{ __('bosta.sending') }}</x-ui.alert>
        @elseif (! $cancelThere)
            @if ($inDoubt)
                <x-ui.alert tone="warning" :title="__('bosta.unknown_title')"><bdi>{{ $s->last_error }}</bdi> {{ __('bosta.unknown', ['number' => $order->number]) }}</x-ui.alert>
            @elseif ($s)
                <x-ui.alert tone="danger" :title="__('bosta.failed_title')"><bdi>{{ $s->last_error }}</bdi><br>{{ __('bosta.failed') }}</x-ui.alert>
            @endif
            @if ($blocked || $bosta['waits'])
                <x-ui.alert :title="$bosta['waits'] && $why !== 'bosta.not_sent' ? __('bosta.waits') : null">{{ __($why, ['city' => $order->city?->label]) }}</x-ui.alert>
            @endif
            @if ($area)
                @can('orders.edit')
                    <x-ui.button icon="truck" class="w-full" data-modal-open="bosta-send">{{ $s ? __('bosta.resend') : __('bosta.send') }}</x-ui.button>
                    <x-ui.modal id="bosta-send" :title="__('bosta.confirm_title')">
                        {{-- Enter only picks a district or adds a line: creating a paid shipment needs a press on the confirm button --}}
                        <form data-ajax-form action="{{ route('admin.orders.bosta.store', $order->id) }}" method="POST" class="space-y-4" novalidate
                            onkeydown="if (event.key === 'Enter' && ! event.target.closest('button, textarea')) event.preventDefault()">
                            {{-- before the token: the window gives the focus to the first match, and a hidden field cannot take it --}}
                            <p tabindex="-1" autofocus class="text-panel-text-muted outline-none">{{ __('bosta.confirm_note') }}</p>
                            @csrf
                            @if ($inDoubt)<div data-field><x-ui.checkbox name="checked" :value="$s->sent_at->timestamp" :label="__('bosta.checked', ['number' => $order->number])" /></div>@endif
                            @if ((float) $order->cod_amount === 0.0 && (float) $order->due() > 0)<x-ui.alert tone="warning">{{ __('bosta.unpaid') }}</x-ui.alert>@endif
                            <dl class="divide-y divide-panel-border">
                                <x-ui.kv :label="__('bosta.name')" :value="$order->customer_name" />
                                <x-ui.kv :label="__('bosta.phone')"><bdi dir="ltr">{{ $bosta['phone'] }}</bdi></x-ui.kv>
                                <x-ui.kv :label="__('bosta.address')"><bdi>{{ $bosta['address'] }}</bdi></x-ui.kv>
                                <x-ui.kv :label="__('bosta.city')" :value="$area['ar']" />
                                <x-ui.kv kind="money" :label="__('bosta.cod')" :value="$money($order->cod_amount)" />
                                <x-ui.kv :label="__('bosta.pieces')" :value="$bosta['pieces']" />
                            </dl>
                            @if ($district['closed'])<x-ui.alert tone="warning">{{ __('bosta.district_closed', ['city' => $order->city->label]) }}</x-ui.alert>@endif
                            {{-- the English panel shows our cities in English, so there the English names can be searched too --}}
                            <x-ui.select name="district_id" required searchable data-fold :label="__('bosta.fields.district_id')" :placeholder="__('bosta.pick_district')" :value="$district['id']"
                                :options="collect($area['districts'])->map(fn ($d) => $d['zone'].' - '.$d['name'].(app()->getLocale() === 'ar' ? '' : ' ('.$d['en'].')'))"
                                :help="$district['certain'] || $district['closed'] ? null : __('bosta.district_check', ['city' => $order->city->label])" />
                            <x-ui.select name="size" :label="__('bosta.fields.size')" :options="__('bosta.sizes')" :value="$bosta['size']" />
                            <x-ui.textarea name="courier_note" rows="2" maxlength="255" :label="__('bosta.fields.courier_note')" :value="$order->notes" />
                            <div class="flex justify-end gap-2">
                                <x-ui.button variant="secondary" data-modal-close>{{ __('admin.cancel') }}</x-ui.button>
                                <x-ui.button type="submit">{{ __('bosta.confirm') }}</x-ui.button>
                            </div>
                        </form>
                    </x-ui.modal>
                @endcan
                @unless ($s) @cannot('orders.edit') <p class="text-panel-text-muted">{{ __('bosta.not_sent_yet') }}</p> @endcannot @endunless
            @endif
        @endif
    </div>
</x-ui.card>
