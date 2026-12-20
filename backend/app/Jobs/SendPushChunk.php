<?php

namespace App\Jobs;

use App\Models\Device;
use App\Models\PushCampaign;
use App\Services\Push\PushDispatcher;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Sends one campaign to a chunk of devices, each in its own language. */
class SendPushChunk implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;   // never re-send a half-delivered chunk

    public int $timeout = 600;   // 50 devices x 10 s worst case; the worker default (60 s) would kill a slow chunk half-way

    /** @param list<int> $deviceIds */
    public function __construct(public int $campaignId, public array $deviceIds) {}

    public function handle(PushDispatcher $push): void
    {
        $c = PushCampaign::find($this->campaignId);
        if (! $c) {
            return;
        }
        $sent = $failed = 0;
        foreach (Device::whereKey($this->deviceIds)->get() as $d) {
            $locale = $d->locale ?: config('app.locale');
            $ok = $push->send($d, $c->getTranslation('title', $locale), $c->getTranslation('body', $locale), array_filter(['url' => $c->url, 'campaign_id' => (string) $c->id]));
            $ok ? $sent++ : $failed++;
        }
        $c->increment('sent_count', $sent);
        $c->increment('failed_count', $failed);
    }
}
