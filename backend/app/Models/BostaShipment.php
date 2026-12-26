<?php

namespace App\Models;

use App\Enums\BostaStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/** The one Bosta delivery of an order: what was sent, who approved it, and the last state Bosta reported. Written only by App\Services\Bosta\BostaShipments. */
class BostaShipment extends Model
{
    /** States after which the delivery is over: delivered, returned, terminated, cancelled, back in stock, lost, damaged, archived. */
    private const CLOSED = [45, 46, 48, 49, 60, 100, 101, 104];

    protected $fillable = ['order_id', 'status', 'bosta_id', 'tracking_number', 'state', 'type', 'exception_code', 'last_error', 'cod_amount', 'size', 'city', 'district', 'approved_by', 'automatic', 'sent_at', 'last_event_ms'];

    protected function casts(): array
    {
        return ['status' => BostaStatus::class, 'cod_amount' => 'decimal:2', 'automatic' => 'bool', 'sent_at' => 'datetime'];
    }

    public function order()
    {
        return $this->belongsTo(Order::class);
    }

    public function approver()
    {
        return $this->belongsTo(Admin::class, 'approved_by');
    }

    /** The delivery may exist without us knowing: no clear answer, or the process stopped while it waited (a call never takes 2 minutes). */
    public function inDoubt(): bool
    {
        return $this->status === BostaStatus::UNKNOWN || ($this->status === BostaStatus::SENDING && $this->sent_at->lt(now()->subMinutes(2)));
    }

    public function isClosed(): bool
    {
        return in_array($this->state, self::CLOSED, true);
    }

    /** When Bosta last reported a state, in the shop's timezone like every other date (its milliseconds alone would read as UTC). */
    public function lastEventAt(): ?Carbon
    {
        return $this->last_event_ms ? Carbon::createFromTimestampMs($this->last_event_ms, config('app.timezone')) : null;
    }

    public function stateLabel(): string
    {
        // RTO = the parcel goes back to the store, and the same numbers then mean the way back: 41 is "on its way to you", not "out for delivery"
        $returning = $this->type === 'RTO' && $this->state !== 46;   // 46 says itself that it is back
        $label = (($returning ? __('bosta.return_states') : []) + __('bosta.states'))[$this->state ?? ''] ?? __('bosta.state_other', ['code' => $this->state ?? '-']);

        return $returning ? __('bosta.returning', ['state' => $label]) : $label;
    }

    /** Why Bosta refused the order or could not deliver it: our own words for the reasons it documents, else its sentence. */
    public function reason(): ?string
    {
        return __('bosta.exceptions')[$this->exception_code ?? ''] ?? $this->last_error;
    }

    public function trackingUrl(): string
    {
        return 'https://bosta.co/'.(app()->getLocale() === 'ar' ? 'ar' : 'en').'-eg/tracking-shipments?shipment-number='.rawurlencode((string) $this->tracking_number);
    }
}
