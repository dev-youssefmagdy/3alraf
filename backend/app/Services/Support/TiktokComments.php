<?php

namespace App\Services\Support;

use App\Models\Setting;
use App\Services\Social\SocialException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Comments on our own TikTok videos through TikTok's Social MCP server: OAuth with PKCE (the owner signs in at TikTok), JSON-RPC tool calls.
 * The app registers itself there once, no developer app is needed. The connection is the encrypted `support_tiktok` setting; TikTok offers its
 * tools by country and account, so `error` can also say that the comment tools are missing, and then nothing is asked again until a new sign-in.
 *
 * Docs: https://business-api.tiktok.com/portal/docs/tiktok-social-mcp-server/v1.3
 */
class TiktokComments
{
    private const SERVER = 'https://business-api.tiktok.com/open_mcp/tt-ads-mcp-organic-social';

    private const TOOLS = ['account_user_post_list_get', 'account_user_comment_list_get', 'account_user_comment_reply_create'];

    /** @return array{client_id: string, redirect: string, access_token: string, refresh_token: string, expires_at: int, since: ?int, error: ?string} */
    public static function state(): array
    {
        return (array) Setting::get('support_tiktok', []) + ['client_id' => '', 'redirect' => '', 'access_token' => '', 'refresh_token' => '', 'expires_at' => 0, 'since' => null, 'error' => null];
    }

    public static function save(array $changes): void
    {
        Setting::put('support_tiktok', [...self::state(), ...$changes], true);
    }

    /** TikTok's consent page. `$state` and `$verifier` come back with the answer (connect()). */
    public function authorizeUrl(string $redirect, string $state, string $verifier): string
    {
        $s = self::state();
        if ($s['client_id'] === '' || $s['redirect'] !== $redirect) {
            $r = $this->http(fn ($http) => $http->asJson()->post($this->endpoint('registration'), ['client_name' => (string) config('app.name'), 'redirect_uris' => [$redirect],
                'token_endpoint_auth_method' => 'none', 'grant_types' => ['authorization_code', 'refresh_token'], 'response_types' => ['code']]));
            self::save($s = ['client_id' => (string) ($r['client_id'] ?? throw new SocialException('TikTok: no client_id')), 'redirect' => $redirect] + $s);
        }

        return $this->endpoint('authorization').'?'.http_build_query(['response_type' => 'code', 'resource' => self::SERVER, 'client_id' => $s['client_id'], 'redirect_uri' => $redirect, 'state' => $state,
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='), 'code_challenge_method' => 'S256']);
    }

    /** Keeps the tokens and looks at once whether TikTok gives this account the comment tools. */
    public function connect(string $code, string $verifier): void
    {
        $this->token(['grant_type' => 'authorization_code', 'code' => $code, 'code_verifier' => $verifier, 'redirect_uri' => self::state()['redirect']]);
        self::save(['since' => null, 'error' => null]);
        $has = array_column($this->rpc('tools/list')['tools'] ?? [], 'name');
        if (array_diff(self::TOOLS, $has)) {
            self::save(['error' => 'no_tools']);
        }
    }

    public function disconnect(): void
    {
        $s = self::state();
        self::save(['access_token' => '', 'refresh_token' => '', 'expires_at' => 0, 'since' => null, 'error' => null]);
        foreach (array_filter(['refresh_token' => $s['refresh_token'], 'access_token' => $s['access_token']]) as $type => $token) {
            rescue(fn () => Http::timeout(15)->asForm()->post($this->endpoint('revocation'), ['token' => $token, 'token_type_hint' => $type, 'client_id' => $s['client_id']]), report: false);
        }
    }

    /** @return list<array<string, mixed>> the latest videos: item_id, caption */
    public function videos(): array
    {
        return array_values($this->call('account_user_post_list_get', ['fields' => ['item_id', 'caption', 'create_time'], 'max_count' => 20])['videos'] ?? []);
    }

    /** @return list<array<string, mixed>> the newest public comments of a video, each with up to three of its replies */
    public function comments(string $videoId): array
    {
        return array_values($this->call('account_user_comment_list_get', ['video_id' => $videoId, 'status' => 'PUBLIC', 'include_replies' => true, 'sort_field' => 'create_time', 'sort_order' => 'desc', 'max_count' => 30])['comments'] ?? []);
    }

    public function reply(string $videoId, string $commentId, string $text): string
    {
        return (string) ($this->call('account_user_comment_reply_create', ['video_id' => $videoId, 'comment_id' => $commentId, 'text' => mb_substr($text, 0, 1000)])['comment_id'] ?? '');
    }

    private function call(string $tool, array $arguments): array
    {
        $r = $this->rpc('tools/call', ['name' => $tool, 'arguments' => $arguments]);
        $text = (string) ($r['content'][0]['text'] ?? '');
        $d = json_decode($text, true);
        if (($r['isError'] ?? false) || ! is_array($d) || (int) ($d['code'] ?? 0) !== 0) {
            throw new SocialException('TikTok: '.Str::limit((string) ($d['message'] ?? $text), 300));
        }

        return (array) ($d['data'] ?? []);
    }

    private function rpc(string $method, array $params = []): array
    {
        $r = $this->http(fn ($http) => $http->withToken($this->accessToken())->asJson()->withHeaders(['Accept' => 'application/json, text/event-stream'])
            ->post(self::SERVER, ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params ?: (object) []]));
        if (isset($r['error'])) {
            throw new SocialException('TikTok: '.Str::limit((string) ($r['error']['message'] ?? json_encode($r['error'])), 300));
        }

        return (array) ($r['result'] ?? []);
    }

    /** A valid token, refreshed when it ends in the next 5 minutes. One at a time: a refresh can replace the refresh token. */
    private function accessToken(): string
    {
        return Cache::lock('support:tiktok:token', 40)->block(30, function () {
            Setting::flush();
            $s = self::state();
            if ($s['access_token'] === '') {
                throw new SocialException(__('support.tiktok.errors.not_connected'));
            }
            if ($s['expires_at'] < now()->addMinutes(5)->timestamp) {
                $this->token(['grant_type' => 'refresh_token', 'refresh_token' => $s['refresh_token']]);
            }

            return self::state()['access_token'];
        });
    }

    private function token(array $form): void
    {
        $r = $this->http(fn ($http) => $http->asForm()->post($this->endpoint('token'), $form + ['client_id' => self::state()['client_id']]));
        if (! is_string($r['access_token'] ?? null)) {
            throw new SocialException('TikTok: no access token');
        }
        self::save(['access_token' => $r['access_token'], 'expires_at' => now()->timestamp + (int) ($r['expires_in'] ?? 86400)] + array_filter(['refresh_token' => $r['refresh_token'] ?? null]));
    }

    /** TikTok asks clients to read the addresses instead of keeping them. */
    private function endpoint(string $name): string
    {
        return (string) ($this->http(fn ($http) => $http->get(self::SERVER.'/oauth/.well-known/openid-configuration'))[$name.'_endpoint'] ?? throw new SocialException('TikTok: no '.$name.' address'));
    }

    /** One request; a 401 means that the sign-in is over (revoked, or a year old). */
    private function http(callable $send): array
    {
        try {
            $r = $send(Http::timeout(30)->acceptJson());
        } catch (ConnectionException $e) {
            throw new SocialException('TikTok: '.$e->getMessage());
        }
        // the server may also answer as an event stream: the last `data:` line is the answer
        $j = (array) ($r->json() ?? json_decode(Str::afterLast("\n".$r->body(), "\ndata:"), true));
        if ($r->status() === 401 || ($j['error'] ?? null) === 'invalid_grant') {
            self::save(['error' => 'signed_out']);
            throw new SocialException(__('support.tiktok.errors.signed_out'));
        }
        if ($r->failed()) {
            throw new SocialException('TikTok HTTP '.$r->status().': '.Str::limit((string) ($j['error_description'] ?? $j['message'] ?? $j['error']['message'] ?? ''), 300));
        }

        return $j;
    }
}
