<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('purchase_orders', function (Blueprint $t) {
            $t->string('supplier_invoice_number', 100)->nullable()->after('ordered_at');
            $t->date('supplier_invoice_date')->nullable()->after('supplier_invoice_number');
            $t->string('invoice_file')->nullable()->after('supplier_invoice_date'); // private disk, like expenses.attachment
        });
    }

    public function down(): void
    {
        Schema::table('purchase_orders', fn (Blueprint $t) => $t->dropColumn(['supplier_invoice_number', 'supplier_invoice_date', 'invoice_file']));
    }
};
