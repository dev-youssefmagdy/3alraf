<?php

namespace App\Http\Controllers\Webhook;

use App\Http\Controllers\Controller;
use App\Services\Bosta\BostaSettings;
use App\Services\Bosta\BostaShipments;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * POST /webhooks/bosta: Bosta tells that the state of a delivery changed. Bosta does not sign its calls, so each delivery is created with a secret
 * header that comes back here. Only the shipment row changes, never the order.
 */
class BostaWebhookController extends Controller
{
    public function __invoke(Request $request, BostaShipments $shipments): JsonResponse
    {
        $secret = BostaSettings::get('webhook_secret');
        abort_unless($secret !== '' && hash_equals($secret, (string) $request->header(BostaShipments::SECRET_HEADER)), 401);

        $event = Validator::make($request->all(), [
            '_id' => ['required', 'string', 'max:64'],
            'trackingNumber' => ['required', 'regex:/^[\w-]{1,64}$/'],   // Bosta's own examples send a number
            'state' => ['required', 'integer', 'between:0,65535'],
            'timeStamp' => ['required', 'integer', 'min:1'],
            'type' => ['nullable', 'string', 'max:30'],
            'businessReference' => ['nullable', 'string', 'max:64'],
            'exceptionReason' => ['nullable', 'string'],
            'exceptionCode' => ['nullable', 'integer', 'between:0,65535'],
        ]);
        if ($event->fails()) {
            return response()->json(['success' => false], 422);   // validate() would answer Bosta with a redirect
        }
        $shipments->applyEvent($event->validated());

        return $this->ok();
    }
}
