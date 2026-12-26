<?php

use App\Enums\Marketing\SuggestionTypeKey;
use App\Http\Controllers\Auth\MarketerLoginController;
use App\Http\Controllers\Marketer\AiDepartmentController;
use App\Http\Controllers\Marketer\AnalyticsController;
use App\Http\Controllers\Marketer\ApiLogController;
use App\Http\Controllers\Marketer\DashboardController;
use App\Http\Controllers\Marketer\GiftFinderController;
use App\Http\Controllers\Marketer\IntegrationClientController;
use App\Http\Controllers\Marketer\MarketerAccountController;
use App\Http\Controllers\Marketer\MarketingTokenController;
use App\Http\Controllers\Marketer\PurchasePhotoController;
use App\Http\Controllers\Marketer\SocialController;
use App\Http\Controllers\Marketer\SuggestionController;
use App\Http\Controllers\Marketer\SupportController;
use App\Http\Controllers\Marketer\Tools;
use Illuminate\Support\Facades\Route;

// Marketer panel /marketer: standalone app with its own accounts (table `marketers`, guard `marketer`), login, locale and roles.
// No route here links to /admin and no admin session opens it (ADMIN_REDESIGN_MARKETER_SPLIT_PLAN.md B1–B3). Names marketer.*.
Route::prefix('marketer')->middleware('admin.locale:marketer')->name('marketer.')->group(function () {
    Route::middleware('guest:marketer')->controller(MarketerLoginController::class)->group(function () {
        Route::get('login', 'show')->name('login');
        Route::post('login/validate', 'validateForm')->middleware('throttle:login-validate')->name('login.validate');
        Route::post('login', 'login')->middleware('throttle:auth')->name('login.submit');
        Route::get('login/otp', 'otpForm')->name('login.otp');
        Route::post('login/otp', 'verifyOtp')->middleware('throttle:auth')->name('login.otp.verify');
        Route::post('login/otp/resend', 'resendOtp')->middleware('throttle:auth-strict')->name('login.otp.resend');
    });
    Route::middleware('auth:marketer')->group(function () {
        Route::post('logout', [MarketerLoginController::class, 'logout'])->name('logout');
        Route::get('locale/{code}', function (string $code) {
            session()->put('marketer_locale', $code);

            return back();
        })->name('locale');
    });
});

// Panel gate `marketing.panel` (any marketing permission on guard `marketer`) + one `can:` per route. Nav: App\Support\Marketing\MarketerNav.
Route::prefix('marketer')->middleware(['admin.locale:marketer', 'auth:marketer', 'can:marketing.panel'])->name('marketer.')->group(function () {
    Route::get('/', [DashboardController::class, 'index'])->name('dashboard');
    Route::get('analytics', [AnalyticsController::class, 'index'])->middleware('can:marketing.analytics')->name('analytics.index');

    // Suggestions Center (P5, MCP.md §16/§17/§24). View: ai_suggestions.view; each action its own permission (+ the type's own approve permission
    // ai_seo / ai_blog / ai_theme .approve, checked by SuggestionEngine). Approve / apply exist ONLY here (never on the API).
    Route::prefix('suggestions')->name('suggestions.')->controller(SuggestionController::class)->group(function () {
        Route::get('/', 'index')->middleware('can:ai_suggestions.view')->name('index');
        Route::get('datatable', 'datatable')->middleware('can:ai_suggestions.view')->name('datatable');
        Route::get('log', 'log')->middleware('can:ai_suggestions.view')->name('log');
        Route::get('log/executions', 'logExecutions')->middleware('can:ai_suggestions.view')->name('log.executions');
        Route::get('log/approvals', 'logApprovals')->middleware('can:ai_suggestions.view')->name('log.approvals');
        foreach (SuggestionTypeKey::pages() as $page) {
            Route::get($page, 'page')->defaults('page', $page)->middleware('can:ai_suggestions.view')->name($page);
        }
        // images downloaded for a new_product suggestion (private disk, by content hash): reviewers only, never public
        Route::get('image/{sha}', 'image')->where('sha', '[a-f0-9]{64}')->middleware('can:ai_suggestions.view')->name('image');
        Route::post('purchases/photos', [PurchasePhotoController::class, 'store'])->middleware('can:ai_suggestions.edit')->name('purchases.photos');
        Route::post('themes/revert', 'themeRevert')->middleware('can:ai_theme.approve')->name('themes.revert');
        Route::post('themes/off', 'themeOff')->middleware('can:ai_theme.approve')->name('themes.off');
        Route::post('themes/{id}/activate', 'themeActivate')->whereNumber('id')->middleware('can:ai_theme.approve')->name('themes.activate');
        Route::post('themes/{id}/window', 'themeWindow')->whereNumber('id')->middleware('can:ai_theme.approve')->name('themes.window');

        Route::prefix('{id}')->whereNumber('id')->group(function () {
            Route::get('/', 'show')->middleware('can:ai_suggestions.view')->name('show');
            Route::get('items/{product}/{variant}', 'item')->whereNumber(['product', 'variant'])->middleware('can:ai_suggestions.view')->name('item');
            Route::get('edit', 'edit')->middleware('can:ai_suggestions.edit')->name('edit');
            Route::post('validate', 'validateEdit')->middleware('can:ai_suggestions.edit')->name('validate');
            Route::put('/', 'update')->middleware('can:ai_suggestions.edit')->name('update');
            Route::post('review', 'review')->middleware('can:ai_suggestions.edit')->name('review');
            Route::post('resnapshot', 'resnapshot')->middleware('can:ai_suggestions.edit')->name('resnapshot');
            Route::post('approve', 'approve')->middleware('can:ai_suggestions.approve')->name('approve');
            Route::post('reject', 'reject')->middleware('can:ai_suggestions.reject')->name('reject');
            Route::post('apply', 'apply')->middleware('can:ai_suggestions.apply')->name('apply');
            Route::post('rollback', 'rollback')->middleware('can:ai_suggestions.apply')->name('rollback');
            Route::post('archive', 'archive')->middleware('can:ai_suggestions.archive')->name('archive');
            Route::post('publish', 'publish')->middleware(['can:ai_suggestions.apply', 'can:ai_blog.approve'])->name('publish');
            Route::get('preview', 'preview')->middleware('can:ai_suggestions.view')->name('preview');
        });
    });

    // Social publishing (Instagram, Facebook, TikTok): accounts + setup guides, publish log. Posts are drafted as social_content suggestions
    // and published when a person with social.publish approves them (SuggestionController@approve). Tokens never leave Laravel.
    Route::prefix('social')->name('social.')->controller(SocialController::class)->group(function () {
        $p = '(instagram|facebook|tiktok)';
        Route::get('accounts', 'accounts')->middleware('can:social.view')->name('accounts');
        Route::get('guide/{platform}', 'guide')->where('platform', $p)->middleware('can:social.view')->name('guide');
        Route::get('posts', 'posts')->middleware('can:social.view')->name('posts');
        Route::post('posts/{id}/retry', 'retry')->whereNumber('id')->middleware(['can:social.publish', 'throttle:10,1'])->name('posts.retry');
        Route::post('posts/{id}/uploaded', 'uploaded')->whereNumber('id')->middleware(['can:social.publish', 'throttle:60,1'])->name('posts.uploaded');
        Route::middleware(['can:social.connect', 'throttle:20,1'])->group(function () use ($p) {
            Route::post('facebook/connect', 'connectFacebook')->name('facebook.connect');
            Route::post('instagram/connect', 'connectInstagram')->name('instagram.connect');
            Route::post('tiktok/connect', 'connectTiktok')->name('tiktok.connect');
            Route::get('tiktok/callback', 'tiktokCallback')->name('tiktok.callback');
            Route::post('{platform}/test', 'test')->where('platform', $p)->name('test');
            Route::post('{platform}/disconnect', 'disconnect')->where('platform', $p)->name('disconnect');
            Route::post('{platform}/automatic', 'automatic')->where('platform', $p)->name('automatic');
        });
    });

    // AI department: agent profiles handed to Claude at the start of a run, business memory and the run history (config/ai_department.php).
    // Notes and history only: nothing here approves, applies or publishes.
    Route::prefix('ai')->name('ai.')->controller(AiDepartmentController::class)->group(function () {
        Route::get('agents', 'agents')->middleware('can:ai_agents.view')->name('agents');
        Route::post('agents/{key}', 'saveAgent')->where('key', '[a-z_]+')->middleware('can:ai_agents.manage')->name('agents.save');
        Route::get('/', 'overview')->middleware('can:ai_agents.view')->name('overview');
        Route::get('runs', 'runs')->middleware('can:ai_agents.view')->name('runs');
        Route::get('studio', 'studio')->middleware('can:ai_agents.view')->name('studio');
        Route::post('studio/{id}/cancel', 'cancelJob')->whereNumber('id')->middleware('can:ai_agents.manage')->name('studio.cancel');
        Route::get('calendar', 'calendar')->middleware('can:ai_memory.view')->name('calendar');
        Route::get('opportunities', 'opportunities')->middleware('can:marketing.analytics')->name('opportunities');
        Route::post('opportunities/weights', 'saveWeights')->middleware('can:ai_agents.manage')->name('opportunities.weights');
        Route::get('memory', 'memory')->middleware('can:ai_memory.view')->name('memory');
        Route::post('memory', 'storeMemory')->middleware('can:ai_memory.manage')->name('memory.store');
        Route::post('memory/{id}/archive', 'archiveMemory')->whereNumber('id')->middleware('can:ai_memory.manage')->name('memory.archive');
    });

    // Customer support: unified Facebook / Instagram inbox, template replies, drafts, human takeover, settings.
    // Messages arrive on POST /webhooks/meta (signed by Meta); platform tokens are the ones of Social → Accounts.
    Route::prefix('support')->name('support.')->controller(SupportController::class)->group(function () {
        Route::get('/', 'inbox')->middleware('can:support.view')->name('inbox');
        Route::middleware(['can:support.reply', 'throttle:60,1'])->group(function () {
            Route::post('messages/{messageId}/approve', 'approve')->whereNumber('messageId')->name('messages.approve');
            Route::post('messages/{messageId}/discard', 'discard')->whereNumber('messageId')->name('messages.discard');
            foreach (['reply', 'takeover', 'release', 'close', 'assign', 'note'] as $action) {
                Route::post("{id}/$action", $action)->whereNumber('id')->name($action);
            }
        });
        Route::middleware('can:support.manage')->group(function () {
            Route::get('settings', 'settings')->name('settings');
            Route::post('settings', 'saveSettings')->name('settings.save');
            Route::post('settings/try', 'try')->middleware('throttle:60,1')->name('settings.try');
            Route::post('settings/tiktok', 'connectTiktok')->middleware('throttle:10,1')->name('settings.tiktok');
            Route::get('settings/tiktok/callback', 'tiktokCallback')->middleware('throttle:10,1')->name('settings.tiktok.callback');
            Route::post('settings/tiktok/disconnect', 'disconnectTiktok')->name('settings.tiktok.disconnect');
            Route::post('settings/subscribe', 'subscribe')->middleware('throttle:10,1')->name('settings.subscribe');
        });
    });

    // Gift Finder admin (moved from /admin/gift-finder; old URLs 301 here)
    Route::prefix('gift-finder')->name('gift-finder.')->controller(GiftFinderController::class)->group(function () {
        Route::get('/', 'index')->middleware('can:gift_finder.view')->name('index');
        Route::get('tags', 'tags')->middleware('can:gift_finder.view')->name('tags');
        Route::post('tags', 'saveTags')->middleware('can:gift_finder.manage')->name('tags.save');
        Route::post('tags/suggest', 'suggestTags')->middleware('can:gift_finder.manage')->name('tags.suggest');
    });

    // n8n integration API clients (moved from /admin/integration-clients; old URLs 301 here)
    Route::prefix('integration-clients')->name('integration-clients.')->controller(IntegrationClientController::class)->group(function () {
        Route::get('/', 'index')->middleware('can:integration_clients.view')->name('index');
        Route::get('datatable', 'datatable')->middleware('can:integration_clients.view')->name('datatable');
        Route::post('/', 'store')->middleware('can:integration_clients.manage')->name('store');
        Route::put('{id}', 'update')->whereNumber('id')->middleware('can:integration_clients.manage')->name('update');
        Route::post('{id}/rotate', 'rotate')->whereNumber('id')->middleware('can:integration_clients.manage')->name('rotate');
        Route::post('{id}/revoke', 'revoke')->whereNumber('id')->middleware('can:integration_clients.manage')->name('revoke');
    });

    // Marketing tools (owner decision Q1: in both panels). Same controllers / services / views as /admin through thin subclasses
    // (App\Http\Controllers\Marketer\Tools\*), own route names marketer.{uri}.*, gated by the marketer guard's own permissions.
    foreach ([
        'banners' => Tools\BannerController::class, 'discount-codes' => Tools\DiscountCodeController::class, 'flash-sales' => Tools\FlashSaleController::class,
        'bundles' => Tools\BundleController::class, 'blog-posts' => Tools\BlogPostController::class, 'static-pages' => Tools\StaticPageController::class,
        'custom-pages' => Tools\CustomPageController::class,
    ] as $uri => $ctl) {
        Route::get("$uri/datatable", [$ctl, 'datatable'])->name("$uri.datatable");
        Route::post("$uri/validate/{id?}", [$ctl, 'validateForm'])->name("$uri.validate");
        Route::resource($uri, $ctl)->except('show')->parameters([$uri => 'id']);
    }
    Route::get('bundles/{id}/qr', [Tools\BundleController::class, 'qr'])->whereNumber('id')->middleware('can:bundles.view')->name('bundles.qr');
    Route::post('bundles/{id}/qr/regenerate', [Tools\BundleController::class, 'regenerateQr'])->whereNumber('id')->middleware('can:bundles.edit')->name('bundles.qr.regenerate');

    Route::get('seo', [Tools\SeoSettingsController::class, 'edit'])->name('seo.edit');
    Route::put('seo', [Tools\SeoSettingsController::class, 'update'])->name('seo.update');
    Route::post('seo/validate', [Tools\SeoSettingsController::class, 'validateForm'])->name('seo.validate');
    Route::get('affiliates/datatable', [Tools\AffiliateController::class, 'datatable'])->name('affiliates.datatable');
    Route::get('affiliates', [Tools\AffiliateController::class, 'index'])->name('affiliates.index');
    Route::post('affiliates/{id}/approve', [Tools\AffiliateController::class, 'approve'])->whereNumber('id')->name('affiliates.approve');
    Route::post('affiliates/{id}/suspend', [Tools\AffiliateController::class, 'suspend'])->whereNumber('id')->name('affiliates.suspend');
    Route::delete('affiliates/{id}', [Tools\AffiliateController::class, 'destroy'])->whereNumber('id')->name('affiliates.destroy');
    Route::get('product-lists', [Tools\ProductListController::class, 'index'])->name('product-lists.index');
    Route::post('product-lists/{type}/validate', [Tools\ProductListController::class, 'validateForm'])->name('product-lists.validate');
    Route::put('product-lists/{type}', [Tools\ProductListController::class, 'update'])->name('product-lists.update');
    Route::get('reviews/datatable', [Tools\ReviewController::class, 'datatable'])->name('reviews.datatable');
    Route::get('reviews', [Tools\ReviewController::class, 'index'])->name('reviews.index');
    Route::post('reviews/{id}/approve', [Tools\ReviewController::class, 'approve'])->whereNumber('id')->name('reviews.approve');
    Route::post('reviews/{id}/reject', [Tools\ReviewController::class, 'reject'])->whereNumber('id')->name('reviews.reject');
    Route::delete('reviews/{id}', [Tools\ReviewController::class, 'destroy'])->whereNumber('id')->name('reviews.destroy');

    // Marketer accounts (own table `marketers`, roles marketer / marketer-owner); the admin panel never manages them
    Route::prefix('accounts')->name('accounts.')->controller(MarketerAccountController::class)->group(function () {
        Route::get('/', 'index')->middleware('can:marketers.view')->name('index');
        Route::middleware('can:marketers.manage')->group(function () {
            Route::get('create', 'create')->name('create');
            Route::post('validate/{id?}', 'validateForm')->whereNumber('id')->name('validate');
            Route::post('/', 'store')->name('store');
            Route::get('{id}/edit', 'edit')->whereNumber('id')->name('edit');
            Route::put('{id}', 'update')->whereNumber('id')->name('update');
            Route::delete('{id}', 'destroy')->whereNumber('id')->name('destroy');
        });
    });

    // Marketing internal API service tokens (MCP server) + their request log
    Route::prefix('api-tokens')->name('tokens.')->middleware('can:marketing.tokens.manage')->controller(MarketingTokenController::class)->group(function () {
        Route::get('/', 'index')->name('index');
        Route::get('datatable', 'datatable')->name('datatable');
        Route::post('validate', 'validateForm')->name('validate');
        Route::post('/', 'store')->name('store');
        Route::post('{id}/revoke', 'revoke')->whereNumber('id')->name('revoke');
    });
    Route::prefix('api-log')->name('api-log.')->middleware('can:marketing.audit.view')->controller(ApiLogController::class)->group(function () {
        Route::get('/', 'index')->name('index');
        Route::get('datatable', 'datatable')->name('datatable');
    });
});
