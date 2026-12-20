<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** "Sign in with Apple" (iOS app): customers.apple_id (Apple `sub`, freed on soft delete) and the refresh token used to revoke it on account deletion. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $t) {
            $t->string('apple_id', 120)->nullable()->unique()->after('google_id');
            $t->text('apple_refresh_token')->nullable()->after('apple_id');
        });
    }

    public function down(): void
    {
        Schema::table('customers', function (Blueprint $t) {
            $t->dropUnique(['apple_id']);
            $t->dropColumn(['apple_id', 'apple_refresh_token']);
        });
    }
};
