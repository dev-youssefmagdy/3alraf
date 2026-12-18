<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * AI department, phase 6: the latest engagement figures of a published social post (likes, comments, shares, reach), read from the
 * platform by `social:refresh-metrics`. Only adds this table; it has no foreign key, so it does not depend on `social_posts` existing.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('social_post_metrics', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('social_post_id')->unique();
            $t->json('metrics');                        // likes, comments, shares, reach, saved: a key is absent when the platform did not give it
            $t->timestamp('fetched_at');
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('social_post_metrics');
    }
};
