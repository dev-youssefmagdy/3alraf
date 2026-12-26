<?php

namespace App\Services\Social;

use App\Models\SocialAccount;
use App\Models\SocialPost;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Connect, test, refresh and disconnect the three accounts. Every token is checked against the platform BEFORE it is saved, so a saved
 * account is a working account. Meta: a long-lived (System User) token + Page id; Instagram reuses the Facebook token unless its own is given.
 * TikTok: OAuth (Login Kit) with the app's client key / secret; access tokens last 24 h and are refreshed from the refresh token.
 */
class SocialConnections
{
    /** Cache key: social:hand-over-facebook leaves Meta alone while it is set, for an hour when Meta answers one of the codes below. */
    public const META_PAUSED = 'social:meta-paused';

    /** Graph error codes that ask to stop and wait: call limits (app, user, Page, custom) and a temporary block (368). */
    private const META_LIMIT_CODES = [4, 17, 32, 341, 368, 613, 80001];

    public function graph(string $path, array $query = [], string $method = 'get', ?string $token = null): array
    {
        $url = config('social.graph_url').'/'.config('social.graph_version').'/'.ltrim($path, '/');
        $req = Http::timeout(config('social.timeout'))->acceptJson()->withToken((string) $token);
        try {
            $r = $method === 'post' ? $req->asForm()->post($url, $query) : $req->get($url, $query);
        } catch (ConnectionException $e) {
            throw new ConnectionException(Str::before($e->getMessage(), ' for http'));   // the rest is the address with the Page's id: not for the log or the post
        }

        return $this->json($r, 'Meta');
    }

    /** Facebook fetches a reel's file from its public address. Not a Graph call: its own host and headers. */
    public function uploadReel(string $videoId, string $fileUrl, string $token): void
    {
        try {
            $r = Http::timeout(config('social.timeout'))->acceptJson()->withHeaders(['Authorization' => 'OAuth '.$token, 'file_url' => $fileUrl])
                ->post('https://rupload.facebook.com/video-upload/'.config('social.graph_version').'/'.$videoId);
        } catch (ConnectionException $e) {
            throw new ConnectionException(Str::before($e->getMessage(), ' for http'));
        }
        $this->json($r, 'Meta');
    }

    /**
     * Facebook Page: verifies the token can see the Page, keeps the Page token when Meta returns one, finds the linked Instagram account.
     * Another Page than before: what the first one holds for later still goes out there, so those posts are failed until a person has
     * deleted them there and presses Retry. Back in the queue by themselves they would go out on both Pages.
     */
    public function connectFacebook(string $pageId, string $token, ?int $by): SocialAccount
    {
        $page = $this->graph($pageId, ['fields' => 'id,name,access_token,instagram_business_account{id,username}'], token: $token);
        $acc = SocialAccount::for('facebook');
        if ($acc->account_id && $acc->account_id !== (string) $page['id']) {
            SocialPost::query()->where('platform', 'facebook')->where('status', 'scheduled')->whereNotNull('external_id')->where('scheduled_at', '>', now())
                ->update(['status' => 'failed', 'error' => __('marketing.social.errors.on_previous_page')]);
        }
        $acc->fill(['status' => 'connected', 'account_id' => (string) $page['id'], 'account_name' => $page['name'] ?? null, 'connected_by' => $by,
            'credentials' => ['access_token' => $page['access_token'] ?? $token, 'user_token' => $token],
            'settings' => [...($acc->settings ?? []), 'instagram_user_id' => $page['instagram_business_account']['id'] ?? null, 'instagram_username' => $page['instagram_business_account']['username'] ?? null],
            'token_expires_at' => null, 'last_checked_at' => now(), 'last_error' => null])->save();

        return $acc;
    }

    /** Instagram professional account linked to the Page. Id and token default to what the Facebook connection found. */
    public function connectInstagram(?string $igUserId, ?string $token, ?int $by): SocialAccount
    {
        $fb = SocialAccount::for('facebook');
        $token = $token ?: $fb->credential('user_token') ?: $fb->credential('access_token');
        $igUserId = $igUserId ?: $fb->setting('instagram_user_id');
        if (! $igUserId && $token && $fb->account_id) {
            // Instagram may have been linked to the Page after Facebook was connected: ask the Page again and remember it.
            $page = $this->graph($fb->account_id, ['fields' => 'instagram_business_account{id,username}'], token: $token);
            $igUserId = $page['instagram_business_account']['id'] ?? null;
            if ($igUserId) {
                $fb->refresh();   // the switch may have been used while Meta was asked
                $fb->update(['settings' => [...($fb->settings ?? []), 'instagram_user_id' => $igUserId, 'instagram_username' => $page['instagram_business_account']['username'] ?? null]]);
            }
        }
        if (! $token || ! $igUserId) {
            throw new SocialException(__('marketing.social.errors.instagram_needs_facebook'));
        }
        $ig = $this->graph($igUserId, ['fields' => 'id,username,name'], token: $token);
        $acc = SocialAccount::for('instagram');
        $acc->fill(['status' => 'connected', 'account_id' => (string) $ig['id'], 'account_name' => '@'.($ig['username'] ?? $ig['id']), 'connected_by' => $by,
            'credentials' => ['access_token' => $token], 'token_expires_at' => null, 'last_checked_at' => now(), 'last_error' => null])->save();

        return $acc;
    }

    /** Step 1 of TikTok OAuth: store the app keys (encrypted), return the TikTok consent URL with a one-time state. */
    public function tiktokAuthorizeUrl(string $clientKey, string $clientSecret, array $settings, string $redirect): string
    {
        $state = Str::random(40);
        $acc = SocialAccount::for('tiktok');
        $acc->fill(['credentials' => [...($acc->credentials ?? []), 'client_key' => $clientKey, 'client_secret' => $clientSecret, 'state' => $state],
            'settings' => [...($acc->settings ?? []), ...$settings], 'status' => $acc->status ?: 'disconnected'])->save();

        return config('social.tiktok_auth_url').'?'.http_build_query(['client_key' => $clientKey, 'scope' => config('social.tiktok_scopes'),
            'response_type' => 'code', 'redirect_uri' => $redirect, 'state' => $state]);
    }

    /** Step 2: the callback exchanges the code for tokens (state must match, one use). */
    public function tiktokCallback(string $code, string $state, string $redirect, ?int $by): SocialAccount
    {
        $acc = SocialAccount::for('tiktok');
        $c = $acc->credentials ?? [];
        if (! $acc->exists || ! isset($c['state']) || ! hash_equals($c['state'], $state)) {
            throw new SocialException(__('marketing.social.errors.bad_state'));
        }
        unset($c['state']);
        $acc->credentials = $c;
        $acc->save();
        $t = $this->tiktokToken(['client_key' => $c['client_key'], 'client_secret' => $c['client_secret'], 'code' => $code, 'grant_type' => 'authorization_code', 'redirect_uri' => $redirect]);
        $this->storeTiktokToken($acc, $t, $by);

        return $this->testTiktok($acc);
    }

    public function test(SocialAccount $acc): SocialAccount
    {
        try {
            match ($acc->platform) {
                'facebook' => $this->graph($acc->account_id, ['fields' => 'id,name'], token: $acc->credential('access_token')),
                'instagram' => $this->graph($acc->account_id, ['fields' => 'id,username'], token: $acc->credential('access_token')),
                'tiktok' => $this->testTiktok($acc),
            };
            $acc->fill(['status' => 'connected', 'last_error' => null]);
        } catch (SocialException $e) {
            $acc->fill(['status' => 'error', 'last_error' => $e->getMessage()]);
        }
        $acc->last_checked_at = now();
        $acc->save();

        return $acc;
    }

    public function disconnect(SocialAccount $acc): void
    {
        $acc->fill(['status' => 'disconnected', 'credentials' => null, 'token_expires_at' => null, 'last_error' => null])->save();
    }

    /**
     * Automatic posting on / off (off = manual: a person uploads the posts). It is kept when the account is connected again, so a new account
     * does not start with the posts that waited for the old one. Turned on again, the posts whose time has passed wait for Retry: a backlog
     * must not go out at once. Turned off again, they are back in the queue: a wrong click on the switch can be undone.
     */
    public function setAutomatic(SocialAccount $acc, bool $on): void
    {
        DB::transaction(function () use ($acc, $on) {
            $posts = SocialPost::query()->where('platform', $acc->platform);
            if ($on && $acc->isManual()) {
                $posts->where('status', 'queued')->where('scheduled_at', '<=', now())
                    ->update(['status' => 'failed', 'error' => __('marketing.social.errors.passed_while_manual')]);
            } elseif (! $on) {
                $posts->where('status', 'failed')->whereIn('error', self::passedWhileManual())->update(['status' => 'queued', 'error' => null]);
            }
            $acc->fill(['settings' => [...($acc->settings ?? []), 'manual' => ! $on]])->save();
        });
    }

    /**
     * The reason setAutomatic() writes on a post, in both languages of the panel. Such a `failed` post was never sent.
     *
     * @return list<string>
     */
    public static function passedWhileManual(): array
    {
        return [__('marketing.social.errors.passed_while_manual', locale: 'ar'), __('marketing.social.errors.passed_while_manual', locale: 'en')];
    }

    /** A valid TikTok access token, refreshed when it expires in the next 5 minutes. */
    public function tiktokAccessToken(SocialAccount $acc): string
    {
        if ($acc->token_expires_at && $acc->token_expires_at->lte(now()->addMinutes(5))) {
            $c = $acc->credentials ?? [];
            $t = $this->tiktokToken(['client_key' => $c['client_key'] ?? '', 'client_secret' => $c['client_secret'] ?? '', 'grant_type' => 'refresh_token', 'refresh_token' => $c['refresh_token'] ?? '']);
            $this->storeTiktokToken($acc, $t, $acc->connected_by);
        }

        return (string) $acc->credential('access_token');
    }

    public function tiktok(string $path, array $body, SocialAccount $acc): array
    {
        $r = Http::timeout(config('social.timeout'))->acceptJson()->withToken($this->tiktokAccessToken($acc))->asJson()
            ->post(config('social.tiktok_url').'/'.ltrim($path, '/'), (object) $body);
        $j = $this->json($r, 'TikTok');
        if (($j['error']['code'] ?? 'ok') !== 'ok') {
            // TikTok reuses one generic message for many rules; the code (e.g. unaudited_client_can_only_post_to_private_accounts) says which.
            throw new SocialException('TikTok ['.$j['error']['code'].']: '.($j['error']['message'] ?? ''));
        }

        return $j['data'] ?? [];
    }

    private function testTiktok(SocialAccount $acc): SocialAccount
    {
        $r = Http::timeout(config('social.timeout'))->acceptJson()->withToken($this->tiktokAccessToken($acc))
            ->get(config('social.tiktok_url').'/v2/user/info/', ['fields' => 'open_id,display_name']);
        $u = $this->json($r, 'TikTok')['data']['user'] ?? [];
        $acc->fill(['status' => 'connected', 'account_id' => $u['open_id'] ?? $acc->account_id, 'account_name' => $u['display_name'] ?? $acc->account_name,
            'last_checked_at' => now(), 'last_error' => null])->save();

        return $acc;
    }

    private function tiktokToken(array $form): array
    {
        $r = Http::timeout(config('social.timeout'))->asForm()->acceptJson()->post(config('social.tiktok_url').'/v2/oauth/token/', $form);
        $j = $this->json($r, 'TikTok');
        if (empty($j['access_token'])) {
            throw new SocialException('TikTok: '.($j['error_description'] ?? $j['error'] ?? 'no access token'));
        }

        return $j;
    }

    private function storeTiktokToken(SocialAccount $acc, array $t, ?int $by): void
    {
        $acc->fill(['status' => 'connected', 'account_id' => $t['open_id'] ?? $acc->account_id, 'connected_by' => $by,
            'credentials' => [...($acc->credentials ?? []), 'access_token' => $t['access_token'], 'refresh_token' => $t['refresh_token'] ?? $acc->credential('refresh_token')],
            'token_expires_at' => now()->addSeconds((int) ($t['expires_in'] ?? 86400))])->save();
    }

    /** JSON body or a SocialException carrying the platform's own error text (tokens are never part of it) and the HTTP status as its code. */
    private function json(Response $r, string $who): array
    {
        $j = (array) $r->json();
        if ($r->failed() || isset($j['error']['message']) && $who === 'Meta') {
            if (in_array($j['error']['code'] ?? null, self::META_LIMIT_CODES, true)) {
                Cache::put(self::META_PAUSED, true, now()->addHour());
            }
            $msg = $j['error']['message'] ?? $j['error_description'] ?? $j['error']['code'] ?? $j['debug_info']['message'] ?? ('HTTP '.$r->status());
            $code = is_string($j['error']['code'] ?? null) && $j['error']['code'] !== $msg ? ' ['.$j['error']['code'].']' : '';
            $e = new SocialException($who.$code.': '.(is_string($msg) ? $msg : json_encode($msg)), $r->status());
            $e->graphCode = is_int($j['error']['code'] ?? null) ? $j['error']['code'] : null;
            throw $e;
        }

        return $j;
    }
}
