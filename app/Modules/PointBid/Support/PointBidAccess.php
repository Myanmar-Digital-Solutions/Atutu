<?php

namespace App\Modules\PointBid\Support;

use App\Modules\PointBid\Models\PointBidPrivateTransaction;
use App\Modules\Users\Models\User;

class PointBidAccess
{
    public static function isParticipant(?User $user, PointBidPrivateTransaction $transaction): bool
    {
        return $user !== null && $transaction->isParticipant($user);
    }

    public static function canViewHiddenPrice(?User $user, PointBidPrivateTransaction $transaction): bool
    {
        return $user !== null && ($user->isAdmin() || $transaction->isParticipant($user));
    }
}
