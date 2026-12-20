<?php

namespace App\Services\Push;

use App\Models\Device;
use Firebase\JWT\JWT;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/** Firebase Cloud Messaging (HTTP v1). Credentials = the service-account JSON at config services.firebase.credentials. */
class FcmPushDispatcher implements PushDispatcher
{
    public function send(Device $device, string $title, string $body, array $data = []): bool
    {
        $sa = $this->serviceAccount();
        $url = $data['url'] ?? null;
        try {
            $res = Http::withToken($this->accessToken($sa))->timeout(10)
                ->post("https://fcm.googleapis.com/v1/projects/{$sa['project_id']}/messages:send", ['message' => array_filter([
                    'token' => $device->token,
                    'notification' => ['title' => $title, 'body' => $body],
                    'data' => $data ?: null,
                    'webpush' => $url ? ['fcm_options' => ['link' => $url]] : null,
                    'apns' => ['payload' => ['aps' => ['sound' => 'default']]],
                ])]);
        } catch (ConnectionException $e) {
            // one network blip must not abort the rest of the chunk
            Log::warning('push.fcm_unreachable', ['device_id' => $device->id, 'error' => $e->getMessage()]);

            return false;
        }
        if ($res->successful()) {
            return true;
        }
        // uninstalled app / revoked browser permission (404) or a junk token posted to the public devices API (400): dead for good
        if (in_array($res->json('error.details.0.errorCode'), ['UNREGISTERED', 'INVALID_ARGUMENT'], true) || $res->status() === 404) {
            $device->delete();
        } else {
            Log::warning('push.fcm_failed', ['device_id' => $device->id, 'status' => $res->status(), 'error' => $res->json('error.message')]);
        }

        return false;
    }

    private function serviceAccount(): array
    {
        $path = (string) config('services.firebase.credentials');
        $sa = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
        if (! is_array($sa) || empty($sa['private_key']) || empty($sa['client_email']) || empty($sa['project_id'])) {
            throw new RuntimeException("Firebase service account file missing or invalid: {$path}");
        }

        return $sa;
    }

    private function accessToken(array $sa): string
    {
        return Cache::remember('fcm.access_token.'.md5($sa['client_email']), 3300, function () use ($sa) {
            $now = time();
            $jwt = JWT::encode([
                'iss' => $sa['client_email'], 'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
                'aud' => 'https://oauth2.googleapis.com/token', 'iat' => $now, 'exp' => $now + 3600,
            ], $sa['private_key'], 'RS256');

            return (string) Http::asForm()->timeout(15)->post('https://oauth2.googleapis.com/token', [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => $jwt,
            ])->throw()->json('access_token');
        });
    }
}
