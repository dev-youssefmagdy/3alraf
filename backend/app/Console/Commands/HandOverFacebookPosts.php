<?php

namespace App\Console\Commands;

use App\Models\SocialAccount;
use App\Models\SocialPost;
use App\Services\Social\SocialConnections;
use App\Services\Social\SocialPublisher;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Every 5 minutes: hands queued Facebook posts over to Facebook ahead of their time (nearest first, a few per run). Facebook holds each one
 * as its own scheduled post and publishes it itself; here it is `scheduled`, then `published` once Facebook has published it (settle).
 * A post Facebook never takes (refused, its page not live, its time too close) stays queued: social:publish-due sends it at its time.
 * Nothing is handed over while Facebook is on manual; what it already holds is still followed.
 */
class HandOverFacebookPosts extends Command
{
    private const BATCH = 3;

    /** Facebook wants at least 10 minutes; the rest is for the uploads of the posts before it in the same run. */
    private const MIN_MINUTES = 20;

    /** Facebook takes a post up to 30 days ahead and a video up to 6 months. */
    private const MAX_DAYS = 28;

    private const MAX_DAYS_VIDEO = 170;

    /** Before a refused post is offered again, and before any post is after an answer that leaves open whether Facebook took it. */
    private const PAUSE_HOURS = 6;

    private const LATE_MINUTES = 60;

    /** How long a failed post that Facebook was given is still looked for among the published ones. */
    private const FAILED_DAYS = 7;

    protected $signature = 'social:hand-over-facebook';

    protected $description = 'Schedule the queued Facebook posts on Facebook itself, and record the ones it has published';

    public function handle(SocialPublisher $publisher): int
    {
        $this->warnAboutInactive($publisher);
        $account = SocialAccount::for('facebook');
        if (! $account->isConnected() || Cache::has(SocialConnections::META_PAUSED)) {
            $this->info('Nothing done: Facebook is not connected, or left alone for a while after an error.');

            return self::SUCCESS;
        }
        try {
            $this->settle($publisher);
        } catch (Throwable $e) {
            report($e);   // no usable list from Facebook: nothing is concluded, the next run asks again
        }
        if ($account->isManual()) {
            $this->info('Nothing given to Facebook: automatic posting is off.');

            return self::SUCCESS;
        }

        $ready = SocialPost::query()->with('suggestion:id,payload,target_entity_type,target_entity_id')->where('platform', 'facebook')->where('status', 'queued')
            ->whereBetween('scheduled_at', [now()->addMinutes(self::MIN_MINUTES), now()->addDays(self::MAX_DAYS_VIDEO)])
            ->where(fn ($q) => $q->whereNull('error')->orWhere('updated_at', '<=', now()->subHours(self::PAUSE_HOURS)))
            ->orderBy('scheduled_at')->orderBy('id')->get()
            ->filter(fn (SocialPost $p) => $p->scheduled_at->lte(now()->addDays(self::MAX_DAYS))
                || collect($p->suggestion->payload['media'] ?? [])->contains(fn (string $url) => SocialPublisher::isVideo($url)));
        $tried = 0;
        foreach ($ready as $post) {
            if ($tried >= self::BATCH || Cache::has(SocialConnections::META_PAUSED)) {
                break;
            }
            $tried += (int) $publisher->handOver($post);
            if ($post->status === 'failed') {
                // Meta has had days when every scheduled post got a 500: going on would leave the whole queue failed instead of sent by this server
                Cache::put(SocialConnections::META_PAUSED, true, now()->addHours(self::PAUSE_HOURS));
            }
        }
        $this->info("Ready for Facebook: {$ready->count()}, tried now: {$tried}");

        return self::SUCCESS;
    }

    /**
     * Facebook publishes what it holds, also when the product / category was switched off since: the posts log then says so and where to stop
     * it. No call to Facebook, so it runs whatever the state of the account.
     */
    private function warnAboutInactive(SocialPublisher $publisher): void
    {
        $ahead = SocialPost::query()->with('suggestion:id,target_entity_type,target_entity_id')->where('platform', 'facebook')->where('status', 'scheduled')
            ->whereNotNull('external_id')->where('scheduled_at', '>', now())->get();
        foreach ($ahead->groupBy('suggestion.target_entity_type') as $type => $posts) {
            $live = $publisher->live($type, $posts->pluck('suggestion.target_entity_id')->all());
            foreach ($posts as $post) {
                $post->update(['error' => in_array($post->suggestion?->target_entity_id, $live, true) ? null : __('marketing.social.errors.held_inactive')]);
            }
        }
    }

    /**
     * The posts Facebook was given, once their time has passed. On the Page's list of published posts = published; a failed one too, because
     * Facebook can publish it hours late. Still scheduled, or on neither list, an hour after its time = a person checks. Leaving the scheduled
     * list proves nothing (a person may have deleted the post there), except where nothing better can be known: the list of published posts is
     * empty or refused (the token may not see it), or the post is a video, which is published under another id than its upload returned.
     */
    private function settle(SocialPublisher $publisher): void
    {
        $given = SocialPost::query()->where('platform', 'facebook')->whereNotNull('external_id');   // no id = uploaded by a person
        $open = (clone $given)->where('scheduled_at', '<=', now())->where(fn ($q) => $q->where('status', 'scheduled')
            ->orWhere(fn ($q) => $q->where('status', 'failed')->where('scheduled_at', '>=', now()->subDays(self::FAILED_DAYS))))->get();
        if ($open->isEmpty()) {
            return;
        }
        $isVideo = fn (SocialPost $post) => ! str_contains($post->external_id, '_');
        $published = $publisher->publishedByFacebook($open);
        // a video keeps the id its upload returned: its figures are read by that one
        $isOut = function (SocialPost $post) use ($published, $isVideo) {
            $id = $isVideo($post) ? $post->external_id : $published[$post->id] ?? $post->external_id;
            $post->update(['status' => 'published', 'published_at' => $post->scheduled_at, 'external_id' => $id, 'permalink' => 'https://www.facebook.com/'.$id, 'error' => null]);
        };
        [$found, $missing] = $open->partition(fn (SocialPost $post) => isset($published[$post->id]));
        $found->each($isOut);

        $due = $missing->where('status', 'scheduled');
        if ($due->isEmpty()) {
            return;
        }
        $held = collect($publisher->heldByFacebook());
        if ($held->isEmpty() && (clone $given)->where('status', 'scheduled')->where('scheduled_at', '>', now())->exists()) {
            Log::warning('facebook lists none of the posts it was given for later: the token cannot see them, so the due ones stay `scheduled`');

            return;
        }
        foreach ($due as $post) {
            // a video can be listed under another id than its upload returned: the same second counts as the same post
            $listed = $held->first(fn (array $h) => SocialPublisher::isSamePost($h['id'], $post->external_id)
                || (int) ($h['scheduled_publish_time'] ?? 0) === $post->scheduled_at->timestamp);
            $time = $listed ? $listed['scheduled_publish_time'] ?? 0 : ($isVideo($post) ? $publisher->videoMovedTo($post->external_id)?->timestamp : 0);
            if ($time > now()->timestamp) {
                $post->update(['scheduled_at' => $time]);   // a person moved it to a later time in Meta Business Suite
            } elseif (! $listed && ($isVideo($post) || $published === null)) {
                $isOut($post);
            } elseif ($post->scheduled_at->lte(now()->subMinutes(self::LATE_MINUTES))) {
                $post->update(['status' => 'failed', 'error' => __('marketing.social.errors.'.($listed ? 'still_scheduled' : 'not_on_facebook'))]);
            }
        }
    }
}
