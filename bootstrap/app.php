<?php

use App\Http\Middleware\EnsureApiAdmin;
use App\Http\Middleware\EnsureUserIsAdmin;
use App\Http\Middleware\EnsureUserIsMingalarparMerchant;
use App\Http\Middleware\EnsureUserOwnsRestaurant;
use App\Http\Middleware\PreventDuplicateSubmission;
use App\Modules\Auth\Http\Middleware\EnsureTokenAbility;
use App\Modules\Security\Http\Middleware\AssignRequestId;
use App\Modules\Security\Http\Middleware\ForceHttps;
use App\Modules\Security\Http\Middleware\SecurityHeaders;
use App\Modules\Shared\Http\Middleware\ApiEnvelope;
use App\Modules\Shared\Http\Middleware\CachePublicResponse;
use App\Modules\Shared\Http\Middleware\HandleIdempotencyKey;
use App\Modules\Shared\Http\Middleware\LegacyApiDeprecation;
use App\Modules\Shared\Http\Middleware\LogApiRequests;
use App\Modules\Shared\Http\Middleware\ResolveMarket;
use App\Modules\Suite\Http\Middleware\EnsureSuitePortal;
use App\Modules\Suite\Http\Middleware\EnsureSuiteWebWorkspace;
use App\Modules\Suite\Http\Middleware\EnsureSuiteWorkspace;
use App\Modules\Territory\Http\Middleware\EnsureTerritoryAgent;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Route;

/*
 * This machine serves several Laravel apps from the same Apache workers.
 * Dotenv's putenv adapter persists a sibling app's variables in the worker
 * process, and its short-circuit then skips this app's .env entirely — which
 * silently pointed the connection at the other app's database. Keep env
 * resolution request-scoped by dropping putenv.
 */
Env::disablePutenv();

/*
 * Antivirus / indexer scans on Windows occasionally hold a short exclusive
 * lock on .env. Dotenv swallows that read failure, so the app would boot on
 * framework defaults (APP_ENV=production, DB_CONNECTION=sqlite) and query the
 * wrong database. Preload the file into $_SERVER so booting does not depend
 * on a single successful read.
 */
$environmentFile = dirname(__DIR__).'/.env';

if (is_file($environmentFile) && ! isset($_ENV['APP_ENV']) && ! isset($_SERVER['APP_ENV'])) {
    $loaded = false;

    for ($attempt = 0; $attempt < 30 && ! $loaded; $attempt++) {
        $contents = @file_get_contents($environmentFile);

        if (is_string($contents) && str_contains($contents, 'APP_KEY=')) {
            foreach (Dotenv\Dotenv::parse($contents) as $name => $value) {
                if (! isset($_ENV[$name]) && ! isset($_SERVER[$name])) {
                    $_SERVER[$name] = $value;
                }
            }

            $loaded = true;
        } else {
            usleep(10000);
        }
    }

    if (! $loaded) {
        throw new RuntimeException('The .env file exists but could not be read; refusing to boot on framework defaults.');
    }
}

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function (): void {
            Route::middleware(['api', ApiEnvelope::class])
                ->prefix('api/v1')
                ->group(base_path('routes/api.php'));

            Broadcast::routes([
                'prefix' => 'api/v1',
                'middleware' => ['api', 'throttle:api', 'auth:sanctum', 'token.ability:mobile'],
            ]);

            /*
             * The desk surfaces hold a session cookie, not a mobile token, and the api
             * group never starts a session, so a console page asking the route above to
             * authorise its channel would arrive anonymous. This is the same door on the
             * web group: it only ever signs off the caller's own `user.{id}` channel.
             */
            Broadcast::routes([
                'prefix' => 'back-office',
                'middleware' => ['web', 'auth'],
            ]);
        },
    )
    ->withBroadcasting(
        __DIR__.'/../routes/channels.php',
        ['prefix' => 'api', 'middleware' => ['api', 'throttle:api', 'auth:sanctum', 'token.ability:mobile']],
    )
    ->withCommands([
        __DIR__.'/../app/Modules/Accounting/Console/Commands',
        __DIR__.'/../app/Modules/Workflow/Console/Commands',
        __DIR__.'/../app/Modules/Ads/Console/Commands',
        __DIR__.'/../app/Modules/Bookings/Console/Commands',
        __DIR__.'/../app/Modules/BusinessAccounts/Console/Commands',
        __DIR__.'/../app/Modules/Calls/Console/Commands',
        __DIR__.'/../app/Modules/Chat/Console/Commands',
        __DIR__.'/../app/Modules/Cinema/Console/Commands',
        __DIR__.'/../app/Modules/Cloud/Console/Commands',
        __DIR__.'/../app/Modules/Devices/Console/Commands',
        __DIR__.'/../app/Modules/Dictionary/Console/Commands',
        __DIR__.'/../app/Modules/Desk/Console/Commands',
        __DIR__.'/../app/Modules/DocScan/Console/Commands',
        __DIR__.'/../app/Modules/Donations/Console/Commands',
        __DIR__.'/../app/Modules/EBooks/Console/Commands',
        __DIR__.'/../app/Modules/GrabIT/Console/Commands',
        __DIR__.'/../app/Modules/Harvest/Console/Commands',
        __DIR__.'/../app/Modules/HireMe/Console/Commands',
        __DIR__.'/../app/Modules/Integrations/Console/Commands',
        __DIR__.'/../app/Modules/Jobs/Console/Commands',
        __DIR__.'/../app/Modules/Live/Console/Commands',
        __DIR__.'/../app/Modules/LostFound/Console/Commands',
        __DIR__.'/../app/Modules/Memberships/Console/Commands',
        __DIR__.'/../app/Modules/Marketplace/Console/Commands',
        __DIR__.'/../app/Modules/MarketPrices/Console/Commands',
        __DIR__.'/../app/Modules/Mate/Console/Commands',
        __DIR__.'/../app/Modules/Mingalarpar/Console/Commands',
        __DIR__.'/../app/Modules/MiniApps/Console/Commands',
        __DIR__.'/../app/Modules/Moments/Console/Commands',
        __DIR__.'/../app/Modules/Notifications/Console/Commands',
        __DIR__.'/../app/Modules/Payments/Console/Commands',
        __DIR__.'/../app/Modules/PointBid/Console/Commands',
        __DIR__.'/../app/Modules/Rewards/Console/Commands',
        __DIR__.'/../app/Modules/Savings/Console/Commands',
        __DIR__.'/../app/Modules/Security/Console/Commands',
        __DIR__.'/../app/Modules/Settings/Console/Commands',
        __DIR__.'/../app/Modules/Shared/Console/Commands',
        __DIR__.'/../app/Modules/Shop/Console/Commands',
        __DIR__.'/../app/Modules/Shorts/Console/Commands',
        __DIR__.'/../app/Modules/Taxi/Console/Commands',
        __DIR__.'/../app/Modules/Territory/Console/Commands',
        __DIR__.'/../app/Modules/Trade/Console/Commands',
        __DIR__.'/../app/Modules/TripAlerts/Console/Commands',
        __DIR__.'/../app/Modules/Wallet/Console/Commands',
        __DIR__.'/../app/Modules/Weather/Console/Commands',
    ])
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'admin' => EnsureUserIsAdmin::class,
            'admin.api' => EnsureApiAdmin::class,
            'merchant' => EnsureUserIsMingalarparMerchant::class,
            'partner' => EnsureUserOwnsRestaurant::class,
            'dedupe' => PreventDuplicateSubmission::class,
            'idempotent' => HandleIdempotencyKey::class,
            'token.ability' => EnsureTokenAbility::class,
            'cache.public' => CachePublicResponse::class,
            'suite.workspace' => EnsureSuiteWorkspace::class,
            'suite.web' => EnsureSuiteWebWorkspace::class,
            'suite.portal' => EnsureSuitePortal::class,
            'territory.agent' => EnsureTerritoryAgent::class,
        ]);

        // The API authenticates with bearer tokens and has no web login route,
        // so unauthenticated API calls must never attempt a guest redirect.
        $middleware->redirectGuestsTo(fn (Request $request) => match (true) {
            $request->is('api/*') => null,
            $request->is('merchant', 'merchant/*') => route('merchant.login'),
            $request->is('partner', 'partner/*') => route('partner.login'),
            // A suite seat is a seller's own account, which signs in at the
            // merchant door; the admin console would refuse them on sight.
            $request->is('suite', 'suite/*') => route('merchant.login'),
            default => route('admin.login'),
        });

        // Resolve the country/city/currency before any API controller reads
        // money configuration. Public routes resolve from headers only.
        $middleware->api(prepend: [ResolveMarket::class]);

        $middleware->prepend(AssignRequestId::class);
        $middleware->append(LogApiRequests::class);
        $middleware->append(LegacyApiDeprecation::class);
        $middleware->append(SecurityHeaders::class);
        $middleware->append(ForceHttps::class);

        $trustedProxies = array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('TRUSTED_PROXIES', '')),
        )));

        if ($trustedProxies !== []) {
            $middleware->trustProxies(at: $trustedProxies);
        }
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn ($request) => $request->is('api/*') || $request->expectsJson(),
        );

        $exceptions->render(
            fn (Throwable $e, Request $request) => ApiEnvelope::renderThrowable($e, $request),
        );
    })->create();
