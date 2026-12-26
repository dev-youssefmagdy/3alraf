<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Orders sent to the shipping company Bosta. unique(order_id) is what keeps one order from ever becoming two paid deliveries. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bosta_shipments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('order_id')->unique()->constrained()->cascadeOnDelete();
            $t->string('status', 10);                                    // App\Enums\BostaStatus
            $t->string('bosta_id', 64)->nullable()->index();
            $t->string('tracking_number', 64)->nullable();
            $t->unsignedSmallInteger('state')->nullable();               // Bosta's own state number (lang bosta.states)
            $t->string('type', 30)->nullable();                          // Bosta's own type from its last status update: SEND, or RTO once the parcel goes back to the store
            $t->unsignedSmallInteger('exception_code')->nullable();      // Bosta's number for the reason of a delivery exception (lang bosta.exceptions)
            $t->string('last_error', 500)->nullable();                   // Bosta's refusal, or its reason for a delivery exception
            $t->decimal('cod_amount', 14, 2);                            // what was sent: cash the courier collects, parcel size, area
            $t->string('size', 12);
            $t->string('city');
            $t->string('district');
            $t->foreignId('approved_by')->nullable()->constrained('admins')->nullOnDelete();
            $t->boolean('automatic')->default(false);                    // kept apart from approved_by, which becomes null when the admin is deleted
            $t->dateTime('sent_at');                                     // when the last request went out
            $t->unsignedBigInteger('last_event_ms')->nullable();         // Bosta's clock (ms), so an older status update never wins
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bosta_shipments');
    }
};
