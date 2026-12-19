<?php

namespace App\Providers;

use App\Modules\Shared\Http\Middleware\ApiEnvelope;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * Loads routes/rewards.php under both the bare `api` prefix and `api/v1`, so the
 * City Rewards surface - points, City Cash, vouchers, City Gift, top-ups and the
 * staff endpoints that record an in-store purchase - is registered as one unit.
 */
class RewardsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        if ($this->app->routesAreCached()) {
            return;
        }

        foreach (['api', 'api/v1'] as $prefix) {
            Route::middleware(['api', ApiEnvelope::class])
                ->prefix($prefix)
                ->group(base_path('routes/rewards.php'));
        }
    }
}