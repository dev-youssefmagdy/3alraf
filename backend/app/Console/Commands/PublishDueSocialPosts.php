<?php

namespace App\Console\Commands;

use App\Models\SocialPost;
use App\Services\Social\SocialPublisher;
use Illuminate\Console\Command;
use Throwable;

/**
 * Every 5 minutes: sends the scheduled social posts whose time has come (oldest first, a few per run so a backlog goes out gradually).
 * A scheduled post lives only in `social_posts` (no delayed queue job to lose). A post whose product / category is not live is skipped
 * and tried again on every run; a post the platform refused is tried again RETRY_MINUTES later, SocialPublisher::MAX_ATTEMPTS times in all.
 */
class PublishDueSocialPosts extends Command
{
    private const BATCH = 3;

    private const RETRY_MINUTES = 15;

    private const STUCK_MINUTES = 30;

    protected $signature = 'social:publish-due';

    protected $description = 'Publish the scheduled social posts whose time has come';

    public function handle(SocialPublisher $publisher): int
    {
        // a run killed mid-post (deploy, reboot) leaves it `publishing` for ever and it is never sent again: show it as failed for a person to check
        $stuck = SocialPost::query()->where('status', 'publishing')->where('updated_at', '<', now()->subMinutes(self::STUCK_MINUTES))
            ->update(['status' => 'failed', 'error' => __('marketing.social.errors.interrupted')]);

        $due = SocialPost::query()->where('status', 'queued')->where('scheduled_at', '<=', now())
            ->where(fn ($q) => $q->where('attempts', 0)->orWhere('updated_at', '<=', now()->subMinutes(self::RETRY_MINUTES)))
            ->orderBy('scheduled_at')->orderBy('id')->pluck('id');
        $sent = 0;
        foreach ($due as $id) {
            if ($sent >= self::BATCH) {
                break;
            }
            try {
                $sent += (int) $publisher->attempt($id, true);
            } catch (Throwable $e) {
                report($e);   // one broken post must not hold back the others
            }
        }
        $this->info("Due: {$due->count()}, sent now: {$sent}, interrupted: {$stuck}");

        return self::SUCCESS;
    }
}
