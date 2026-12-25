<?php

namespace App\Console\Commands;

use App\Services\Marketing\ThemeService;
use Illuminate\Console\Command;

/**
 * Every 5 minutes: seasonal themes by date. A theme version with a window (starts_at / ends_at) is switched on when the window opens and
 * the storefront goes back to the default colours when it closes (ThemeService::runSchedule, which also refreshes the cached CSS).
 */
class SwitchSeasonalTheme extends Command
{
    protected $signature = 'marketing:switch-theme';

    protected $description = 'Switch the storefront to the seasonal theme whose dates are live, and back to the default colours when they end';

    public function handle(ThemeService $themes): int
    {
        $r = $themes->runSchedule();
        $this->info($r ? 'Theme switched: '.($r['before'] ?? 'default').' → '.($r['after'] ?? 'default') : 'No change.');

        return self::SUCCESS;
    }
}
