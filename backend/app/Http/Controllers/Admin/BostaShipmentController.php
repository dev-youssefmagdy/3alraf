<?php

namespace App\Http\Controllers\Admin;

use App\DTOs\Orders\BostaSendData;
use App\Enums\BostaStatus;
use App\Exceptions\BostaException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\BostaShipmentRequest;
use App\Models\BostaShipment;
use App\Models\Order;
use App\Services\Bosta\BostaClient;
use App\Services\Bosta\BostaShipments;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;

class BostaShipmentController extends Controller implements HasMiddleware
{
    public static function middleware(): array
    {
        return [new Middleware('can:orders.edit', only: ['store']), new Middleware('can:orders.view', only: ['label'])];
    }

    /** The approval: a person confirmed the window, so this one order goes to Bosta now. */
    public function store(BostaShipmentRequest $request, BostaShipments $shipments, int $id): JsonResponse
    {
        $shipment = $shipments->send(Order::query()->with(['items', 'city'])->findOrFail($id), BostaSendData::fromRequest($request), auth('admin')->id());
        $sent = $shipment->status === BostaStatus::SENT;

        // every outcome is explained by the card, which a phone shows far down the order page. `t` makes the address new, because the browser does not load a page
        // again when only the part after # differs
        return $this->ok($sent ? __('bosta.sent', ['number' => $shipment->tracking_number]) : null, route('admin.orders.show', [$id, 't' => time()]).'#bosta-card', ['status' => $shipment->status->value]);
    }

    /** Bosta's airway bill (PDF) for the parcel. */
    public function label(BostaClient $client, int $id)
    {
        $shipment = BostaShipment::query()->where('order_id', $id)->whereNotNull('tracking_number')->firstOrFail();
        try {
            $pdf = $client->airwayBill($shipment->tracking_number);
        } catch (BostaException $e) {
            return redirect()->route('admin.orders.show', $id)->with('bosta_error', $e->getMessage())->withFragment('bosta-card');
        }

        return response($pdf, 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="bosta-'.$id.'.pdf"']);
    }
}
