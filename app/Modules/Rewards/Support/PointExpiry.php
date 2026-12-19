<?php

declare(strict_types=1);

namespace App\Modules\Rewards\Support;

use Illuminate\Support\Carbon;

/**
 * The programme's expiry rule: points expire "after a year at the end of the
 * equivalent month in which they were earned". Expiry is therefore a property of
 * each earn, computed once and stored on the batch, never derived from the balance.
 */
final class PointExpiry
{
    public static function for(Carbon|string $earnedAt): Carbon
    {
        return Carbon::parse($earnedAt)
            ->addYear()
            ->endOfMonth();
    }

    public static function isOverdue(Carbon $expiresAt): bool
    {
        return $expiresAt->isPast();
    }

    public static function daysRemaining(Carbon $expiresAt, ?Carbon $now = null): int
    {
        return (int) ($now ?? Carbon::now())
            ->startOfDay()
            ->diffInDays($expiresAt->startOfDay(), false);
    }

    /**
     * The boundary used to report points expiring inside a window, e.g. 30 days.
     */
    public static function until(int $days): Carbon
    {
        return Carbon::now()->addDays($days)->endOfDay();
    }
}