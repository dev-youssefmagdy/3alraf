<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Blog post cover (media disk path): shown on the blog cards and the post page, and used as the post's og:image. Empty = the tinted band as before. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('blog_posts', function (Blueprint $t) {
            $t->string('cover_image')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('blog_posts', function (Blueprint $t) {
            $t->dropColumn('cover_image');
        });
    }
};
