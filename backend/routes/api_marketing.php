<?php

use App\Enums\Marketing\SuggestionTypeKey;
use App\Http\Controllers\Api\Marketing\AiDepartmentController as AI;
use App\Http\Controllers\Api\Marketing\AnalyticsController as A;
use App\Http\Controllers\Api\Marketing\CatalogController as C;
use App\Http\Controllers\Api\Marketing\ContentController as T;
use App\Http\Controllers\Api\Marketing\CreativeController as CR;
use App\Http\Controllers\Api\Marketing\ImageCandidateController as IC;
use App\Http\Controllers\Api\Marketing\ImageEmbeddingController as IE;
use App\Http\Controllers\Api\Marketing\ImageSuggestionController as IS;
use App\Http\Controllers\Api\Marketing\MerchandisingController as M;
use App\Http\Controllers\Api\Marketing\PurchasePhotoController as PP;
use App\Http\Controllers\Api\Marketing\SocialController;
use App\Http\Controllers\Api\Marketing\SuggestionController as S;
use App\Support\Marketing\MarketingResponse;
use Illuminate\Support\Facades\Route;

// Marketing internal API for the MCP server (P4, MARKETER_PLAN.md): /api/internal/marketing/* (bootstrap/app.php; names marketing-api.*).
// `api` group only (no session). Auth = marketing.token:{scope} (Bearer service token, scopes, expiry/revoke, per-token throttle, request log).
// Suggestion writes need the scope of that suggestion's type, `suggestions:write:{type}` (create / edit own draft / submit) — there is deliberately NO approve, reject,
// apply or rollback route (dashboard-only). Docs: docs/marketing/API_DOCUMENTATION.md, docs/marketing/MCP_SUGGESTION_TOOLS.md.
Route::middleware('marketing.token:suggestions:write:{type}')->prefix('suggestions')->name('suggestions.')->group(function () {
    Route::post('{type}', [S::class, 'store'])->whereIn('type', SuggestionTypeKey::values())->name('store');
    Route::patch('{id}', [S::class, 'update'])->whereNumber('id')->name('update');
    Route::post('{id}/submit', [S::class, 'submit'])->whereNumber('id')->name('submit');
});

// Image-search index (IMAGE_SEARCH_PLAN.md §3.4): the only non-suggestion write. It queues MISSING embeddings of the internal index, never
// recomputes existing ones and changes no store content (MCP.md "Image embeddings"). Separate opt-in scope embeddings:write.
// Product / variant images uploaded in one call -> a `product_update` suggestion (pending review). Same scope as creating that suggestion type;
// applying still happens only in the Suggestions Center (approve + apply, with rollback).
Route::middleware('marketing.token:suggestions:write:product_update')->post('products/{id}/image-suggestion', [IS::class, 'store'])->whereNumber('id')->name('products.image-suggestion');
// Image discovery (docs/IMAGE_DISCOVERY.md): pictures an agent found by reverse image search are queued for scoring and shown in
// Admin > Image discovery. Nothing changes in the store: a person compares and applies there.
Route::middleware('marketing.token:suggestions:write:product_update')->post('products/{id}/image-candidates', [IC::class, 'store'])->whereNumber('id')->name('products.image-candidates');
Route::middleware('marketing.token:suggestions:write:slider')->post('banners/image-suggestion', [IS::class, 'banner'])->name('banners.image-suggestion');

// Purchase order from product photos: a photo and / or its count goes into the ACTIVE purchase_order suggestion (a new one starts once the last was approved).
Route::middleware('marketing.token:suggestions:write:purchase_order')->post('purchase-photos', [PP::class, 'store'])->name('purchase-photos.store');

Route::middleware('marketing.token:embeddings:write')->post('image-embeddings/fill-missing', [IE::class, 'fillMissing'])->name('image-embeddings.fill-missing');

// AI department: business memory notes and the agent run history. They store notes only and change no store data.
Route::middleware('marketing.token:memory:write')->post('memory', [AI::class, 'remember'])->name('memory.store');
Route::middleware('marketing.token:memory:write')->post('market-reports', [AI::class, 'marketReport'])->name('market-reports.store');
Route::middleware('marketing.token:memory:write')->post('campaign-briefs', [AI::class, 'campaignBrief'])->name('campaign-briefs.store');
// Creative studio: Claude queues a job (a file is made, nothing in the store changes); the worker on the owner's computer does it.
Route::middleware('marketing.token:creative:write')->post('creative/jobs', [CR::class, 'store'])->name('creative.jobs.store');
Route::middleware('marketing.token:creative:write')->post('creative/assets', [CR::class, 'upload'])->name('creative.assets.store');
Route::middleware('marketing.token:creative:work')->prefix('creative/worker')->name('creative.worker.')->group(function () {
    Route::post('claim', [CR::class, 'claim'])->name('claim');
    Route::post('jobs/{id}/complete', [CR::class, 'complete'])->whereNumber('id')->name('complete');
    Route::post('jobs/{id}/fail', [CR::class, 'fail'])->whereNumber('id')->name('fail');
});
Route::middleware('marketing.token:agents:run')->group(function () {
    Route::post('agent-runs', [AI::class, 'startRun'])->name('agent-runs.store');
    Route::post('agent-runs/{id}/finish', [AI::class, 'finishRun'])->whereNumber('id')->name('agent-runs.finish');
});

Route::middleware('marketing.token:marketing:read')->group(function () {
    Route::get('agents', [AI::class, 'agents'])->name('agents.index');
    Route::get('memory', [AI::class, 'memories'])->name('memory.index');
    Route::get('agent-runs', [AI::class, 'runs'])->name('agent-runs.index');
    Route::get('department-status', [AI::class, 'status'])->name('department-status');
    Route::get('campaigns', [AI::class, 'campaigns'])->name('campaigns.index');
    Route::get('content-calendar', [AI::class, 'calendar'])->name('content-calendar');
    Route::get('customer-insights', [AI::class, 'customerInsights'])->name('customer-insights');   // counts only, no customer data
    Route::get('reviews', [AI::class, 'reviews'])->name('reviews.index');                             // review texts without the customer
    Route::get('social-analytics', [AI::class, 'socialAnalytics'])->name('social-analytics');
    Route::get('creative/capabilities', [CR::class, 'capabilities'])->name('creative.capabilities');
    Route::get('creative/jobs', [CR::class, 'index'])->name('creative.jobs.index');
    Route::get('creative/jobs/{id}', [CR::class, 'show'])->whereNumber('id')->name('creative.jobs.show');
    Route::get('social/accounts', [SocialController::class, 'accounts'])->name('social.accounts');   // connected platforms, no secrets
    Route::get('overview', [A::class, 'overview'])->name('overview');
    Route::get('sales-summary', [A::class, 'salesSummary'])->name('sales-summary');
    Route::get('orders-summary', [A::class, 'ordersSummary'])->name('orders-summary');
    Route::get('best-sellers', [A::class, 'bestSellers'])->name('best-sellers');
    Route::get('slow-moving', [A::class, 'slowMoving'])->name('slow-moving');
    Route::get('declining-products', [A::class, 'decliningProducts'])->name('declining-products');
    Route::get('category-performance', [A::class, 'categoryPerformance'])->name('category-performance');
    Route::get('low-stock', [A::class, 'lowStock'])->name('low-stock');
    Route::get('campaign-candidates', [A::class, 'campaignCandidates'])->name('campaign-candidates');
    Route::get('marketing-metrics', [A::class, 'marketingMetrics'])->name('marketing-metrics');
    Route::get('gift-finder/stats', [A::class, 'giftFinderStats'])->name('gift-finder.stats');
    Route::get('image-embeddings/status', [IE::class, 'status'])->name('image-embeddings.status');

    Route::get('products', [C::class, 'products'])->name('products.index');
    Route::get('products/{id}', [C::class, 'product'])->whereNumber('id')->name('products.show');
    Route::get('products/{id}/profitability', [A::class, 'profitability'])->whereNumber('id')->name('products.profitability');
    Route::get('products/{id}/images', [C::class, 'images'])->whereNumber('id')->name('products.images');
    Route::get('categories', [C::class, 'categories'])->name('categories');
    Route::get('brands', [C::class, 'brands'])->name('brands');
    Route::get('attributes', [C::class, 'attributes'])->name('attributes');   // variant axes + values (new_product suggestions)
    Route::get('tags', [C::class, 'tags'])->name('tags');
    Route::get('inventory', [C::class, 'inventory'])->name('inventory');

    Route::get('purchase-photos', [PP::class, 'show'])->name('purchase-photos.show');
    Route::get('purchase-photos/{capture}', [PP::class, 'photo'])->where('capture', '[a-z0-9]{6,16}')->name('purchase-photos.photo');

    Route::get('bundles', [M::class, 'bundles'])->name('bundles');
    Route::get('banners', [M::class, 'banners'])->name('banners');
    Route::get('offers', [M::class, 'offers'])->name('offers');
    Route::get('coupons', [M::class, 'coupons'])->name('coupons');

    Route::get('theme', [T::class, 'theme'])->name('theme');
    Route::get('static-pages', [T::class, 'staticPages'])->name('static-pages');
    Route::get('seo-data', [T::class, 'seoData'])->name('seo-data');
    Route::get('blog-posts', [T::class, 'blogPosts'])->name('blog-posts');
    Route::get('blog-categories', [T::class, 'blogCategories'])->name('blog-categories');
    Route::get('seasonal-calendar', [T::class, 'seasonalCalendar'])->name('seasonal-calendar');

    // existing suggestions (P5)
    Route::get('suggestions', [S::class, 'index'])->name('suggestions.index');
    Route::get('suggestions/{id}', [S::class, 'show'])->whereNumber('id')->name('suggestions.show');
    Route::get('suggestions/{id}/status', [S::class, 'status'])->whereNumber('id')->name('suggestions.status');
    Route::get('suggestions/{id}/result', [S::class, 'result'])->whereNumber('id')->name('suggestions.result');

    // Unknown paths under the prefix (authenticated callers only): JSON 404 in the envelope, never the storefront.
    Route::any('{any}', fn () => MarketingResponse::error(404, 'not_found'))->where('any', '.*')->name('fallback');
});
