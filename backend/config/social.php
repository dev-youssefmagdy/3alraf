<?php

/**
 * Social publishing (marketer panel → Social accounts; docs/marketing/SOCIAL_PUBLISHING.md). Account tokens live encrypted in `social_accounts`,
 * never in .env, never returned by an API or written to a log. Publishing happens only for an APPROVED `social_content` suggestion.
 */
return [
    'platforms' => ['instagram', 'facebook', 'tiktok'],

    'graph_url' => rtrim(env('SOCIAL_GRAPH_URL', 'https://graph.facebook.com'), '/'),
    'graph_version' => env('SOCIAL_GRAPH_VERSION', 'v24.0'),

    'tiktok_url' => rtrim(env('SOCIAL_TIKTOK_URL', 'https://open.tiktokapis.com'), '/'),
    'tiktok_auth_url' => 'https://www.tiktok.com/v2/auth/authorize/',
    'tiktok_scopes' => 'user.info.basic,video.upload,video.publish',

    'timeout' => (int) env('SOCIAL_TIMEOUT', 30),
    // Instagram / TikTok process videos asynchronously: poll every N seconds up to M times before giving up (job timeout must allow it).
    'poll_seconds' => (int) env('SOCIAL_POLL_SECONDS', 5),
    'poll_max' => (int) env('SOCIAL_POLL_MAX', 36),
    'max_media' => 10,
];
