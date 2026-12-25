<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Seasonal themes by date: an optional window per theme version. `marketing:switch-theme` (every 5 minutes) activates the version whose
 * window has opened and goes back to the default colours when the active one's window has closed. Both empty = manual only, as before.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('marketing_themes', function (Blueprint $t) {
            $t->timestamp('starts_at')->nullable();
            $t->timestamp('ends_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('marketing_themes', function (Blueprint $t) {
            $t->dropColumn(['starts_at', 'ends_at']);
        });
    }
};
