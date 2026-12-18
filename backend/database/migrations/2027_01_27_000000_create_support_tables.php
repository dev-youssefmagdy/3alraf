<?php

use App\Models\Marketer;
use Database\Seeders\PermissionSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

/**
 * AI customer support: one conversation per customer thread (a DM thread, or one customer's comments
 * on one post) and its messages. `external_id` is unique per platform, which is what makes a redelivered webhook harmless.
 * Existing marketer accounts get the new `support.*` permissions (same owner decision as 2027_01_24).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('support_conversations', function (Blueprint $t) {
            $t->id();
            $t->string('platform', 20);                 // facebook | instagram
            $t->string('kind', 10);                     // dm | comment
            $t->string('thread_key', 190)->unique();    // platform:kind:customer[:post]
            $t->string('customer_id', 64);              // PSID / IGSID / commenter id
            $t->string('customer_name')->nullable();
            $t->string('post_id', 100)->nullable();     // comments only
            $t->string('status', 20)->default('open');  // open | human | closed
            $t->boolean('ai_paused')->default(false);   // true while a person owns the conversation
            $t->foreignId('assigned_to')->nullable()->constrained('marketers')->nullOnDelete();
            $t->string('intent', 40)->nullable();
            $t->unsignedTinyInteger('confidence')->nullable();
            $t->unsignedInteger('unread')->default(0);
            $t->timestamp('last_customer_at')->nullable();   // start of the platform's 24 h reply window
            $t->timestamp('last_message_at')->nullable()->index();
            $t->timestamps();
            $t->index(['status', 'last_message_at']);
        });

        Schema::create('support_messages', function (Blueprint $t) {
            $t->id();
            $t->foreignId('conversation_id')->constrained('support_conversations')->cascadeOnDelete();
            $t->string('platform', 20);
            $t->string('external_id', 190)->nullable();  // platform message / comment id
            $t->string('direction', 10);                 // in | out | note
            $t->string('author', 10);                    // customer | ai | human
            $t->text('body');
            $t->string('status', 20)->default('received'); // received | suggested | sent | failed | discarded
            $t->json('meta')->nullable();                // intent, confidence, reason, provider, tokens
            $t->text('error')->nullable();
            $t->foreignId('sent_by')->nullable()->constrained('marketers')->nullOnDelete();
            $t->timestamps();
            $t->unique(['platform', 'external_id']);
            $t->index(['conversation_id', 'id']);
        });

        if (Schema::hasTable('permissions') && Schema::hasTable('marketers')) {
            (new PermissionSeeder)->run();
            app(PermissionRegistrar::class)->forgetCachedPermissions();
            Marketer::query()->each(fn (Marketer $m) => $m->givePermissionTo(['support.view', 'support.reply', 'support.manage']));
            app(PermissionRegistrar::class)->forgetCachedPermissions();
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('support_messages');
        Schema::dropIfExists('support_conversations');
    }
};
