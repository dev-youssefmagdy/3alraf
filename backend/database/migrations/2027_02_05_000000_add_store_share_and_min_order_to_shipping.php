<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The store's share of the carrier cost (on the company = the default of its zones, on a price row = that zone's own) and a zone's own
 * minimum order. All empty = as before: the customer price is typed by hand and the general minimum applies.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['shipping_companies', 'shipping_rates'] as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->string('absorb_type', 10)->nullable();      // percent|fixed
                $t->decimal('absorb_value', 14, 2)->nullable();
            });
        }
        Schema::table('shipping_rates', function (Blueprint $t) {
            $t->decimal('min_order', 14, 2)->nullable();        // goods subtotal (null = the general setting, 0 = no minimum)
        });
    }

    /** `price` keeps the last calculated customer price, so the shop goes on charging the same after a rollback. */
    public function down(): void
    {
        Schema::table('shipping_rates', function (Blueprint $t) {
            $t->dropColumn(['absorb_type', 'absorb_value', 'min_order']);
        });
        Schema::table('shipping_companies', function (Blueprint $t) {
            $t->dropColumn(['absorb_type', 'absorb_value']);
        });
    }
};
