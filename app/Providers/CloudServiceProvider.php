<?php

namespace App\Providers;

use App\Modules\Cloud\Services\CloudQuotaService;
use App\Modules\Shared\Http\Middleware\ApiEnvelope;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * Loads routes/cloud.php and keeps the locker switched on only when it is configured.
 *
 * A paid product should not answer traffic while it is disabled: every Cloud route is
 * still registered so clients can call it and read the refusal, but the quota service
 * reports `enabled` false and the write paths fail with a reason rather than a 404 that
 * a client would treat as a missing feature.
 */
class CloudServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(CloudQuotaService::class);
    }

    public function boot(): void
    {
        if ($this->app->routesAreCached()) {
            return;
        }

        foreach (['api', 'api/v1'] as $prefix) {
            Route::middleware(['api', ApiEnvelope::class])
                ->prefix($prefix)
                ->group(base_path('routes/cloud.php'));
        }
    }
}
