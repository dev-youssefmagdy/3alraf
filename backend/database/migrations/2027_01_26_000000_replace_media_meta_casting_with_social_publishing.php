<?php

use App\Models\Marketer;
use App\Support\Marketing\MarketingPermissions;
use Database\Seeders\PermissionSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Owner decision 2026-12-13: the private social-media library, Meta ad drafts and the AI Casting Studio are removed from the marketer panel.
 * Replaced by direct social publishing: connected accounts (social_accounts) + one published post per approved `social_content` suggestion
 * (social_posts). Drops the old tables / permissions / token scopes and the `media_asset` suggestions (briefs only, nothing published).
 * down() recreates only the new tables' absence: the removed data is not restorable.
 */
return new class extends Migration
{
    private const DROP = ['casting_live_products', 'model_usage_history', 'model_pose_presets', 'model_generation_history', 'casting_candidates', 'casting_sessions',
        'virtual_model_reference_images', 'virtual_models', 'social_media_asset_versions', 'social_media_assets', 'meta_audit_logs', 'meta_campaign_approvals', 'meta_campaign_drafts'];

    private const OLD_SCOPES = ['media:write', 'meta:read', 'meta:draft', 'suggestions:write:media_asset'];

    public function up(): void
    {
        Schema::disableForeignKeyConstraints();
        foreach (self::DROP as $t) {
            Schema::dropIfExists($t);
        }
        Schema::enableForeignKeyConstraints();

        Schema::create('social_accounts', function (Blueprint $t) {
            $t->id();
            $t->string('platform', 20)->unique();                 // facebook | instagram | tiktok
            $t->string('status', 20)->default('disconnected');    // connected | disconnected | error
            $t->string('account_id', 100)->nullable();            // Page id / Instagram user id / TikTok open_id
            $t->string('account_name', 191)->nullable();
            $t->text('credentials')->nullable();                  // encrypted JSON (tokens, client key / secret); never returned or logged
            $t->json('settings')->nullable();                     // non-secret options (TikTok privacy level / mode)
            $t->timestamp('token_expires_at')->nullable();
            $t->timestamp('last_checked_at')->nullable();
            $t->text('last_error')->nullable();
            $t->foreignId('connected_by')->nullable()->constrained('marketers')->nullOnDelete();
            $t->timestamps();
        });

        Schema::create('social_posts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('suggestion_id')->unique()->constrained('marketing_suggestions')->cascadeOnDelete();
            $t->string('platform', 20)->index();
            $t->string('status', 20)->default('queued')->index();   // queued | publishing | published | failed
            $t->string('external_id', 191)->nullable();
            $t->string('permalink', 500)->nullable();
            $t->text('error')->nullable();
            $t->unsignedSmallInteger('attempts')->default(0);
            $t->timestamp('scheduled_at')->nullable();
            $t->timestamp('published_at')->nullable();
            $t->foreignId('requested_by')->nullable()->constrained('marketers')->nullOnDelete();
            $t->timestamps();
        });

        if (Schema::hasTable('marketing_suggestions')) {
            DB::table('marketing_suggestions')->where('type', 'media_asset')->delete();
            // old platform values → the three publishable platforms; anything else can no longer be published
            foreach (DB::table('marketing_suggestions')->where('type', 'social_content')->get(['id', 'payload', 'status']) as $s) {
                $p = json_decode((string) $s->payload, true) ?: [];
                [$platform, $format] = match ($p['platform'] ?? null) {
                    'instagram_story' => ['instagram', 'story'], 'reels' => ['instagram', 'reel'], default => [$p['platform'] ?? null, $p['format'] ?? 'post'],
                };
                $p['platform'] = $platform;
                $p['format'] = $format;
                $update = ['payload' => json_encode($p, JSON_UNESCAPED_UNICODE)];
                if (! in_array($platform, ['facebook', 'instagram', 'tiktok'], true) && ! in_array($s->status, ['applied', 'rejected', 'archived', 'expired'], true)) {
                    $update['status'] = 'archived';
                }
                DB::table('marketing_suggestions')->where('id', $s->id)->update($update);
            }
        }

        if (Schema::hasTable('marketing_api_tokens')) {
            foreach (DB::table('marketing_api_tokens')->get(['id', 'scopes']) as $t) {
                $scopes = json_decode((string) $t->scopes, true) ?: [];
                if (array_intersect($scopes, self::OLD_SCOPES)) {
                    DB::table('marketing_api_tokens')->where('id', $t->id)->update(['scopes' => json_encode(array_values(array_diff($scopes, self::OLD_SCOPES)))]);
                }
            }
        }

        if (Schema::hasTable('permissions')) {
            $old = DB::table('permissions')->where(fn ($q) => $q->where('name', 'like', 'ai_media.%')->orWhere('name', 'like', 'ai_casting.%')->orWhere('name', 'like', 'meta_ads.%'))->pluck('id');
            DB::table('role_has_permissions')->whereIn('permission_id', $old)->delete();
            DB::table('model_has_permissions')->whereIn('permission_id', $old)->delete();
            DB::table('permissions')->whereIn('id', $old)->delete();
            app(PermissionRegistrar::class)->forgetCachedPermissions();
            if (Schema::hasTable('marketers')) {
                (new PermissionSeeder)->run();   // creates social.* and syncs marketer-owner
                app(PermissionRegistrar::class)->forgetCachedPermissions();
                Role::query()->where(['name' => MarketingPermissions::ROLE, 'guard_name' => MarketingPermissions::GUARD])->first()?->givePermissionTo('social.view');
                // accounts that held direct permissions (2027_01_24) keep full access, including the new social ones
                Marketer::query()->whereHas('permissions')->each(fn (Marketer $m) => $m->givePermissionTo(MarketingPermissions::PANEL));
                app(PermissionRegistrar::class)->forgetCachedPermissions();
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('social_posts');
        Schema::dropIfExists('social_accounts');
    }
};
