<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * AI department, phase 5: the creative studio queue. A job is asked for by Claude (MCP), done by the local worker
 * (`php artisan creative:work`: ComfyUI or FFmpeg) and its finished files are the asset library. Only adds this table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('creative_jobs', function (Blueprint $t) {
            $t->id();
            $t->string('kind', 10);                         // image | video
            $t->string('engine', 10);                       // comfyui | ffmpeg
            $t->string('status', 12)->default('queued')->index();   // queued | running | succeeded | failed | cancelled
            $t->string('title', 200);
            $t->unsignedBigInteger('product_id')->nullable()->index();
            $t->json('input');                              // prompt, workflow, preset, sources, texts…
            $t->json('result')->nullable();                 // files: [{path, url, mime, bytes}], meta
            $t->string('error', 1000)->nullable();
            $t->string('worker', 80)->nullable();
            $t->unsignedBigInteger('token_id')->nullable();         // the token that asked
            $t->unsignedBigInteger('worker_token_id')->nullable();  // the token that claimed it
            $t->timestamp('claimed_at')->nullable();
            $t->timestamp('finished_at')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('creative_jobs');
    }
};
