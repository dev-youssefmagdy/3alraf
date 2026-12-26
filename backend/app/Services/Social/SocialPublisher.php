<?php

namespace App\Services\Social;

use App\Models\Category;
use App\Models\Product;
use App\Models\SocialAccount;
use App\Models\SocialPost;
use Generator;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Publishes one approved social_content payload to its platform and returns [external id, permalink|null].
 * Media are public HTTPS URLs the platforms download themselves (Instagram / TikTok cannot take uploads from here).
 * Facebook: text, link, one or more photos, or one video. Instagram: photo, carousel (2–10), reel, story. TikTok: video or photo post.
 */
class SocialPublisher
{
    /** Tries of one scheduled post (social:publish-due) before it is marked failed. */
    public const MAX_ATTEMPTS = 3;

    public function __construct(private SocialConnections $c) {}

    /**
     * Sends one post and records the result; false = nothing was sent (already sent / being sent, or it waits for its page or its time).
     * The claim (queued | failed → publishing in one UPDATE) is what keeps a post from ever going out twice, whoever calls this: the queue
     * job, the Retry button or social:publish-due. $scheduled (publish-due only): a clear refusal by the platform (SocialException: nothing
     * was posted) puts the post back in the queue until MAX_ATTEMPTS; a dropped connection or a server error (HTTP 5xx) may be a call that
     * did post, so it is recorded as failed and a person checks the platform before pressing Retry.
     */
    public function attempt(int $postId, bool $scheduled = false): bool
    {
        $post = SocialPost::query()->with('suggestion')->find($postId);
        if (! $post || ! in_array($post->status, ['queued', 'failed'], true)) {
            return false;
        }
        if ($reason = $this->blocked($post)) {
            // it waits as a scheduled post, a failed one sent again with Retry too: social:publish-due sends it once the page is live
            DB::table('social_posts')->where('id', $postId)->whereIn('status', ['queued', 'failed'])
                ->update(['status' => 'queued', 'error' => $reason, 'scheduled_at' => $post->scheduled_at ?? now()]);

            return false;
        }
        if (! $scheduled && $post->platform === 'facebook' && $post->scheduled_at?->isFuture()) {
            // Retry before its time: back in the queue, to be handed over to Facebook or sent at its time
            DB::table('social_posts')->where('id', $postId)->where('status', 'failed')->update(['status' => 'queued', 'error' => null, 'attempts' => 0]);

            return false;
        }
        $claimed = DB::table('social_posts')->where('id', $postId)->whereIn('status', ['queued', 'failed'])
            // since this run listed it: moved to a later time (re-import) = not yet, its platform switched to manual = a person's turn
            ->when($scheduled, fn ($q) => $q->where('scheduled_at', '<=', now())->whereNotIn('platform', SocialAccount::manualPlatforms()))
            ->update(['status' => 'publishing', 'attempts' => DB::raw('attempts + 1'), 'error' => null, 'updated_at' => now()]);
        if (! $claimed) {
            return false;
        }
        $post->refresh();
        try {
            [$id, $url] = $this->publish($post);
            $post->update(['status' => 'published', 'external_id' => $id, 'permalink' => $url, 'published_at' => now()]);
        } catch (Throwable $e) {
            Log::warning('social publish failed', ['post' => $post->id, 'platform' => $post->platform, 'attempt' => $post->attempts, 'error' => $e->getMessage()]);
            $again = $scheduled && $e instanceof SocialException && $e->getCode() < 500 && $post->attempts < self::MAX_ATTEMPTS;
            $post->update(['status' => $again ? 'queued' : 'failed', 'error' => mb_substr($e->getMessage(), 0, 2000)]);
        }

        return true;
    }

    /**
     * Creates a queued Facebook post on Facebook as a scheduled post: Facebook publishes it itself at scheduled_at. True = it was tried.
     * Same claim as attempt(), so it never goes out twice, but `attempts` stays as it is: those tries belong to social:publish-due, which still
     * sends the post at its time when Facebook does not take it. A clear refusal leaves it queued with the reason; any other error may have
     * created it (Graph codes 1 and 2 too, whatever their HTTP status), so it is failed and a person looks on Facebook before pressing Retry.
     */
    public function handOver(SocialPost $post): bool
    {
        if ($this->blocked($post)) {
            return false;
        }
        $claimed = DB::table('social_posts')->where('id', $post->id)->where('status', 'queued')
            // since this run listed it: moved to another time (re-import), or Facebook switched to manual = not now
            ->where('scheduled_at', $post->scheduled_at)->whereNotIn('platform', SocialAccount::manualPlatforms())
            ->update(['status' => 'publishing', 'error' => null, 'updated_at' => now()]);
        if (! $claimed) {
            return false;
        }
        $post->refresh();
        try {
            [$id] = $this->publish($post, $post->scheduled_at->timestamp);
            $post->update(['status' => 'scheduled', 'external_id' => $id]);
        } catch (Throwable $e) {
            Log::warning('facebook hand-over failed', ['post' => $post->id, 'error' => $e->getMessage()]);
            $refused = $e instanceof SocialException && $e->isRefusal();
            $post->update(['status' => $refused ? 'queued' : 'failed',
                'error' => $refused ? mb_substr($e->getMessage(), 0, 2000) : __('marketing.social.errors.hand_over_unclear')]);
        }

        return true;
    }

    /**
     * Records that a person has put this post on its manual platform: `published` when its time has passed, else `scheduled`, which
     * social:publish-due turns into `published` at that time. Returns the new status, or null when nothing changed: the platform is automatic,
     * or the post is already recorded or being sent. The platform is never asked.
     */
    public function markUploaded(SocialPost $post): ?string
    {
        if (! SocialAccount::for($post->platform)->isManual()) {
            return null;
        }
        $status = $post->scheduled_at?->isFuture() ? 'scheduled' : 'published';
        $changed = DB::table('social_posts')->where('id', $post->id)->whereIn('status', ['queued', 'failed'])->update(['status' => $status, 'error' => null,
            'external_id' => null, 'published_at' => $status === 'published' ? $post->scheduled_at ?? now() : null, 'updated_at' => now()]);

        return $changed ? $status : null;
    }

    /**
     * Every post Facebook still holds as scheduled, whoever made it. All pages of the list: a month of posts does not fit in one.
     *
     * @return list<array{id: string, scheduled_publish_time?: int}>
     */
    public function heldByFacebook(): array
    {
        return array_merge(...iterator_to_array($this->facebookPages('scheduled_posts', 'id,scheduled_publish_time')));
    }

    /**
     * Those of these posts that the Page's list of published posts shows: row id => the id it has there. Null when the list is empty: then it
     * says nothing, the token may not be allowed to see it. Newest first: it stops when it has them all, or after a page that ends before the
     * oldest row (a post is never older than its row).
     *
     * @param  Collection<int, SocialPost>  $posts
     * @return ?array<int, string>
     */
    public function publishedByFacebook(Collection $posts): ?array
    {
        $out = null;
        foreach ($this->facebookPages('published_posts', 'id,created_time') as $page) {
            foreach ($page ? $posts : [] as $post) {
                // Meta does not say whether a scheduled post keeps its id once it is out: published within 10 minutes of its time is the same post
                $item = Arr::first($page, fn (array $i) => self::isSamePost($i['id'], $post->external_id))
                    ?? Arr::first($page, fn (array $i) => abs(strtotime($i['created_time'] ?? '') - $post->scheduled_at->timestamp) <= 600);
                $out ??= [];
                if ($item) {
                    $out[$post->id] = $item['id'];
                }
            }
            $oldest = last($page)['created_time'] ?? null;
            if (count($out ?? []) === $posts->count() || ($oldest && $posts->min('created_at')->gt($oldest))) {
                break;
            }
        }

        return $out;
    }

    /** Facebook lists a post as {page}_{post}; some answers name it without the Page's id. */
    public static function isSamePost(string $listedId, string $ourId): bool
    {
        return str_ends_with('_'.$listedId, '_'.$ourId);
    }

    /**
     * One of the Page's lists, page by page; the next page is asked for only when the caller reads on. A list that Meta refuses to this token
     * is empty, except the scheduled posts: nothing can be concluded without those.
     *
     * @return Generator<int, list<array<string, mixed>>>
     */
    private function facebookPages(string $list, string $fields): Generator
    {
        $acc = SocialAccount::for('facebook');
        $query = ['fields' => $fields, 'limit' => 100];
        do {
            try {
                $page = $this->c->graph($acc->account_id.'/'.$list, $query, token: $acc->credential('access_token'));
            } catch (SocialException $e) {
                if ($list === 'scheduled_posts' || ! $e->isRefusal() || Cache::has(SocialConnections::META_PAUSED)) {
                    throw $e;
                }

                return;
            }
            yield $page['data'];
            parse_str((string) parse_url($page['paging']['next'] ?? '', PHP_URL_QUERY), $query);
            unset($query['access_token']);   // graph() sends it as a header; in the URL it would show in the text of a connection error
        } while ($query);   // Meta: a page may be empty and still have a next one
    }

    /** Why the post must wait, or null: the product / category it shows has no live storefront page yet (its link and QR would open a 404). */
    public function blocked(SocialPost $post): ?string
    {
        $s = $post->suggestion;

        return $this->live($s?->target_entity_type, [$s?->target_entity_id]) ? null : __('marketing.social.errors.'.$s->target_entity_type.'_inactive');
    }

    /** Those of these products / categories whose storefront page is live, in one query; a post about neither has nothing to wait for. */
    public function live(?string $type, array $ids): array
    {
        return match ($type) {
            'product' => Product::query()->whereKey($ids)->where('is_active', true)->whereNotNull('price')->pluck('id')->all(),
            'category' => Category::query()->whereKey($ids)->where('is_active', true)->pluck('id')->all(),
            default => $ids,
        };
    }

    /**
     * $at (Unix time, Facebook only): create it as a scheduled post of the platform instead of publishing it now.
     *
     * @return array{0:string,1:?string}
     */
    public function publish(SocialPost $post, ?int $at = null): array
    {
        $p = (array) $post->suggestion->payload;
        $acc = SocialAccount::for($post->platform);
        if (! $acc->isConnected()) {
            throw new SocialException(__('marketing.social.errors.not_connected', ['platform' => $post->platform]));
        }

        return match ($post->platform) {
            'facebook' => $this->facebook($acc, $p, $at),
            'instagram' => $this->instagram($acc, $p),
            'tiktok' => $this->tiktok($acc, $p),
        };
    }

    /** Caption locales (ar first) + call to action + hashtags, as one text. */
    public static function text(array $p): string
    {
        $parts = array_values(array_filter([...array_values((array) ($p['caption'] ?? [])), $p['cta'] ?? null, implode(' ', (array) ($p['hashtags'] ?? []))]));

        return trim(implode("\n\n", $parts));
    }

    public static function isVideo(string $url): bool
    {
        return (bool) preg_match('~\.(mp4|mov|m4v)(\?|#|$)~i', $url);
    }

    private function facebook(SocialAccount $acc, array $p, ?int $at = null): array
    {
        $page = $acc->account_id;
        $tok = $acc->credential('access_token');
        $text = self::text($p);
        $media = (array) ($p['media'] ?? []);
        $videos = array_values(array_filter($media, [self::class, 'isVideo']));
        $images = array_values(array_diff($media, $videos));
        $later = $at ? ['published' => 'false', 'scheduled_publish_time' => $at, 'unpublished_content_type' => 'SCHEDULED'] : [];

        if ($videos) {
            $id = $this->reel($page, $tok, $videos[0], $text, $at);
        } elseif (count($images) === 1 && ! $later) {
            $r = $this->c->graph("$page/photos", ['url' => $images[0], 'caption' => $text], 'post', $tok);
            $id = $r['post_id'] ?? $r['id'];
        } elseif ($images) {
            try {
                $ids = array_map(fn ($u) => ['media_fbid' => $this->c->graph("$page/photos",
                    ['url' => $u, 'published' => 'false'] + ($later ? ['temporary' => 'true'] : []), 'post', $tok)['id']], $images);
            } catch (Throwable $e) {
                // photos on their own post nothing: whatever stopped them, the post for later was not created and can be tried again
                throw $later ? new SocialException($e->getMessage()) : $e;
            }
            $id = $this->c->graph("$page/feed", ['message' => $text, 'attached_media' => json_encode($ids)] + $later, 'post', $tok)['id'];
        } else {
            $id = $this->c->graph("$page/feed", array_filter(['message' => $text, 'link' => $p['link'] ?? null]) + $later, 'post', $tok)['id'];
        }
        if ($later) {
            return [(string) $id, null];   // nobody can open it before its time
        }

        return [(string) $id, $this->quiet(fn () => $this->c->graph($id, ['fields' => 'permalink_url'], token: $tok)['permalink_url'] ?? null) ?? 'https://www.facebook.com/'.$id];
    }

    /**
     * A Facebook video goes out as a reel: Meta refuses POST /{page}/videos to our system user (#200), but takes this. Returns the id of its post.
     * shortcut: 9:16 and 3 to 90 seconds only; any other video needs /videos and a system user with full control of the Page.
     */
    private function reel(string $page, string $tok, string $url, string $text, ?int $at): string
    {
        try {
            $id = (string) $this->c->graph("$page/video_reels", ['upload_phase' => 'start'], 'post', $tok)['video_id'];
            $this->c->uploadReel($id, $url, $tok);
        } catch (Throwable $e) {
            throw $at ? new SocialException($e->getMessage()) : $e;   // nothing is posted before the last step
        }
        $r = $this->c->graph("$page/video_reels", ['upload_phase' => 'finish', 'video_id' => $id, 'description' => $text]
            + ($at ? ['video_state' => 'SCHEDULED', 'scheduled_publish_time' => $at] : ['video_state' => 'PUBLISHED']), 'post', $tok);

        return isset($r['post_id']) ? Str::start((string) $r['post_id'], $page.'_') : $id;
    }

    private function instagram(SocialAccount $acc, array $p): array
    {
        $ig = $acc->account_id;
        $tok = $acc->credential('access_token');
        $media = array_values((array) ($p['media'] ?? []));
        $caption = self::text($p);
        $format = $p['format'] ?? 'post';
        $one = fn (string $u, array $extra = []) => $this->container($ig, $tok, (self::isVideo($u) ? ['video_url' => $u] : ['image_url' => $u]) + $extra);

        if ($format === 'story') {
            $id = $one($media[0], ['media_type' => 'STORIES']);
        } elseif ($format === 'reel' || $format === 'video' || (count($media) === 1 && self::isVideo($media[0]))) {
            $id = $this->container($ig, $tok, ['media_type' => 'REELS', 'video_url' => $media[0], 'caption' => $caption]);
        } elseif (count($media) === 1) {
            $id = $one($media[0], ['caption' => $caption]);
        } else {
            $children = array_map(fn ($u) => $one($u, ['is_carousel_item' => 'true'] + (self::isVideo($u) ? ['media_type' => 'VIDEO'] : [])), $media);
            $id = $this->container($ig, $tok, ['media_type' => 'CAROUSEL', 'children' => implode(',', $children), 'caption' => $caption]);
        }
        $postId = $this->c->graph("$ig/media_publish", ['creation_id' => $id], 'post', $tok)['id'];

        return [(string) $postId, $this->quiet(fn () => $this->c->graph($postId, ['fields' => 'permalink'], token: $tok)['permalink'] ?? null)];
    }

    /** Creates a media container and waits until Instagram has processed it (videos take a while). */
    private function container(string $ig, ?string $tok, array $params): string
    {
        $id = (string) $this->c->graph("$ig/media", $params, 'post', $tok)['id'];
        for ($i = 0; $i < config('social.poll_max'); $i++) {
            $s = $this->c->graph($id, ['fields' => 'status_code,status'], token: $tok);
            if (($s['status_code'] ?? 'FINISHED') === 'FINISHED') {
                return $id;
            }
            if (in_array($s['status_code'], ['ERROR', 'EXPIRED'], true)) {
                throw new SocialException('Instagram: '.($s['status'] ?? $s['status_code']));
            }
            sleep(config('social.poll_seconds'));
        }
        throw new SocialException('Instagram: '.__('marketing.social.errors.processing_timeout'));
    }

    private function tiktok(SocialAccount $acc, array $p): array
    {
        $media = array_values((array) ($p['media'] ?? []));
        $text = mb_substr(self::text($p), 0, 2200);
        $inbox = $acc->setting('mode', 'direct') === 'inbox';
        $info = ['privacy_level' => $acc->setting('privacy_level', 'SELF_ONLY'), 'disable_comment' => false, 'brand_content_toggle' => false, 'brand_organic_toggle' => false];
        if (! $inbox) {
            // TikTok's Direct Post rules: ask creator_info first; privacy must be one the creator may use right now (unaudited apps: SELF_ONLY only).
            $options = (array) ($this->c->tiktok('v2/post/publish/creator_info/query/', [], $acc)['privacy_level_options'] ?? []);
            if (! in_array($info['privacy_level'], $options, true)) {
                throw new SocialException('TikTok: '.__('marketing.social.errors.tiktok_privacy', ['level' => $info['privacy_level'], 'options' => implode(', ', $options) ?: '-']));
            }
        }

        if (self::isVideo($media[0])) {
            $source = ['source' => 'PULL_FROM_URL', 'video_url' => $media[0]];
            $data = $inbox ? $this->c->tiktok('v2/post/publish/inbox/video/init/', ['source_info' => $source], $acc)
                : $this->c->tiktok('v2/post/publish/video/init/', ['post_info' => $info + ['title' => $text], 'source_info' => $source], $acc);
        } else {
            $data = $this->c->tiktok('v2/post/publish/content/init/', [
                'post_info' => ($inbox ? [] : $info) + ['title' => mb_substr((string) (array_values((array) ($p['caption'] ?? []))[0] ?? ''), 0, 90), 'description' => mb_substr($text, 0, 4000)],
                'source_info' => ['source' => 'PULL_FROM_URL', 'photo_cover_index' => 0, 'photo_images' => array_slice($media, 0, 35)],
                'post_mode' => $inbox ? 'MEDIA_UPLOAD' : 'DIRECT_POST', 'media_type' => 'PHOTO'], $acc);
        }
        $publishId = (string) $data['publish_id'];
        for ($i = 0; $i < config('social.poll_max'); $i++) {
            try {
                $s = $this->c->tiktok('v2/post/publish/status/fetch/', ['publish_id' => $publishId], $acc);
            } catch (Throwable) {
                $s = [];   // TikTok already accepted the post: a status check that fails is not a failed post (sending again would post twice)
            }
            if (($s['status'] ?? '') === 'FAILED') {
                throw new SocialException('TikTok: '.($s['fail_reason'] ?? 'failed'));
            }
            if (in_array($s['status'] ?? '', ['PUBLISH_COMPLETE', 'SEND_TO_USER_INBOX'], true)) {
                $postId = $s['publicaly_available_post_id'][0] ?? null;

                return [(string) ($postId ?? $publishId), null];   // TikTok gives no URL; the post is in the account's profile / inbox
            }
            sleep(config('social.poll_seconds'));
        }

        return [$publishId, null];   // still processing on TikTok's side: accepted, the post appears when TikTok finishes
    }

    /** The permalink lookup runs after the post is live: no error in it may turn a published post into a failed one (a retry would post twice). */
    private function quiet(callable $fn): ?string
    {
        try {
            return $fn();
        } catch (Throwable) {
            return null;
        }
    }
}
