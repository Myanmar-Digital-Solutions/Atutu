<?php

declare(strict_types=1);

namespace App\Modules\GrabIT\Services;

use App\Modules\GrabIT\Models\GrabitGrab;
use App\Modules\GrabIT\Models\GrabitPref;
use App\Modules\Users\Models\User;
use Illuminate\Support\Carbon;

/*
 * What one member is actually allowed to do, in one place.
 *
 * A preference is a wish and the platform config is a wall, so every number the
 * engine reads is the smaller of the two. Keeping that comparison here rather
 * than at each call site is what stops a settings screen from quietly becoming a
 * way to raise one's own limits.
 */
final class GrabitSettings
{
    /**
     * @return array<string, int>
     */
    public function limits(User|int $user): array
    {
        $pref = GrabitPref::for($user);

        return [
            'max_file_bytes' => max(1048576, (int) config('grabit.limits.max_file_bytes', 536870912)),
            'pump_seconds' => max(2, (int) config('grabit.limits.pump_seconds', 8)),
            'pump_bytes' => max(262144, (int) config('grabit.limits.pump_bytes', 8388608)),
            'page_timeout_seconds' => max(5, (int) config('grabit.limits.page_timeout_seconds', 25)),
            'read_stall_seconds' => max(5, (int) config('grabit.limits.read_stall_seconds', 45)),
            'max_attempts' => max(1, (int) config('grabit.limits.max_attempts', 4)),
            'retry_backoff_seconds' => max(5, (int) config('grabit.limits.retry_backoff_seconds', 30)),
            'stream_ttl_seconds' => max(60, (int) config('grabit.sources.stream_ttl_seconds', 900)),
            'retention_days' => max(1, (int) config('grabit.retention_days', 7)),
            'stale_seconds' => max(120, (int) config('grabit.stale_grab_seconds', 900)),
            'slices' => $pref->slicesAllowed(),
            'active_jobs' => $pref->concurrentAllowed(),
            'daily_jobs' => max(0, (int) config('grabit.quota.daily_jobs', 60)),
            'monthly_bytes' => max(0, (int) config('grabit.quota.monthly_bytes', 21474836480)),
        ];
    }

    /**
     * Jobs started today and bytes promised this month. A grab that failed still
     * spent the member's allowance, so the window counts every row they made.
     *
     * @return array{jobs: int, bytes: int, month: string}
     */
    public function usage(User|int $user): array
    {
        $userId = $user instanceof User ? (int) $user->getKey() : $user;
        $month = Carbon::now()->startOfMonth();

        $row = GrabitGrab::query()
            ->where('user_id', $userId)
            ->where('created_at', '>=', $month)
            ->selectRaw('count(*) as jobs')->selectRaw('coalesce(sum(bytes_total), 0) as bytes')
            ->first();

        return [
            'jobs' => (int) ($row->jobs ?? 0),
            'bytes' => (int) ($row->bytes ?? 0),
            'month' => $month->toDateString(),
        ];
    }

    /**
     * @return array{active: int, kept: int, kept_bytes: int}
     */
    public function footprint(User|int $user): array
    {
        $userId = $user instanceof User ? (int) $user->getKey() : $user;

        return [
            'active' => GrabitGrab::query()->where('user_id', $userId)->active()->count(),
            'kept' => GrabitGrab::query()->where('user_id', $userId)
                ->where('status', GrabitGrab::STATUS_DONE)->whereNull('purged_at')->count(),
            'kept_bytes' => (int) GrabitGrab::query()->where('user_id', $userId)
                ->where('status', GrabitGrab::STATUS_DONE)->whereNull('purged_at')
                ->sum('bytes_done'),
        ];
    }
}
