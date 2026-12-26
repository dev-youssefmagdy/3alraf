<?php

namespace App\Http\Controllers\Marketer;

use App\Http\Controllers\Controller;
use App\Jobs\PublishSocialPostJob;
use App\Models\SocialAccount;
use App\Models\SocialPost;
use App\Services\Social\SocialConnections;
use App\Services\Social\SocialException;
use App\Services\Social\SocialPublisher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Social → Accounts (connect / test / disconnect Instagram, Facebook, TikTok + a setup guide per platform) and Social → Published posts.
 * Tokens are validated against the platform before they are stored (encrypted) and are never rendered back.
 * Perms: social.view (pages), social.connect (account changes), social.publish (retry a failed post, record one uploaded by hand).
 */
class SocialController extends Controller
{
    public function __construct(private SocialConnections $c) {}

    public function accounts()
    {
        $accounts = collect(config('social.platforms'))->mapWithKeys(fn ($p) => [$p => SocialAccount::for($p)]);

        return view('marketer.social.accounts', ['accounts' => $accounts, 'tiktokRedirect' => route('marketer.social.tiktok.callback')]);
    }

    public function guide(string $platform)
    {
        return view('marketer.social.guide', ['platform' => $platform, 'tiktokRedirect' => route('marketer.social.tiktok.callback')]);
    }

    public function connectFacebook(Request $r): JsonResponse
    {
        $v = $r->validate(['page_id' => ['required', 'regex:/^\d{5,30}$/'], 'access_token' => ['required', 'string', 'min:20', 'max:1000']]);

        return $this->attempt(fn () => $this->c->connectFacebook($v['page_id'], trim($v['access_token']), $r->user('marketer')->id));
    }

    public function connectInstagram(Request $r): JsonResponse
    {
        $v = $r->validate(['ig_user_id' => ['nullable', 'regex:/^\d{5,30}$/'], 'ig_access_token' => ['nullable', 'string', 'min:20', 'max:1000']]);

        return $this->attempt(fn () => $this->c->connectInstagram($v['ig_user_id'] ?? null, isset($v['ig_access_token']) ? trim($v['ig_access_token']) : null, $r->user('marketer')->id));
    }

    /** Saves the TikTok app keys and sends the browser to TikTok's consent screen (ajax-form follows `redirect`). */
    public function connectTiktok(Request $r): JsonResponse
    {
        $v = $r->validate(['client_key' => ['required', 'string', 'max:100'], 'client_secret' => ['required', 'string', 'max:200'],
            'privacy_level' => ['required', Rule::in(['SELF_ONLY', 'MUTUAL_FOLLOW_FRIENDS', 'FOLLOWER_OF_CREATOR', 'PUBLIC_TO_EVERYONE'])],
            'mode' => ['required', Rule::in(['direct', 'inbox'])]]);
        $url = $this->c->tiktokAuthorizeUrl(trim($v['client_key']), trim($v['client_secret']), ['privacy_level' => $v['privacy_level'], 'mode' => $v['mode']],
            route('marketer.social.tiktok.callback'));

        return $this->ok(__('marketing.social.redirecting'), $url);
    }

    public function tiktokCallback(Request $r)
    {
        $back = redirect()->route('marketer.social.accounts');
        if ($r->filled('error') || ! $r->filled('code') || ! $r->filled('state')) {
            return $back->with('error', __('marketing.social.errors.tiktok_denied', ['e' => (string) $r->input('error_description', $r->input('error', '-'))]));
        }
        try {
            $this->c->tiktokCallback((string) $r->input('code'), (string) $r->input('state'), route('marketer.social.tiktok.callback'), $r->user('marketer')->id);
        } catch (SocialException $e) {
            return $back->with('error', $e->getMessage());
        }

        return $back->with('success', __('marketing.social.connected', ['platform' => 'TikTok']));
    }

    public function test(string $platform): JsonResponse
    {
        $acc = SocialAccount::for($platform);
        if (! $acc->exists || $acc->status === 'disconnected') {
            return response()->json(['success' => false, 'message' => __('marketing.social.errors.not_connected', ['platform' => $platform])], 422);
        }
        $acc = $this->c->test($acc);

        return $acc->status === 'connected' ? $this->ok(__('marketing.social.test_ok'), route('marketer.social.accounts'))
            : response()->json(['success' => false, 'message' => $acc->last_error], 422);
    }

    public function disconnect(string $platform): JsonResponse
    {
        $this->c->disconnect(SocialAccount::for($platform));

        return $this->ok(__('marketing.social.disconnected'), route('marketer.social.accounts'));
    }

    /** Automatic posting on / off for one platform (connected or not); off = a person uploads its posts. */
    public function automatic(Request $r, string $platform): JsonResponse
    {
        $on = (bool) $r->validate(['automatic' => ['required', 'boolean']])['automatic'];
        $this->c->setAutomatic(SocialAccount::for($platform), $on);

        return $this->ok(__('marketing.social.'.($on ? 'automatic_on' : 'automatic_off')), route('marketer.social.accounts'));
    }

    /** ?platform= & ?status= narrow the log, e.g. Instagram + failed = the posts to send again once it is connected, or to post by hand. */
    public function posts(Request $r)
    {
        $platform = in_array($r->query('platform'), (array) config('social.platforms'), true) ? $r->query('platform') : null;
        $status = in_array($r->query('status'), ['queued', 'scheduled', 'publishing', 'published', 'failed'], true) ? $r->query('status') : null;
        $manual = SocialAccount::manualPlatforms();
        $posts = SocialPost::query()->with('suggestion:id,title')
            ->when($platform, fn ($q) => $q->where('platform', $platform))->when($status, fn ($q) => $q->where('status', $status))
            ->when($status === 'queued' && in_array($platform, $manual, true), fn ($q) => $q->orderBy('scheduled_at'))   // a person uploads the nearest one first
            ->latest('id')->paginate(25)->withQueryString();

        return view('marketer.social.posts', ['posts' => $posts, 'platform' => $platform, 'status' => $status, 'manual' => $manual]);
    }

    public function retry(int $id): JsonResponse
    {
        $post = SocialPost::query()->findOrFail($id);
        abort_unless($post->status === 'failed', 409, __('marketing.social.errors.not_failed'));
        PublishSocialPostJob::dispatch($post->id);

        return $this->ok(__('marketing.social.queued'));   // no redirect: the log reloads where it is, so its filter and page stay
    }

    /** A person has put this post on its manual platform. */
    public function uploaded(SocialPublisher $publisher, int $id): JsonResponse
    {
        abort_unless($publisher->markUploaded(SocialPost::query()->findOrFail($id)) !== null, 409, __('marketing.social.errors.not_for_upload'));

        return $this->ok(__('marketing.social.marked_uploaded'));
    }

    private function attempt(callable $fn): JsonResponse
    {
        try {
            $acc = $fn();
        } catch (SocialException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        return $this->ok(__('marketing.social.connected', ['platform' => $acc->account_name ?: ucfirst($acc->platform)]), route('marketer.social.accounts'));
    }
}
