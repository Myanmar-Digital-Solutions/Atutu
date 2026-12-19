<?php

namespace App\Providers;

use App\Modules\Calls\Events\CallStarted;
use App\Modules\Chat\Events\MessageSent;
use App\Modules\GrabIT\Contracts\ByteStream;
use App\Modules\GrabIT\Support\GrabByteStream;
use App\Modules\GrabIT\Support\SourceRegistry;
use App\Modules\Integrations\Ai\AiManager;
use App\Modules\Integrations\Ai\Contracts\AiClient;
use App\Modules\Integrations\Listeners\DispatchWebhookForCall;
use App\Modules\Integrations\Listeners\DispatchWebhookForMessage;
use App\Modules\Integrations\Listeners\DispatchWebhookForUserRegistered;
use App\Modules\Integrations\Listeners\SendPushOnCallStarted;
use App\Modules\Integrations\Listeners\SendPushOnMessageSent;
use App\Modules\Integrations\Listeners\SendWebPushOnNotificationCreated;
use App\Modules\Integrations\Push\Contracts\BrowserPushSender;
use App\Modules\Integrations\Push\Contracts\PushSender;
use App\Modules\Integrations\Push\PushManager;
use App\Modules\Integrations\Push\WebPushSender;
use App\Modules\Integrations\Sms\Contracts\SmsSender;
use App\Modules\Integrations\Sms\SmsManager;
use App\Modules\MiniApps\Platform\CapabilityRegistry;
use App\Modules\MiniApps\Platform\ClassLocator;
use App\Modules\MiniApps\Platform\DeepLinkResolver;
use App\Modules\MiniApps\Platform\PlatformEventBus;
use App\Modules\MiniApps\Support\Bundle\BundleSigner;
use App\Modules\MiniApps\Support\Bundle\BundleStore;
use App\Modules\MiniApps\Support\Bundle\ReleaseCatalog;
use App\Modules\MiniApps\Support\Bundle\ReleasePublisher;
use App\Modules\MiniApps\Support\Manifest\ManifestRegistry;
use App\Modules\Notifications\Events\NotificationCreated;
use App\Modules\Notifications\Listeners\NotifyOnCallStarted;
use App\Modules\Notifications\Listeners\NotifyOnMessageSent;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Observers\PaymentObserver;
use App\Modules\Security\Support\BlindIndexGuard;
use App\Modules\Settings\Services\SettingsConfigurator;
use App\Modules\Shared\Mail\ApplyGlobalReplyTo;
use App\Modules\Shared\Support\MarketContext;
use App\Modules\Shared\Support\MarketResolver;
use App\Modules\Shared\Support\Phone;
use App\Modules\Shared\Uploads\Scanning\MalwareScanner;
use App\Modules\Shared\Uploads\Scanning\UploadScanManager;
use App\Modules\Suite\Support\BusinessSchema;
use App\Modules\Suite\Support\BusinessSchemaConnector;
use App\Modules\Suite\Support\SuiteContext;
use App\Modules\Taxi\Services\TaxiPlatformSettings;
use App\Modules\Territory\Support\TerritoryContext;
use App\Modules\Trade\Events\TradeOrderUpdated;
use App\Modules\Trade\Models\TradeOrder;
use App\Modules\Users\Events\UserRegistered;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Connectors\ConnectionFactory;
use Illuminate\Foundation\Http\Middleware\TrimStrings;
use Illuminate\Http\Request;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(SmsSender::class, fn () => new SmsManager(
            (string) config('services.sms.driver', 'log'),
        ));

        $this->app->singleton(PushSender::class, fn () => new PushManager(
            (string) config('services.push.driver', 'log'),
        ));

        $this->app->singleton(BrowserPushSender::class, fn () => new WebPushSender);

        $this->app->singleton(AiClient::class, fn () => new AiManager(
            (string) config('services.ai.driver', 'gemini'),
        ));

        $this->app->singleton(MalwareScanner::class, fn () => new UploadScanManager(
            (string) config('atutu.uploads.scan.driver', 'null'),
        ));

        /*
         * Mini app platform. One manifest scan per request feeds the launcher, the
         * deep-link resolver, the capability broker and the event bus, so they share
         * a single instance instead of re-reading the module tree per tile.
         */
        $this->app->singleton(ClassLocator::class);
        $this->app->singleton(ManifestRegistry::class);
        $this->app->singleton(DeepLinkResolver::class);
        $this->app->singleton(CapabilityRegistry::class);
        $this->app->singleton(PlatformEventBus::class);

        /*
         * Bundle delivery sits on top of that same scan. The signer and the store read
         * configuration at construction, so they are built here rather than left to
         * reflection, which would silently hand every release an empty keyring.
         */
        $this->app->singleton(BundleStore::class, fn (): BundleStore => BundleStore::default());
        $this->app->bind(BundleSigner::class, fn (): BundleSigner => BundleSigner::fromConfig());
        $this->app->singleton(ReleasePublisher::class);
        $this->app->singleton(ReleaseCatalog::class);

        /*
         * GrabIT. The resolver list is built by hand — order decides which site
         * answers a paste — so one registry per request is what keeps a link and the
         * grab made from it on the same answer. The stream is bound to its contract
         * because the engine pumps bytes through the interface and a test replaces it.
         */
        $this->app->singleton(SourceRegistry::class, fn (): SourceRegistry => SourceRegistry::make());
        $this->app->bind(ByteStream::class, GrabByteStream::class);

        /*
         * Request-scoped workspace. EnsureSuiteWorkspace writes it once; every
         * suite service reads the same instance, so a tenant resolved from a
         * member seat can never be re-derived from request input later.
         */
        $this->app->scoped(SuiteContext::class);

        /*
         * Request-scoped territory. EnsureTerritoryAgent writes it from the caller's
         * own live hold; the BelongsToTerritory scope reads it, so the ground a
         * person represents is decided by their appointment and never by the query
         * string they typed.
         */
        $this->app->scoped(TerritoryContext::class);

        /*
         * The Business Suite schema. Resolving `business` provisions atutu_business
         * when it does not exist yet, so migrate and a fresh checkout work without
         * somebody first remembering to create the database.
         */
        $this->app->resolving('db', function ($db): void {
            $db->extend(BusinessSchema::CONNECTION, BusinessSchemaConnector::register(
                $this->app->make(ConnectionFactory::class),
            ));
        });

        /*
         * Request-scoped market. The API middleware replaces this instance
         * after resolving headers/profile; CLI and queue work gets the
         * configured fallback. Bound (not singleton) so tests that make
         * several requests never reuse another request's market.
         */
        $this->app->bind(MarketContext::class, function ($app): MarketContext {
            return $app->make(MarketResolver::class)->resolve(
                $app->bound('request') ? $app['request'] : null,
            );
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->guardProductionPaymentDriver();
        $this->guardProductionOtpShortcut();
        $this->guardBlindIndexKey();
        $this->makeServedLocalMediaSeekable();

        try {
            $this->app->make(SettingsConfigurator::class)->apply();
            $this->app->make(TaxiPlatformSettings::class)->apply();
        } catch (\Throwable $exception) {
            Log::warning('Applying saved settings failed.', [
                'error' => $exception->getMessage(),
            ]);
        }

        // Saved settings may overlay the driver after the boot guards ran.
        $this->guardProductionPaymentDriver();

        // The configured wallet currency is the fallback before a market
        // resolves, so admin-saved currency settings are respected offline.
        config([
            'markets.base_currency' => strtoupper((string) config(
                'atutu.wallet.currency',
                config('markets.base_currency', 'ATT'),
            )),
        ]);

        Event::listen(MessageSending::class, ApplyGlobalReplyTo::class);

        RateLimiter::for('api', fn (Request $request) => Limit::perMinute(max(1, (int) config('atutu.limits.api', 120)))
            ->by('ip:'.$request->ip()));

        // Read-only public catalogues get their own IP bucket so browsing
        // stays and prices does not consume the general API allowance.
        RateLimiter::for('catalog-read', fn (Request $request) => Limit::perMinute(max(1, (int) config('atutu.limits.catalog_read', 240)))
            ->by('catalog:'.$request->ip()));

        // A workspace's published pages are read by people with no account in
        // this platform, so they get an IP bucket of their own rather than
        // eating into a signed-in caller's allowance.
        RateLimiter::for('suite-portal', fn (Request $request) => Limit::perMinute(max(1, (int) config('atutu.limits.suite_portal', 60)))
            ->by('suite-portal:'.$request->ip()));

        // The hand-off ticket is a credential that crosses an address bar, so the
        // public half of the exchange gets its own IP bucket: minting is already
        // covered by the signed-in allowance, but spending is reached by whoever
        // holds the link.
        RateLimiter::for('suite-entry', fn (Request $request) => Limit::perMinute(max(1, (int) config('atutu.limits.suite_entry', 20)))
            ->by('suite-entry:'.$request->ip()));

        // Letting a stranger write into somebody's ledger-adjacent workspace is
        // the direction that needs a ceiling: submissions are counted per address
        // against the workspace whose door they knocked on, so one noisy shop
        // cannot spend another shop's patience.
        RateLimiter::for('suite-portal-write', fn (Request $request) => [
            Limit::perHour(max(1, (int) config('atutu.limits.suite_portal_writes', 15)))
                ->by('suite-portal-write:'.$request->ip().'|'.$request->route('workspace')),
            Limit::perMinute(20)->by('suite-portal-burst:'.$request->ip()),
        ]);

        // SDP payloads must keep trailing CRLF; the browser rejects a final line without it.
        TrimStrings::skipWhen(fn (Request $request) => $request->is('api/calls/*/signal'));

        RateLimiter::for('user-api', fn (Request $request) => Limit::perMinute(max(1, (int) config('atutu.limits.user_api', 240)))
            ->by('user:'.($request->user()?->id ?? $request->ip())));

        // GrabIT's queue endpoints are ordinary reads and ride the member's own
        // allowance, but a paste makes Atutu fetch somebody else's page. That cost
        // is per member, and search is metered apart from it so a member browsing a
        // results list cannot spend their ability to save a link.
        RateLimiter::for('grabit-reads', fn (Request $request) => Limit::perMinute(max(1, (int) config('atutu.limits.grabit_reads', 20)))
            ->by('grabit:'.($request->user()?->id ?? $request->ip())));

        RateLimiter::for('grabit-search', fn (Request $request) => Limit::perMinute(max(1, (int) config('atutu.limits.grabit_search', 20)))
            ->by('grabit-search:'.($request->user()?->id ?? $request->ip())));

        // Thumbnails are fetched by an image tag with no token in it, so the only
        // identity available is the address asking.
        RateLimiter::for('grabit-thumbs', fn (Request $request) => Limit::perMinute(max(1, (int) config('atutu.limits.grabit_thumbs', 240)))
            ->by('grabit-thumb:'.$request->ip()));

        TradeOrder::updated(function (TradeOrder $order): void {
            if ($order->wasChanged(['status', 'payment_status', 'escrow_status'])) {
                event(new TradeOrderUpdated($order));
            }
        });

        Payment::observe(PaymentObserver::class);

        RateLimiter::for('otp-request', fn (Request $request) => [
            Limit::perMinute(max(1, (int) config('atutu.limits.otp_request', 5)))->by('otp-ip:'.$request->ip()),
            Limit::perMinutes(
                max(1, (int) config('atutu.limits.otp_request_window', 15)),
                max(1, (int) config('atutu.limits.otp_request_identity', 3)),
            )->by('otp-identity:'.self::otpIdentity($request)),
        ]);

        RateLimiter::for('otp-verify', fn (Request $request) => Limit::perMinutes(
            max(1, (int) config('atutu.limits.otp_verify_window', 10)),
            max(1, (int) config('atutu.limits.otp_verify', 10)),
        )->by('otp-verify:'.$request->ip().'|'.self::otpIdentity($request)));

        // PIN login is the offline sign-in path: the PIN is the whole account,
        // so attempts are metered per address and per account identity, and the
        // account itself locks after repeated failures (see AuthController).
        RateLimiter::for('pin-login', fn (Request $request) => [
            Limit::perMinutes(
                max(1, (int) config('atutu.limits.pin_login_ip_window', 1)),
                max(1, (int) config('atutu.limits.pin_login_ip', 5)),
            )->by('pin-ip:'.$request->ip()),
            Limit::perMinutes(
                max(1, (int) config('atutu.limits.pin_login_window', 15)),
                max(1, (int) config('atutu.limits.pin_login', 5)),
            )->by('pin-login:'.self::otpIdentity($request)),
        ]);

        RateLimiter::for('auth-refresh', fn (Request $request) => Limit::perMinute(
            max(1, (int) config('atutu.limits.auth_refresh', 10)),
        )->by('auth-refresh:'.($request->user()?->id ?? $request->ip())));

        RateLimiter::for('messages', fn (Request $request) => Limit::perMinute(max(1, (int) config('atutu.limits.messages', 60)))
            ->by('messages:'.($request->user()?->id ?? $request->ip())));

        RateLimiter::for('typing', fn (Request $request) => Limit::perMinute(max(1, (int) config('atutu.limits.typing', 120)))
            ->by('typing:'.($request->user()?->id ?? $request->ip())));

        RateLimiter::for('media', fn (Request $request) => Limit::perMinute(max(1, (int) config('atutu.limits.media', 30)))
            ->by('media:'.($request->user()?->id ?? $request->ip())));

        RateLimiter::for('locations', fn (Request $request) => Limit::perMinute(max(1, (int) config('atutu.limits.locations', 20)))
            ->by('locations:'.($request->user()?->id ?? $request->ip())));

        RateLimiter::for('location-updates', fn (Request $request) => Limit::perMinute(max(1, (int) config('atutu.limits.location_updates', 120)))
            ->by('location-updates:'.($request->user()?->id ?? $request->ip())));

        RateLimiter::for('device-events', fn (Request $request) => Limit::perMinute(max(1, (int) config('atutu.limits.device_events', 120)))
            ->by('device-events:'.($request->user()?->id ?? $request->ip())));

        RateLimiter::for('payments', fn (Request $request) => Limit::perMinute(max(1, (int) config('atutu.limits.payments', 10)))
            ->by('payments:'.($request->user()?->id ?? $request->ip())));

        RateLimiter::for('pay-code', fn (Request $request) => Limit::perMinute(max(1, (int) config('atutu.limits.pay_code', 5)))
            ->by('pay-code:'.($request->user()?->id ?? $request->ip())));

        // PIN guesses are throttled separately from payment creation so a wallet
        // cannot be brute-forced while still allowing normal transaction volume.
        RateLimiter::for('wallet-pin', fn (Request $request) => Limit::perMinute(max(1, (int) config('atutu.limits.wallet_pin', 6)))
            ->by('wallet-pin:'.($request->user()?->id ?? $request->ip())));

        RateLimiter::for('orders', fn (Request $request) => Limit::perMinute(max(1, (int) config('atutu.limits.orders', 10)))
            ->by('orders:'.($request->user()?->id ?? $request->ip())));

        RateLimiter::for('moments', fn (Request $request) => Limit::perMinute(max(1, (int) config('atutu.limits.moments', 30)))
            ->by('moments:'.($request->user()?->id ?? $request->ip())));

        RateLimiter::for('moment-taps', fn (Request $request) => Limit::perMinute(max(1, (int) config('atutu.limits.moment_taps', 120)))
            ->by('moment-taps:'.($request->user()?->id ?? $request->ip())));

        RateLimiter::for('reviews', fn (Request $request) => Limit::perMinute(max(1, (int) config('atutu.limits.reviews', 15)))
            ->by('reviews:'.($request->user()?->id ?? $request->ip())));

        RateLimiter::for('reports', fn (Request $request) => Limit::perMinute(max(1, (int) config('atutu.limits.reports', 10)))
            ->by('reports:'.($request->user()?->id ?? $request->ip())));

        RateLimiter::for('job-applications', fn (Request $request) => Limit::perMinute(max(1, (int) config('atutu.limits.job_applications', 10)))
            ->by('job-applications:'.($request->user()?->id ?? $request->ip())));

        RateLimiter::for('job-shares', fn (Request $request) => Limit::perMinute(max(1, (int) config('atutu.limits.job_shares', 30)))
            ->by('job-shares:'.($request->user()?->id ?? $request->ip())));

        RateLimiter::for('job-writes', fn (Request $request) => Limit::perMinute(max(1, (int) config('atutu.limits.job_writes', 30)))
            ->by('job-writes:'.($request->user()?->id ?? $request->ip())));

        RateLimiter::for('economy-writes', fn (Request $request) => Limit::perMinute(max(1, (int) config('atutu.limits.economy_writes', 30)))
            ->by('economy-writes:'.($request->user()?->id ?? $request->ip())));

        RateLimiter::for('hire-posts', fn (Request $request) => Limit::perHour(max(1, (int) config('atutu.limits.hire_posts', 5)))
            ->by('hire-posts:'.($request->user()?->id ?? $request->ip())));

        RateLimiter::for('hire-offers', fn (Request $request) => Limit::perHour(max(1, (int) config('atutu.hire_me.offer_rate_limit_per_hour', 10)))
            ->by('hire-offers:'.($request->user()?->id ?? $request->ip())));

        RateLimiter::for('enrollments', fn (Request $request) => Limit::perMinute(max(1, (int) config('atutu.limits.enrollments', 20)))
            ->by((string) ($request->user()?->id ?? $request->ip())));

        RateLimiter::for('marketplace-offers', fn (Request $request) => Limit::perMinute(max(1, (int) config('atutu.limits.marketplace_offers', 15)))
            ->by('marketplace-offers:'.($request->user()?->id ?? $request->ip())));

        RateLimiter::for('pointbid-writes', fn (Request $request) => Limit::perMinute(max(1, (int) config('atutu.limits.pointbid_writes', 30)))
            ->by('pointbid:'.($request->user()?->id ?? $request->ip())));

        RateLimiter::for('mingalarpar-redeem', fn (Request $request) => Limit::perMinute(max(1, (int) config('atutu.limits.mingalarpar_redeem', 10)))
            ->by('mingalarpar-redeem:'.($request->user()?->id ?? $request->ip())));

        RateLimiter::for('mingalarpar-validate', fn (Request $request) => Limit::perMinute(max(1, (int) config('atutu.limits.mingalarpar_validate', 60)))
            ->by('mingalarpar-validate:'.($request->user()?->id ?? $request->ip())));

        RateLimiter::for('taxi-quotes', fn (Request $request) => Limit::perMinute(max(1, (int) config('atutu.limits.taxi_quotes', 30)))
            ->by('taxi-quotes:'.($request->user()?->id ?? $request->ip())));

        RateLimiter::for('taxi-bookings', fn (Request $request) => Limit::perMinute(max(1, (int) config('atutu.limits.taxi_bookings', 10)))
            ->by('taxi-bookings:'.($request->user()?->id ?? $request->ip())));

        RateLimiter::for('taxi-location', fn (Request $request) => Limit::perMinute(max(1, (int) config('atutu.limits.taxi_location', 180)))
            ->by('taxi-location:'.($request->user()?->id ?? $request->ip())));

        RateLimiter::for('taxi-places', fn (Request $request) => Limit::perMinute(max(1, (int) config('atutu.limits.taxi_places', 40)))
            ->by('taxi-places:'.($request->user()?->id ?? $request->ip())));

        RateLimiter::for('delivery-location', fn (Request $request) => Limit::perMinute(max(1, (int) config('atutu.limits.delivery_location', 180)))
            ->by('delivery-location:'.($request->user()?->id ?? $request->ip())));

        RateLimiter::for('bills-lookup', fn (Request $request) => Limit::perMinute(max(1, (int) config('atutu.limits.bills_lookup', 30)))
            ->by('bills-lookup:'.($request->user()?->id ?? $request->ip())));

        RateLimiter::for('price-reports', fn (Request $request) => Limit::perMinute(max(1, (int) config('atutu.limits.price_reports', 10)))
            ->by('price-reports:'.($request->user()?->id ?? $request->ip())));

        RateLimiter::for('price-scan', fn (Request $request) => Limit::perMinute(max(1, (int) config('atutu.limits.price_scan', 20)))
            ->by('price-scan:'.($request->user()?->id ?? $request->ip())));

        RateLimiter::for('trade-writes', fn (Request $request) => Limit::perMinute(max(1, (int) config('atutu.limits.trade_writes', 60)))
            ->by('trade-writes:'.($request->user()?->id ?? $request->ip())));

        RateLimiter::for('booking-writes', fn (Request $request) => Limit::perMinute(max(1, (int) config('atutu.limits.booking_writes', 15)))
            ->by('booking-writes:'.($request->user()?->id ?? $request->ip())));

        RateLimiter::for('booking-search', fn (Request $request) => Limit::perMinute(max(1, (int) config('atutu.limits.booking_search', 60)))
            ->by('booking-search:'.$request->ip()));

        // One visitor walking past forty booths counts forty beacons, so the floor
        // traffic counter is budgeted per device rather than per member.
        RateLimiter::for('expo-beacon', fn (Request $request) => Limit::perMinute(max(1, (int) config('atutu.limits.expo_beacon', 240)))
            ->by('expo-beacon:'.$request->ip().'|'.$request->input('visitor_token', '')));

        RateLimiter::for('ticket-writes', fn (Request $request) => Limit::perMinute(max(1, (int) config('atutu.limits.ticket_writes', 10)))
            ->by('ticket-writes:'.($request->user()?->id ?? $request->ip())));

        RateLimiter::for('dining-writes', fn (Request $request) => Limit::perMinute(max(1, (int) config('atutu.limits.dining_writes', 12)))
            ->by('dining-writes:'.($request->user()?->id ?? $request->ip())));

        RateLimiter::for('cinema-writes', fn (Request $request) => Limit::perMinute(max(1, (int) config('atutu.limits.cinema_writes', 12)))
            ->by('cinema-writes:'.($request->user()?->id ?? $request->ip())));

        RateLimiter::for('tour-writes', fn (Request $request) => Limit::perMinute(max(1, (int) config('atutu.limits.tour_writes', 10)))
            ->by('tour-writes:'.($request->user()?->id ?? $request->ip())));

        RateLimiter::for('wellness-writes', fn (Request $request) => Limit::perMinute(max(1, (int) config('atutu.limits.wellness_writes', 10)))
            ->by('wellness-writes:'.($request->user()?->id ?? $request->ip())));

        // Alerts create notifications and scan every active destination, so
        // they get their own budget instead of sharing the location-ping bucket.
        RateLimiter::for('trip-alert-writes', fn (Request $request) => Limit::perMinute(max(1, (int) config('atutu.limits.trip_alert_writes', 20)))
            ->by('trip-alert-writes:'.($request->user()?->id ?? $request->ip())));

        RateLimiter::for('trip-alert-pings', fn (Request $request) => Limit::perMinute(max(1, (int) config('atutu.limits.trip_alert_pings', 120)))
            ->by('trip-alert-pings:'.($request->user()?->id ?? $request->ip())));

        // A finale is a burst: fans vote in the same minute the camera cuts to the
        // stage, so voting gets a budget of its own instead of the ticket bucket.
        RateLimiter::for('awards-votes', fn (Request $request) => Limit::perMinute(max(1, (int) config('atutu.limits.awards_votes', 30)))
            ->by('awards-votes:'.($request->user()?->id ?? $request->ip())));

        RateLimiter::for('awards-nominations', fn (Request $request) => Limit::perMinute(max(1, (int) config('atutu.limits.awards_nominations', 10)))
            ->by('awards-nominations:'.($request->user()?->id ?? $request->ip())));

        // An entry carries evidence, so a filing is a heavier request than a nomination and
        // a member retyping a rejected form should not exhaust the bucket mid-correction.
        RateLimiter::for('awards-applications', fn (Request $request) => Limit::perMinute(max(1, (int) config('atutu.limits.awards_applications', 12)))
            ->by('awards-applications:'.($request->user()?->id ?? $request->ip())));

        RateLimiter::for('shorts-writes', fn (Request $request) => Limit::perMinute(max(1, (int) config('atutu.limits.shorts_writes', 10)))
            ->by('shorts-writes:'.($request->user()?->id ?? $request->ip())));

        RateLimiter::for('shorts-comments', fn (Request $request) => Limit::perMinute(max(1, (int) config('atutu.limits.shorts_comments', 20)))
            ->by('shorts-comments:'.($request->user()?->id ?? $request->ip())));

        // A swipe fires one ping per clip, so this is far looser than the write limit;
        // the ledger already dedupes the count itself.
        RateLimiter::for('shorts-views', fn (Request $request) => Limit::perMinute(max(1, (int) config('atutu.limits.shorts_views', 120)))
            ->by('shorts-views:'.($request->user()?->id ?? $request->ip())));

        // A tip moves real money, so it is throttled harder than a comment.
        RateLimiter::for('shorts-tips', fn (Request $request) => Limit::perMinute(max(1, (int) config('atutu.limits.shorts_tips', 10)))
            ->by('shorts-tips:'.($request->user()?->id ?? $request->ip())));

        // A watch ping fires per open player, so it is keyed per feed address, not per
        // match: a busy fixture would otherwise throttle its whole audience at once.
        RateLimiter::for('live-watch', fn (Request $request) => Limit::perMinute(max(1, (int) config('atutu.limits.live_watch', 60)))
            ->by('live-watch:'.($request->user()?->id ?? $request->ip())));

        // An opening is one click on a door, so it is loose; the play ledger dedupes
        // the tally itself. A claim is the one that ends in ATT, so it is not.
        RateLimiter::for('games-play', fn (Request $request) => Limit::perMinute(max(1, (int) config('atutu.limits.games_play', 40)))
            ->by('games-play:'.($request->user()?->id ?? $request->ip())));

        RateLimiter::for('games-claims', fn (Request $request) => Limit::perMinute(max(1, (int) config('atutu.limits.games_claims', 10)))
            ->by('games-claims:'.(string) $request->user()?->id));

        RateLimiter::for('admin-login', fn (Request $request) => Limit::perMinute(max(1, (int) config('atutu.security.admin_login_attempts', 5)))
            ->by('admin-login:'.$request->ip().'|'.Str::lower((string) $request->input('email', ''))));

        RateLimiter::for('merchant-login', fn (Request $request) => Limit::perMinute(max(1, (int) config('atutu.security.admin_login_attempts', 5)))
            ->by('merchant-login:'.$request->ip().'|'.Str::lower((string) $request->input('email', ''))));

        RateLimiter::for('partner-login', fn (Request $request) => Limit::perMinute(max(1, (int) config('atutu.security.admin_login_attempts', 5)))
            ->by('partner-login:'.$request->ip().'|'.$request->input('phone', '')));

        RateLimiter::for('password-reset', fn (Request $request) => Limit::perMinute(max(1, (int) config('atutu.security.password_reset_attempts', 5)))
            ->by('password-reset:'.$request->ip().'|'.Str::lower((string) $request->input('email', ''))));

        RateLimiter::for('invoices-email', fn (Request $request) => Limit::perMinute(max(1, (int) config('atutu.limits.invoices_email', 5)))
            ->by('invoices-email:'.($request->user()?->getAuthIdentifier() ?? $request->ip())));

        Event::listen(MessageSent::class, SendPushOnMessageSent::class);
        Event::listen(MessageSent::class, DispatchWebhookForMessage::class);
        Event::listen(MessageSent::class, NotifyOnMessageSent::class);
        Event::listen(CallStarted::class, SendPushOnCallStarted::class);
        Event::listen(CallStarted::class, DispatchWebhookForCall::class);
        Event::listen(CallStarted::class, NotifyOnCallStarted::class);
        Event::listen(UserRegistered::class, DispatchWebhookForUserRegistered::class);
        Event::listen(NotificationCreated::class, SendWebPushOnNotificationCreated::class);
    }

    /**
     * OTP rate limits are keyed by whichever identity the request carries:
     * the email for email OTP login, the phone otherwise.
     */
    private static function otpIdentity(Request $request): string
    {
        $email = trim((string) $request->input('email', ''));

        if ($email !== '') {
            return strtolower($email);
        }

        return Phone::normalize((string) $request->input('phone', ''));
    }

    /**
     * Fail fast instead of silently crediting wallets with the local mock
     * gateway on a production deployment.
     */
    private function guardProductionPaymentDriver(): void
    {
        if (! $this->app->isProduction()) {
            return;
        }

        $driver = (string) config('atutu.payments.driver', 'mock');
        $allowMock = (bool) config('atutu.payments.allow_mock', false);

        if ($driver === 'mock' && ! $allowMock) {
            throw new \RuntimeException(
                'ATUTU_PAYMENT_DRIVER is still "mock" in production. '
                .'Configure a real gateway or set ATUTU_ALLOW_MOCK_PAYMENTS=true for a controlled demo.'
            );
        }
    }

    /**
     * A fixed OTP accepted for every phone is a full account takeover vector.
     * Refuse to boot with it set on a production deployment.
     */
    private function guardProductionOtpShortcut(): void
    {
        if (! $this->app->isProduction()) {
            return;
        }

        $fixedCode = trim((string) config('atutu.otp.fixed_code', ''));

        if ($fixedCode !== '' && ! (bool) config('atutu.otp.allow_fixed_code', false)) {
            throw new \RuntimeException(
                'ATUTU_OTP_FIXED_CODE is still set in production, which would accept one code for every phone. '
                .'Set it to an empty value to use real SMS codes, or ATUTU_ALLOW_FIXED_OTP=true for a controlled demo.'
            );
        }

        $fallbackCode = trim((string) config('atutu.otp.fallback_code', ''));

        if ($fallbackCode !== '') {
            throw new \RuntimeException(
                'ATUTU_OTP_FALLBACK_CODE is still set in production, which would accept one code for every phone and email. '
                .'Set it to an empty value to only accept the delivered codes.'
            );
        }
    }

    /**
     * A rotated PII key makes every identity lookup miss silently. Checking
     * against one real row turns that into a boot failure instead of a
     * platform-wide login outage nobody can explain.
     */
    private function guardBlindIndexKey(): void
    {
        if (! $this->app->isProduction()) {
            return;
        }

        try {
            $problem = Cache::remember(
                'atutu.security.blind_index_check',
                600,
                fn () => BlindIndexGuard::problem(),
            );
        } catch (\Throwable) {
            // Database not reachable yet (first deploy, during migrations).
            return;
        }

        if (is_string($problem) && $problem !== '') {
            throw new \RuntimeException($problem);
        }
    }

    /**
     * Make the framework's own local-disk file route seekable.
     *
     * `Storage::serve()` falls back to a StreamedResponse when no disk carries a serve
     * callback, so a chat video attachment answered a byte-range request with the whole
     * file at 200 — an unscrubbable player. That route already gates the path by
     * signature, so only the response class needed changing.
     */
    private function makeServedLocalMediaSeekable(): void
    {
        foreach ((array) config('filesystems.disks') as $disk => $settings) {
            if (($settings['driver'] ?? null) !== 'local' || empty($settings['serve'])) {
                continue;
            }

            app('filesystem')->disk($disk)->serveUsing(
                fn ($request, string $path, array $headers = []) => response()->file(
                    app('filesystem')->disk($disk)->path($path),
                    $headers + ['Accept-Ranges' => 'bytes'],
                )
            );
        }
    }
}
