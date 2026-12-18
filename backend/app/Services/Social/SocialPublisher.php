<?php

namespace App\Services\Social;

use App\Models\SocialAccount;
use App\Models\SocialPost;

/**
 * Publishes one approved social_content payload to its platform and returns [external id, permalink|null].
 * Media are public HTTPS URLs the platforms download themselves (Instagram / TikTok cannot take uploads from here).
 * Facebook: text, link, one or more photos, or one video. Instagram: photo, carousel (2–10), reel, story. TikTok: video or photo post.
 */
class SocialPublisher
{
    public function __construct(private SocialConnections $c) {}

    /** @return array{0:string,1:?string} */
    public function publish(SocialPost $post): array
    {
        $p = (array) $post->suggestion->payload;
        $acc = SocialAccount::for($post->platform);
        if (! $acc->isConnected()) {
            throw new SocialException(__('marketing.social.errors.not_connected', ['platform' => $post->platform]));
        }

        return match ($post->platform) {
            'facebook' => $this->facebook($acc, $p),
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

    private function facebook(SocialAccount $acc, array $p): array
    {
        $page = $acc->account_id;
        $tok = $acc->credential('access_token');
        $text = self::text($p);
        $media = (array) ($p['media'] ?? []);
        $videos = array_values(array_filter($media, [self::class, 'isVideo']));
        $images = array_values(array_diff($media, $videos));

        if ($videos) {
            $id = $this->c->graph("$page/videos", ['file_url' => $videos[0], 'description' => $text], 'post', $tok)['id'];
        } elseif (count($images) === 1) {
            $r = $this->c->graph("$page/photos", ['url' => $images[0], 'caption' => $text], 'post', $tok);
            $id = $r['post_id'] ?? $r['id'];
        } elseif ($images) {
            $ids = array_map(fn ($u) => ['media_fbid' => $this->c->graph("$page/photos", ['url' => $u, 'published' => 'false'], 'post', $tok)['id']], $images);
            $id = $this->c->graph("$page/feed", ['message' => $text, 'attached_media' => json_encode($ids)], 'post', $tok)['id'];
        } else {
            $id = $this->c->graph("$page/feed", array_filter(['message' => $text, 'link' => $p['link'] ?? null]), 'post', $tok)['id'];
        }

        return [(string) $id, $this->quiet(fn () => $this->c->graph($id, ['fields' => 'permalink_url'], token: $tok)['permalink_url'] ?? null) ?? 'https://www.facebook.com/'.$id];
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
            $s = $this->c->tiktok('v2/post/publish/status/fetch/', ['publish_id' => $publishId], $acc);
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

    private function quiet(callable $fn): ?string
    {
        try {
            return $fn();
        } catch (SocialException) {
            return null;
        }
    }
}
