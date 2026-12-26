<?php

namespace App\Jobs;

use App\Services\Social\SocialPublisher;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Publishes one SocialPost right away (approval without a future time, or the Retry button). One try only: a retry after a half-finished
 * call could post twice, so a failure is recorded and a person retries from Social → Published posts. A post already publishing /
 * published is never sent again (SocialPublisher::attempt). Posts with a future time are sent by `social:publish-due`, not by a delayed job;
 * Retry on a Facebook post whose time is still ahead only puts it back in that queue.
 */
class PublishSocialPostJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 600;   // Instagram / TikTok video processing is polled inside the job

    public function __construct(public int $postId) {}

    public function handle(SocialPublisher $publisher): void
    {
        $publisher->attempt($this->postId);
    }
}
