<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // [{label, amount}]: the breakdown of the order's extra costs. Their sum is kept in other_cost (shipping_cost = 0), so every calculation is unchanged.
        Schema::table('purchase_orders', fn (Blueprint $t) => $t->json('expenses')->nullable()->after('other_cost'));
    }

    public function down(): void
    {
        Schema::table('purchase_orders', fn (Blueprint $t) => $t->dropColumn('expenses'));
    }
};
