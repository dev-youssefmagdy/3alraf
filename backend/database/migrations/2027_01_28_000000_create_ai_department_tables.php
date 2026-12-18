<?php

use App\Support\Marketing\MarketingPermissions;
use Database\Seeders\PermissionSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * AI department, phase 2: agent profiles (overrides of config/ai_department.php), business memory and the agent run history.
 * Only adds tables and the permissions ai_agents.* / ai_memory.*; touches no existing table or data.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('marketing_agents', function (Blueprint $t) {
            $t->id();
            $t->string('key', 40)->unique();
            $t->text('instructions')->nullable();          // null = the default of config/ai_department.php
            $t->string('provider', 20)->nullable();
            $t->string('model', 80)->nullable();
            $t->json('tools')->nullable();                 // null = the default tool list
            $t->unsignedInteger('daily_run_limit')->nullable();   // null = no limit
            $t->boolean('is_active')->default(true);
            $t->unsignedBigInteger('updated_by')->nullable();     // marketers.id
            $t->timestamps();
        });

        Schema::create('marketing_memories', function (Blueprint $t) {
            $t->id();
            $t->string('kind', 30);
            $t->string('title', 200);
            $t->text('body');
            $t->json('data')->nullable();                  // structured extras, e.g. source links of a market report
            $t->date('occurred_on');
            $t->string('source', 10);                      // mcp | panel
            $t->unsignedBigInteger('token_id')->nullable();
            $t->unsignedBigInteger('marketer_id')->nullable();
            $t->timestamp('archived_at')->nullable();
            $t->timestamps();
            $t->index(['kind', 'occurred_on']);
        });

        Schema::create('marketing_agent_runs', function (Blueprint $t) {
            $t->id();
            $t->string('agent', 40);
            $t->string('request', 500);
            $t->string('status', 12)->default('started'); // started | succeeded | failed
            $t->text('summary')->nullable();
            $t->json('tools')->nullable();                 // tool names the run used
            $t->string('error', 500)->nullable();
            $t->unsignedBigInteger('token_id')->nullable();
            $t->timestamp('finished_at')->nullable();
            $t->timestamps();
            $t->index(['agent', 'created_at']);
        });

        if (Schema::hasTable('permissions') && Schema::hasTable('roles')) {
            (new PermissionSeeder)->run();   // creates the new permissions and re-syncs marketer-owner
            app(PermissionRegistrar::class)->forgetCachedPermissions();
            Role::query()->where(['name' => MarketingPermissions::ROLE, 'guard_name' => MarketingPermissions::GUARD])->first()
                ?->givePermissionTo(['ai_agents.view', 'ai_memory.view']);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('marketing_agent_runs');
        Schema::dropIfExists('marketing_memories');
        Schema::dropIfExists('marketing_agents');
    }
};
