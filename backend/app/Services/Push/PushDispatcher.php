<?php

namespace App\Services\Push;

use App\Models\Device;

/** Sends a push notification to a device. Implementations: LogPushDispatcher (default, no-op), FcmPushDispatcher (MOBILE_PUSH_DRIVER=fcm). */
interface PushDispatcher
{
    /**
     * @param  array<string,string>  $data
     * @return bool delivered to the push service
     */
    public function send(Device $device, string $title, string $body, array $data = []): bool;
}
