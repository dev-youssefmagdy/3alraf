<?php

use App\Exceptions\ApiExceptionRenderer;
use App\Http\Controllers\Webhook\MetaWebhookController;
use App\Http\Controllers\Webhook\WhatsappEventController;
use App\Http\Middleware\Api\ApiAuth;
use App\Http\Middleware\Api\ApiContext;
use App\Http\Middleware\Api\IntegrationAuth;
use App\Http\Middleware\Api\IntegrationIpAllowlist;
use App\Http\Middleware\Api\MarketingTokenAuth;
use App\Http\Middleware\CaptureAttribution;
use App\Http\Middleware\EnsureAccountActive;
use App\Http\Middleware\EnsureGiftFinderEnabled;
use App\Http\Middleware\LegacyHostRedirect;
use App\Http\Middleware\SeoRedirects;
use App\Http\Middleware\SetAdminLocale;
use App\Http\Middleware\SetLocale;
use App\Http\Middleware\TrackAffiliateClick;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Sentry\Laravel\Integration;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function () {
            // One host (APP_URL). Legacy `{any}.host` requests are 301-redirected by LegacyHostRedirect (global middleware), except webhooks/* and api/*.
            // Mobile JSON API, registered first so `/api/...` never reaches the storefront custom-page catch-all.
            Route::middleware(['api', 'api.context'])->prefix('api/v1')->name('api.v1.')->group(base_path('routes/api_v1.php'));
            Route::middleware('api')->prefix('api/v1')->group(base_path('routes/api.php'));
            // Node WhatsApp gateway -> Laravel session events (HMAC-signed).
            Route::middleware('api')->post('internal/whatsapp/events', WhatsappEventController::class)->name('internal.whatsapp.events');
            // Meta (Facebook Page + Instagram) -> support inbox: GET = URL verification, POST = signed events.
            Route::middleware('api')->get('webhooks/meta', [MetaWebhookController::class, 'verify'])->name('webhooks.meta');
            Route::middleware('api')->post('webhooks/meta', [MetaWebhookController::class, 'receive']);
            // n8n integration API (bearer + HMAC; read-only: ping, health, gift-finder reads).
            Route::middleware(['api', 'integration.ip', 'throttle:integration-ip'])->prefix('api/integration/v1')->name('integration.')->group(base_path('routes/api_integration.php'));
            // Marketing internal API for the MCP server (service token, no session; read-only in P4).
            Route::middleware('api')->prefix('api/internal/marketing')->name('marketing-api.')->group(base_path('routes/api_marketing.php'));
            // order matters: /admin and /marketer first, then the /{locale} storefront (its `/{slug}` custom-page catch-all is last)
            Route::middleware(['web', 'auth.active'])->group(base_path('routes/admin.php'));
            Route::middleware(['web', 'auth.active'])->group(base_path('routes/marketer.php'));
            // seo.redirects: 301 for old slugs (P5 SEO suggestions), only when a storefront page answers 404
            Route::middleware(['web', 'auth.active', 'seo.redirects'])->group(base_path('routes/storefront.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->validateCsrfTokens(except: ['webhooks/*']);
        // Behind nginx/LB: trust only configured proxies (default: private ranges + loopback) and only our own hosts.
        $middleware->trustProxies(at: env('TRUSTED_PROXIES') === '*' ? '*' : array_filter(explode(',', (env('TRUSTED_PROXIES') ?: '127.0.0.1,10.0.0.0/8,172.16.0.0/12,192.168.0.0/16'))));
        // the site host + its subdomains (legacy shop hosts are only redirected / served for webhooks + API)
        $middleware->trustHosts(at: fn () => ['^(.+\.)?'.preg_quote((string) config('app.host'), '/').'$'], subdomains: false);
        $middleware->prepend(LegacyHostRedirect::class);
        $middleware->alias([
            'set.locale' => SetLocale::class,
            'admin.locale' => SetAdminLocale::class,
            'api.context' => ApiContext::class,
            'api.auth' => ApiAuth::class,
            'affiliate.track' => TrackAffiliateClick::class,
            'integration.ip' => IntegrationIpAllowlist::class,
            'integration.auth' => IntegrationAuth::class,
            'attribution.capture' => CaptureAttribution::class,
            'gift_finder.enabled' => EnsureGiftFinderEnabled::class,
            'auth.active' => EnsureAccountActive::class,
            'marketing.token' => MarketingTokenAuth::class,
            'seo.redirects' => SeoRedirects::class,
        ]);
        // Inactive-account logout must run before route auth (Authenticate is priority-sorted ahead of plain group middleware).
        $middleware->prependToPriorityList(before: AuthenticatesRequests::class, prepend: EnsureAccountActive::class);
        $middleware->redirectGuestsTo(function (Request $request) {
            if ($request->is('api/*')) {
                return null; // JSON 401 (ApiExceptionRenderer), never a redirect
            }
            if ($request->is('admin') || $request->is('admin/*')) {
                return route('admin.login');
            }
            if ($request->is('marketer') || $request->is('marketer/*')) {
                return route('marketer.login');
            }
            $locale = $request->segment(1) ?: (string) setting('default_locale', app()->getLocale());
            if ($request->is('*/affiliate/*') || $request->is('*/affiliate')) {
                return route('storefront.affiliate.login', ['locale' => $locale]);
            }

            return route('storefront.login', ['locale' => $locale]);
        });
        $middleware->redirectUsersTo(function (Request $request) {
            if ($request->is('admin') || $request->is('admin/*')) {
                return route('admin.welcome');
            }
            if ($request->is('marketer') || $request->is('marketer/*')) {
                return route('marketer.dashboard');
            }
            $locale = $request->segment(1) ?: (string) setting('default_locale', app()->getLocale());
            if ($request->is('*/affiliate/*') || $request->is('*/affiliate')) {
                return route('storefront.affiliate.dashboard', ['locale' => $locale]);
            }

            return route('storefront.home', ['locale' => $locale]);
        });
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->render(new ApiExceptionRenderer);
        // Error tracker: reports to Sentry when SENTRY_LARAVEL_DSN is set (no-op otherwise).
        Integration::handles($exceptions);
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
