<?php

namespace App\Http\Controllers\Webhook;

use App\Http\Controllers\Controller;
use App\Services\Support\SupportInbox;
use App\Services\Support\SupportSettings;
use Illuminate\Http\Request;

/**
 * Meta (Facebook Page + Instagram) webhooks for the support inbox. GET = Meta's one-time URL verification (hub.challenge echoed when the verify
 * token matches). POST = events, accepted only with a valid X-Hub-Signature-256 (HMAC-SHA256 of the raw body with the app secret).
 * Storing is quick and idempotent; the AI runs on the queue, so Meta always gets its 200 in time.
 */
class MetaWebhookController extends Controller
{
    public function verify(Request $r)
    {
        $token = SupportSettings::get('verify_token');
        abort_unless($r->query('hub_mode') === 'subscribe' && $token !== '' && hash_equals($token, (string) $r->query('hub_verify_token')), 403);

        return response((string) $r->query('hub_challenge'), 200)->header('Content-Type', 'text/plain');
    }

    public function receive(Request $r, SupportInbox $inbox)
    {
        $secret = SupportSettings::get('app_secret');
        abort_unless($secret !== '' && hash_equals('sha256='.hash_hmac('sha256', $r->getContent(), $secret), (string) $r->header('X-Hub-Signature-256')), 401);
        $inbox->ingest((array) $r->json()->all());

        return response('EVENT_RECEIVED', 200);
    }
}
