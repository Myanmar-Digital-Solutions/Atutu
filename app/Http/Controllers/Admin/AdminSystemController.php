<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\InteractsWithAdminPanel;
use App\Modules\Integrations\Http\Controllers\HealthController;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\View\View;

class AdminSystemController extends Controller
{
    use InteractsWithAdminPanel;

    public function health(Request $request): View
    {
        $payload = app(HealthController::class)()->getData(true);

        $checks = $payload['checks'] ?? [];
        $services = $payload['services'] ?? [];
        $details = $payload['details'] ?? [];

        $failing = array_keys(array_filter($checks, fn ($passed) => $passed === false));

        $failedJobs = [];
        $failedTable = (string) config('queue.failed.table', 'failed_jobs');

        if (Schema::hasTable($failedTable)) {
            $failedJobs = DB::table($failedTable)
                ->select(['id', 'connection', 'queue', 'payload', 'exception', 'failed_at'])
                ->orderByDesc('id')
                ->limit(10)
                ->get()
                ->map(fn ($job) => [
                    'id' => $job->id,
                    'queue' => $job->queue,
                    'exception' => mb_substr((string) strtok((string) $job->exception, "\n"), 0, 160),
                    'failed_at' => $job->failed_at
                        ? Carbon::parse($job->failed_at)->diffForHumans()
                        : null,
                ])
                ->all();
        }

        return view('admin.system.health', [
            'healthy' => ! in_array(false, $checks, true),
            'checks' => $checks,
            'services' => $services,
            'details' => $details,
            'failing' => $failing,
            'failedJobs' => $failedJobs,
            'checkedAt' => $payload['time'] ?? now()->toIso8601String(),
            'environment' => $payload['environment'] ?? app()->environment(),
        ]);
    }
}
