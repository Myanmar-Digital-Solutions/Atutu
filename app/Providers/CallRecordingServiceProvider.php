<?php

namespace App\Providers;

use App\Modules\Calls\Events\CallEnded;
use App\Modules\Calls\Listeners\CloseLiveRecordingsOnCallEnd;
use App\Modules\Shared\Http\Middleware\ApiEnvelope;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * Loads routes/call-recordings.php and keeps recordings honest when a call dies.
 *
 * This exists so call recording can be built without editing routes/api.php or
 * bootstrap/app.php. Both prefixes mirror how the framework already mounts the API:
 * `api/...` from the default api route file and `api/v1/...` from the explicit group,
 * so a client on either shape reaches the same handler.
 */
class CallRecordingServiceProvider extends ServiceProvider
{
    /**
     * A capture is stopped by a person or by the call ending, and only the first of
     * those happens in this module's own controller. `CallEnded` is dispatched both
     * when a member hangs up and when the expiry job force-ends a stale call, so
     * listening here covers teardown without touching either caller.
     */
    public function boot(): void
    {
        Event::listen(CallEnded::class, CloseLiveRecordingsOnCallEnd::class);

        if ($this->app->routesAreCached()) {
            return;
        }

        foreach (['api', 'api/v1'] as $prefix) {
            Route::middleware(['api', ApiEnvelope::class])
                ->prefix($prefix)
                ->group(base_path('routes/call-recordings.php'));
        }
    }
}
