<?php

namespace App\Listeners;

use App\Enums\OrderStatus;
use App\Events\OrderStatusChanged;
use App\Models\Setting;
use App\Services\Bosta\BostaSettings;
use App\Services\Bosta\BostaShipments;
use Illuminate\Contracts\Queue\ShouldQueue;

/** Automatic shipping: only while its switch is ON does a confirmed order of the linked company go to Bosta without the button. */
class SendConfirmedOrderToBosta implements ShouldQueue
{
    public bool $afterCommit = true;

    public int $tries = 1;   // a second try could be a second paid delivery

    public function __construct(private BostaShipments $shipments) {}

    public function shouldQueue(OrderStatusChanged $event): bool
    {
        return $event->to === OrderStatus::CONFIRMED && BostaSettings::get('auto') && BostaSettings::carries($event->order);
    }

    public function handle(OrderStatusChanged $event): void
    {
        Setting::flush();   // a queue worker keeps settings between jobs: a switch turned OFF meanwhile must count
        $this->shipments->sendAutomatically($event->order);
    }
}
