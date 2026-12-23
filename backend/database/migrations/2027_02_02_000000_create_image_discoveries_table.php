<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Image discovery (docs/IMAGE_DISCOVERY.md): one run per product and the scored web pictures it found. Only adds these two tables.
 * A candidate that was applied keeps the detached original image rows in `backup` (their files stay on the media disk) until it is restored.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('image_discoveries', function (Blueprint $t) {
            $t->id();
            $t->foreignId('product_id')->constrained()->cascadeOnDelete();
            $t->unsignedBigInteger('admin_id')->nullable();
            $t->string('status', 10)->default('pending')->index();  // pending | running | done | failed
            $t->json('identification')->nullable();                 // brand, name, model, size read from the current photo
            $t->json('queries')->nullable();
            $t->json('notes')->nullable();                          // codes of the parts that could not run (lang image_discovery.notes)
            $t->timestamps();
        });
        Schema::create('image_discovery_candidates', function (Blueprint $t) {
            $t->id();
            $t->foreignId('image_discovery_id')->constrained()->cascadeOnDelete();
            $t->char('url_hash', 40);
            $t->text('image_url');
            $t->text('thumbnail_url')->nullable();
            $t->text('page_url')->nullable();
            $t->string('title', 300)->nullable();
            $t->string('source', 255)->nullable();                  // domain of the page
            $t->string('origin', 20)->default('bing');              // bing | duckduckgo | google_lens | bing_visual | other
            $t->unsignedInteger('width')->nullable();
            $t->unsignedInteger('height')->nullable();
            $t->float('similarity')->nullable();                    // cosine with the current photo (embedder)
            $t->json('scores')->nullable();                         // parts 0-100; null until the picture was downloaded and measured
            $t->unsignedTinyInteger('score')->nullable();
            $t->string('license', 12)->default('unknown');          // unknown | restricted | trusted
            $t->timestamp('applied_at')->nullable();
            $t->unsignedBigInteger('applied_by')->nullable();
            $t->unsignedBigInteger('applied_image_id')->nullable();
            $t->json('backup')->nullable();                         // [{path, thumb_path, sort_order}] of the replaced image
            $t->timestamp('restored_at')->nullable();
            $t->timestamps();
            $t->unique(['image_discovery_id', 'url_hash']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('image_discovery_candidates');
        Schema::dropIfExists('image_discoveries');
    }
};
