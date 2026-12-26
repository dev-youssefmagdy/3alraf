<?php

namespace App\Services\Bosta;

use App\DTOs\Orders\BostaSendData;
use App\Enums\BostaStatus;
use App\Enums\OrderStatus;
use App\Exceptions\BostaException;
use App\Models\BostaShipment;
use App\Models\Order;
use App\Support\Phone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Sends an order to Bosta as exactly one delivery and follows its state. A delivery is a paid order, so its row (unique order_id) is claimed before the
 * HTTP call, nothing is retried on its own, and after an unclear answer only a person can send again. The order is never changed here: its status has
 * accounting effects and stays with the admin.
 */
final class BostaShipments
{
    /** Header Bosta sends back with every status update; its value is the webhook secret. */
    public const SECRET_HEADER = 'X-Bosta-Secret';

    private const MAX_COD = 30000;

    public function __construct(private BostaClient $client, private BostaAreas $areas) {}

    /**
     * Data of the card on the order page, null when the order has nothing to do with Bosta. `area` is set only when the order can be sent now.
     *
     * @return array{shipment:?BostaShipment, blocked:?string, area:?array<string,mixed>, district:?array{id:?string, certain:bool, closed:bool}, waits:bool, phone:?string, address:?string, pieces:int, size:string}|null
     */
    public function card(Order $order): ?array
    {
        $shipment = BostaShipment::query()->with('approver')->firstWhere('order_id', $order->id);
        if (! $shipment && ! BostaSettings::carries($order)) {
            return null;
        }
        $sendable = ! $shipment || $shipment->status === BostaStatus::FAILED || $shipment->inDoubt();
        $blocked = $sendable ? $this->blocked($order) : null;
        $area = $sendable && ! $blocked ? $this->areas->forCity($order->city) : null;
        $district = $area ? $this->areas->district($area, $order->city, $order->address) : null;

        return ['shipment' => $shipment, 'blocked' => $blocked, 'area' => $area, 'district' => $district,
            'waits' => BostaSettings::get('auto') && ! $shipment && $blocked !== 'not_confirmed',
            'phone' => $this->phone($order), 'address' => $area ? $this->address($order) : null, 'pieces' => $this->pieces($order), 'size' => BostaSettings::get('size')];
    }

    /**
     * Creates the delivery. The returned row holds the result: sent, failed (Bosta refused) or unknown.
     *
     * @throws ValidationException when nothing may be sent
     */
    public function send(Order $order, BostaSendData $data, ?int $adminId): BostaShipment
    {
        if ($blocked = $this->blocked($order)) {
            $this->refuse('bosta', __('bosta.blocked.'.$blocked));
        }
        $area = $this->areas->forCity($order->city);
        $district = $area['districts'][$data->districtId] ?? $this->refuse('district_id', __('bosta.errors.district'));
        $sent = ['cod_amount' => $order->cod_amount, 'size' => $data->size, 'city' => $area['ar'], 'district' => $district['zone'].' - '.$district['name']];

        $shipment = BostaShipment::query()->firstWhere('order_id', $order->id);
        $inDoubt = (bool) $shipment?->inDoubt();
        if ($inDoubt && $data->checkedTry !== $shipment->sent_at->timestamp) {
            // a tick about an earlier try says nothing about the newest one, and that page has to be loaded again to show it
            $data->checkedTry ? $this->refuse('bosta', __('bosta.errors.already')) : $this->refuse('checked', __('bosta.errors.check_first'));
        }
        if ($shipment && ! $inDoubt && $shipment->status !== BostaStatus::FAILED) {
            $this->refuse('bosta', __('bosta.errors.already'));
        }
        if ($inDoubt) {
            try {
                if ($found = $this->client->findByReference($order->number)) {
                    return $this->finish($shipment, ['status' => BostaStatus::SENT, ...$found]);
                }
            } catch (BostaException $e) {
                if (! $e->refused) {
                    return $this->finish($shipment, ['status' => BostaStatus::UNKNOWN, 'last_error' => $e->getMessage()]);
                }
                // the search cannot tell: go on, because a person checked and Bosta refuses a second delivery with the same uniqueBusinessReference
            }
        }
        // only now: a delivery the search found keeps who approved it, when, and what was really sent
        $shipment = $this->claim($order, $shipment, $sent, $adminId);
        try {
            return $this->finish($shipment, ['status' => BostaStatus::SENT, ...$this->client->create($this->body($order, $area['name'], $data))]);
        } catch (BostaException $e) {
            // after an unclear try a refusal proves nothing: it can be about the delivery that try did create, which Bosta's search did not list yet
            return $this->finish($shipment, ['status' => $e->refused && ! $inDoubt ? BostaStatus::FAILED : BostaStatus::UNKNOWN, 'last_error' => $e->getMessage()]);
        }
    }

    /** Automatic mode: the same send, only with the switch ON and only when nothing needs a person. Otherwise the card says what the order waits for. */
    public function sendAutomatically(Order $order): void
    {
        if (! BostaSettings::get('auto') || BostaShipment::query()->where('order_id', $order->id)->exists() || $this->blocked($order)) {
            return;
        }
        $district = $this->areas->district($this->areas->forCity($order->city), $order->city, $order->address);
        if ($district['certain']) {
            $this->send($order, new BostaSendData($district['id'], BostaSettings::get('size'), $order->notes), null);
        }
    }

    /**
     * A status update from Bosta. An older one never replaces a newer one, and a shipment we do not know is ignored.
     *
     * @param  array{_id:string, trackingNumber:string|int, state:int, timeStamp:int, type?:?string, businessReference?:?string, exceptionReason?:?string, exceptionCode?:?int}  $event
     */
    public function applyEvent(array $event): void
    {
        $reference = $event['businessReference'] ?? null;
        $shipment = BostaShipment::query()->firstWhere('bosta_id', $event['_id'])
            // sent without a clear answer: its first status update is the proof that the delivery exists
            ?? ($reference ? BostaShipment::query()->whereNull('bosta_id')->whereRelation('order', 'number', $reference)->first() : null);
        if (! $shipment) {
            return;
        }
        BostaShipment::query()->whereKey($shipment->id)->where(fn ($q) => $q->whereNull('last_event_ms')->orWhere('last_event_ms', '<=', $event['timeStamp']))
            ->update(['status' => BostaStatus::SENT, 'bosta_id' => $event['_id'], 'tracking_number' => (string) $event['trackingNumber'], 'state' => $event['state'], 'type' => $event['type'] ?? null,
                'exception_code' => $event['exceptionCode'] ?? null, 'last_error' => ($event['exceptionReason'] ?? null) ? Str::limit($event['exceptionReason'], 400) : null, 'last_event_ms' => $event['timeStamp']]);
    }

    /** Why the order cannot go to Bosta now (key of bosta.blocked), null = it can. The areas come last because they may have to be downloaded. */
    private function blocked(Order $order): ?string
    {
        return match (true) {
            BostaSettings::get('api_key') === '' => 'no_key',
            ! BostaSettings::carries($order) => 'other_company',
            ! in_array($order->status, [OrderStatus::CONFIRMED, OrderStatus::PROCESSING], true) => 'not_confirmed',
            $order->counter_sale => 'counter_sale',   // passes through "confirmed" on its way to delivered, all at the counter
            mb_strlen(trim($order->address)) <= 5 => 'address',
            $this->phone($order) === null => 'phone',
            (float) $order->cod_amount > self::MAX_COD => 'cod',
            $this->areas->all() === [] => 'no_list',
            ! $order->city || ! ($area = $this->areas->forCity($order->city)) => 'city',
            $area['districts'] === [] => 'city_closed',
            default => null,
        };
    }

    /**
     * The one atomic step before the call: only the request that inserts the row, or moves it on from exactly what it read, may send.
     *
     * @throws ValidationException
     */
    private function claim(Order $order, ?BostaShipment $shipment, array $sent, ?int $adminId): BostaShipment
    {
        $claim = ['status' => BostaStatus::SENDING, 'approved_by' => $adminId, 'automatic' => $adminId === null, 'sent_at' => now(), ...$sent];
        if (! $shipment) {
            try {
                return BostaShipment::query()->create(['order_id' => $order->id, ...$claim]);
            } catch (UniqueConstraintViolationException) {
                $this->refuse('bosta', __('bosta.errors.already'));
            }
        }

        return $this->unchanged($shipment)->update($claim) ? $shipment->refresh() : $this->refuse('bosta', __('bosta.errors.already'));
    }

    /** Writes the result, unless a status update from Bosta or another request was faster. */
    private function finish(BostaShipment $shipment, array $result): BostaShipment
    {
        $this->unchanged($shipment)->update($result + ['last_error' => null]);

        return $shipment->refresh();
    }

    /** The row, but only while it still is the try this request read. */
    private function unchanged(BostaShipment $shipment): Builder
    {
        return BostaShipment::query()->whereKey($shipment->id)->where('status', $shipment->status)->where('sent_at', $shipment->sent_at);
    }

    /** @return array<string,mixed> */
    private function body(Order $order, string $city, BostaSendData $data): array
    {
        [$first, $last] = array_pad(explode(' ', Str::squish($order->customer_name), 2), 2, null);

        return array_filter([
            'type' => 10,
            'cod' => (float) $order->cod_amount,
            'specs' => (str_ends_with($data->size, 'Bulky') ? ['packageType' => $data->size] : ['packageType' => 'Parcel', 'size' => $data->size]) + ['packageDetails' => ['itemsCount' => $this->pieces($order)]],
            'receiver' => array_filter(['firstName' => $first, 'lastName' => $last, 'phone' => $this->phone($order)]),
            'dropOffAddress' => ['city' => $city, 'districtId' => $data->districtId, 'firstLine' => $this->address($order)],
            'businessReference' => $order->number,
            'uniqueBusinessReference' => $order->number,
            'notes' => $data->note,
            'businessLocationId' => BostaSettings::get('location_id') ?: null,
            'webhookUrl' => route('webhooks.bosta'),
            'webhookCustomHeaders' => [self::SECRET_HEADER => BostaSettings::get('webhook_secret')],
        ], fn ($v) => $v !== null);
    }

    /** The Egyptian mobile number Bosta needs (01xxxxxxxxx), null when the order has another kind of number. */
    private function phone(Order $order): ?string
    {
        return in_array($order->phone_country_code, [null, '', '+20'], true) ? Phone::normalize((string) $order->customer_phone, 'EG')[0] : null;
    }

    /** What the courier reads, with the city in front: the customer picks it in a field of its own and does not write it again, and Bosta's district can be another place. */
    private function address(Order $order): string
    {
        return $order->city->getTranslation('name', 'ar').' - '.trim($order->address);
    }

    private function pieces(Order $order): int
    {
        return (int) $order->items->sum('quantity');
    }

    /** @throws ValidationException */
    private function refuse(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
