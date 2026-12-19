<?php

use App\Http\Controllers\Admin\AdminAdCampaignController;
use App\Http\Controllers\Admin\AdminAnalyticsController;
use App\Http\Controllers\Admin\AdminApprovalController;
use App\Http\Controllers\Admin\AdminAuditController;
use App\Http\Controllers\Admin\AdminAuthController;
use App\Http\Controllers\Admin\AdminAwardsController;
use App\Http\Controllers\Admin\AdminBillsController;
use App\Http\Controllers\Admin\AdminBookingController;
use App\Http\Controllers\Admin\AdminBusinessAccountController;
use App\Http\Controllers\Admin\AdminCallController;
use App\Http\Controllers\Admin\AdminCinemaController;
use App\Http\Controllers\Admin\AdminCloudController;
use App\Http\Controllers\Admin\AdminContributorBookController;
use App\Http\Controllers\Admin\AdminConversationController;
use App\Http\Controllers\Admin\AdminCouponController;
use App\Http\Controllers\Admin\AdminCourierPartnerController;
use App\Http\Controllers\Admin\AdminDashboardController;
use App\Http\Controllers\Admin\AdminDeliveryController;
use App\Http\Controllers\Admin\AdminDeviceController;
use App\Http\Controllers\Admin\AdminDictionaryController;
use App\Http\Controllers\Admin\AdminDiningController;
use App\Http\Controllers\Admin\AdminDiscountController;
use App\Http\Controllers\Admin\AdminDonationController;
use App\Http\Controllers\Admin\AdminEBooksController;
use App\Http\Controllers\Admin\AdminEconomyController;
use App\Http\Controllers\Admin\AdminGamesController;
use App\Http\Controllers\Admin\AdminHarvestController;
use App\Http\Controllers\Admin\AdminHazardBulletinController;
use App\Http\Controllers\Admin\AdminHireInvoiceController;
use App\Http\Controllers\Admin\AdminHireMeController;
use App\Http\Controllers\Admin\AdminHireOfferController;
use App\Http\Controllers\Admin\AdminHireProfessionController;
use App\Http\Controllers\Admin\AdminHireReviewController;
use App\Http\Controllers\Admin\AdminHireSessionController;
use App\Http\Controllers\Admin\AdminJobController;
use App\Http\Controllers\Admin\AdminJobTeamController;
use App\Http\Controllers\Admin\AdminLearningController;
use App\Http\Controllers\Admin\AdminLiveController;
use App\Http\Controllers\Admin\AdminLocationController;
use App\Http\Controllers\Admin\AdminLostFoundController;
use App\Http\Controllers\Admin\AdminLoyaltyController;
use App\Http\Controllers\Admin\AdminMarketplaceController;
use App\Http\Controllers\Admin\AdminMarketPricesController;
use App\Http\Controllers\Admin\AdminMembershipController;
use App\Http\Controllers\Admin\AdminMindfulnessController;
use App\Http\Controllers\Admin\AdminMingalarparController;
use App\Http\Controllers\Admin\AdminMiniAppReleaseController;
use App\Http\Controllers\Admin\AdminMiniAppsController;
use App\Http\Controllers\Admin\AdminModuleSettingsController;
use App\Http\Controllers\Admin\AdminMomentController;
use App\Http\Controllers\Admin\AdminNotificationController;
use App\Http\Controllers\Admin\AdminOtpController;
use App\Http\Controllers\Admin\AdminPaymentController;
use App\Http\Controllers\Admin\AdminPointBidController;
use App\Http\Controllers\Admin\AdminPublicServicesController;
use App\Http\Controllers\Admin\AdminPublisherController;
use App\Http\Controllers\Admin\AdminRecordController;
use App\Http\Controllers\Admin\AdminReportController;
use App\Http\Controllers\Admin\AdminRestaurantController;
use App\Http\Controllers\Admin\AdminSavingsController;
use App\Http\Controllers\Admin\AdminSettingsController;
use App\Http\Controllers\Admin\AdminShopController;
use App\Http\Controllers\Admin\AdminShortController;
use App\Http\Controllers\Admin\AdminSuiteController;
use App\Http\Controllers\Admin\AdminSystemController;
use App\Http\Controllers\Admin\AdminTaxiController;
use App\Http\Controllers\Admin\AdminTerritoryController;
use App\Http\Controllers\Admin\AdminToursController;
use App\Http\Controllers\Admin\AdminTradeAnalyticsController;
use App\Http\Controllers\Admin\AdminTradeController;
use App\Http\Controllers\Admin\AdminTradeFxController;
use App\Http\Controllers\Admin\AdminTradeQualityController;
use App\Http\Controllers\Admin\AdminTradeRiskController;
use App\Http\Controllers\Admin\AdminTradeV2Controller;
use App\Http\Controllers\Admin\AdminUserController;
use App\Http\Controllers\Admin\AdminVendorController;
use App\Http\Controllers\Admin\AdminWalletController;
use App\Http\Controllers\Admin\AdminWeatherController;
use App\Http\Controllers\Admin\AdminWebhookController;
use App\Http\Controllers\Admin\AdminWellnessController;
use App\Http\Controllers\Merchant\MerchantAuthController;
use App\Http\Controllers\Merchant\MerchantDashboardController;
use App\Http\Controllers\Merchant\MerchantOfferController;
use App\Http\Controllers\Partner\KitchenController;
use App\Http\Controllers\Partner\MenuController;
use App\Http\Controllers\Partner\PartnerAuthController;
use App\Http\Controllers\Partner\SettingsController;
use App\Http\Controllers\PublicRestaurantController;
use App\Modules\Accounting\Http\Controllers\PortalPageController;
use App\Modules\Assistant\Http\Controllers\AssistantWebController;
use App\Modules\Auth\Http\Controllers\PortalPasswordResetController;
use App\Modules\Delivery\Http\Controllers\DeliveryProofController;
use App\Modules\Expo\Http\Controllers\ExpoWebController;
use App\Modules\Mate\Http\Controllers\MateMediaController;
use App\Modules\Notifications\Http\Controllers\BackOfficeNotificationController;
use App\Modules\Suite\Http\Controllers\SuiteWebController;
use App\Modules\Suite\Http\Controllers\SuiteWebEntryController;
use App\Modules\Taxi\Http\Controllers\TaxiInvoiceController as TaxiInvoiceShareController;
use App\Modules\Territory\Http\Controllers\AgentConsoleController;
use App\Modules\Voice\Http\Controllers\VoiceAudioController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// The door a QR, a bookmark or a typed host name actually lands on. Deriving the
// target from the request keeps the host, scheme and subdirectory the visitor
// used, because APP_URL is one fixed address: pointing a phone at the box's LAN
// address, then being thrown at whatever host the deployer last wrote in .env,
// strands anyone who cannot reach that host.
Route::get('/', fn (Request $request) => redirect(rtrim($request->root(), '/').'/web/'));

// Shareable restaurant menu page (no login) used by share links and search.
Route::get('r/{slug}', [PublicRestaurantController::class, 'show'])
    ->where('slug', '[a-z0-9-]+')
    ->name('restaurants.public');

/*
 * The trade-expo floor page. A visitor reaches it by scanning a QR printed on a stand,
 * which means no login, no app install, and one URL per booth (`?b=A12`) so the signage
 * can send someone straight to their own booth's detail.
 */
Route::get('expo/{slug}', [ExpoWebController::class, 'show'])
    ->where('slug', '[a-z0-9][a-z0-9-]{1,80}')
    ->middleware(['throttle:catalog-read'])
    ->name('expo.public');

// Printed/shareable taxi receipt. The unguessable token is the credential and
// may be revoked by the rider or driver at any time.
Route::get('invoice/{token}', [TaxiInvoiceShareController::class, 'page'])
    ->where('token', '[A-Za-z0-9]{20,64}')
    ->middleware('throttle:api')
    ->name('taxi.invoice.public');

// Proof-of-delivery photos live on a private disk; the signature on this URL
// is the credential and expires within the configured TTL.
Route::get('delivery/proofs/{proof}', [DeliveryProofController::class, 'show'])
    ->whereNumber('proof')
    ->middleware('signed')
    ->name('delivery.proofs.show');

/*
 * A member's own recordings, on the same private-disk arrangement as proof photos:
 * the signature is the credential and it expires within the configured TTL. This is a
 * separate door from the API rather than an API route because an <audio> element cannot
 * attach an Authorization header, and seeking a lecture needs plain ranged GETs.
 */
Route::get('voice/recordings/{recording}/audio', [VoiceAudioController::class, 'show'])
    ->whereNumber('recording')
    ->middleware('signed')
    ->name('voice.audio');

/*
 * Mate's own private material — a voice intro, a voice note on a post, a room cover — behind the
 * same arrangement: the signature is the credential, it expires inside `atutu.mate.url_ttl`, and
 * it is bound to one path. A member can therefore share a clip without the file becoming
 * public, and a deleted post stops being fetchable without a sweep of the disk.
 *
 * The path lives in the URL rather than a column lookup because nothing identifies the row: the
 * controller re-checks the `mate/` prefix so a signature minted for another module's file cannot
 * be walked into this vertical.
 */
Route::get('mate/file/{path}', [MateMediaController::class, 'show'])
    ->where('path', '.*')
    ->middleware(['signed', 'throttle:media'])
    ->name('mate.media');

// A customer's own window onto their account. The page itself holds no data and
// no key: it reads the key back off the address bar in the browser and asks the
// portal API for the account, so a saved copy of this HTML is worth nothing.
Route::get('portal/books', [PortalPageController::class, 'page'])
    ->name('suite.portal.books');

/*
 * The bell on a desk surface. One inbox per signed-in person, whatever they are sitting
 * at, so the same three endpoints are installed at every desk prefix behind that prefix's
 * own gate. The surface tag decides only which page a row links into: the rows are always
 * the person's own, and the socket ping that makes the bell fetch them arrives on their own
 * channel either way. A locked suite workspace still gets an inbox, because a licence gates
 * the apps and not the notices.
 */
foreach ([
    ['admin', ['auth', 'admin']],
    ['merchant', ['auth', 'merchant']],
    ['partner', ['auth', 'partner']],
    ['suite', ['auth']],
] as [$bellSurface, $bellGate]) {
    Route::middleware($bellGate)->prefix($bellSurface)->name($bellSurface.'.')
        ->group(function () use ($bellSurface): void {
            Route::get('notifications/inbox', [BackOfficeNotificationController::class, 'index'])
                ->defaults('surface', $bellSurface)
                ->name('notifications.inbox');
            Route::post('notifications/read-all', [BackOfficeNotificationController::class, 'readAll'])
                ->defaults('surface', $bellSurface)
                ->name('notifications.read_all');
            Route::post('notifications/{notification}/read', [BackOfficeNotificationController::class, 'read'])
                ->whereNumber('notification')
                ->defaults('surface', $bellSurface)
                ->name('notifications.read');
        });
}

/*
 * The other half of the hand-off from a desk that holds a bearer token — the web
 * shell, the mobile app — into the browser suite. It sits outside the auth group
 * because the ticket, not a session, is the credential here, and it is spent on
 * the way in: the same address asked for twice gets the sign-in door, never a
 * second session. Only a session route can start one, which is why the token side
 * of the exchange lives at POST /api/v1/suite/web-entry.
 */
Route::get('suite/entry/{ticket}', [SuiteWebEntryController::class, 'show'])
    ->where('ticket', '[a-f0-9]{64}')
    ->middleware('throttle:suite-entry')
    ->name('suite.entry');

/*
 * The Business Suite in a browser: the launcher a workspace opens on and the
 * seats and switches that run it. These are separate from /api/v1/suite because
 * the API answers to a mobile-ability token while a person at a desk holds only
 * a signed-in session. Both run the tenant, the entitlement and the role floor
 * through the same services, so a screen cannot show what the API would refuse.
 */
Route::middleware('auth')->prefix('suite')->name('suite.')->group(function () {
    // Before a workspace exists there is no tenant to gate on, so these two sit
    // outside suite.web rather than teaching it to tolerate a missing seat.
    Route::get('create', [SuiteWebController::class, 'create'])->name('create');
    Route::post('create', [SuiteWebController::class, 'store'])->name('store');

    Route::middleware('suite.web')->group(function () {
        Route::get('/', [SuiteWebController::class, 'home'])->name('home');

        Route::get('organization', [SuiteWebController::class, 'organization'])->name('organization');
        Route::patch('organization', [SuiteWebController::class, 'updateOrganization'])->name('organization.update');

        Route::get('members', [SuiteWebController::class, 'members'])->name('members');
        Route::post('members', [SuiteWebController::class, 'invite'])
            ->middleware('dedupe')->name('members.invite');
        Route::patch('members/{member}', [SuiteWebController::class, 'updateMember'])
            ->whereNumber('member')->name('members.update');
        Route::patch('members/{member}/apps', [SuiteWebController::class, 'updateMemberApps'])
            ->whereNumber('member')->name('members.apps');
        Route::delete('members/{member}', [SuiteWebController::class, 'removeMember'])
            ->whereNumber('member')->name('members.remove');

        // The whole promise list, searchable — the rail's Apps entry.
        Route::get('apps', [SuiteWebController::class, 'apps'])->name('apps');

        Route::post('apps/{app}/toggle', [SuiteWebController::class, 'toggleApp'])
            ->where('app', '[a-z-]+')->name('app.toggle');
        Route::post('apps/{app}/favorite', [SuiteWebController::class, 'toggleFavorite'])
            ->where('app', '[a-z-]+')->middleware('throttle:60,1')->name('app.favorite');

        // The bill stays reachable while every app is closed: a plan is what lifts
        // the paywall, so gating it behind an app the plan sells would be circular.
        Route::get('plans', [SuiteWebController::class, 'plans'])->name('plans');
        Route::post('plans/{plan}/subscribe', [SuiteWebController::class, 'subscribe'])
            ->whereNumber('plan')->middleware(['throttle:payments', 'dedupe'])->name('plans.subscribe');
        Route::post('subscription/renew', [SuiteWebController::class, 'renew'])
            ->middleware(['throttle:payments', 'dedupe'])->name('subscription.renew');
        Route::post('subscription/cancel', [SuiteWebController::class, 'cancel'])
            ->middleware('dedupe')->name('subscription.cancel');

        Route::get('settings/{app}', [SuiteWebController::class, 'settings'])
            ->where('app', '[a-z-]+')->name('settings');
        Route::patch('settings/{app}', [SuiteWebController::class, 'updateSettings'])
            ->where('app', '[a-z-]+')->name('settings.update');

        Route::get('app/{app}', [SuiteWebController::class, 'app'])
            ->where('app', '[a-z-]+')->name('app');
        Route::get('app/{app}/{page}', [SuiteWebController::class, 'app'])
            ->where(['app' => '[a-z-]+', 'page' => '[a-z0-9-]+'])->name('app.page');
        Route::get('app/{app}/{page}/{record}', [SuiteWebController::class, 'app'])
            ->where(['app' => '[a-z-]+', 'page' => '[a-z0-9-]+', 'record' => '[0-9]+'])->name('app.record');

        // An app that is promised but not built gets its own honest home. The segment
        // is not called {app} on purpose: suite.web reads that name to run the
        // entitlement gate, and a promise has no entitlement to clear yet.
        Route::get('preview/{promise}', [SuiteWebController::class, 'preview'])
            ->where('promise', '[a-z-]+')->name('preview');

        // The built-in guide. No {app} segment on purpose: `suite.web` runs the
        // entitlement gate only when it sees one, and a person who cannot afford
        // the apps still needs to be told how the suite works. The answers come
        // from this codebase, so none of them can leak a tenant's data further
        // than the seat that asked.
        Route::get('helper', [AssistantWebController::class, 'show'])->name('helper');
        Route::post('helper/ask', [AssistantWebController::class, 'ask'])
            // Throttled, not deduped: asking the same question twice in a row is
            // how a person checks whether a figure has moved.
            ->middleware('throttle:40,1')->name('helper.ask');
        Route::delete('helper/thread', [AssistantWebController::class, 'clear'])->name('helper.clear');
    });
});

Route::prefix('merchant')->name('merchant.')->group(function () {
    Route::get('login', [MerchantAuthController::class, 'showLoginForm'])->name('login');
    Route::post('login', [MerchantAuthController::class, 'login'])
        ->middleware('throttle:merchant-login')
        ->name('login.attempt');

    Route::get('forgot-password', [PortalPasswordResetController::class, 'showRequest'])
        ->defaults('portal', 'merchant')
        ->name('password.request');
    Route::post('forgot-password', [PortalPasswordResetController::class, 'sendLink'])
        ->defaults('portal', 'merchant')
        ->middleware('throttle:password-reset')
        ->name('password.email');
    Route::get('reset-password/{user}/{token}', [PortalPasswordResetController::class, 'showReset'])
        ->defaults('portal', 'merchant')
        ->whereNumber('user')
        ->name('password.reset');
    Route::post('reset-password/{user}/{token}', [PortalPasswordResetController::class, 'updatePassword'])
        ->defaults('portal', 'merchant')
        ->whereNumber('user')
        ->middleware('throttle:password-reset')
        ->name('password.update');

    Route::middleware('merchant')->group(function () {
        Route::post('logout', [MerchantAuthController::class, 'logout'])->name('logout');
        Route::get('/', [MerchantDashboardController::class, 'index'])->name('dashboard');

        Route::get('offers/create', [MerchantOfferController::class, 'create'])->name('offers.create');
        Route::post('offers', [MerchantOfferController::class, 'store'])->name('offers.store');
        Route::get('offers/{offer}/edit', [MerchantOfferController::class, 'edit'])
            ->whereNumber('offer')
            ->name('offers.edit');
        Route::put('offers/{offer}', [MerchantOfferController::class, 'update'])
            ->whereNumber('offer')
            ->name('offers.update');
        Route::post('offers/{offer}/submit', [MerchantOfferController::class, 'submit'])
            ->whereNumber('offer')
            ->name('offers.submit');
    });
});

// Restaurant partner portal. Owners sign in with the same phone OTP as the
// app; the session is only valid for an active restaurant account.
Route::prefix('partner')->name('partner.')->group(function () {
    Route::get('login', [PartnerAuthController::class, 'showLogin'])->name('login');
    Route::post('otp', [PartnerAuthController::class, 'requestCode'])
        ->middleware('throttle:otp-request')
        ->name('otp');
    Route::post('login', [PartnerAuthController::class, 'login'])
        ->middleware('throttle:partner-login')
        ->name('login.attempt');

    Route::middleware('partner')->group(function () {
        Route::post('logout', [PartnerAuthController::class, 'logout'])->name('logout');

        Route::get('/', [KitchenController::class, 'index'])->name('dashboard');
        Route::post('accepting', [SettingsController::class, 'toggleAccepting'])->name('accepting');
        Route::post('orders/{order}/status', [KitchenController::class, 'transition'])
            ->whereNumber('order')
            ->name('orders.status');
        Route::post('orders/{order}/reject', [KitchenController::class, 'reject'])
            ->whereNumber('order')
            ->name('orders.reject');

        Route::get('menu', [MenuController::class, 'index'])->name('menu.index');
        Route::post('menu/categories', [MenuController::class, 'storeCategory'])->name('menu.categories.store');
        Route::post('menu/dishes', [MenuController::class, 'storeDish'])->name('menu.dishes.store');
        Route::put('menu/dishes/{product}', [MenuController::class, 'updateDish'])
            ->whereNumber('product')
            ->name('menu.dishes.update');
        Route::post('menu/dishes/{product}/toggle', [MenuController::class, 'toggleDish'])
            ->whereNumber('product')
            ->name('menu.dishes.toggle');
        Route::get('menu/dishes/{product}/options', [MenuController::class, 'options'])
            ->whereNumber('product')
            ->name('menu.options');
        Route::post('menu/dishes/{product}/option-groups', [MenuController::class, 'storeGroup'])
            ->whereNumber('product')
            ->name('menu.groups.store');
        Route::put('menu/dishes/{product}/option-groups/{group}', [MenuController::class, 'updateGroup'])
            ->whereNumber('product')
            ->whereNumber('group')
            ->name('menu.groups.update');
        Route::delete('menu/dishes/{product}/option-groups/{group}', [MenuController::class, 'destroyGroup'])
            ->whereNumber('product')
            ->whereNumber('group')
            ->name('menu.groups.destroy');
        Route::post('menu/dishes/{product}/option-groups/{group}/options', [MenuController::class, 'storeOption'])
            ->whereNumber('product')
            ->whereNumber('group')
            ->name('menu.options.store');
        Route::put('menu/dishes/{product}/option-groups/{group}/options/{option}', [MenuController::class, 'updateOption'])
            ->whereNumber('product')
            ->whereNumber('group')
            ->whereNumber('option')
            ->name('menu.options.update');
        Route::delete('menu/dishes/{product}/option-groups/{group}/options/{option}', [MenuController::class, 'destroyOption'])
            ->whereNumber('product')
            ->whereNumber('group')
            ->whereNumber('option')
            ->name('menu.options.destroy');

        Route::get('settings', [SettingsController::class, 'edit'])->name('settings.edit');
        Route::put('settings', [SettingsController::class, 'update'])->name('settings.update');
    });
});

/*
 * The exclusive representative surface (ကိုယ်စားလှယ် အပိုင်စား).
 *
 * Applying sits outside the agent gate on purpose: asking for a township is the one
 * thing a person without a territory can do, and gating it would turn
 * EnsureTerritoryAgent's redirect straight back into itself.
 */
Route::middleware('auth')->prefix('agent')->name('agent.')->group(function () {
    Route::get('apply', [AgentConsoleController::class, 'apply'])->name('apply');
    Route::post('apply', [AgentConsoleController::class, 'submit'])
        ->middleware('dedupe')->name('apply.store');

    Route::middleware('territory.agent')->group(function () {
        Route::get('/', [AgentConsoleController::class, 'dashboard'])->name('home');
        Route::get('territory', [AgentConsoleController::class, 'territory'])->name('territory');

        Route::get('book', [AgentConsoleController::class, 'book'])->name('book');
        Route::post('book', [AgentConsoleController::class, 'record'])
            ->middleware('dedupe')->name('book.store');
        Route::patch('book/{link}', [AgentConsoleController::class, 'revise'])
            ->whereNumber('link')->middleware('dedupe')->name('book.update');
        Route::delete('book/{link}', [AgentConsoleController::class, 'archive'])
            ->whereNumber('link')->middleware('dedupe')->name('book.archive');

        Route::get('fence', [AgentConsoleController::class, 'fence'])->name('fence');

        Route::get('requests', [AgentConsoleController::class, 'requests'])->name('requests');
        Route::post('requests', [AgentConsoleController::class, 'ask'])
            ->middleware('dedupe')->name('requests.store');
        Route::patch('requests/{change}/withdraw', [AgentConsoleController::class, 'withdraw'])
            ->whereNumber('change')->middleware('dedupe')->name('requests.withdraw');
    });
});

Route::prefix('admin')->name('admin.')->group(function () {
    Route::get('login', [AdminAuthController::class, 'showLoginForm'])->name('login');
    Route::post('login', [AdminAuthController::class, 'login'])
        ->middleware('throttle:admin-login')
        ->name('login.attempt');

    Route::get('forgot-password', [PortalPasswordResetController::class, 'showRequest'])
        ->defaults('portal', 'admin')
        ->name('password.request');
    Route::post('forgot-password', [PortalPasswordResetController::class, 'sendLink'])
        ->defaults('portal', 'admin')
        ->middleware('throttle:password-reset')
        ->name('password.email');
    Route::get('reset-password/{user}/{token}', [PortalPasswordResetController::class, 'showReset'])
        ->defaults('portal', 'admin')
        ->whereNumber('user')
        ->name('password.reset');
    Route::post('reset-password/{user}/{token}', [PortalPasswordResetController::class, 'updatePassword'])
        ->defaults('portal', 'admin')
        ->whereNumber('user')
        ->middleware('throttle:password-reset')
        ->name('password.update');

    Route::middleware('admin')->group(function () {
        Route::post('logout', [AdminAuthController::class, 'logout'])->name('logout');

        Route::get('/', AdminDashboardController::class)->name('dashboard');
        Route::get('analytics', AdminAnalyticsController::class)->name('analytics.index');

        // One detail view for record rows that have no page of their own. The
        // row click asks for ?fragment=1 and gets just the drawer body.
        Route::get('records/{record}/{id}', [AdminRecordController::class, 'show'])
            ->where('record', '[a-z\-]+')
            ->whereNumber('id')
            ->name('records.show');

        // Module settings pages share one controller. Each route supplies the
        // settings group to edit and the module whose tab bar is rendered.
        foreach ([
            'ads' => 'ads',
            'approvals' => 'payments',
            'audit' => 'security',
            'business' => 'business',
            'calls' => 'calls',
            'conversations' => 'conversations',
            'devices' => 'devices',
            'donations' => 'donations',
            'grabit' => 'grabit',
            'harvest' => 'harvest',
            'hireme' => 'hireme',
            'learning' => 'learning',
            'locations' => 'locations',
            'marketplace' => 'marketplace',
            'market-prices' => 'market_prices',
            'memberships' => 'memberships',
            'miniapps' => 'miniapps',
            'notifications' => 'notifications',
            'otps' => 'security',
            'payments' => 'payments',
            'reports' => 'security',
            'savings' => 'wallet',
            'shop' => 'shop',
            'taxi' => 'taxi',
            'trades' => 'trades',
            'users' => 'security',
            'vpn' => 'vpn',
            'wallets' => 'wallet',
            'weather' => 'weather',
            'webhooks' => 'integrations',
        ] as $module => $group) {
            $path = $module === 'miniapps' ? 'mini-apps' : $module;

            Route::get($path.'/settings', [AdminModuleSettingsController::class, 'show'])
                ->defaults('module', $module)
                ->defaults('group', $group)
                ->name($module.'.settings');

            Route::put($path.'/settings', [AdminModuleSettingsController::class, 'update'])
                ->defaults('module', $module)
                ->defaults('group', $group)
                ->name($module.'.settings.update');
        }

        Route::get('devices', [AdminDeviceController::class, 'index'])->name('devices.index');
        Route::get('devices/installs', [AdminDeviceController::class, 'installs'])->name('devices.installs');
        Route::get('devices/claimed', [AdminDeviceController::class, 'claimed'])->name('devices.claimed');
        Route::get('devices/anonymous', [AdminDeviceController::class, 'anonymous'])->name('devices.anonymous');
        Route::get('devices/active', [AdminDeviceController::class, 'active'])->name('devices.active');
        Route::get('devices/uninstalled', [AdminDeviceController::class, 'uninstalled'])->name('devices.uninstalled');
        Route::get('devices/events', [AdminDeviceController::class, 'events'])->name('devices.events');
        Route::get('devices/export', [AdminDeviceController::class, 'exportList'])->name('devices.export');
        Route::get('devices/{device}', [AdminDeviceController::class, 'show'])->name('devices.show');

        Route::get('locations', [AdminLocationController::class, 'index'])->name('locations.index');
        Route::get('locations/map', [AdminLocationController::class, 'map'])->name('locations.map');
        Route::get('locations/history', [AdminLocationController::class, 'history'])->name('locations.history');
        Route::get('locations/screens', [AdminLocationController::class, 'screens'])->name('locations.screens');
        Route::get('locations/devices', [AdminLocationController::class, 'devices'])->name('locations.devices');
        Route::get('locations/reports', [AdminLocationController::class, 'reports'])->name('locations.reports');
        Route::get('locations/export', [AdminLocationController::class, 'exportList'])->name('locations.export');

        Route::get('users', [AdminUserController::class, 'index'])->name('users.index');
        Route::get('users/overview', [AdminUserController::class, 'overview'])->name('users.overview');
        Route::get('users/admins', [AdminUserController::class, 'admins'])->name('users.admins');
        Route::get('users/verified', [AdminUserController::class, 'verified'])->name('users.verified');
        Route::get('users/banned', [AdminUserController::class, 'banned'])->name('users.banned');
        Route::get('users/deactivated', [AdminUserController::class, 'deactivated'])->name('users.deactivated');
        Route::get('users/export', [AdminUserController::class, 'exportList'])->name('users.export.csv');
        Route::post('users/bulk', [AdminUserController::class, 'bulk'])->name('users.bulk');
        Route::get('users/{user}', [AdminUserController::class, 'show'])->name('users.show');
        Route::get('users/{user}/export', [AdminUserController::class, 'export'])->name('users.export');
        Route::post('users/{user}/ban', [AdminUserController::class, 'toggleBan'])->name('users.ban');
        Route::post('users/{user}/verify', [AdminUserController::class, 'toggleVerified'])->name('users.verify');
        Route::post('users/{user}/logout', [AdminUserController::class, 'forceLogout'])->name('users.logout');

        Route::get('conversations', [AdminConversationController::class, 'index'])->name('conversations.index');
        Route::get('conversations/export', [AdminConversationController::class, 'exportList'])->name('conversations.export');
        Route::get('conversations/{conversation}', [AdminConversationController::class, 'show'])->name('conversations.show');
        Route::get('conversations/{conversation}/export', [AdminConversationController::class, 'exportMessages'])->name('conversations.messages.export');

        Route::get('calls', [AdminCallController::class, 'index'])->name('calls.index');
        Route::get('calls/live', [AdminCallController::class, 'live'])->name('calls.live');
        Route::get('calls/history', [AdminCallController::class, 'history'])->name('calls.history');
        Route::get('calls/missed', [AdminCallController::class, 'missed'])->name('calls.missed');
        Route::get('calls/video', [AdminCallController::class, 'video'])->name('calls.video');
        Route::get('calls/group', [AdminCallController::class, 'group'])->name('calls.group');
        Route::get('calls/reports', [AdminCallController::class, 'reports'])->name('calls.reports');
        Route::get('calls/export', [AdminCallController::class, 'exportList'])->name('calls.export');
        Route::get('calls/{call}', [AdminCallController::class, 'show'])->name('calls.show');

        Route::get('otps', [AdminOtpController::class, 'index'])->name('otps.index');
        Route::get('otps/codes', [AdminOtpController::class, 'codes'])->name('otps.codes');
        Route::get('otps/active', [AdminOtpController::class, 'active'])->name('otps.active');
        Route::get('otps/consumed', [AdminOtpController::class, 'consumed'])->name('otps.consumed');
        Route::get('otps/expired', [AdminOtpController::class, 'expired'])->name('otps.expired');
        Route::get('otps/high-attempts', [AdminOtpController::class, 'highAttempts'])->name('otps.attempts');
        Route::get('otps/phones', [AdminOtpController::class, 'phones'])->name('otps.phones');
        Route::get('otps/reports', [AdminOtpController::class, 'reports'])->name('otps.reports');
        Route::get('otps/export', [AdminOtpController::class, 'exportList'])->name('otps.export');

        Route::get('approvals', [AdminApprovalController::class, 'index'])->name('approvals.index');
        Route::get('approvals/topups/{payment}/receipt', [AdminApprovalController::class, 'topUpReceipt'])
            ->whereNumber('payment')
            ->name('approvals.topups.receipt');
        Route::post('approvals/topups/{payment}/approve', [AdminApprovalController::class, 'approveTopUp'])
            ->whereNumber('payment')
            ->middleware('dedupe')
            ->name('approvals.topups.approve');
        Route::post('approvals/topups/{payment}/reject', [AdminApprovalController::class, 'rejectTopUp'])
            ->whereNumber('payment')
            ->middleware('dedupe')
            ->name('approvals.topups.reject');
        Route::get('approvals/methods/{paymentMethod}/receipt', [AdminApprovalController::class, 'methodReceipt'])
            ->whereNumber('paymentMethod')
            ->name('approvals.methods.receipt');
        Route::post('approvals/methods/{paymentMethod}/approve', [AdminApprovalController::class, 'approveMethod'])
            ->whereNumber('paymentMethod')
            ->middleware('dedupe')
            ->name('approvals.methods.approve');
        Route::post('approvals/methods/{paymentMethod}/reject', [AdminApprovalController::class, 'rejectMethod'])
            ->whereNumber('paymentMethod')
            ->middleware('dedupe')
            ->name('approvals.methods.reject');
        Route::post('approvals/withdrawals/{withdrawal}/approve', [AdminApprovalController::class, 'approveWithdrawal'])
            ->whereNumber('withdrawal')
            ->middleware('dedupe')
            ->name('approvals.withdrawals.approve');
        Route::post('approvals/withdrawals/{withdrawal}/reject', [AdminApprovalController::class, 'rejectWithdrawal'])
            ->whereNumber('withdrawal')
            ->middleware('dedupe')
            ->name('approvals.withdrawals.reject');
        Route::post('approvals/reseller/programs/{program}/approve', [AdminApprovalController::class, 'approveProgram'])
            ->whereNumber('program')
            ->middleware('dedupe')
            ->name('approvals.reseller.programs.approve');
        Route::post('approvals/reseller/programs/{program}/reject', [AdminApprovalController::class, 'rejectProgram'])
            ->whereNumber('program')
            ->middleware('dedupe')
            ->name('approvals.reseller.programs.reject');
        Route::post('approvals/reseller/commissions/{earning}/release', [AdminApprovalController::class, 'releaseCommission'])
            ->whereNumber('earning')
            ->middleware('dedupe')
            ->name('approvals.reseller.commissions.release');
        Route::post('approvals/reseller/commissions/{earning}/void', [AdminApprovalController::class, 'voidCommission'])
            ->whereNumber('earning')
            ->middleware('dedupe')
            ->name('approvals.reseller.commissions.void');
        Route::post('approvals/gigs/{gig}/approve', [AdminApprovalController::class, 'approveGig'])
            ->whereNumber('gig')
            ->middleware('dedupe')
            ->name('approvals.gigs.approve');
        Route::post('approvals/gigs/{gig}/reject', [AdminApprovalController::class, 'rejectGig'])
            ->whereNumber('gig')
            ->middleware('dedupe')
            ->name('approvals.gigs.reject');
        Route::post('approvals/gigs/{gig}/settle', [AdminApprovalController::class, 'settleGig'])
            ->whereNumber('gig')
            ->middleware('dedupe')
            ->name('approvals.gigs.settle');

        Route::get('harvest', [AdminHarvestController::class, 'index'])->name('harvest.index');
        Route::get('harvest/sources', [AdminHarvestController::class, 'sources'])->name('harvest.sources');
        Route::get('harvest/sources/create', [AdminHarvestController::class, 'createSource'])->name('harvest.sources.create');
        Route::post('harvest/sources', [AdminHarvestController::class, 'storeSource'])
            ->middleware('dedupe')
            ->name('harvest.sources.store');
        Route::get('harvest/sources/{source}', [AdminHarvestController::class, 'showSource'])
            ->whereNumber('source')
            ->name('harvest.sources.show');
        Route::get('harvest/sources/{source}/edit', [AdminHarvestController::class, 'editSource'])
            ->whereNumber('source')
            ->name('harvest.sources.edit');
        Route::put('harvest/sources/{source}', [AdminHarvestController::class, 'updateSource'])
            ->whereNumber('source')
            ->middleware('dedupe')
            ->name('harvest.sources.update');
        Route::post('harvest/sources/{source}/toggle', [AdminHarvestController::class, 'toggleSource'])
            ->whereNumber('source')
            ->middleware('dedupe')
            ->name('harvest.sources.toggle');
        Route::delete('harvest/sources/{source}', [AdminHarvestController::class, 'destroySource'])
            ->whereNumber('source')
            ->middleware('dedupe')
            ->name('harvest.sources.destroy');
        Route::post('harvest/sources/{source}/run', [AdminHarvestController::class, 'runNow'])
            ->whereNumber('source')
            ->middleware('dedupe')
            ->name('harvest.sources.run');
        Route::get('harvest/items/{item}', [AdminHarvestController::class, 'show'])
            ->whereNumber('item')
            ->name('harvest.show');
        Route::post('harvest/items/{item}/approve', [AdminHarvestController::class, 'approve'])
            ->whereNumber('item')
            ->middleware('dedupe')
            ->name('harvest.approve');
        Route::post('harvest/items/{item}/reject', [AdminHarvestController::class, 'reject'])
            ->whereNumber('item')
            ->middleware('dedupe')
            ->name('harvest.reject');
        Route::post('harvest/bulk', [AdminHarvestController::class, 'bulk'])
            ->middleware('dedupe')
            ->name('harvest.bulk');

        Route::get('payments', [AdminPaymentController::class, 'index'])->name('payments.index');
        Route::get('payments/export', [AdminPaymentController::class, 'exportList'])->name('payments.export');
        Route::get('payments/transactions', [AdminPaymentController::class, 'transactions'])->name('payments.transactions');
        Route::get('payments/refunds', [AdminPaymentController::class, 'refunds'])->name('payments.refunds');
        Route::get('payments/topups', [AdminPaymentController::class, 'topUps'])->name('payments.topups');
        Route::get('payments/methods', [AdminPaymentController::class, 'methods'])->name('payments.methods.index');
        Route::get('payments/gateways', [AdminPaymentController::class, 'gateways'])->name('payments.gateways');
        Route::get('payments/reports', [AdminPaymentController::class, 'reports'])->name('payments.reports');
        Route::get('payments/{payment}', [AdminPaymentController::class, 'show'])->name('payments.show');
        Route::post('payments/{payment}/refund', [AdminPaymentController::class, 'refund'])
            ->middleware('dedupe')
            ->name('payments.refund');
        Route::post('payments/settlements/{settlement}/retry', [AdminPaymentController::class, 'retrySettlement'])
            ->whereNumber('settlement')
            ->middleware('dedupe')
            ->name('payments.settlements.retry');

        Route::get('ads', [AdminAdCampaignController::class, 'index'])->name('ads.index');
        Route::get('ads/export', [AdminAdCampaignController::class, 'exportList'])->name('ads.export');
        Route::get('ads/campaigns', [AdminAdCampaignController::class, 'campaigns'])->name('ads.campaigns');
        Route::get('ads/pending', [AdminAdCampaignController::class, 'pending'])->name('ads.pending');
        Route::get('ads/advertisers', [AdminAdCampaignController::class, 'advertisers'])->name('ads.advertisers');
        Route::get('ads/placements', [AdminAdCampaignController::class, 'placements'])->name('ads.placements');
        Route::get('ads/viewers', [AdminAdCampaignController::class, 'viewers'])->name('ads.viewers');
        Route::get('ads/reports', [AdminAdCampaignController::class, 'reports'])->name('ads.reports');
        Route::get('ads/{ad}', [AdminAdCampaignController::class, 'show'])
            ->whereNumber('ad')
            ->name('ads.show');
        Route::post('ads/{ad}/cancel', [AdminAdCampaignController::class, 'cancel'])
            ->whereNumber('ad')
            ->middleware('dedupe')
            ->name('ads.cancel');
        Route::post('ads/{ad}/approve', [AdminAdCampaignController::class, 'approve'])
            ->whereNumber('ad')
            ->middleware('dedupe')
            ->name('ads.approve');
        Route::post('ads/{ad}/reject', [AdminAdCampaignController::class, 'reject'])
            ->whereNumber('ad')
            ->middleware('dedupe')
            ->name('ads.reject');
        Route::post('ads/{ad}/pause', [AdminAdCampaignController::class, 'pause'])
            ->whereNumber('ad')
            ->middleware('dedupe')
            ->name('ads.pause');
        Route::post('ads/{ad}/resume', [AdminAdCampaignController::class, 'resume'])
            ->whereNumber('ad')
            ->middleware('dedupe')
            ->name('ads.resume');

        Route::get('shop', [AdminShopController::class, 'overview'])->name('shop.index');

        Route::get('restaurants', [AdminRestaurantController::class, 'index'])->name('restaurants.index');
        Route::get('restaurants/create', [AdminRestaurantController::class, 'create'])->name('restaurants.create');
        Route::post('restaurants', [AdminRestaurantController::class, 'store'])
            ->middleware('dedupe')
            ->name('restaurants.store');
        Route::get('restaurants/{vendor}', [AdminRestaurantController::class, 'show'])
            ->whereNumber('vendor')
            ->name('restaurants.show');
        Route::get('restaurants/{vendor}/edit', [AdminRestaurantController::class, 'edit'])
            ->whereNumber('vendor')
            ->name('restaurants.edit');
        Route::put('restaurants/{vendor}', [AdminRestaurantController::class, 'update'])
            ->whereNumber('vendor')
            ->name('restaurants.update');
        Route::get('restaurants/{vendor}/products/{product}/options', [AdminRestaurantController::class, 'options'])
            ->whereNumber('vendor')
            ->whereNumber('product')
            ->name('restaurants.products.options');
        Route::post('restaurants/{vendor}/products/{product}/option-groups', [AdminRestaurantController::class, 'storeGroup'])
            ->whereNumber('vendor')
            ->whereNumber('product')
            ->name('restaurants.products.groups.store');
        Route::put('restaurants/{vendor}/products/{product}/option-groups/{group}', [AdminRestaurantController::class, 'updateGroup'])
            ->whereNumber('vendor')
            ->whereNumber('product')
            ->whereNumber('group')
            ->name('restaurants.products.groups.update');
        Route::delete('restaurants/{vendor}/products/{product}/option-groups/{group}', [AdminRestaurantController::class, 'destroyGroup'])
            ->whereNumber('vendor')
            ->whereNumber('product')
            ->whereNumber('group')
            ->name('restaurants.products.groups.destroy');
        Route::post('restaurants/{vendor}/products/{product}/option-groups/{group}/options', [AdminRestaurantController::class, 'storeOption'])
            ->whereNumber('vendor')
            ->whereNumber('product')
            ->whereNumber('group')
            ->name('restaurants.products.options.store');
        Route::put('restaurants/{vendor}/products/{product}/option-groups/{group}/options/{option}', [AdminRestaurantController::class, 'updateOption'])
            ->whereNumber('vendor')
            ->whereNumber('product')
            ->whereNumber('group')
            ->whereNumber('option')
            ->name('restaurants.products.options.update');
        Route::delete('restaurants/{vendor}/products/{product}/option-groups/{group}/options/{option}', [AdminRestaurantController::class, 'destroyOption'])
            ->whereNumber('vendor')
            ->whereNumber('product')
            ->whereNumber('group')
            ->whereNumber('option')
            ->name('restaurants.products.options.destroy');
        Route::delete('restaurants/{vendor}/reviews/{review}', [AdminRestaurantController::class, 'destroyReview'])
            ->whereNumber('vendor')
            ->whereNumber('review')
            ->name('restaurants.reviews.destroy');
        Route::post('restaurants/{vendor}/settings', [AdminRestaurantController::class, 'updateSettings'])
            ->whereNumber('vendor')
            ->middleware('dedupe')
            ->name('restaurants.settings');
        Route::post('restaurants/{vendor}/accepting', [AdminRestaurantController::class, 'toggleAccepting'])
            ->whereNumber('vendor')
            ->middleware('dedupe')
            ->name('restaurants.accepting');
        Route::post('restaurants/{vendor}/type', [AdminRestaurantController::class, 'toggleType'])
            ->whereNumber('vendor')
            ->middleware('dedupe')
            ->name('restaurants.type');
        Route::get('shop/publishers', [AdminPublisherController::class, 'index'])->name('shop.publishers.index');
        Route::get('shop/publishers/create', [AdminPublisherController::class, 'create'])->name('shop.publishers.create');
        Route::post('shop/publishers', [AdminPublisherController::class, 'store'])->middleware('dedupe')->name('shop.publishers.store');
        Route::get('shop/publishers/{publisher}/edit', [AdminPublisherController::class, 'edit'])->name('shop.publishers.edit');
        Route::put('shop/publishers/{publisher}', [AdminPublisherController::class, 'update'])->name('shop.publishers.update');
        Route::post('shop/publishers/{publisher}/toggle', [AdminPublisherController::class, 'toggle'])->middleware('dedupe')->name('shop.publishers.toggle');

        Route::get('shop/products', [AdminShopController::class, 'index'])->name('shop.products.index');
        Route::get('shop/music', [AdminShopController::class, 'music'])->name('shop.music.index');
        Route::get('shop/ebooks', [AdminShopController::class, 'ebooks'])->name('shop.ebooks.index');
        Route::get('shop/contributors', [AdminContributorBookController::class, 'index'])->name('shop.contributors.index');
        Route::post('shop/contributors/{product}/approve', [AdminContributorBookController::class, 'approve'])
            ->middleware('dedupe')
            ->name('shop.contributors.approve');
        Route::post('shop/contributors/{product}/reject', [AdminContributorBookController::class, 'reject'])
            ->middleware('dedupe')
            ->name('shop.contributors.reject');
        Route::get('shop/products/export', [AdminShopController::class, 'exportProducts'])->name('shop.products.export');
        Route::post('shop/products/bulk', [AdminShopController::class, 'bulkProducts'])->name('shop.products.bulk');
        Route::get('shop/products/create', [AdminShopController::class, 'create'])->name('shop.products.create');
        Route::post('shop/products', [AdminShopController::class, 'store'])->middleware('dedupe')->name('shop.products.store');
        Route::get('shop/products/{product}', [AdminShopController::class, 'show'])->name('shop.products.show');
        Route::get('shop/products/{product}/edit', [AdminShopController::class, 'edit'])->name('shop.products.edit');
        Route::put('shop/products/{product}', [AdminShopController::class, 'update'])->name('shop.products.update');
        Route::delete('shop/products/{product}', [AdminShopController::class, 'destroy'])->name('shop.products.destroy');
        Route::post('shop/products/{product}/toggle', [AdminShopController::class, 'toggleActive'])->middleware('dedupe')->name('shop.products.toggle');
        Route::post('shop/products/{product}/stock', [AdminShopController::class, 'updateStock'])->middleware('dedupe')->name('shop.products.stock');
        Route::post('shop/products/{product}/price', [AdminShopController::class, 'updatePrice'])->middleware('dedupe')->name('shop.products.price');
        Route::post('shop/products/{product}/duplicate', [AdminShopController::class, 'duplicate'])->middleware('dedupe')->name('shop.products.duplicate');
        Route::post('shop/categories', [AdminShopController::class, 'storeCategory'])->middleware('dedupe')->name('shop.categories.store');
        Route::put('shop/categories/{category}', [AdminShopController::class, 'updateCategory'])->name('shop.categories.update');
        Route::delete('shop/categories/{category}', [AdminShopController::class, 'destroyCategory'])->name('shop.categories.destroy');

        Route::get('shop/vendors', [AdminVendorController::class, 'index'])->name('vendors.index');
        Route::get('shop/vendors/export', [AdminVendorController::class, 'exportList'])->name('vendors.export');
        Route::post('shop/vendors/bulk', [AdminVendorController::class, 'bulk'])->name('vendors.bulk');
        Route::get('shop/vendors/{vendor}', [AdminVendorController::class, 'show'])->name('vendors.show');
        Route::get('shop/vendors/{vendor}/edit', [AdminVendorController::class, 'edit'])->name('vendors.edit');
        Route::put('shop/vendors/{vendor}', [AdminVendorController::class, 'update'])->name('vendors.update');
        Route::post('shop/vendors/{vendor}/approve', [AdminVendorController::class, 'approve'])->name('vendors.approve');
        Route::post('shop/vendors/{vendor}/reject', [AdminVendorController::class, 'reject'])->name('vendors.reject');
        Route::post('shop/vendors/{vendor}/status', [AdminVendorController::class, 'updateStatus'])->name('vendors.status');
        Route::post('shop/vendors/{vendor}/verification', [AdminVendorController::class, 'toggleVerification'])->name('vendors.verification');
        Route::post('shop/vendors/{vendor}/commission', [AdminVendorController::class, 'updateCommission'])->name('vendors.commission');
        Route::get('shop/vendors/{vendor}/business/search', [AdminVendorController::class, 'searchBusinesses'])->name('vendors.business.search');
        Route::post('shop/vendors/{vendor}/business', [AdminVendorController::class, 'linkBusiness'])->name('vendors.business.link');
        Route::delete('shop/vendors/{vendor}/business/{business}', [AdminVendorController::class, 'unlinkBusiness'])->name('vendors.business.unlink');

        Route::get('delivery/courier-partners', [AdminCourierPartnerController::class, 'index'])->name('delivery.couriers.index');
        Route::get('delivery/courier-partners/export', [AdminCourierPartnerController::class, 'export'])->name('delivery.couriers.export');
        Route::post('delivery/courier-partners/{partner}/review', [AdminCourierPartnerController::class, 'review'])
            ->whereNumber('partner')
            ->middleware('dedupe')
            ->name('delivery.couriers.review');

        Route::get('delivery', [AdminDeliveryController::class, 'index'])->name('delivery.index');
        Route::get('delivery/export', [AdminDeliveryController::class, 'export'])->name('delivery.export');
        Route::get('delivery/{delivery}', [AdminDeliveryController::class, 'show'])
            ->whereNumber('delivery')
            ->name('delivery.show');

        Route::get('bills', [AdminBillsController::class, 'index'])->name('bills.index');
        Route::get('bills/providers', [AdminBillsController::class, 'providers'])->name('bills.providers');
        Route::post('bills/providers/{provider}/toggle', [AdminBillsController::class, 'toggleProvider'])
            ->whereNumber('provider')
            ->middleware('dedupe')
            ->name('bills.providers.toggle');
        Route::post('bills/products/{product}/toggle', [AdminBillsController::class, 'toggleProduct'])
            ->whereNumber('product')
            ->middleware('dedupe')
            ->name('bills.products.toggle');
        Route::get('bills/payments', [AdminBillsController::class, 'payments'])->name('bills.payments');
        Route::get('bills/payments/export', [AdminBillsController::class, 'export'])->name('bills.payments.export');

        Route::get('weather', [AdminWeatherController::class, 'index'])->name('weather.index');

        Route::get('weather/bulletins', [AdminHazardBulletinController::class, 'index'])->name('weather.bulletins');
        Route::post('weather/bulletins', [AdminHazardBulletinController::class, 'store'])
            ->middleware('dedupe')
            ->name('weather.bulletins.store');
        Route::patch('weather/bulletins/{bulletin}', [AdminHazardBulletinController::class, 'update'])
            ->whereNumber('bulletin')
            ->middleware('dedupe')
            ->name('weather.bulletins.update');
        Route::post('weather/bulletins/{bulletin}/toggle', [AdminHazardBulletinController::class, 'toggle'])
            ->whereNumber('bulletin')
            ->middleware('dedupe')
            ->name('weather.bulletins.toggle');
        Route::delete('weather/bulletins/{bulletin}', [AdminHazardBulletinController::class, 'destroy'])
            ->whereNumber('bulletin')
            ->name('weather.bulletins.destroy');

        Route::get('dictionary', [AdminDictionaryController::class, 'index'])->name('dictionary.index');
        Route::get('dictionary/entries', [AdminDictionaryController::class, 'entries'])->name('dictionary.entries');
        Route::get('dictionary/entries/export', [AdminDictionaryController::class, 'export'])->name('dictionary.entries.export');
        Route::post('dictionary/entries/import', [AdminDictionaryController::class, 'import'])
            ->middleware('dedupe')
            ->name('dictionary.entries.import');
        Route::post('dictionary/entries', [AdminDictionaryController::class, 'store'])
            ->middleware('dedupe')
            ->name('dictionary.entries.store');
        Route::post('dictionary/entries/bulk', [AdminDictionaryController::class, 'bulk'])
            ->middleware('dedupe')
            ->name('dictionary.entries.bulk');
        Route::patch('dictionary/entries/{entry}', [AdminDictionaryController::class, 'update'])
            ->whereNumber('entry')
            ->name('dictionary.entries.update');
        Route::post('dictionary/entries/{entry}/toggle', [AdminDictionaryController::class, 'toggleFeatured'])
            ->whereNumber('entry')
            ->middleware('dedupe')
            ->name('dictionary.entries.toggle');
        Route::delete('dictionary/entries/{entry}', [AdminDictionaryController::class, 'destroy'])
            ->whereNumber('entry')
            ->name('dictionary.entries.destroy');
        Route::get('dictionary/favorites', [AdminDictionaryController::class, 'favorites'])->name('dictionary.favorites');
        Route::get('dictionary/quiz', [AdminDictionaryController::class, 'quiz'])->name('dictionary.quiz');
        Route::get('dictionary/duplicates', [AdminDictionaryController::class, 'duplicates'])->name('dictionary.duplicates');

        Route::get('public-services', [AdminPublicServicesController::class, 'index'])->name('public-services.index');
        Route::get('public-services/export', [AdminPublicServicesController::class, 'export'])->name('public-services.export');
        Route::post('public-services/services', [AdminPublicServicesController::class, 'storeService'])
            ->middleware('dedupe')
            ->name('public-services.services.store');
        Route::patch('public-services/services/{service}', [AdminPublicServicesController::class, 'updateService'])
            ->whereNumber('service')
            ->middleware('dedupe')
            ->name('public-services.services.update');
        Route::post('public-services/services/{service}/toggle', [AdminPublicServicesController::class, 'toggleService'])
            ->whereNumber('service')
            ->middleware('dedupe')
            ->name('public-services.services.toggle');
        Route::delete('public-services/services/{service}', [AdminPublicServicesController::class, 'destroyService'])
            ->whereNumber('service')
            ->middleware('dedupe')
            ->name('public-services.services.destroy');
        Route::post('public-services/offices', [AdminPublicServicesController::class, 'storeOffice'])
            ->middleware('dedupe')
            ->name('public-services.offices.store');
        Route::patch('public-services/offices/{office}', [AdminPublicServicesController::class, 'updateOffice'])
            ->whereNumber('office')
            ->middleware('dedupe')
            ->name('public-services.offices.update');
        Route::delete('public-services/offices/{office}', [AdminPublicServicesController::class, 'destroyOffice'])
            ->whereNumber('office')
            ->middleware('dedupe')
            ->name('public-services.offices.destroy');

        Route::get('market-prices', [AdminMarketPricesController::class, 'index'])->name('prices.index');
        Route::get('market-prices/items', [AdminMarketPricesController::class, 'items'])->name('prices.items');
        Route::get('market-prices/items/export', [AdminMarketPricesController::class, 'exportItems'])->name('prices.items.export');
        Route::post('market-prices/items/import', [AdminMarketPricesController::class, 'importItems'])
            ->middleware('dedupe')
            ->name('prices.items.import');
        Route::post('market-prices/items', [AdminMarketPricesController::class, 'storeItem'])
            ->middleware('dedupe')
            ->name('prices.items.store');
        Route::patch('market-prices/items/{item}', [AdminMarketPricesController::class, 'updateItem'])
            ->whereNumber('item')
            ->middleware('dedupe')
            ->name('prices.items.update');
        Route::post('market-prices/items/{item}/toggle', [AdminMarketPricesController::class, 'toggleItem'])
            ->whereNumber('item')
            ->name('prices.items.toggle');
        Route::delete('market-prices/items/{item}', [AdminMarketPricesController::class, 'destroyItem'])
            ->whereNumber('item')
            ->name('prices.items.destroy');
        Route::get('market-prices/quotes', [AdminMarketPricesController::class, 'quotes'])->name('prices.quotes');
        Route::get('market-prices/quotes/export', [AdminMarketPricesController::class, 'exportQuotes'])->name('prices.quotes.export');
        Route::post('market-prices/quotes', [AdminMarketPricesController::class, 'storeQuote'])
            ->middleware('dedupe')
            ->name('prices.quotes.store');
        Route::post('market-prices/quotes/{quote}/approve', [AdminMarketPricesController::class, 'approveQuote'])
            ->whereNumber('quote')
            ->name('prices.quotes.approve');
        Route::post('market-prices/quotes/{quote}/reject', [AdminMarketPricesController::class, 'rejectQuote'])
            ->whereNumber('quote')
            ->name('prices.quotes.reject');
        Route::delete('market-prices/quotes/{quote}', [AdminMarketPricesController::class, 'destroyQuote'])
            ->whereNumber('quote')
            ->name('prices.quotes.destroy');
        Route::get('market-prices/alerts', [AdminMarketPricesController::class, 'alerts'])->name('prices.alerts');
        Route::delete('market-prices/alerts/{alert}', [AdminMarketPricesController::class, 'destroyAlert'])
            ->whereNumber('alert')
            ->name('prices.alerts.destroy');

        Route::get('business', [AdminBusinessAccountController::class, 'index'])->name('business.index');
        Route::get('business/export', [AdminBusinessAccountController::class, 'export'])->name('business.export');
        Route::get('business/plans', [AdminBusinessAccountController::class, 'plans'])->name('business.plans.index');
        Route::get('business/addons', [AdminBusinessAccountController::class, 'addons'])->name('business.addons.index');
        Route::get('business/purchases', [AdminBusinessAccountController::class, 'purchases'])->name('business.purchases.index');
        Route::get('business/subscribers', [AdminBusinessAccountController::class, 'subscribers'])->name('business.subscribers.index');
        Route::get('business/broadcasts', [AdminBusinessAccountController::class, 'broadcasts'])->name('business.broadcasts.index');
        Route::post('business/plans', [AdminBusinessAccountController::class, 'storePlan'])
            ->middleware('dedupe')
            ->name('business.plans.store');
        Route::put('business/plans/{plan}', [AdminBusinessAccountController::class, 'updatePlan'])
            ->whereNumber('plan')
            ->name('business.plans.update');
        Route::post('business/plans/{plan}/toggle', [AdminBusinessAccountController::class, 'togglePlan'])
            ->whereNumber('plan')
            ->middleware('dedupe')
            ->name('business.plans.toggle');
        Route::post('business/addons', [AdminBusinessAccountController::class, 'storeAddon'])
            ->middleware('dedupe')
            ->name('business.addons.store');
        Route::put('business/addons/{addon}', [AdminBusinessAccountController::class, 'updateAddon'])
            ->whereNumber('addon')
            ->name('business.addons.update');
        Route::post('business/addons/{addon}/toggle', [AdminBusinessAccountController::class, 'toggleAddon'])
            ->whereNumber('addon')
            ->middleware('dedupe')
            ->name('business.addons.toggle');
        Route::post('business/subscriptions/{subscription}/status', [AdminBusinessAccountController::class, 'subscriptionStatus'])
            ->whereNumber('subscription')
            ->middleware('dedupe')
            ->name('business.subscriptions.status');

        Route::get('shop/orders', [AdminShopController::class, 'orders'])->name('shop.orders.index');
        Route::get('shop/orders/export', [AdminShopController::class, 'exportOrders'])->name('shop.orders.export');
        Route::get('shop/orders/{order}', [AdminShopController::class, 'showOrder'])->name('shop.orders.show');
        Route::post('shop/orders/{order}/status', [AdminShopController::class, 'updateOrder'])->middleware('dedupe')->name('shop.orders.status');

        Route::get('shop/coupons', [AdminCouponController::class, 'index'])->name('coupons.index');
        Route::get('shop/coupons/export', [AdminCouponController::class, 'exportList'])->name('coupons.export');
        Route::get('shop/coupons/create', [AdminCouponController::class, 'create'])->name('coupons.create');
        Route::post('shop/coupons', [AdminCouponController::class, 'store'])->middleware('dedupe')->name('coupons.store');
        Route::post('shop/coupons/bulk', [AdminCouponController::class, 'bulk'])->middleware('dedupe')->name('coupons.bulk');
        Route::get('shop/coupons/{coupon}', [AdminCouponController::class, 'show'])->whereNumber('coupon')->name('coupons.show');
        Route::get('shop/coupons/{coupon}/edit', [AdminCouponController::class, 'edit'])->whereNumber('coupon')->name('coupons.edit');
        Route::put('shop/coupons/{coupon}', [AdminCouponController::class, 'update'])->whereNumber('coupon')->name('coupons.update');
        Route::delete('shop/coupons/{coupon}', [AdminCouponController::class, 'destroy'])->whereNumber('coupon')->name('coupons.destroy');
        Route::post('shop/coupons/{coupon}/toggle', [AdminCouponController::class, 'toggle'])->whereNumber('coupon')->name('coupons.toggle');
        Route::post('shop/coupons/{coupon}/duplicate', [AdminCouponController::class, 'duplicate'])->whereNumber('coupon')->name('coupons.duplicate');

        Route::get('shop/discounts', [AdminDiscountController::class, 'index'])->name('discounts.index');
        Route::get('shop/discounts/export', [AdminDiscountController::class, 'exportList'])->name('discounts.export');
        Route::get('shop/discounts/create', [AdminDiscountController::class, 'create'])->name('discounts.create');
        Route::post('shop/discounts', [AdminDiscountController::class, 'store'])->middleware('dedupe')->name('discounts.store');
        Route::get('shop/discounts/{discount}', [AdminDiscountController::class, 'show'])->name('discounts.show');
        Route::get('shop/discounts/{discount}/edit', [AdminDiscountController::class, 'edit'])->name('discounts.edit');
        Route::put('shop/discounts/{discount}', [AdminDiscountController::class, 'update'])->name('discounts.update');
        Route::delete('shop/discounts/{discount}', [AdminDiscountController::class, 'destroy'])->name('discounts.destroy');
        Route::post('shop/discounts/{discount}/toggle', [AdminDiscountController::class, 'toggle'])->name('discounts.toggle');

        Route::get('cloud', [AdminCloudController::class, 'index'])->name('cloud.index');
        Route::get('cloud/plans', [AdminCloudController::class, 'plans'])->name('cloud.plans');
        Route::get('cloud/plans/create', [AdminCloudController::class, 'createPlan'])->name('cloud.plans.create');
        Route::post('cloud/plans', [AdminCloudController::class, 'storePlan'])->middleware('dedupe')->name('cloud.plans.store');
        Route::get('cloud/plans/{plan}/edit', [AdminCloudController::class, 'editPlan'])->whereNumber('plan')->name('cloud.plans.edit');
        Route::put('cloud/plans/{plan}', [AdminCloudController::class, 'updatePlan'])->whereNumber('plan')->name('cloud.plans.update');
        Route::post('cloud/plans/{plan}/toggle', [AdminCloudController::class, 'togglePlan'])->whereNumber('plan')->name('cloud.plans.toggle');
        Route::delete('cloud/plans/{plan}', [AdminCloudController::class, 'destroyPlan'])->whereNumber('plan')->name('cloud.plans.destroy');
        Route::get('cloud/members', [AdminCloudController::class, 'members'])->name('cloud.members');
        Route::get('cloud/members/export', [AdminCloudController::class, 'exportMembers'])->name('cloud.members.export');
        Route::get('cloud/windows', [AdminCloudController::class, 'windows'])->name('cloud.windows');
        Route::get('cloud/revenue', [AdminCloudController::class, 'revenue'])->name('cloud.revenue');
        Route::get('cloud/settings', [AdminCloudController::class, 'settings'])->name('cloud.settings');
        Route::post('cloud/grant', [AdminCloudController::class, 'grant'])->middleware('dedupe')->name('cloud.grant');
        Route::post('cloud/enforce', [AdminCloudController::class, 'enforce'])->middleware('dedupe')->name('cloud.enforce');
        Route::post('cloud/windows/{subscription}/extend', [AdminCloudController::class, 'extend'])->whereNumber('subscription')->middleware('dedupe')->name('cloud.windows.extend');
        Route::post('cloud/windows/{subscription}/cancel', [AdminCloudController::class, 'cancel'])->whereNumber('subscription')->name('cloud.windows.cancel');
        Route::post('cloud/windows/{subscription}/auto-renew', [AdminCloudController::class, 'toggleAutoRenew'])->whereNumber('subscription')->name('cloud.windows.auto-renew');
        Route::post('cloud/windows/{subscription}/force-expire', [AdminCloudController::class, 'forceExpire'])->whereNumber('subscription')->name('cloud.windows.force-expire');
        Route::post('cloud/windows/{subscription}/refund', [AdminCloudController::class, 'refund'])->whereNumber('subscription')->middleware('dedupe')->name('cloud.windows.refund');

        Route::get('memberships', [AdminMembershipController::class, 'index'])->name('memberships.index');
        Route::get('memberships/export', [AdminMembershipController::class, 'exportPlans'])->name('memberships.export');
        Route::get('memberships/create', [AdminMembershipController::class, 'create'])->name('memberships.create');
        Route::post('memberships', [AdminMembershipController::class, 'store'])->middleware('dedupe')->name('memberships.store');
        Route::get('memberships/plans', [AdminMembershipController::class, 'plans'])->name('memberships.plans');
        Route::get('memberships/subscribers', [AdminMembershipController::class, 'subscribers'])->name('memberships.subscribers');
        Route::get('memberships/subscribers/export', [AdminMembershipController::class, 'exportSubscribers'])->name('memberships.subscribers.export');
        Route::get('memberships/renewals', [AdminMembershipController::class, 'renewals'])->name('memberships.renewals');
        Route::get('memberships/renewals/export', [AdminMembershipController::class, 'exportRenewals'])->name('memberships.renewals.export');
        Route::get('memberships/revenue', [AdminMembershipController::class, 'revenue'])->name('memberships.revenue');
        Route::get('memberships/revenue/export', [AdminMembershipController::class, 'exportRevenue'])->name('memberships.revenue.export');
        Route::get('memberships/reports', [AdminMembershipController::class, 'reports'])->name('memberships.reports');
        Route::get('memberships/reports/export', [AdminMembershipController::class, 'exportReports'])->name('memberships.reports.export');
        Route::get('memberships/{plan}', [AdminMembershipController::class, 'show'])->name('memberships.show');
        Route::get('memberships/{plan}/edit', [AdminMembershipController::class, 'edit'])->name('memberships.edit');
        Route::put('memberships/{plan}', [AdminMembershipController::class, 'update'])->name('memberships.update');
        Route::delete('memberships/{plan}', [AdminMembershipController::class, 'destroy'])->name('memberships.destroy');
        Route::post('memberships/bulk', [AdminMembershipController::class, 'bulk'])
            ->middleware('dedupe')
            ->name('memberships.bulk');
        Route::post('memberships/{plan}/toggle', [AdminMembershipController::class, 'toggle'])
            ->middleware('dedupe')
            ->name('memberships.toggle');
        Route::post('memberships/{plan}/duplicate', [AdminMembershipController::class, 'duplicate'])
            ->middleware('dedupe')
            ->name('memberships.duplicate');
        Route::post('memberships/{plan}/move', [AdminMembershipController::class, 'move'])
            ->middleware('dedupe')
            ->name('memberships.move');
        Route::post('memberships/subscriptions/grant', [AdminMembershipController::class, 'grant'])
            ->middleware('dedupe')
            ->name('memberships.subscriptions.grant');
        Route::post('memberships/subscriptions/{subscription}/cancel', [AdminMembershipController::class, 'cancelSubscription'])
            ->middleware('dedupe')
            ->name('memberships.subscriptions.cancel');
        Route::post('memberships/subscriptions/{subscription}/extend', [AdminMembershipController::class, 'extend'])
            ->middleware('dedupe')
            ->name('memberships.subscriptions.extend');
        Route::post('memberships/subscriptions/{subscription}/refund', [AdminMembershipController::class, 'refund'])
            ->middleware('dedupe')
            ->name('memberships.subscriptions.refund');
        Route::post('memberships/subscriptions/{subscription}/force-expire', [AdminMembershipController::class, 'forceExpire'])
            ->middleware('dedupe')
            ->name('memberships.subscriptions.force_expire');
        Route::post('memberships/subscriptions/{subscription}/auto-renew', [AdminMembershipController::class, 'toggleAutoRenew'])
            ->middleware('dedupe')
            ->name('memberships.subscriptions.auto_renew');

        Route::get('loyalty', [AdminLoyaltyController::class, 'index'])->name('loyalty.index');
        Route::get('loyalty/accounts', [AdminLoyaltyController::class, 'accounts'])->name('loyalty.accounts');
        Route::get('loyalty/transactions', [AdminLoyaltyController::class, 'transactions'])->name('loyalty.transactions');
        Route::get('loyalty/transactions/export', [AdminLoyaltyController::class, 'exportTransactions'])->name('loyalty.transactions.export');
        Route::get('loyalty/redemptions', [AdminLoyaltyController::class, 'redemptions'])->name('loyalty.redemptions');
        Route::get('loyalty/redemptions/export', [AdminLoyaltyController::class, 'exportRedemptions'])->name('loyalty.redemptions.export');
        Route::get('loyalty/tiers', [AdminLoyaltyController::class, 'tiers'])->name('loyalty.tiers');
        Route::get('loyalty/reports', [AdminLoyaltyController::class, 'reports'])->name('loyalty.reports');
        Route::get('loyalty/reports/export', [AdminLoyaltyController::class, 'exportReports'])->name('loyalty.reports.export');
        Route::get('loyalty/settings', [AdminLoyaltyController::class, 'settings'])->name('loyalty.settings');
        Route::get('loyalty/export', [AdminLoyaltyController::class, 'exportList'])->name('loyalty.export');
        Route::get('loyalty/{user}', [AdminLoyaltyController::class, 'show'])->name('loyalty.show');
        Route::post('loyalty/{user}/adjust', [AdminLoyaltyController::class, 'adjust'])->middleware('dedupe')->name('loyalty.adjust');

        Route::get('mingalarpar', [AdminMingalarparController::class, 'index'])->name('mingalarpar.index');
        Route::get('mingalarpar/cards', [AdminMingalarparController::class, 'cards'])->name('mingalarpar.cards');
        Route::get('mingalarpar/members', [AdminMingalarparController::class, 'members'])->name('mingalarpar.members');
        Route::get('mingalarpar/discounts', [AdminMingalarparController::class, 'discounts'])->name('mingalarpar.discounts');
        Route::get('mingalarpar/promotions', [AdminMingalarparController::class, 'promotions'])->name('mingalarpar.promotions');
        Route::patch('mingalarpar/promotions/{promotion}/toggle', [AdminMingalarparController::class, 'togglePromotion'])
            ->whereNumber('promotion')->middleware('dedupe')->name('mingalarpar.promotions.toggle');
        Route::delete('mingalarpar/promotions/{promotion}', [AdminMingalarparController::class, 'destroyPromotion'])
            ->whereNumber('promotion')->name('mingalarpar.promotions.destroy');
        Route::get('mingalarpar/settings', [AdminMingalarparController::class, 'settings'])->name('mingalarpar.settings');
        Route::put('mingalarpar/settings', [AdminMingalarparController::class, 'updateSettings'])
            ->name('mingalarpar.settings.update');

        Route::get('mingalarpar/categories', [AdminMingalarparController::class, 'categories'])->name('mingalarpar.categories');
        Route::post('mingalarpar/categories', [AdminMingalarparController::class, 'storeCategory'])
            ->middleware('dedupe')->name('mingalarpar.categories.store');
        Route::patch('mingalarpar/categories/{category}', [AdminMingalarparController::class, 'updateCategory'])
            ->whereNumber('category')->middleware('dedupe')->name('mingalarpar.categories.update');
        Route::delete('mingalarpar/categories/{category}', [AdminMingalarparController::class, 'destroyCategory'])
            ->whereNumber('category')->name('mingalarpar.categories.destroy');
        Route::patch('mingalarpar/categories/{category}/toggle', [AdminMingalarparController::class, 'toggleCategory'])
            ->whereNumber('category')->middleware('dedupe')->name('mingalarpar.categories.toggle');
        Route::post('mingalarpar/categories/{category}/move', [AdminMingalarparController::class, 'moveCategory'])
            ->whereNumber('category')->name('mingalarpar.categories.move');

        Route::get('mingalarpar/merchants', [AdminMingalarparController::class, 'merchants'])->name('mingalarpar.merchants');
        Route::get('mingalarpar/merchants/{merchant}', [AdminMingalarparController::class, 'merchant'])
            ->whereNumber('merchant')->name('mingalarpar.merchants.show');
        Route::post('mingalarpar/merchants/{merchant}/approve', [AdminMingalarparController::class, 'approveMerchant'])
            ->whereNumber('merchant')->middleware('dedupe')->name('mingalarpar.merchants.approve');
        Route::post('mingalarpar/merchants/{merchant}/reject', [AdminMingalarparController::class, 'rejectMerchant'])
            ->whereNumber('merchant')->middleware('dedupe')->name('mingalarpar.merchants.reject');
        Route::post('mingalarpar/merchants/{merchant}/suspend', [AdminMingalarparController::class, 'suspendMerchant'])
            ->whereNumber('merchant')->middleware('dedupe')->name('mingalarpar.merchants.suspend');
        Route::post('mingalarpar/merchants/{merchant}/reactivate', [AdminMingalarparController::class, 'reactivateMerchant'])
            ->whereNumber('merchant')->middleware('dedupe')->name('mingalarpar.merchants.reactivate');

        Route::get('mingalarpar/offers', [AdminMingalarparController::class, 'offers'])->name('mingalarpar.offers');
        Route::get('mingalarpar/offers/{offer}', [AdminMingalarparController::class, 'offer'])
            ->whereNumber('offer')->name('mingalarpar.offers.show');
        Route::post('mingalarpar/offers/{offer}/review', [AdminMingalarparController::class, 'reviewOffer'])
            ->whereNumber('offer')->middleware('dedupe')->name('mingalarpar.offers.review');
        Route::post('mingalarpar/offers/{offer}/feature', [AdminMingalarparController::class, 'featureOffer'])
            ->whereNumber('offer')->middleware('dedupe')->name('mingalarpar.offers.feature');

        Route::get('mingalarpar/redemptions/export', [AdminMingalarparController::class, 'exportRedemptions'])
            ->name('mingalarpar.redemptions.export');
        Route::get('mingalarpar/redemptions', [AdminMingalarparController::class, 'redemptions'])->name('mingalarpar.redemptions');
        Route::get('mingalarpar/redemptions/{redemption}', [AdminMingalarparController::class, 'redemption'])
            ->whereNumber('redemption')->name('mingalarpar.redemptions.show');
        Route::post('mingalarpar/redemptions/{redemption}/bill/approve', [AdminMingalarparController::class, 'approveRedemptionBill'])
            ->whereNumber('redemption')->middleware('dedupe')->name('mingalarpar.redemptions.bill.approve');
        Route::post('mingalarpar/redemptions/{redemption}/bill/reject', [AdminMingalarparController::class, 'rejectRedemptionBill'])
            ->whereNumber('redemption')->middleware('dedupe')->name('mingalarpar.redemptions.bill.reject');

        Route::get('moments', [AdminMomentController::class, 'index'])->name('moments.index');
        Route::get('moments/posts', [AdminMomentController::class, 'posts'])->name('moments.posts');
        Route::get('moments/comments', [AdminMomentController::class, 'comments'])->name('moments.comments');
        Route::get('moments/reactions', [AdminMomentController::class, 'reactions'])->name('moments.reactions');
        Route::get('moments/media', [AdminMomentController::class, 'media'])->name('moments.media');
        Route::get('moments/audience', [AdminMomentController::class, 'audience'])->name('moments.audience');
        Route::get('moments/reports', [AdminMomentController::class, 'reports'])->name('moments.reports');
        Route::get('moments/settings', [AdminMomentController::class, 'settings'])->name('moments.settings');
        Route::get('moments/export', [AdminMomentController::class, 'exportList'])->name('moments.export');
        Route::post('moments/bulk', [AdminMomentController::class, 'bulk'])->name('moments.bulk');
        Route::get('moments/{moment}', [AdminMomentController::class, 'show'])->whereNumber('moment')->name('moments.show');
        Route::delete('moments/{moment}', [AdminMomentController::class, 'destroy'])->whereNumber('moment')->name('moments.destroy');
        Route::post('moments/{moment}/restore', [AdminMomentController::class, 'restore'])->whereNumber('moment')->name('moments.restore');
        Route::delete('moments/{moment}/comments/{comment}', [AdminMomentController::class, 'destroyComment'])
            ->whereNumber(['moment', 'comment'])
            ->name('moments.comments.destroy');

        Route::get('jobs', [AdminJobController::class, 'index'])->name('jobs.index');
        Route::get('jobs/postings', [AdminJobController::class, 'postings'])->name('jobs.postings');
        Route::get('jobs/export', [AdminJobController::class, 'exportList'])->name('jobs.export');
        Route::get('jobs/teams', [AdminJobTeamController::class, 'index'])->name('jobs.teams.index');
        Route::get('jobs/teams/export', [AdminJobTeamController::class, 'export'])->name('jobs.teams.export');
        Route::get('jobs/teams/{team}', [AdminJobTeamController::class, 'show'])
            ->whereNumber('team')
            ->name('jobs.teams.show');
        Route::post('jobs/teams/{team}/verify', [AdminJobTeamController::class, 'verify'])
            ->whereNumber('team')
            ->middleware('dedupe')
            ->name('jobs.teams.verify');
        Route::post('jobs/teams/{team}/suspend', [AdminJobTeamController::class, 'suspend'])
            ->whereNumber('team')
            ->middleware('dedupe')
            ->name('jobs.teams.suspend');
        Route::post('jobs/teams/{team}/reactivate', [AdminJobTeamController::class, 'reactivate'])
            ->whereNumber('team')
            ->middleware('dedupe')
            ->name('jobs.teams.reactivate');
        Route::post('jobs/teams/{team}/reviews/{review}/status', [AdminJobTeamController::class, 'moderateReview'])
            ->whereNumber(['team', 'review'])
            ->middleware('dedupe')
            ->name('jobs.teams.reviews.status');

        Route::get('economy', [AdminEconomyController::class, 'index'])->name('economy.index');
        Route::get('economy/export', [AdminEconomyController::class, 'export'])->name('economy.export');
        Route::get('economy/earnings/export', [AdminEconomyController::class, 'exportEarnings'])->name('economy.earnings.export');
        Route::get('economy/profiles/{profile}', [AdminEconomyController::class, 'show'])
            ->whereNumber('profile')
            ->name('economy.profiles.show');
        Route::post('economy/profiles/{profile}/visibility', [AdminEconomyController::class, 'visibility'])
            ->whereNumber('profile')
            ->middleware('dedupe')
            ->name('economy.profiles.visibility');
        Route::post('economy/profiles/{profile}/amounts', [AdminEconomyController::class, 'amounts'])
            ->whereNumber('profile')
            ->middleware('dedupe')
            ->name('economy.profiles.amounts');
        Route::get('jobs/applications', [AdminJobController::class, 'applications'])->name('jobs.applications.index');
        Route::get('jobs/applications/export', [AdminJobController::class, 'exportApplications'])->name('jobs.applications.export');
        Route::get('jobs/employers', [AdminJobController::class, 'employers'])->name('jobs.employers.index');
        Route::get('jobs/categories', [AdminJobController::class, 'categories'])->name('jobs.categories.index');
        Route::get('jobs/companies', [AdminJobController::class, 'companies'])->name('jobs.companies.index');
        Route::post('jobs/companies/{company}/toggle', [AdminJobController::class, 'toggleCompany'])->middleware('dedupe')->name('jobs.companies.toggle');
        Route::post('jobs/companies/{company}/verify', [AdminJobController::class, 'verifyCompany'])->middleware('dedupe')->name('jobs.companies.verify');
        Route::get('jobs/reports', [AdminJobController::class, 'reports'])->name('jobs.reports');
        Route::get('jobs/settings', [AdminJobController::class, 'settings'])->name('jobs.settings');
        Route::put('jobs/settings', [AdminJobController::class, 'updateSettings'])->middleware('dedupe')->name('jobs.settings.update');
        Route::post('jobs/bulk', [AdminJobController::class, 'bulk'])->middleware('dedupe')->name('jobs.bulk');
        Route::get('jobs/{job}/edit', [AdminJobController::class, 'edit'])->name('jobs.edit');
        Route::put('jobs/{job}', [AdminJobController::class, 'update'])->middleware('dedupe')->name('jobs.update');
        Route::get('jobs/{job}', [AdminJobController::class, 'show'])->name('jobs.show');
        Route::post('jobs/{job}/toggle', [AdminJobController::class, 'toggleActive'])->middleware('dedupe')->name('jobs.toggle');
        Route::post('jobs/{job}/feature', [AdminJobController::class, 'toggleFeatured'])->middleware('dedupe')->name('jobs.feature');
        Route::post('jobs/{job}/applications/{application}/status', [AdminJobController::class, 'updateApplicationStatus'])->middleware('dedupe')->name('jobs.applications.status');
        Route::delete('jobs/{job}', [AdminJobController::class, 'destroy'])->middleware('dedupe')->name('jobs.destroy');

        Route::get('trades', [AdminTradeController::class, 'index'])->name('trades.index');
        Route::get('trades/export', [AdminTradeController::class, 'exportList'])->name('trades.export');
        Route::get('trades/inquiries', [AdminTradeController::class, 'inquiries'])->name('trades.inquiries');
        Route::get('trades/sellers', [AdminTradeController::class, 'sellers'])->name('trades.sellers');
        Route::get('trades/reports', [AdminTradeController::class, 'reports'])->name('trades.reports');

        Route::get('trades/analytics', [AdminTradeAnalyticsController::class, 'index'])->name('trades.analytics');
        Route::get('trades/analytics/export', [AdminTradeAnalyticsController::class, 'export'])->name('trades.analytics.export');

        Route::get('trades/verifications', [AdminTradeV2Controller::class, 'verifications'])->name('trades.verifications');
        Route::post('trades/verifications/sweep', [AdminTradeV2Controller::class, 'sweepVerifications'])
            ->middleware('dedupe')->name('trades.verifications.sweep');
        Route::post('trades/verifications/{verification}/approve', [AdminTradeV2Controller::class, 'approveVerification'])
            ->whereNumber('verification')->middleware('dedupe')->name('trades.verifications.approve');
        Route::post('trades/verifications/{verification}/reject', [AdminTradeV2Controller::class, 'rejectVerification'])
            ->whereNumber('verification')->middleware('dedupe')->name('trades.verifications.reject');

        Route::get('trades/products', [AdminTradeV2Controller::class, 'products'])->name('trades.products');
        Route::post('trades/products/{product}/status', [AdminTradeV2Controller::class, 'updateProductStatus'])
            ->whereNumber('product')->middleware('dedupe')->name('trades.products.status');
        Route::post('trades/products/{product}/feature', [AdminTradeV2Controller::class, 'toggleProductFeatured'])
            ->whereNumber('product')->middleware('dedupe')->name('trades.products.feature');

        Route::get('trades/categories', [AdminTradeV2Controller::class, 'categories'])->name('trades.categories');
        Route::post('trades/categories', [AdminTradeV2Controller::class, 'storeCategory'])
            ->middleware('dedupe')->name('trades.categories.store');
        Route::put('trades/categories/{category}', [AdminTradeV2Controller::class, 'updateCategory'])
            ->whereNumber('category')->middleware('dedupe')->name('trades.categories.update');
        Route::post('trades/categories/{category}/toggle', [AdminTradeV2Controller::class, 'toggleCategory'])
            ->whereNumber('category')->middleware('dedupe')->name('trades.categories.toggle');

        Route::get('trades/escrow', [AdminTradeV2Controller::class, 'escrow'])->name('trades.escrow');
        Route::post('trades/escrow/{order}/release', [AdminTradeV2Controller::class, 'releaseOrderEscrow'])
            ->whereNumber('order')->middleware('dedupe')->name('trades.escrow.release');
        Route::post('trades/escrow/{order}/refund', [AdminTradeV2Controller::class, 'refundOrderEscrow'])
            ->whereNumber('order')->middleware('dedupe')->name('trades.escrow.refund');

        Route::get('trades/disputes', [AdminTradeV2Controller::class, 'disputes'])->name('trades.disputes');
        Route::post('trades/disputes/{dispute}/resolve', [AdminTradeV2Controller::class, 'resolveDispute'])
            ->whereNumber('dispute')->middleware('dedupe')->name('trades.disputes.resolve');

        Route::get('trades/tenders', [AdminTradeV2Controller::class, 'tenders'])->name('trades.tenders');
        Route::get('trades/audit', [AdminTradeV2Controller::class, 'audit'])->name('trades.audit');
        Route::get('trades/audit/export', [AdminTradeV2Controller::class, 'exportAudit'])->name('trades.audit.export');

        Route::get('trades/risk', [AdminTradeRiskController::class, 'index'])->name('trades.risk');
        Route::post('trades/risk/{flag}/resolve', [AdminTradeRiskController::class, 'resolve'])
            ->whereNumber('flag')->middleware('dedupe')->name('trades.risk.resolve');
        Route::get('trades/sanctions', [AdminTradeRiskController::class, 'sanctions'])->name('trades.sanctions');
        Route::post('trades/sanctions', [AdminTradeRiskController::class, 'storeSanction'])
            ->middleware('dedupe')->name('trades.sanctions.store');
        Route::post('trades/sanctions/{entry}/toggle', [AdminTradeRiskController::class, 'toggleSanction'])
            ->whereNumber('entry')->middleware('dedupe')->name('trades.sanctions.toggle');
        Route::post('trades/sanctions/{result}/review', [AdminTradeRiskController::class, 'reviewScreening'])
            ->whereNumber('result')->middleware('dedupe')->name('trades.sanctions.review');
        Route::post('trades/organizations/{organization}/screen', [AdminTradeRiskController::class, 'screenOrganization'])
            ->whereNumber('organization')->middleware('dedupe')->name('trades.organizations.screen');

        Route::get('trades/quality', [AdminTradeQualityController::class, 'index'])->name('trades.quality');
        Route::post('trades/quality/providers', [AdminTradeQualityController::class, 'storeProvider'])
            ->middleware('dedupe')->name('trades.quality.providers.store');
        Route::post('trades/quality/providers/{provider}/toggle', [AdminTradeQualityController::class, 'toggleProvider'])
            ->whereNumber('provider')->middleware('dedupe')->name('trades.quality.providers.toggle');

        Route::get('trades/fx', [AdminTradeFxController::class, 'index'])->name('trades.fx');
        Route::post('trades/fx', [AdminTradeFxController::class, 'storeRate'])
            ->middleware('dedupe')->name('trades.fx.store');
        Route::post('trades/fx/{rate}/deactivate', [AdminTradeFxController::class, 'deactivateRate'])
            ->whereNumber('rate')->middleware('dedupe')->name('trades.fx.deactivate');

        Route::get('trades/{trade}', [AdminTradeController::class, 'show'])->name('trades.show');
        Route::post('trades/{trade}/status', [AdminTradeController::class, 'updateStatus'])->middleware('dedupe')->name('trades.status');
        Route::post('trades/{trade}/feature', [AdminTradeController::class, 'toggleFeatured'])->middleware('dedupe')->name('trades.feature');
        Route::delete('trades/{trade}', [AdminTradeController::class, 'destroy'])->middleware('dedupe')->name('trades.destroy');

        Route::get('learning', [AdminLearningController::class, 'index'])->name('learning.index');
        Route::get('learning/courses', [AdminLearningController::class, 'courses'])->name('learning.courses');
        Route::get('learning/courses/export', [AdminLearningController::class, 'exportCourses'])->name('learning.courses.export');
        Route::get('learning/enrollments', [AdminLearningController::class, 'enrollments'])->name('learning.enrollments');
        Route::get('learning/enrollments/export', [AdminLearningController::class, 'exportEnrollments'])->name('learning.enrollments.export');
        Route::get('learning/instructors', [AdminLearningController::class, 'instructors'])->name('learning.instructors');
        Route::get('learning/instructors/{user}', [AdminLearningController::class, 'showInstructor'])
            ->whereNumber('user')->name('learning.instructors.show');
        Route::post('learning/courses/{course}/publish', [AdminLearningController::class, 'togglePublish'])
            ->whereNumber('course')->middleware('dedupe')->name('learning.courses.publish');
        Route::post('learning/courses/{course}/feature', [AdminLearningController::class, 'toggleFeatured'])
            ->whereNumber('course')->middleware('dedupe')->name('learning.courses.feature');
        Route::post('learning/courses/{course}/restore', [AdminLearningController::class, 'restoreCourse'])
            ->whereNumber('course')->middleware('dedupe')->name('learning.courses.restore');
        Route::delete('learning/courses/{course}', [AdminLearningController::class, 'destroyCourse'])
            ->whereNumber('course')->middleware('dedupe')->name('learning.courses.destroy');
        Route::get('learning/courses/{course}', [AdminLearningController::class, 'showCourse'])
            ->whereNumber('course')->name('learning.courses.show');

        Route::get('mindfulness', [AdminMindfulnessController::class, 'index'])->name('mindfulness.index');
        Route::get('mindfulness/create', [AdminMindfulnessController::class, 'create'])->name('mindfulness.create');
        Route::post('mindfulness', [AdminMindfulnessController::class, 'store'])
            ->middleware('dedupe')->name('mindfulness.store');
        Route::get('mindfulness/{item}/edit', [AdminMindfulnessController::class, 'edit'])
            ->whereNumber('item')->name('mindfulness.edit');
        Route::put('mindfulness/{item}', [AdminMindfulnessController::class, 'update'])
            ->whereNumber('item')->middleware('dedupe')->name('mindfulness.update');
        Route::post('mindfulness/{item}/toggle', [AdminMindfulnessController::class, 'toggle'])
            ->whereNumber('item')->middleware('dedupe')->name('mindfulness.toggle');
        Route::delete('mindfulness/{item}', [AdminMindfulnessController::class, 'destroy'])
            ->whereNumber('item')->middleware('dedupe')->name('mindfulness.destroy');

        Route::get('mindfulness/questions', [AdminMindfulnessController::class, 'questions'])
            ->name('mindfulness.questions');
        Route::post('mindfulness/questions/{question}/answer', [AdminMindfulnessController::class, 'answerQuestion'])
            ->whereNumber('question')->middleware('dedupe')->name('mindfulness.questions.answer');
        Route::post('mindfulness/questions/{question}/toggle', [AdminMindfulnessController::class, 'toggleQuestion'])
            ->whereNumber('question')->middleware('dedupe')->name('mindfulness.questions.toggle');
        Route::post('mindfulness/questions/{question}/reject', [AdminMindfulnessController::class, 'rejectQuestion'])
            ->whereNumber('question')->middleware('dedupe')->name('mindfulness.questions.reject');

        Route::get('mindfulness/contributions', [AdminMindfulnessController::class, 'contributions'])
            ->name('mindfulness.contributions');
        Route::post('mindfulness/contributions/{item}/approve', [AdminMindfulnessController::class, 'approveContribution'])
            ->whereNumber('item')->middleware('dedupe')->name('mindfulness.contributions.approve');
        Route::post('mindfulness/contributions/{item}/reject', [AdminMindfulnessController::class, 'rejectContribution'])
            ->whereNumber('item')->middleware('dedupe')->name('mindfulness.contributions.reject');
        Route::post('mindfulness/contributions/{item}/restore', [AdminMindfulnessController::class, 'restoreContribution'])
            ->whereNumber('item')->middleware('dedupe')->name('mindfulness.contributions.restore');

        // The Books tile's reading desk. Shop owns the catalogue rows; these screens own the
        // borrowing rates, the Friday shelf, the serial runs, the files and the paper copies.
        Route::get('ebooks', [AdminEBooksController::class, 'index'])->name('ebooks.index');

        Route::get('ebooks/plans', [AdminEBooksController::class, 'plans'])->name('ebooks.plans');
        Route::post('ebooks/plans', [AdminEBooksController::class, 'storePlan'])
            ->middleware('dedupe')->name('ebooks.plans.store');
        Route::put('ebooks/plans/{plan}', [AdminEBooksController::class, 'updatePlan'])
            ->whereNumber('plan')->middleware('dedupe')->name('ebooks.plans.update');
        Route::post('ebooks/plans/{plan}/toggle', [AdminEBooksController::class, 'togglePlan'])
            ->whereNumber('plan')->middleware('dedupe')->name('ebooks.plans.toggle');
        Route::delete('ebooks/plans/{plan}', [AdminEBooksController::class, 'destroyPlan'])
            ->whereNumber('plan')->middleware('dedupe')->name('ebooks.plans.destroy');

        Route::get('ebooks/rentals', [AdminEBooksController::class, 'rentals'])->name('ebooks.rentals');
        Route::post('ebooks/rentals/settle', [AdminEBooksController::class, 'settle'])
            ->middleware('dedupe')->name('ebooks.rentals.settle');
        Route::post('ebooks/rentals/{rental}/close', [AdminEBooksController::class, 'closeRental'])
            ->whereNumber('rental')->middleware('dedupe')->name('ebooks.rentals.close');

        Route::get('ebooks/promotions', [AdminEBooksController::class, 'promotions'])->name('ebooks.promotions');
        Route::post('ebooks/promotions', [AdminEBooksController::class, 'storePromotion'])
            ->middleware('dedupe')->name('ebooks.promotions.store');
        Route::put('ebooks/promotions/{promotion}', [AdminEBooksController::class, 'updatePromotion'])
            ->whereNumber('promotion')->middleware('dedupe')->name('ebooks.promotions.update');
        Route::post('ebooks/promotions/{promotion}/toggle', [AdminEBooksController::class, 'togglePromotion'])
            ->whereNumber('promotion')->middleware('dedupe')->name('ebooks.promotions.toggle');
        Route::delete('ebooks/promotions/{promotion}', [AdminEBooksController::class, 'destroyPromotion'])
            ->whereNumber('promotion')->middleware('dedupe')->name('ebooks.promotions.destroy');

        Route::get('ebooks/series', [AdminEBooksController::class, 'series'])->name('ebooks.series');
        Route::post('ebooks/series', [AdminEBooksController::class, 'storeSeries'])
            ->middleware('dedupe')->name('ebooks.series.store');
        Route::post('ebooks/series/{series}/toggle', [AdminEBooksController::class, 'toggleSeries'])
            ->whereNumber('series')->middleware('dedupe')->name('ebooks.series.toggle');
        Route::get('ebooks/series/{series}', [AdminEBooksController::class, 'run'])
            ->whereNumber('series')->name('ebooks.series.show');
        Route::post('ebooks/series/{series}/episodes', [AdminEBooksController::class, 'storeEpisode'])
            ->whereNumber('series')->middleware('dedupe')->name('ebooks.episodes.store');
        Route::put('ebooks/episodes/{episode}', [AdminEBooksController::class, 'updateEpisode'])
            ->whereNumber('episode')->middleware('dedupe')->name('ebooks.episodes.update');
        Route::post('ebooks/episodes/{episode}/publish', [AdminEBooksController::class, 'publishEpisode'])
            ->whereNumber('episode')->middleware('dedupe')->name('ebooks.episodes.publish');
        Route::delete('ebooks/episodes/{episode}', [AdminEBooksController::class, 'destroyEpisode'])
            ->whereNumber('episode')->middleware('dedupe')->name('ebooks.episodes.destroy');

        Route::get('ebooks/files', [AdminEBooksController::class, 'files'])->name('ebooks.files');
        Route::post('ebooks/files', [AdminEBooksController::class, 'storeFile'])
            ->middleware('dedupe')->name('ebooks.files.store');
        Route::post('ebooks/files/{file}/primary', [AdminEBooksController::class, 'makeFilePrimary'])
            ->whereNumber('file')->middleware('dedupe')->name('ebooks.files.primary');
        Route::delete('ebooks/files/{file}', [AdminEBooksController::class, 'destroyFile'])
            ->whereNumber('file')->middleware('dedupe')->name('ebooks.files.destroy');

        Route::get('ebooks/print', [AdminEBooksController::class, 'print'])->name('ebooks.print');
        Route::post('ebooks/print', [AdminEBooksController::class, 'storePrint'])
            ->middleware('dedupe')->name('ebooks.print.store');
        Route::put('ebooks/print/{edition}', [AdminEBooksController::class, 'updatePrint'])
            ->whereNumber('edition')->middleware('dedupe')->name('ebooks.print.update');
        Route::post('ebooks/print/{edition}/toggle', [AdminEBooksController::class, 'togglePrint'])
            ->whereNumber('edition')->middleware('dedupe')->name('ebooks.print.toggle');
        Route::delete('ebooks/print/{edition}', [AdminEBooksController::class, 'destroyPrint'])
            ->whereNumber('edition')->middleware('dedupe')->name('ebooks.print.destroy');

        Route::get('lost-found', [AdminLostFoundController::class, 'index'])->name('lost-found.index');
        Route::get('lost-found/posts/{post}', [AdminLostFoundController::class, 'showPost'])
            ->whereNumber('post')->name('lost-found.posts.show');
        Route::post('lost-found/posts/{post}/cancel', [AdminLostFoundController::class, 'cancelPost'])
            ->whereNumber('post')->middleware('dedupe')->name('lost-found.posts.cancel');
        Route::get('lost-found/claims/{claim}', [AdminLostFoundController::class, 'showClaim'])
            ->whereNumber('claim')->name('lost-found.claims.show');
        Route::post('lost-found/claims/{claim}/resolve', [AdminLostFoundController::class, 'resolve'])
            ->whereNumber('claim')->middleware('dedupe')->name('lost-found.claims.resolve');

        Route::get('suite', [AdminSuiteController::class, 'index'])->name('suite.index');
        Route::get('suite/person/{user}', [AdminSuiteController::class, 'user'])
            ->whereNumber('user')->name('suite.user');
        Route::get('suite/{workspace}', [AdminSuiteController::class, 'show'])
            ->whereNumber('workspace')->name('suite.show');
        Route::patch('suite/{workspace}', [AdminSuiteController::class, 'update'])
            ->whereNumber('workspace')->middleware('dedupe')->name('suite.update');
        Route::post('suite/{workspace}/plan', [AdminSuiteController::class, 'grantPlan'])
            ->whereNumber('workspace')->middleware('dedupe')->name('suite.plan.grant');
        Route::delete('suite/{workspace}/plan', [AdminSuiteController::class, 'cancelPlan'])
            ->whereNumber('workspace')->name('suite.plan.cancel');
        Route::post('suite/{workspace}/status', [AdminSuiteController::class, 'updateStatus'])
            ->whereNumber('workspace')->middleware('dedupe')->name('suite.status');
        Route::post('suite/{workspace}/apps/{app}/toggle', [AdminSuiteController::class, 'toggleApp'])
            ->whereNumber('workspace')->where('app', '[a-z\-]+')
            ->middleware('dedupe')->name('suite.apps.toggle');
        Route::post('suite/seats', [AdminSuiteController::class, 'storeMember'])
            ->middleware('dedupe')->name('suite.seats.store');
        Route::patch('suite/members/{member}', [AdminSuiteController::class, 'updateMember'])
            ->whereNumber('member')->middleware('dedupe')->name('suite.members.update');
        Route::patch('suite/members/{member}/apps', [AdminSuiteController::class, 'updateMemberApps'])
            ->whereNumber('member')->middleware('dedupe')->name('suite.members.apps');
        Route::delete('suite/members/{member}', [AdminSuiteController::class, 'destroyMember'])
            ->whereNumber('member')->name('suite.members.destroy');

        Route::get('awards', [AdminAwardsController::class, 'index'])->name('awards.index');
        Route::post('awards/editions', [AdminAwardsController::class, 'store'])
            ->middleware('dedupe')->name('awards.editions.store');
        Route::get('awards/editions/{edition}', [AdminAwardsController::class, 'show'])->name('awards.editions.show');
        Route::patch('awards/editions/{edition}', [AdminAwardsController::class, 'update'])->name('awards.editions.update');
        Route::post('awards/editions/{edition}/status', [AdminAwardsController::class, 'status'])
            ->middleware('dedupe')->name('awards.editions.status');
        Route::post('awards/editions/{edition}/voting', [AdminAwardsController::class, 'openVoting'])
            ->middleware('dedupe')->name('awards.editions.voting');
        Route::post('awards/editions/{edition}/reveal', [AdminAwardsController::class, 'revealEdition'])
            ->middleware('dedupe')->name('awards.editions.reveal');
        Route::post('awards/editions/{edition}/settle', [AdminAwardsController::class, 'settle'])
            ->middleware('dedupe')->name('awards.editions.settle');
        Route::get('awards/editions/{edition}/fraud', [AdminAwardsController::class, 'fraud'])->name('awards.editions.fraud');
        Route::post('awards/editions/{edition}/categories', [AdminAwardsController::class, 'storeCategory'])
            ->whereNumber('edition')->middleware('dedupe')->name('awards.categories.store');

        Route::patch('awards/categories/{category}', [AdminAwardsController::class, 'updateCategory'])
            ->whereNumber('category')->name('awards.categories.update');
        Route::delete('awards/categories/{category}', [AdminAwardsController::class, 'destroyCategory'])
            ->whereNumber('category')->middleware('dedupe')->name('awards.categories.destroy');
        Route::post('awards/categories/{category}/seal', [AdminAwardsController::class, 'seal'])
            ->whereNumber('category')->middleware('dedupe')->name('awards.categories.seal');
        Route::post('awards/categories/{category}/nominees', [AdminAwardsController::class, 'storeNominee'])
            ->whereNumber('category')->middleware('dedupe')->name('awards.nominees.store');

        Route::patch('awards/nominees/{nominee}', [AdminAwardsController::class, 'updateNominee'])
            ->whereNumber('nominee')->name('awards.nominees.update');
        Route::delete('awards/nominees/{nominee}', [AdminAwardsController::class, 'destroyNominee'])
            ->whereNumber('nominee')->middleware('dedupe')->name('awards.nominees.destroy');
        Route::post('awards/nominees/{nominee}/shortlist', [AdminAwardsController::class, 'shortlist'])
            ->whereNumber('nominee')->middleware('dedupe')->name('awards.nominees.shortlist');
        Route::post('awards/nominees/{nominee}/jury', [AdminAwardsController::class, 'storeJuryScore'])
            ->whereNumber('nominee')->middleware('dedupe')->name('awards.nominees.jury');

        Route::post('awards/rounds/{round}/status', [AdminAwardsController::class, 'roundStatus'])
            ->whereNumber('round')->middleware('dedupe')->name('awards.rounds.status');
        Route::post('awards/results/{result}/reveal', [AdminAwardsController::class, 'reveal'])
            ->whereNumber('result')->middleware('dedupe')->name('awards.results.reveal');

        Route::get('live', [AdminLiveController::class, 'index'])->name('live.index');
        Route::post('live/matches', [AdminLiveController::class, 'store'])
            ->middleware('dedupe')->name('live.matches.store');
        Route::get('live/matches/{match}', [AdminLiveController::class, 'show'])
            ->whereNumber('match')->name('live.matches.show');
        Route::patch('live/matches/{match}', [AdminLiveController::class, 'update'])
            ->whereNumber('match')->name('live.matches.update');
        Route::post('live/matches/{match}/status', [AdminLiveController::class, 'status'])
            ->whereNumber('match')->middleware('dedupe')->name('live.matches.status');
        Route::post('live/matches/{match}/feed', [AdminLiveController::class, 'feed'])
            ->whereNumber('match')->middleware('dedupe')->name('live.matches.feed');
        Route::post('live/matches/{match}/score', [AdminLiveController::class, 'score'])
            ->whereNumber('match')->middleware('dedupe')->name('live.matches.score');
        Route::post('live/matches/{match}/feature', [AdminLiveController::class, 'feature'])
            ->whereNumber('match')->middleware('dedupe')->name('live.matches.feature');
        Route::delete('live/matches/{match}', [AdminLiveController::class, 'destroy'])
            ->whereNumber('match')->middleware('dedupe')->name('live.matches.destroy');

        Route::get('shorts', [AdminShortController::class, 'index'])->name('shorts.index');
        Route::get('shorts/creators', [AdminShortController::class, 'creators'])->name('shorts.creators');
        Route::get('shorts/{short}', [AdminShortController::class, 'show'])
            ->whereNumber('short')->name('shorts.show');
        Route::get('shorts/{short}/media', [AdminShortController::class, 'media'])
            ->whereNumber('short')->name('shorts.media');
        Route::post('shorts/{short}/hide', [AdminShortController::class, 'hide'])
            ->whereNumber('short')->middleware('dedupe')->name('shorts.hide');
        Route::post('shorts/{short}/restore', [AdminShortController::class, 'restore'])
            ->whereNumber('short')->middleware('dedupe')->name('shorts.restore');
        Route::post('shorts/{short}/feature', [AdminShortController::class, 'feature'])
            ->whereNumber('short')->middleware('dedupe')->name('shorts.feature');
        Route::post('shorts/{short}/visibility', [AdminShortController::class, 'visibility'])
            ->whereNumber('short')->middleware('dedupe')->name('shorts.visibility');
        Route::delete('shorts/{short}', [AdminShortController::class, 'destroy'])
            ->whereNumber('short')->middleware('dedupe')->name('shorts.destroy');
        Route::delete('shorts/{short}/comments/{comment}', [AdminShortController::class, 'deleteComment'])
            ->whereNumber('short')->whereNumber('comment')->middleware('dedupe')->name('shorts.comments.destroy');

        Route::get('games', [AdminGamesController::class, 'index'])->name('games.index');
        Route::get('games/scores', [AdminGamesController::class, 'scores'])->name('games.scores');
        Route::post('games/scores/{score}/review', [AdminGamesController::class, 'review'])
            ->whereNumber('score')->middleware('dedupe')->name('games.scores.review');
        Route::post('games', [AdminGamesController::class, 'store'])
            ->middleware('dedupe')->name('games.store');
        Route::get('games/{game}', [AdminGamesController::class, 'show'])
            ->whereNumber('game')->name('games.show');
        Route::patch('games/{game}', [AdminGamesController::class, 'update'])
            ->whereNumber('game')->name('games.update');
        Route::post('games/{game}/status', [AdminGamesController::class, 'status'])
            ->whereNumber('game')->middleware('dedupe')->name('games.status');
        Route::post('games/{game}/door', [AdminGamesController::class, 'door'])
            ->whereNumber('game')->middleware('dedupe')->name('games.door');
        Route::post('games/{game}/board', [AdminGamesController::class, 'board'])
            ->whereNumber('game')->middleware('dedupe')->name('games.board');
        Route::post('games/{game}/feature', [AdminGamesController::class, 'feature'])
            ->whereNumber('game')->middleware('dedupe')->name('games.feature');
        Route::delete('games/{game}', [AdminGamesController::class, 'destroy'])
            ->whereNumber('game')->middleware('dedupe')->name('games.destroy');

        Route::get('marketplace', [AdminMarketplaceController::class, 'index'])->name('marketplace.index');
        Route::get('marketplace/listings', [AdminMarketplaceController::class, 'listings'])->name('marketplace.listings');
        Route::get('marketplace/listings/export', [AdminMarketplaceController::class, 'exportListings'])->name('marketplace.listings.export');
        Route::get('marketplace/offers', [AdminMarketplaceController::class, 'offers'])->name('marketplace.offers');
        Route::get('marketplace/offers/export', [AdminMarketplaceController::class, 'exportOffers'])->name('marketplace.offers.export');
        Route::get('marketplace/sellers', [AdminMarketplaceController::class, 'sellers'])->name('marketplace.sellers');
        Route::get('marketplace/listings/{listing}', [AdminMarketplaceController::class, 'show'])
            ->whereNumber('listing')->name('marketplace.listings.show');
        Route::post('marketplace/listings/{listing}/status', [AdminMarketplaceController::class, 'updateStatus'])
            ->whereNumber('listing')->middleware('dedupe')->name('marketplace.listings.status');
        Route::post('marketplace/listings/{listing}/feature', [AdminMarketplaceController::class, 'toggleFeatured'])
            ->whereNumber('listing')->middleware('dedupe')->name('marketplace.listings.feature');
        Route::delete('marketplace/listings/{listing}', [AdminMarketplaceController::class, 'destroy'])
            ->whereNumber('listing')->middleware('dedupe')->name('marketplace.listings.destroy');
        Route::post('marketplace/offers/{offer}/status', [AdminMarketplaceController::class, 'updateOfferStatus'])
            ->whereNumber('offer')->middleware('dedupe')->name('marketplace.offers.status');

        Route::get('pointbid', [AdminPointBidController::class, 'index'])->name('pointbid.index');
        Route::get('pointbid/auctions', [AdminPointBidController::class, 'auctions'])->name('pointbid.auctions');
        Route::get('pointbid/auctions/{auction}', [AdminPointBidController::class, 'auction'])
            ->whereNumber('auction')->name('pointbid.auctions.show');
        Route::post('pointbid/auctions/{auction}/cancel', [AdminPointBidController::class, 'cancelAuction'])
            ->whereNumber('auction')->middleware('dedupe')->name('pointbid.auctions.cancel');
        Route::get('pointbid/deals', [AdminPointBidController::class, 'deals'])->name('pointbid.deals');
        Route::get('pointbid/deals/{transaction}', [AdminPointBidController::class, 'deal'])
            ->whereNumber('transaction')->name('pointbid.deals.show');
        Route::get('pointbid/leaderboard', [AdminPointBidController::class, 'leaderboard'])->name('pointbid.leaderboard');

        Route::get('mini-apps', [AdminMiniAppsController::class, 'index'])->name('miniapps.index');
        Route::get('mini-apps/apps', [AdminMiniAppsController::class, 'apps'])->name('miniapps.apps');
        Route::post('mini-apps/apps', [AdminMiniAppsController::class, 'storeApp'])
            ->middleware('dedupe')->name('miniapps.apps.store');
        Route::patch('mini-apps/apps/{app}', [AdminMiniAppsController::class, 'updateApp'])
            ->whereNumber('app')->middleware('dedupe')->name('miniapps.apps.update');
        Route::patch('mini-apps/apps/{app}/toggle', [AdminMiniAppsController::class, 'toggleApp'])
            ->whereNumber('app')->middleware('dedupe')->name('miniapps.apps.toggle');
        Route::patch('mini-apps/apps/{app}/move', [AdminMiniAppsController::class, 'moveApp'])
            ->whereNumber('app')->middleware('dedupe')->name('miniapps.apps.move');
        Route::delete('mini-apps/apps/{app}', [AdminMiniAppsController::class, 'destroyApp'])
            ->whereNumber('app')->middleware('dedupe')->name('miniapps.apps.destroy');
        Route::get('mini-apps/releases', [AdminMiniAppReleaseController::class, 'releases'])->name('miniapps.releases');
        Route::patch('mini-apps/releases/{release}/publish', [AdminMiniAppReleaseController::class, 'publish'])
            ->whereNumber('release')->middleware('dedupe')->name('miniapps.releases.publish');
        Route::patch('mini-apps/releases/{release}/retire', [AdminMiniAppReleaseController::class, 'retire'])
            ->whereNumber('release')->middleware('dedupe')->name('miniapps.releases.retire');
        Route::patch('mini-apps/releases/{release}/rollout', [AdminMiniAppReleaseController::class, 'rollout'])
            ->whereNumber('release')->middleware('dedupe')->name('miniapps.releases.rollout');
        Route::patch('mini-apps/releases/{release}/channel', [AdminMiniAppReleaseController::class, 'channel'])
            ->whereNumber('release')->middleware('dedupe')->name('miniapps.releases.channel');
        Route::post('mini-apps/releases/{release}/verify', [AdminMiniAppReleaseController::class, 'verify'])
            ->whereNumber('release')->middleware('dedupe')->name('miniapps.releases.verify');
        Route::get('mini-apps/businesses', [AdminMiniAppsController::class, 'businesses'])->name('miniapps.businesses');
        Route::get('mini-apps/businesses/export', [AdminMiniAppsController::class, 'exportBusinesses'])->name('miniapps.businesses.export');
        Route::get('mini-apps/businesses/{business}', [AdminMiniAppsController::class, 'showBusiness'])
            ->whereNumber('business')->name('miniapps.businesses.show');
        Route::post('mini-apps/businesses/{business}/toggle', [AdminMiniAppsController::class, 'toggleBusiness'])
            ->whereNumber('business')->middleware('dedupe')->name('miniapps.businesses.toggle');
        Route::patch('mini-apps/businesses/{business}', [AdminMiniAppsController::class, 'updateBusiness'])
            ->whereNumber('business')->middleware('dedupe')->name('miniapps.businesses.update');
        Route::post('mini-apps/businesses/{business}/verify', [AdminMiniAppsController::class, 'verifyBusiness'])
            ->whereNumber('business')->middleware('dedupe')->name('miniapps.businesses.verify');
        Route::post('mini-apps/businesses/{business}/reviews/{review}', [AdminMiniAppsController::class, 'moderateBusinessReview'])
            ->whereNumber(['business', 'review'])->middleware('dedupe')->name('miniapps.businesses.reviews.moderate');
        Route::post('mini-apps/businesses/{business}/restore', [AdminMiniAppsController::class, 'restoreBusiness'])
            ->whereNumber('business')->middleware('dedupe')->name('miniapps.businesses.restore');
        Route::delete('mini-apps/businesses/{business}', [AdminMiniAppsController::class, 'destroyBusiness'])
            ->whereNumber('business')->middleware('dedupe')->name('miniapps.businesses.destroy');
        Route::get('mini-apps/promotions', [AdminMiniAppsController::class, 'promotions'])->name('miniapps.promotions');
        Route::patch('mini-apps/promotions/{promotion}/toggle', [AdminMiniAppsController::class, 'togglePromotion'])
            ->whereNumber('promotion')->middleware('dedupe')->name('miniapps.promotions.toggle');
        Route::delete('mini-apps/promotions/{promotion}', [AdminMiniAppsController::class, 'destroyPromotion'])
            ->whereNumber('promotion')->middleware('dedupe')->name('miniapps.promotions.destroy');
        Route::get('mini-apps/areas', [AdminMiniAppsController::class, 'areas'])->name('miniapps.areas');
        Route::post('mini-apps/areas', [AdminMiniAppsController::class, 'storeArea'])
            ->middleware('dedupe')->name('miniapps.areas.store');
        Route::patch('mini-apps/areas/{area}', [AdminMiniAppsController::class, 'updateArea'])
            ->whereNumber('area')->middleware('dedupe')->name('miniapps.areas.update');
        Route::patch('mini-apps/areas/{area}/toggle', [AdminMiniAppsController::class, 'toggleArea'])
            ->whereNumber('area')->middleware('dedupe')->name('miniapps.areas.toggle');
        Route::delete('mini-apps/areas/{area}', [AdminMiniAppsController::class, 'destroyArea'])
            ->whereNumber('area')->middleware('dedupe')->name('miniapps.areas.destroy');

        /*
         * Territory: the ladder the country is cut into, who holds each rung, and
         * what is waiting for a decision. Deletion is folded into the update route
         * behind a `delete` flag, because a territory row is an appointment's ground
         * and the guards that refuse it belong beside the ones that save it.
         */
        Route::get('territory/divisions', [AdminTerritoryController::class, 'divisions'])->name('territory.divisions');
        Route::post('territory/divisions', [AdminTerritoryController::class, 'storeDivision'])
            ->middleware('dedupe')->name('territory.divisions.store');
        Route::patch('territory/divisions/{division}', [AdminTerritoryController::class, 'updateDivision'])
            ->whereNumber('division')->middleware('dedupe')->name('territory.divisions.update');
        Route::patch('territory/divisions/{division}/toggle', [AdminTerritoryController::class, 'toggleDivision'])
            ->whereNumber('division')->middleware('dedupe')->name('territory.divisions.toggle');
        Route::get('territory/agents', [AdminTerritoryController::class, 'agents'])->name('territory.agents');
        Route::post('territory/agents', [AdminTerritoryController::class, 'appoint'])
            ->middleware('dedupe')->name('territory.agents.appoint');
        Route::patch('territory/agents/{agent}/suspend', [AdminTerritoryController::class, 'suspend'])
            ->whereNumber('agent')->middleware('dedupe')->name('territory.agents.suspend');
        Route::patch('territory/agents/{agent}/reinstate', [AdminTerritoryController::class, 'reinstate'])
            ->whereNumber('agent')->middleware('dedupe')->name('territory.agents.reinstate');
        Route::get('territory/applications', [AdminTerritoryController::class, 'applications'])->name('territory.applications');
        Route::patch('territory/applications/{agent}/approve', [AdminTerritoryController::class, 'approve'])
            ->whereNumber('agent')->middleware('dedupe')->name('territory.applications.approve');
        Route::patch('territory/applications/{agent}/reject', [AdminTerritoryController::class, 'reject'])
            ->whereNumber('agent')->middleware('dedupe')->name('territory.applications.reject');

        /*
         * Fences: the outline each rung of the ladder really covers. Drawing is a
         * PATCH on the territory it belongs to, because a fence without a territory
         * is a shape on a map and nothing else.
         */
        Route::get('territory/boundaries', [AdminTerritoryController::class, 'boundaries'])->name('territory.boundaries');
        Route::patch('territory/boundaries/{division}', [AdminTerritoryController::class, 'saveBoundary'])
            ->whereNumber('division')->middleware('dedupe')->name('territory.boundaries.save');
        Route::delete('territory/boundaries/{division}', [AdminTerritoryController::class, 'clearBoundary'])
            ->whereNumber('division')->middleware('dedupe')->name('territory.boundaries.clear');

        /*
         * The queue of what representatives were refused and asked for instead.
         * Carrying out a removal is its own route: the approval is one person's
         * decision, the deletion is a second action.
         */
        Route::get('territory/requests', [AdminTerritoryController::class, 'requests'])->name('territory.requests');
        Route::patch('territory/requests/{change}/decide', [AdminTerritoryController::class, 'decideRequest'])
            ->whereNumber('change')->middleware('dedupe')->name('territory.requests.decide');
        Route::patch('territory/requests/{change}/carry-out', [AdminTerritoryController::class, 'carryOutRequest'])
            ->whereNumber('change')->middleware('dedupe')->name('territory.requests.carry');
        Route::get('mini-apps/bus-routes', [AdminMiniAppsController::class, 'busRoutes'])->name('miniapps.bus-routes');
        Route::get('mini-apps/bus-routes/export', [AdminMiniAppsController::class, 'exportBusRoutes'])
            ->name('miniapps.bus-routes.export');
        Route::post('mini-apps/bus-routes/import', [AdminMiniAppsController::class, 'importBusRoutes'])
            ->middleware('dedupe')->name('miniapps.bus-routes.import');
        Route::post('mini-apps/bus-routes', [AdminMiniAppsController::class, 'storeBusRoute'])
            ->middleware('dedupe')->name('miniapps.bus-routes.store');
        Route::patch('mini-apps/bus-routes/{route}', [AdminMiniAppsController::class, 'updateBusRoute'])
            ->whereNumber('route')->middleware('dedupe')->name('miniapps.bus-routes.update');
        Route::patch('mini-apps/bus-routes/{route}/toggle', [AdminMiniAppsController::class, 'toggleBusRoute'])
            ->whereNumber('route')->middleware('dedupe')->name('miniapps.bus-routes.toggle');
        Route::delete('mini-apps/bus-routes/{route}', [AdminMiniAppsController::class, 'destroyBusRoute'])
            ->whereNumber('route')->middleware('dedupe')->name('miniapps.bus-routes.destroy');

        Route::get('wallets', [AdminWalletController::class, 'index'])->name('wallets.index');
        Route::get('wallets/export', [AdminWalletController::class, 'exportList'])->name('wallets.export');
        Route::get('wallets/accounts', [AdminWalletController::class, 'accounts'])->name('wallets.accounts.index');
        Route::get('wallets/transactions', [AdminWalletController::class, 'transactions'])->name('wallets.transactions.index');
        Route::get('wallets/transfers', [AdminWalletController::class, 'transfers'])->name('wallets.transfers.index');
        Route::get('wallets/withdrawals', [AdminWalletController::class, 'withdrawals'])->name('wallets.withdrawals.index');
        Route::post('wallets/withdrawals/{withdrawal}/approve', [AdminApprovalController::class, 'approveWithdrawal'])
            ->whereNumber('withdrawal')
            ->middleware('dedupe')
            ->name('wallets.withdrawals.approve');
        Route::post('wallets/withdrawals/{withdrawal}/reject', [AdminApprovalController::class, 'rejectWithdrawal'])
            ->whereNumber('withdrawal')
            ->middleware('dedupe')
            ->name('wallets.withdrawals.reject');
        Route::get('wallets/red-packets', [AdminWalletController::class, 'redPackets'])->name('wallets.red-packets.index');
        Route::get('wallets/system', [AdminWalletController::class, 'systemAccounts'])->name('wallets.system.index');
        Route::get('wallets/reports', [AdminWalletController::class, 'reports'])->name('wallets.reports');
        Route::get('wallets/reconciliations', [AdminWalletController::class, 'reconciliations'])->name('wallets.reconciliations.index');
        Route::post('wallets/reconciliations', [AdminWalletController::class, 'runReconciliation'])->middleware('dedupe')->name('wallets.reconciliations.run');
        Route::get('wallets/periods', [AdminWalletController::class, 'periods'])->name('wallets.periods.index');
        Route::post('wallets/periods', [AdminWalletController::class, 'closePeriod'])->middleware('dedupe')->name('wallets.periods.close');
        Route::get('wallets/{wallet}', [AdminWalletController::class, 'show'])->whereNumber('wallet')->name('wallets.show');
        Route::post('wallets/{wallet}/adjust', [AdminWalletController::class, 'adjust'])->whereNumber('wallet')->middleware('dedupe')->name('wallets.adjust');
        Route::post('wallets/{wallet}/freeze', [AdminWalletController::class, 'freeze'])->whereNumber('wallet')->middleware('dedupe')->name('wallets.freeze');
        Route::post('wallets/{wallet}/unfreeze', [AdminWalletController::class, 'unfreeze'])->whereNumber('wallet')->middleware('dedupe')->name('wallets.unfreeze');

        Route::get('savings', [AdminSavingsController::class, 'index'])->name('savings.index');
        Route::get('savings/plans', [AdminSavingsController::class, 'plans'])->name('savings.plans.index');
        Route::get('savings/plans/{plan}/edit', [AdminSavingsController::class, 'edit'])->name('savings.edit');
        Route::put('savings/plans/{plan}', [AdminSavingsController::class, 'update'])->name('savings.update');
        Route::post('savings/plans/{plan}/toggle', [AdminSavingsController::class, 'toggle'])->middleware('dedupe')->name('savings.toggle');
        Route::get('savings/accounts', [AdminSavingsController::class, 'accounts'])->name('savings.accounts.index');
        Route::get('savings/accounts/export', [AdminSavingsController::class, 'exportAccounts'])->name('savings.accounts.export');
        Route::get('savings/accounts/{account}', [AdminSavingsController::class, 'showAccount'])
            ->whereNumber('account')
            ->name('savings.accounts.show');
        Route::get('savings/transactions', [AdminSavingsController::class, 'transactions'])->name('savings.transactions.index');
        Route::get('savings/transactions/export', [AdminSavingsController::class, 'exportTransactions'])->name('savings.transactions.export');
        Route::get('savings/maturities', [AdminSavingsController::class, 'maturities'])->name('savings.maturities');
        Route::get('savings/interest', [AdminSavingsController::class, 'interest'])->name('savings.interest');
        Route::get('savings/reports', [AdminSavingsController::class, 'reports'])->name('savings.reports');

        Route::get('donations', [AdminDonationController::class, 'index'])->name('donations.index');
        Route::get('donations/export', [AdminDonationController::class, 'export'])->name('donations.export');
        Route::get('donations/campaigns/export', [AdminDonationController::class, 'campaignsExport'])->name('donations.campaigns.export');
        Route::get('donations/campaigns', [AdminDonationController::class, 'campaigns'])->name('donations.campaigns');
        Route::get('donations/records', [AdminDonationController::class, 'records'])->name('donations.records');
        Route::get('donations/recurring', [AdminDonationController::class, 'recurring'])->name('donations.recurring');
        Route::get('donations/donors', [AdminDonationController::class, 'donors'])->name('donations.donors');
        Route::get('donations/reports', [AdminDonationController::class, 'reports'])->name('donations.reports');
        Route::post('donations/campaigns', [AdminDonationController::class, 'store'])->middleware('dedupe')->name('donations.store');
        Route::delete('donations/updates/{update}', [AdminDonationController::class, 'destroyUpdate'])
            ->whereNumber('update')
            ->middleware('dedupe')
            ->name('donations.updates.destroy');
        Route::post('donations/recurring/{plan}/status', [AdminDonationController::class, 'recurringStatus'])
            ->whereNumber('plan')
            ->middleware('dedupe')
            ->name('donations.recurring.status');
        Route::post('donations/{donation}/refund', [AdminDonationController::class, 'refund'])
            ->whereNumber('donation')
            ->middleware('dedupe')
            ->name('donations.refund');
        Route::get('donations/{campaign}', [AdminDonationController::class, 'show'])
            ->whereNumber('campaign')
            ->name('donations.show');
        Route::put('donations/{campaign}', [AdminDonationController::class, 'update'])
            ->whereNumber('campaign')
            ->name('donations.update');
        Route::post('donations/{campaign}/status', [AdminDonationController::class, 'status'])
            ->whereNumber('campaign')
            ->middleware('dedupe')
            ->name('donations.status');
        Route::post('donations/{campaign}/updates', [AdminDonationController::class, 'storeUpdate'])
            ->whereNumber('campaign')
            ->middleware('dedupe')
            ->name('donations.updates.store');

        Route::get('stays', [AdminBookingController::class, 'index'])->name('stays.index');
        Route::get('stays/properties', [AdminBookingController::class, 'properties'])->name('stays.properties.index');
        Route::post('stays/properties', [AdminBookingController::class, 'storeProperty'])
            ->middleware('dedupe')
            ->name('stays.properties.store');
        Route::get('stays/properties/{property}', [AdminBookingController::class, 'showProperty'])
            ->whereNumber('property')
            ->name('stays.properties.show');
        Route::put('stays/properties/{property}', [AdminBookingController::class, 'updateProperty'])
            ->whereNumber('property')
            ->name('stays.properties.update');
        Route::post('stays/properties/{property}/status', [AdminBookingController::class, 'propertyStatus'])
            ->whereNumber('property')
            ->middleware('dedupe')
            ->name('stays.properties.status');
        Route::post('stays/properties/{property}/room-types', [AdminBookingController::class, 'storeRoomType'])
            ->whereNumber('property')
            ->middleware('dedupe')
            ->name('stays.properties.room-types.store');
        Route::put('stays/properties/{property}/room-types/{room_type}', [AdminBookingController::class, 'updateRoomType'])
            ->whereNumber('property')
            ->whereNumber('room_type')
            ->name('stays.properties.room-types.update');
        Route::delete('stays/properties/{property}/room-types/{room_type}', [AdminBookingController::class, 'destroyRoomType'])
            ->whereNumber('property')
            ->whereNumber('room_type')
            ->name('stays.properties.room-types.destroy');
        Route::get('stays/room-types/{room_type}/inventory', [AdminBookingController::class, 'inventory'])
            ->whereNumber('room_type')
            ->name('stays.room-types.inventory');
        Route::post('stays/room-types/{room_type}/inventory', [AdminBookingController::class, 'updateInventory'])
            ->whereNumber('room_type')
            ->middleware('dedupe')
            ->name('stays.room-types.inventory.update');
        Route::get('stays/bookings', [AdminBookingController::class, 'stays'])->name('stays.bookings.index');
        Route::get('stays/bookings/{stay}', [AdminBookingController::class, 'showStay'])
            ->whereNumber('stay')
            ->name('stays.bookings.show');
        Route::post('stays/bookings/{stay}/cancel', [AdminBookingController::class, 'cancelStay'])
            ->whereNumber('stay')
            ->middleware('dedupe')
            ->name('stays.bookings.cancel');
        Route::post('stays/bookings/{stay}/check-in', [AdminBookingController::class, 'checkInStay'])
            ->whereNumber('stay')
            ->middleware('dedupe')
            ->name('stays.bookings.check-in');
        Route::post('stays/bookings/{stay}/check-out', [AdminBookingController::class, 'checkOutStay'])
            ->whereNumber('stay')
            ->middleware('dedupe')
            ->name('stays.bookings.check-out');

        Route::get('events', [AdminBookingController::class, 'events'])->name('events.index');
        Route::post('events', [AdminBookingController::class, 'storeEvent'])
            ->middleware('dedupe')
            ->name('events.store');
        Route::get('events/ticket-orders', [AdminBookingController::class, 'ticketOrders'])->name('events.orders.index');
        Route::get('events/ticket-orders/{order}', [AdminBookingController::class, 'showTicketOrder'])
            ->whereNumber('order')
            ->name('events.orders.show');
        Route::post('events/ticket-orders/{order}/refund', [AdminBookingController::class, 'refundTicketOrder'])
            ->whereNumber('order')
            ->middleware('dedupe')
            ->name('events.orders.refund');
        Route::get('events/{event}', [AdminBookingController::class, 'showEvent'])
            ->whereNumber('event')
            ->name('events.show');
        Route::put('events/{event}', [AdminBookingController::class, 'updateEvent'])
            ->whereNumber('event')
            ->name('events.update');
        Route::post('events/{event}/status', [AdminBookingController::class, 'eventStatus'])
            ->whereNumber('event')
            ->middleware('dedupe')
            ->name('events.status');
        Route::post('events/{event}/ticket-types', [AdminBookingController::class, 'storeTicketType'])
            ->whereNumber('event')
            ->middleware('dedupe')
            ->name('events.ticket-types.store');
        Route::put('events/{event}/ticket-types/{ticket_type}', [AdminBookingController::class, 'updateTicketType'])
            ->whereNumber('event')
            ->whereNumber('ticket_type')
            ->name('events.ticket-types.update');
        Route::delete('events/{event}/ticket-types/{ticket_type}', [AdminBookingController::class, 'destroyTicketType'])
            ->whereNumber('event')
            ->whereNumber('ticket_type')
            ->name('events.ticket-types.destroy');
        Route::post('events/{event}/check-in', [AdminBookingController::class, 'checkInTicket'])
            ->whereNumber('event')
            ->middleware('dedupe')
            ->name('events.check-in');
        Route::post('events/{event}/settle', [AdminBookingController::class, 'settleEvent'])
            ->whereNumber('event')
            ->middleware('dedupe')
            ->name('events.settle');

        Route::get('dining', [AdminDiningController::class, 'index'])->name('dining.index');
        Route::post('dining/venues', [AdminDiningController::class, 'storeVenue'])
            ->middleware('dedupe')
            ->name('dining.venues.store');
        Route::post('dining/venues/{venue}/tables', [AdminDiningController::class, 'storeTable'])
            ->whereNumber('venue')
            ->middleware('dedupe')
            ->name('dining.venues.tables.store');
        Route::post('dining/venues/{venue}/status', [AdminDiningController::class, 'venueStatus'])
            ->whereNumber('venue')
            ->middleware('dedupe')
            ->name('dining.venues.status');
        Route::post('dining/reservations/{reservation}/cancel', [AdminDiningController::class, 'cancelReservation'])
            ->whereNumber('reservation')
            ->middleware('dedupe')
            ->name('dining.reservations.cancel');
        Route::post('dining/reservations/{reservation}/seat', [AdminDiningController::class, 'seatReservation'])
            ->whereNumber('reservation')
            ->middleware('dedupe')
            ->name('dining.reservations.seat');
        Route::post('dining/reservations/{reservation}/complete', [AdminDiningController::class, 'completeReservation'])
            ->whereNumber('reservation')
            ->middleware('dedupe')
            ->name('dining.reservations.complete');

        Route::get('cinema', [AdminCinemaController::class, 'index'])->name('cinema.index');
        Route::get('cinema/venues', [AdminCinemaController::class, 'venues'])->name('cinema.venues');
        Route::get('cinema/movies', [AdminCinemaController::class, 'movies'])->name('cinema.movies');
        Route::get('cinema/showtimes', [AdminCinemaController::class, 'showtimes'])->name('cinema.showtimes');
        Route::get('cinema/sales', [AdminCinemaController::class, 'sales'])->name('cinema.sales');
        Route::get('cinema/tickets', [AdminCinemaController::class, 'tickets'])->name('cinema.tickets');
        Route::post('cinema/venues', [AdminCinemaController::class, 'storeVenue'])
            ->middleware('dedupe')
            ->name('cinema.venues.store');
        Route::post('cinema/venues/{venue}/update', [AdminCinemaController::class, 'updateVenue'])
            ->whereNumber('venue')
            ->middleware('dedupe')
            ->name('cinema.venues.update');
        Route::post('cinema/venues/{venue}/status', [AdminCinemaController::class, 'venueStatus'])
            ->whereNumber('venue')
            ->middleware('dedupe')
            ->name('cinema.venues.status');
        Route::post('cinema/movies', [AdminCinemaController::class, 'storeMovie'])
            ->middleware('dedupe')
            ->name('cinema.movies.store');
        Route::post('cinema/movies/{movie}/update', [AdminCinemaController::class, 'updateMovie'])
            ->whereNumber('movie')
            ->middleware('dedupe')
            ->name('cinema.movies.update');
        Route::post('cinema/movies/{movie}/status', [AdminCinemaController::class, 'movieStatus'])
            ->whereNumber('movie')
            ->middleware('dedupe')
            ->name('cinema.movies.status');
        Route::post('cinema/showtimes', [AdminCinemaController::class, 'storeShowtime'])
            ->middleware('dedupe')
            ->name('cinema.showtimes.store');
        Route::post('cinema/showtimes/{showtime}/reschedule', [AdminCinemaController::class, 'rescheduleShowtime'])
            ->whereNumber('showtime')
            ->middleware('dedupe')
            ->name('cinema.showtimes.reschedule');
        Route::post('cinema/showtimes/{showtime}/cancel', [AdminCinemaController::class, 'cancelShowtime'])
            ->whereNumber('showtime')
            ->middleware('dedupe')
            ->name('cinema.showtimes.cancel');
        Route::post('cinema/check-in', [AdminCinemaController::class, 'checkIn'])
            ->middleware('dedupe')
            ->name('cinema.check-in');
        Route::post('cinema/orders/{order}/refund', [AdminCinemaController::class, 'refundOrder'])
            ->whereNumber('order')
            ->middleware('dedupe')
            ->name('cinema.orders.refund');

        Route::get('tours', [AdminToursController::class, 'index'])->name('tours.index');
        Route::get('tours/export', [AdminToursController::class, 'export'])->name('tours.export');
        Route::post('tours', [AdminToursController::class, 'storeTour'])
            ->middleware('dedupe')
            ->name('tours.store');
        Route::put('tours/{tour}', [AdminToursController::class, 'updateTour'])
            ->whereNumber('tour')
            ->middleware('dedupe')
            ->name('tours.update');
        Route::post('tours/{tour}/status', [AdminToursController::class, 'tourStatus'])
            ->whereNumber('tour')
            ->middleware('dedupe')
            ->name('tours.status');
        Route::post('tours/departures', [AdminToursController::class, 'storeDeparture'])
            ->middleware('dedupe')
            ->name('tours.departures.store');
        Route::put('tours/departures/{departure}', [AdminToursController::class, 'updateDeparture'])
            ->whereNumber('departure')
            ->middleware('dedupe')
            ->name('tours.departures.update');
        Route::post('tours/departures/{departure}/cancel', [AdminToursController::class, 'cancelDeparture'])
            ->whereNumber('departure')
            ->middleware('dedupe')
            ->name('tours.departures.cancel');
        Route::post('tours/departures/{departure}/status', [AdminToursController::class, 'departureStatus'])
            ->whereNumber('departure')
            ->middleware('dedupe')
            ->name('tours.departures.status');
        Route::post('tours/bookings/{booking}/cancel', [AdminToursController::class, 'cancelBooking'])
            ->whereNumber('booking')
            ->middleware('dedupe')
            ->name('tours.bookings.cancel');
        Route::post('tours/bookings/{booking}/complete', [AdminToursController::class, 'completeBooking'])
            ->whereNumber('booking')
            ->middleware('dedupe')
            ->name('tours.bookings.complete');

        Route::get('wellness', [AdminWellnessController::class, 'index'])->name('wellness.index');
        Route::post('wellness/venues', [AdminWellnessController::class, 'storeVenue'])
            ->middleware('dedupe')
            ->name('wellness.venues.store');
        Route::post('wellness/venues/{venue}/status', [AdminWellnessController::class, 'venueStatus'])
            ->whereNumber('venue')
            ->middleware('dedupe')
            ->name('wellness.venues.status');
        Route::post('wellness/venues/{venue}/services', [AdminWellnessController::class, 'storeService'])
            ->whereNumber('venue')
            ->middleware('dedupe')
            ->name('wellness.venues.services.store');
        Route::post('wellness/appointments/{appointment}/cancel', [AdminWellnessController::class, 'cancelAppointment'])
            ->whereNumber('appointment')
            ->middleware('dedupe')
            ->name('wellness.appointments.cancel');
        Route::post('wellness/appointments/{appointment}/check-in', [AdminWellnessController::class, 'checkInAppointment'])
            ->whereNumber('appointment')
            ->middleware('dedupe')
            ->name('wellness.appointments.check-in');
        Route::post('wellness/appointments/{appointment}/complete', [AdminWellnessController::class, 'completeAppointment'])
            ->whereNumber('appointment')
            ->middleware('dedupe')
            ->name('wellness.appointments.complete');

        Route::get('taxi', [AdminTaxiController::class, 'index'])->name('taxi.index');
        Route::get('taxi/drivers', [AdminTaxiController::class, 'drivers'])->name('taxi.drivers.index');
        Route::get('taxi/riders', [AdminTaxiController::class, 'riders'])->name('taxi.riders.index');
        Route::get('taxi/live', [AdminTaxiController::class, 'live'])->name('taxi.live');
        Route::get('taxi/invoices', [AdminTaxiController::class, 'invoices'])->name('taxi.invoices.index');
        Route::get('taxi/invoices/{ride}', [AdminTaxiController::class, 'showInvoice'])
            ->whereNumber('ride')
            ->name('taxi.invoices.show');
        Route::get('taxi/reports', [AdminTaxiController::class, 'reports'])->name('taxi.reports');
        Route::get('taxi/rides', [AdminTaxiController::class, 'rides'])->name('taxi.rides.index');
        Route::get('taxi/rides/export', [AdminTaxiController::class, 'exportRides'])->name('taxi.rides.export');
        Route::get('taxi/rides/{ride}', [AdminTaxiController::class, 'showRide'])
            ->whereNumber('ride')
            ->name('taxi.rides.show');
        Route::post('taxi/drivers/{driver}/approve', [AdminTaxiController::class, 'approve'])->name('taxi.drivers.approve');
        Route::post('taxi/drivers/{driver}/reject', [AdminTaxiController::class, 'reject'])->name('taxi.drivers.reject');
        Route::post('taxi/drivers/{driver}/suspend', [AdminTaxiController::class, 'suspend'])->name('taxi.drivers.suspend');
        Route::get('taxi/pricing-rules', [AdminTaxiController::class, 'pricingRules'])->name('taxi.pricing-rules');
        Route::put('taxi/pricing-rules', [AdminTaxiController::class, 'updatePricingRules'])->name('taxi.pricing-rules.update');
        Route::get('taxi/fare-calculator', [AdminTaxiController::class, 'fareCalculator'])->name('taxi.fare-calculator');
        Route::get('taxi/vehicle-types', [AdminTaxiController::class, 'vehicleTypes'])->name('taxi.vehicle-types');
        Route::get('taxi/vehicle-types/{vehicleType}/edit', [AdminTaxiController::class, 'editVehicleType'])->name('taxi.vehicle-types.edit');
        Route::put('taxi/vehicle-types/{vehicleType}', [AdminTaxiController::class, 'updateVehicleType'])->name('taxi.vehicle-types.update');
        Route::post('taxi/vehicle-types/{vehicleType}/toggle', [AdminTaxiController::class, 'toggleVehicleType'])->name('taxi.vehicle-types.toggle');
        Route::get('taxi/fixed-routes', [AdminTaxiController::class, 'fixedRoutes'])->name('taxi.fixed-routes');
        Route::get('taxi/fixed-routes/create', [AdminTaxiController::class, 'createFixedRoute'])->name('taxi.fixed-routes.create');
        Route::post('taxi/fixed-routes', [AdminTaxiController::class, 'storeFixedRoute'])->name('taxi.fixed-routes.store');
        Route::get('taxi/fixed-routes/{fixedRoute}/edit', [AdminTaxiController::class, 'editFixedRoute'])
            ->whereNumber('fixedRoute')
            ->name('taxi.fixed-routes.edit');
        Route::put('taxi/fixed-routes/{fixedRoute}', [AdminTaxiController::class, 'updateFixedRoute'])
            ->whereNumber('fixedRoute')
            ->name('taxi.fixed-routes.update');
        Route::post('taxi/fixed-routes/{fixedRoute}/toggle', [AdminTaxiController::class, 'toggleFixedRoute'])
            ->whereNumber('fixedRoute')
            ->name('taxi.fixed-routes.toggle');

        Route::get('hireme', [AdminHireMeController::class, 'index'])->name('hireme.index');

        Route::get('hireme/requests', [AdminHireMeController::class, 'requests'])->name('hireme.requests.index');
        Route::get('hireme/requests/export', [AdminHireMeController::class, 'exportRequests'])->name('hireme.requests.export');
        Route::get('hireme/requests/{serviceRequest}', [AdminHireMeController::class, 'showRequest'])
            ->whereNumber('serviceRequest')
            ->name('hireme.requests.show');

        Route::get('hireme/offers', [AdminHireOfferController::class, 'index'])->name('hireme.offers.index');
        Route::get('hireme/offers/export', [AdminHireOfferController::class, 'export'])->name('hireme.offers.export');
        Route::get('hireme/offers/{offer}', [AdminHireOfferController::class, 'show'])
            ->whereNumber('offer')
            ->name('hireme.offers.show');

        Route::get('hireme/sessions', [AdminHireSessionController::class, 'index'])->name('hireme.sessions.index');
        Route::get('hireme/sessions/export', [AdminHireSessionController::class, 'export'])->name('hireme.sessions.export');
        Route::get('hireme/sessions/{session}', [AdminHireSessionController::class, 'show'])
            ->whereNumber('session')
            ->name('hireme.sessions.show');

        Route::get('hireme/invoices', [AdminHireInvoiceController::class, 'index'])->name('hireme.invoices.index');
        Route::get('hireme/invoices/export', [AdminHireInvoiceController::class, 'export'])->name('hireme.invoices.export');
        Route::get('hireme/invoices/disputes', [AdminHireInvoiceController::class, 'disputes'])->name('hireme.disputes.index');
        Route::get('hireme/invoices/{invoice}', [AdminHireInvoiceController::class, 'show'])
            ->whereNumber('invoice')
            ->name('hireme.invoices.show');
        Route::post('hireme/invoices/{invoice}/settle', [AdminHireInvoiceController::class, 'settle'])
            ->whereNumber('invoice')
            ->middleware('dedupe')
            ->name('hireme.invoices.settle');
        Route::post('hireme/invoices/{invoice}/refund', [AdminHireInvoiceController::class, 'refund'])
            ->whereNumber('invoice')
            ->middleware('dedupe')
            ->name('hireme.invoices.refund');
        Route::post('hireme/invoices/{invoice}/rework', [AdminHireInvoiceController::class, 'rework'])
            ->whereNumber('invoice')
            ->middleware('dedupe')
            ->name('hireme.invoices.rework');
        Route::post('hireme/invoices/{invoice}/void', [AdminHireInvoiceController::class, 'void'])
            ->whereNumber('invoice')
            ->middleware('dedupe')
            ->name('hireme.invoices.void');

        Route::get('hireme/reviews', [AdminHireReviewController::class, 'index'])->name('hireme.reviews.index');
        Route::get('hireme/reviews/export', [AdminHireReviewController::class, 'export'])->name('hireme.reviews.export');
        Route::get('hireme/reviews/{review}', [AdminHireReviewController::class, 'show'])
            ->whereNumber('review')
            ->name('hireme.reviews.show');
        Route::post('hireme/reviews/{review}/hide', [AdminHireReviewController::class, 'hide'])
            ->whereNumber('review')
            ->middleware('dedupe')
            ->name('hireme.reviews.hide');
        Route::post('hireme/reviews/{review}/unhide', [AdminHireReviewController::class, 'unhide'])
            ->whereNumber('review')
            ->middleware('dedupe')
            ->name('hireme.reviews.unhide');

        Route::get('hireme/professionals', [AdminHireMeController::class, 'index'])->name('hireme.profiles.index');
        Route::get('hireme/professionals/{profile}', [AdminHireMeController::class, 'showProfile'])
            ->name('hireme.profiles.show');
        Route::put('hireme/professionals/{profile}', [AdminHireMeController::class, 'updateProfile'])
            ->middleware('dedupe')
            ->name('hireme.profiles.update');
        Route::post('hireme/professionals/{profile}/approve', [AdminHireMeController::class, 'approve'])
            ->name('hireme.profiles.approve');
        Route::post('hireme/professionals/{profile}/reject', [AdminHireMeController::class, 'reject'])
            ->name('hireme.profiles.reject');
        Route::post('hireme/professionals/{profile}/suspend', [AdminHireMeController::class, 'suspend'])
            ->name('hireme.profiles.suspend');
        Route::post('hireme/professionals/{profile}/unblock', [AdminHireMeController::class, 'unblock'])
            ->name('hireme.profiles.unblock');
        Route::post('hireme/professionals/{profile}/adjust-wallet', [AdminHireMeController::class, 'adjustWallet'])
            ->whereNumber('profile')
            ->middleware('dedupe')
            ->name('hireme.profiles.adjust');

        Route::get('hireme/professions', [AdminHireProfessionController::class, 'index'])
            ->name('hireme.professions.index');
        Route::get('hireme/professions/create', [AdminHireProfessionController::class, 'create'])
            ->name('hireme.professions.create');
        Route::post('hireme/professions', [AdminHireProfessionController::class, 'store'])
            ->middleware('dedupe')
            ->name('hireme.professions.store');
        Route::get('hireme/professions/{profession}/edit', [AdminHireProfessionController::class, 'edit'])
            ->whereNumber('profession')
            ->name('hireme.professions.edit');
        Route::put('hireme/professions/{profession}', [AdminHireProfessionController::class, 'update'])
            ->whereNumber('profession')
            ->middleware('dedupe')
            ->name('hireme.professions.update');
        Route::post('hireme/professions/{profession}/toggle', [AdminHireProfessionController::class, 'toggle'])
            ->whereNumber('profession')
            ->name('hireme.professions.toggle');
        Route::delete('hireme/professions/{profession}', [AdminHireProfessionController::class, 'destroy'])
            ->whereNumber('profession')
            ->middleware('dedupe')
            ->name('hireme.professions.destroy');

        Route::get('notifications', [AdminNotificationController::class, 'index'])->name('notifications.index');
        Route::get('notifications/feed', [AdminNotificationController::class, 'feed'])->name('notifications.feed');
        Route::get('notifications/unread', [AdminNotificationController::class, 'unread'])->name('notifications.unread');
        Route::get('notifications/recipients', [AdminNotificationController::class, 'recipients'])->name('notifications.recipients');
        Route::get('notifications/types', [AdminNotificationController::class, 'types'])->name('notifications.types');
        Route::get('notifications/broadcast', [AdminNotificationController::class, 'compose'])->name('notifications.compose');
        Route::get('notifications/export', [AdminNotificationController::class, 'exportList'])->name('notifications.export');
        Route::get('notifications/deliveries', [AdminNotificationController::class, 'deliveries'])->name('notifications.deliveries');
        Route::post('notifications/broadcast', [AdminNotificationController::class, 'broadcast'])->middleware('dedupe')->name('notifications.broadcast');
        Route::post('notifications/bulk', [AdminNotificationController::class, 'bulk'])->name('notifications.bulk');
        Route::delete('notifications/{notification}', [AdminNotificationController::class, 'destroy'])->name('notifications.destroy');

        Route::get('reports', [AdminReportController::class, 'index'])->name('reports.index');
        Route::get('reports/export', [AdminReportController::class, 'exportList'])->name('reports.export');
        Route::post('reports/bulk', [AdminReportController::class, 'bulk'])->name('reports.bulk');
        Route::get('reports/{report}', [AdminReportController::class, 'show'])->name('reports.show');
        Route::post('reports/{report}/reviewing', [AdminReportController::class, 'markReviewing'])->name('reports.reviewing');
        Route::post('reports/{report}/resolve', [AdminReportController::class, 'resolve'])->middleware('dedupe')->name('reports.resolve');

        Route::get('settings', [AdminSettingsController::class, 'index'])->name('settings.index');
        Route::get('system/health', [AdminSystemController::class, 'health'])->name('system.health');
        Route::get('settings/{group}', [AdminSettingsController::class, 'show'])->name('settings.show');
        Route::put('settings/{group}', [AdminSettingsController::class, 'update'])->name('settings.update');
        Route::post('settings/mail/test', [AdminSettingsController::class, 'sendTestMail'])
            ->middleware('throttle:10,1')
            ->name('settings.mail.test');

        Route::get('audit', [AdminAuditController::class, 'index'])->name('audit.index');

        Route::get('webhooks', [AdminWebhookController::class, 'index'])->name('webhooks.index');
        Route::get('webhooks/deliveries', [AdminWebhookController::class, 'deliveries'])->name('webhooks.deliveries');
        Route::get('webhooks/deliveries/export', [AdminWebhookController::class, 'exportDeliveries'])->name('webhooks.deliveries.export');
        Route::get('webhooks/failed', [AdminWebhookController::class, 'failed'])->name('webhooks.failed');
        Route::get('webhooks/endpoints', [AdminWebhookController::class, 'endpoints'])->name('webhooks.endpoints');
        Route::get('webhooks/events', [AdminWebhookController::class, 'events'])->name('webhooks.events');
        Route::get('webhooks/{delivery}', [AdminWebhookController::class, 'show'])->name('webhooks.show');
        Route::post('webhooks/{delivery}/retry', [AdminWebhookController::class, 'retry'])->middleware('dedupe')->name('webhooks.retry');
    });
});

Route::view('docs', 'docs.api')->name('docs.index');
Route::get('docs/openapi.yaml', fn () => response()->file(
    base_path('docs/openapi.yaml'),
    ['Content-Type' => 'application/yaml'],
))->name('docs.openapi');
