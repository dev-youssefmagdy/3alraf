<?php

namespace App\Console\Commands;

use App\Services\Social\SocialMetrics;
use Illuminate\Console\Command;

/** Daily: read likes, comments, shares and reach of the posts published in the last 30 days (Facebook, Instagram). */
class RefreshSocialMetrics extends Command
{
    protected $signature = 'social:refresh-metrics {--days=30}';

    protected $description = 'Read the engagement of recently published social posts from the platforms';

    public function handle(SocialMetrics $metrics): int
    {
        $this->info(json_encode($metrics->refresh(max(1, (int) $this->option('days')))));

        return self::SUCCESS;
    }
}
