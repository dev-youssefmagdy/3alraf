<?php

/*
 * AI department → Creative studio (docs: the Phase 5 report). The store only keeps a queue of creative jobs and the finished files.
 * The heavy work runs on the owner's own computer: `php artisan creative:work` pulls one job at a time, drives ComfyUI (images, video)
 * or FFmpeg (slideshow video, text on an image) there and uploads the result. Nothing here names a model, a workflow or a node:
 * workflows are the JSON files the owner exports from ComfyUI into `workflows_dir`, read when the worker starts a job.
 */
return [
    // Store side
    'max_queued' => 20,                                  // jobs waiting at once
    'stale_minutes' => 30,                               // a running job with no answer for this long counts as failed
    'max_upload_kb' => (int) env('CREATIVE_MAX_UPLOAD_KB', 18000),   // one result file; keep under PHP upload_max_filesize
    'video_presets' => [                                 // FFmpeg output sizes
        'reel' => ['width' => 1080, 'height' => 1920, 'fps' => 30],        // Instagram reel / story, TikTok
        'square' => ['width' => 1080, 'height' => 1080, 'fps' => 30],      // feed post
        'portrait' => ['width' => 1080, 'height' => 1350, 'fps' => 30],    // 4:5 feed post
        'landscape' => ['width' => 1920, 'height' => 1080, 'fps' => 30],
    ],

    // Worker side (the owner's computer)
    'api_url' => env('CREATIVE_API_URL', rtrim((string) env('APP_URL', 'http://localhost'), '/').'/api/internal/marketing'),
    'api_token' => env('CREATIVE_API_TOKEN'),            // marketing token with the scope creative:work
    'comfyui_url' => env('COMFYUI_URL', 'http://127.0.0.1:8188'),
    'comfyui_timeout' => (int) env('COMFYUI_TIMEOUT', 1200),   // seconds for one ComfyUI job
    'workflows_dir' => env('CREATIVE_WORKFLOWS_DIR', storage_path('app/creative/workflows')),
    'ffmpeg_bin' => env('FFMPEG_BIN', 'ffmpeg'),
    'ffprobe_bin' => env('FFPROBE_BIN', 'ffprobe'),
    'chrome_bin' => env('CHROME_BIN', 'google-chrome'),  // renders text (Arabic included) to a transparent PNG; this FFmpeg build has no drawtext
    'max_clip_seconds' => 15,                            // a source video is cut to this
    'brand_color' => '#e5177a',
    'text_font' => "'Cairo', 'Noto Sans Arabic', 'Noto Sans', sans-serif",
    'logo' => public_path('logo.png'),
];
