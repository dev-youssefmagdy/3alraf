<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('affiliates:approve-commissions')->dailyAt('03:00');

// Ops: nightly backup (database + private files), retention clean-up, health monitor, housekeeping.
Schedule::command('backup:clean')->dailyAt('01:30');
Schedule::command('backup:run')->dailyAt('02:00');
Schedule::command('backup:monitor')->dailyAt('03:30');
Schedule::command('activitylog:clean')->dailyAt('04:00');
Schedule::command('queue:prune-failed --hours=336')->dailyAt('04:15');
Schedule::command('sanctum:prune-expired --hours=24')->dailyAt('04:30');

// Media hygiene: weekly report of unreferenced files (dry run; delete manually with `media:prune-orphans`).
Schedule::command('media:prune-orphans --dry-run')->weeklyOn(0, '05:00');

// Retention: purge / anonymise soft-deleted records older than SOFT_DELETE_RETENTION_DAYS (default 60), off-peak.
Schedule::command('retention:purge')->dailyAt('04:45')->withoutOverlapping()->onOneServer();

// n8n integration API: call-log retention.
Schedule::command('integration:prune')->dailyAt('03:10')->onOneServer();
// Marketing internal API (MCP): request-log retention (config marketing.request_log_days).
Schedule::command('marketing:prune-requests')->dailyAt('03:15')->onOneServer();
Schedule::command('marketing:expire-suggestions')->dailyAt('03:25')->onOneServer();
Schedule::command('marketing:recover-stuck-suggestions')->everyFiveMinutes()->withoutOverlapping()->onOneServer();
Schedule::command('marketing:prune-suggestion-images')->dailyAt('03:35')->onOneServer();
// Seasonal themes with dates go live and back to the default colours by themselves.
Schedule::command('marketing:switch-theme')->everyFiveMinutes()->withoutOverlapping()->onOneServer();

// WhatsApp chat retention (config whatsapp_chat.retention_days, 0 = keep forever).
Schedule::command('whatsapp:chat-prune')->dailyAt('04:20')->withoutOverlapping()->onOneServer();

// ERP: monthly fixed-asset depreciation for the previous month (idempotent per asset + month).
Schedule::command('erp:depreciate')->monthlyOn(1, '03:20')->withoutOverlapping()->onOneServer();

// ERP: weekly ledger integrity audit (non-zero exit is reported by the scheduler; wire an alert on failure).
Schedule::command('erp:verify')->weeklyOn(1, '04:10')->withoutOverlapping()->onOneServer();

// Image search (IMAGE_SEARCH_PLAN.md): nightly safety net, queues only missing / replaced image embeddings (queue `embeddings`).
Schedule::command('embeddings:fill-missing')->dailyAt('03:45')->withoutOverlapping()->onOneServer();

// AI department: engagement of published social posts (read-only on the platforms).
Schedule::command('social:refresh-metrics')->dailyAt('05:15')->withoutOverlapping()->onOneServer();
// Creative studio files of social posts are deleted 3 days after publishing (the platforms keep their own copy).
Schedule::command('social:prune-media')->dailyAt('05:25')->withoutOverlapping()->onOneServer();

// Push notifications: announce flash sales / bundles / products that went live (once each; Admin → Push notifications switches them off).
// Support: new comments on our TikTok videos. Does nothing while the channel is off or not connected.
Schedule::command('support:tiktok-comments')->everyFiveMinutes()->withoutOverlapping(30)->onOneServer();

Schedule::command('push:auto')->everyTenMinutes()->withoutOverlapping()->onOneServer();

// Social: scheduled posts go out at their time (kept in `social_posts`, not in a delayed queue job). Last two in this file: a video post can take minutes.
Schedule::command('social:publish-due')->everyFiveMinutes()->withoutOverlapping(30)->onOneServer();
// Facebook posts are given to Facebook before their time, as its own scheduled posts; one it has not taken still goes out with the line above.
Schedule::command('social:hand-over-facebook')->everyFiveMinutes()->withoutOverlapping(30)->onOneServer();
