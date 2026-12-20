<?php

namespace App\Console\Commands;

use App\Services\Push\PushCampaignService;
use Illuminate\Console\Command;

class PushAuto extends Command
{
    protected $signature = 'push:auto';

    protected $description = 'Send the automatic push notifications (new flash sales, bundles, products)';

    public function handle(PushCampaignService $push): int
    {
        $this->info($push->runAuto().' campaign(s) queued');

        return self::SUCCESS;
    }
}
