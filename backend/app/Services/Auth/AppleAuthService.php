<?php

namespace App\Services\Auth;

use App\Models\Customer;
use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * "Sign in with Apple" (iOS app): verifies the identity token against Apple's public keys, and, when the Apple key is configured
 * (services.apple), keeps a refresh token so the login can be revoked when the customer deletes the account (App Store rule 5.1.1(v)).
 */
class AppleAuthService
{
    private const ISSUER = 'https://appleid.apple.com';

    /** @return array<string,mixed>|null the verified claims (sub, email, email_verified...) */
    public function verify(string $idToken): ?array
    {
        try {
            $keys = Cache::remember('apple.jwks', 86400, fn () => Http::timeout(8)->get(self::ISSUER.'/auth/keys')->throw()->json());
            $claims = (array) JWT::decode($idToken, JWK::parseKeySet($keys, 'RS256'));
        } catch (Throwable) {
            Cache::forget('apple.jwks');   // Apple rotates keys: refetch next time

            return null;
        }
        $ok = ($claims['iss'] ?? null) === self::ISSUER && in_array($claims['aud'] ?? null, (array) config('services.apple.client_ids'), true) && ! empty($claims['sub']);

        return $ok ? $claims : null;
    }

    /** Authorization code (single use, from the app) -> refresh token, or null when the key is not configured / Apple refuses. */
    public function refreshToken(string $code): ?string
    {
        $res = $this->call('/auth/token', ['grant_type' => 'authorization_code', 'code' => $code]);

        return $res['refresh_token'] ?? null;
    }

    public function revoke(Customer $c): void
    {
        if ($c->apple_refresh_token) {
            $this->call('/auth/revoke', ['token' => $c->apple_refresh_token, 'token_type_hint' => 'refresh_token']);
        }
    }

    private function call(string $path, array $form): ?array
    {
        $cfg = config('services.apple');
        $key = is_file((string) $cfg['private_key']) ? file_get_contents($cfg['private_key']) : null;
        if (! $key || empty($cfg['team_id']) || empty($cfg['key_id'])) {
            return null;
        }
        $client = $cfg['client_ids'][0];
        $secret = JWT::encode(['iss' => $cfg['team_id'], 'iat' => time(), 'exp' => time() + 300, 'aud' => self::ISSUER, 'sub' => $client], $key, 'ES256', $cfg['key_id']);
        try {
            $res = Http::asForm()->timeout(10)->post(self::ISSUER.$path, $form + ['client_id' => $client, 'client_secret' => $secret]);
            if ($res->successful()) {
                return (array) $res->json();
            }
            Log::warning('apple.auth_call_failed', ['path' => $path, 'status' => $res->status(), 'error' => $res->json('error')]);
        } catch (Throwable $e) {
            Log::warning('apple.auth_call_failed', ['path' => $path, 'error' => $e->getMessage()]);
        }

        return null;
    }
}
