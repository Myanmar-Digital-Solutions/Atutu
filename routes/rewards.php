<?php

use App\Http\Middleware\RejectBannedUsers;
use App\Modules\Rewards\Http\Controllers\RewardAdminController;
use App\Modules\Rewards\Http\Controllers\RewardsCatalogController;
use App\Modules\Rewards\Http\Controllers\RewardsCityCashController;
use App\Modules\Rewards\Http\Controllers\RewardsController;
use App\Modules\Rewards\Http\Controllers\RewardsTelcoController;
use App\Modules\Rewards\Http\Controllers\RewardsVoucherController;
use App\Modules\Users\Http\Middleware\TouchLastSeen;
use Illuminate\Support\Facades\Route;

/*
 * City Rewards lives in its own route file rather than inside routes/api.php, so
 * the whole programme surface can be reviewed as one unit and so a change here
 * does not sit in the same hunk as everyone else's.
 *
 * The middleware stack is the one every member endpoint runs. Anything that moves
 * value - points to City Cash, a City Cash spend, a voucher at the till - carries
 * the payments throttle and the platform replay middleware, because the client
 * sends an `Idempotency-Key` on every call it may retry. Reads share the user
 * limiter.
 *
 * Points are only ever minted by staff, against a card, with a receipt reference
 * that is unique per member; a member cannot award themselves points from here.
 */
Route::middleware(['auth:sanctum', 'token.ability:mobile', RejectBannedUsers::class, TouchLastSeen::class, 'throttle:user-api'])
    ->group(function () {
        Route::get('loyalty', [RewardsController::class, 'show']);
        Route::get('rewards', [RewardsController::class, 'show']);
        Route::get('rewards/history', [RewardsController::class, 'history']);
        Route::get('rewards/expiry', [RewardsController::class, 'expiry']);

        Route::get('rewards/card', [RewardsController::class, 'card']);
        Route::post('rewards/card', [RewardsController::class, 'issueCard'])
            ->middleware(['throttle:payments', 'idempotent']);
        Route::post('rewards/card/suspend', [RewardsController::class, 'suspendCard'])
            ->middleware('idempotent');
        Route::post('rewards/card/replace', [RewardsController::class, 'replaceCard'])
            ->middleware(['throttle:payments', 'idempotent']);

        Route::get('rewards/merchants', [RewardsCatalogController::class, 'merchants']);
        Route::get('rewards/merchants/{merchant:slug}', [RewardsCatalogController::class, 'merchant'])
            ->where('merchant', '[A-Za-z0-9\-]+');
        Route::get('rewards/outlets', [RewardsCatalogController::class, 'outlets']);
        Route::get('rewards/earned-by-merchant', [RewardsCatalogController::class, 'earnedByMerchant']);

        Route::get('rewards/vouchers', [RewardsVoucherController::class, 'index']);
        Route::post('rewards/vouchers/redeem', [RewardsVoucherController::class, 'redeem'])
            ->middleware(['throttle:payments', 'idempotent']);

        Route::get('rewards/offset-quote', [RewardsCityCashController::class, 'quote']);
        Route::get('rewards/city-cash', [RewardsCityCashController::class, 'show']);
        Route::post('rewards/city-cash/convert', [RewardsCityCashController::class, 'convert'])
            ->middleware(['throttle:payments', 'idempotent']);

        Route::get('rewards/gifts', [RewardsCityCashController::class, 'gifts']);
        Route::post('rewards/gifts/{gift:slug}/purchase', [RewardsCityCashController::class, 'purchaseGift'])
            ->where('gift', '[A-Za-z0-9\-]+')
            ->middleware(['throttle:payments', 'idempotent']);

        Route::get('rewards/telco/operators', [RewardsTelcoController::class, 'operators']);
        Route::get('rewards/telco/topups', [RewardsTelcoController::class, 'topups']);
        Route::post('rewards/telco/topups', [RewardsTelcoController::class, 'topup'])
            ->middleware(['throttle:payments', 'idempotent']);
    });

Route::middleware(['auth:sanctum', 'token.ability:mobile', RejectBannedUsers::class, TouchLastSeen::class, 'throttle:user-api', 'admin.api'])
    ->prefix('admin/rewards')
    ->group(function () {
        Route::get('summary', [RewardAdminController::class, 'summary']);
        Route::post('expire', [RewardAdminController::class, 'runExpiry'])
            ->middleware(['throttle:payments', 'idempotent']);

        Route::get('earnings', [RewardAdminController::class, 'earnings']);
        Route::post('earnings', [RewardAdminController::class, 'storeEarning'])
            ->middleware(['throttle:payments', 'idempotent']);

        Route::get('merchants', [RewardAdminController::class, 'merchants']);
        Route::post('merchants', [RewardAdminController::class, 'storeMerchant'])
            ->middleware('idempotent');
        Route::patch('merchants/{merchant}', [RewardAdminController::class, 'updateMerchant'])
            ->whereNumber('merchant');

        Route::get('outlets', [RewardAdminController::class, 'outlets']);
        Route::post('outlets', [RewardAdminController::class, 'storeOutlet'])
            ->middleware('idempotent');
        Route::patch('outlets/{outlet}', [RewardAdminController::class, 'updateOutlet'])
            ->whereNumber('outlet');

        Route::get('vouchers', [RewardAdminController::class, 'vouchers']);
        Route::post('vouchers', [RewardAdminController::class, 'storeVoucher'])
            ->middleware(['throttle:payments', 'idempotent']);
        Route::post('vouchers/{voucher}/cancel', [RewardAdminController::class, 'cancelVoucher'])
            ->whereNumber('voucher')
            ->middleware('idempotent');

        Route::post('city-cash/adjust', [RewardAdminController::class, 'adjustCityCash'])
            ->middleware(['throttle:payments', 'idempotent']);

        Route::get('topups', [RewardAdminController::class, 'topups']);
        Route::post('topups/{topup}/deliver', [RewardAdminController::class, 'deliverTopup'])
            ->whereNumber('topup')
            ->middleware('idempotent');
        Route::post('topups/{topup}/fail', [RewardAdminController::class, 'failTopup'])
            ->whereNumber('topup')
            ->middleware('idempotent');

        Route::get('gifts', [RewardAdminController::class, 'gifts']);
        Route::post('gifts', [RewardAdminController::class, 'storeGift'])
            ->middleware('idempotent');
    });