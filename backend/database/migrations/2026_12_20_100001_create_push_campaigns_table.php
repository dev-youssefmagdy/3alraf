<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Push notifications sent to app / website devices: written by an admin (source manual) or by `push:auto`. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('push_campaigns', function (Blueprint $t) {
            $t->id();
            $t->json('title');
            $t->json('body');
            $t->string('url', 500)->nullable();
            $t->string('source', 30)->default('manual');   // manual | flash_sale | bundle | new_products
            $t->unsignedBigInteger('subject_id')->nullable();
            $t->unsignedInteger('sent_count')->default(0);
            $t->unsignedInteger('failed_count')->default(0);
            $t->timestamps();
            $t->unique(['source', 'subject_id']);   // one automatic notification per flash sale / bundle (NULLs never collide)
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('push_campaigns');
    }
};
