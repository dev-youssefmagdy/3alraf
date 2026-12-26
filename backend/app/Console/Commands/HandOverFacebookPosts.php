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
 * as its own scheduled post and publishes it itself; here it is `scheduled`, then `published` once its time has passed and Facebook no longer
 * lists it. A post Facebook never takes (refused, its page not live, its time too close) stays queued: social:publish-due sends it at its time.
 * Nothing is handed over while Facebook is on manual.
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

    protected $signature = 'social:hand-over-facebook';

    protected $description = 'Schedule the queued Facebook posts on Facebook itself, and record the ones it has published';

    public function handle(SocialPublisher $publisher): int
    {
        $account = SocialAccount::for('facebook');
        if (! $account->isConnected() || $account->isManual() || Cache::has(SocialConnections::META_PAUSED)) {
            $this->info('Nothing done: Facebook is not connected, on manual, or left alone for a while after an error.');

            return self::SUCCESS;
        }
        try {
            $this->settle($publisher);
        } catch (Throwable $e) {
            report($e);   // no usable list from Facebook: nothing is concluded, the next run asks again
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

    /** The posts whose time has passed: off Facebook's list of scheduled posts = published, still on it an hour later = a person checks. */
    private function settle(SocialPublisher $publisher): void
    {
        $scheduled = SocialPost::query()->where('platform', 'facebook')->where('status', 'scheduled')->whereNotNull('external_id');   // no id = uploaded by a person
        $due = (clone $scheduled)->where('scheduled_at', '<=', now())->get();
        if ($due->isEmpty()) {
            return;
        }
        $held = collect($publisher->heldByFacebook());
        if ($held->isEmpty() && (clone $scheduled)->where('scheduled_at', '>', now())->exists()) {
            Log::warning('facebook lists none of the posts it was given for later: the token cannot see them, so the due ones stay `scheduled`');

            return;
        }
        foreach ($due as $post) {
            // a video can be listed under another id than its upload returned: the same second counts as the same post
            $listed = $held->first(fn (array $h) => str_ends_with('_'.$h['id'], '_'.$post->external_id)
                || (int) ($h['scheduled_publish_time'] ?? 0) === $post->scheduled_at->timestamp);
            if (! $listed) {
                $post->update(['status' => 'published', 'published_at' => $post->scheduled_at, 'permalink' => 'https://www.facebook.com/'.$post->external_id]);
            } elseif (($listed['scheduled_publish_time'] ?? 0) > now()->timestamp) {
                $post->update(['scheduled_at' => $listed['scheduled_publish_time']]);   // a person moved it to a later time in Meta Business Suite
            } elseif ($post->scheduled_at->lte(now()->subMinutes(self::LATE_MINUTES))) {
                $post->update(['status' => 'failed', 'error' => __('marketing.social.errors.still_scheduled')]);
            }
        }
    }
}
