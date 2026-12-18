<?php

namespace App\Jobs;

use App\Models\SocialPost;
use App\Services\Social\SocialPublisher;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Publishes one SocialPost. One try only: a retry after a half-finished call could post twice, so a failure is recorded and a person
 * retries from Social → Published posts. A post already publishing / published is never sent again.
 */
class PublishSocialPostJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 600;   // Instagram / TikTok video processing is polled inside the job

    public function __construct(public int $postId) {}

    public function handle(SocialPublisher $publisher): void
    {
        $claimed = DB::table('social_posts')->where('id', $this->postId)->whereIn('status', ['queued', 'failed'])
            ->update(['status' => 'publishing', 'attempts' => DB::raw('attempts + 1'), 'error' => null, 'updated_at' => now()]);
        if (! $claimed) {
            return;
        }
        $post = SocialPost::query()->with('suggestion')->findOrFail($this->postId);
        try {
            [$id, $url] = $publisher->publish($post);
            $post->update(['status' => 'published', 'external_id' => $id, 'permalink' => $url, 'published_at' => now()]);
        } catch (Throwable $e) {
            Log::warning('social publish failed', ['post' => $post->id, 'platform' => $post->platform, 'error' => $e->getMessage()]);
            $post->update(['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 2000)]);
        }
    }
}
