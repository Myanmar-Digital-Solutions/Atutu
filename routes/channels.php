<?php

use App\Modules\Bookings\Models\BookingEvent;
use App\Modules\Bookings\Services\EventLiveService;
use App\Modules\Delivery\Models\Delivery;
use App\Modules\HireMe\Models\HireProfile;
use App\Modules\HireMe\Models\HireServiceRequest;
use App\Modules\Live\Models\LiveMatch;
use App\Modules\Live\Services\LiveMatchService;
use App\Modules\Mate\Models\MateRoom;
use App\Modules\Taxi\Models\TaxiRide;
use App\Modules\Users\Models\User;
use Illuminate\Support\Facades\Broadcast;

Broadcast::channel('delivery.{deliveryId}', function (User $user, string|int $deliveryId) {
    if ($user->isBanned()) {
        return false;
    }

    return Delivery::query()
        ->whereKey((int) $deliveryId)
        ->where(function ($query) use ($user) {
            $query->where('user_id', $user->id)
                ->orWhere('driver_user_id', $user->id)
                ->orWhereHas('courierPartner', fn ($partner) => $partner->where('user_id', $user->id));
        })
        ->exists();
});

Broadcast::channel('conversation.{conversationId}', function (User $user, int $conversationId) {
    if ($user->isBanned()) {
        return false;
    }

    return $user->conversations()->whereKey($conversationId)->exists();
});

Broadcast::channel('user.{userId}', function (User $user, string|int $userId) {
    if ($user->isBanned()) {
        return false;
    }

    return $user->id === (int) $userId;
});

Broadcast::channel('taxi.ride.{rideId}', function (User $user, string|int $rideId) {
    if ($user->isBanned()) {
        return false;
    }

    return TaxiRide::query()
        ->whereKey((int) $rideId)
        ->where(function ($query) use ($user) {
            $query->where('rider_id', $user->id)
                ->orWhereHas('driver', fn ($driver) => $driver->where('user_id', $user->id));
        })
        ->exists();
});

Broadcast::channel('taxi.driver.{userId}', function (User $user, string|int $userId) {
    if ($user->isBanned()) {
        return false;
    }

    return $user->id === (int) $userId;
});

Broadcast::channel('hire.request.{serviceRequestId}', function (User $user, string|int $serviceRequestId) {
    if ($user->isBanned()) {
        return false;
    }

    return HireServiceRequest::query()
        ->whereKey((int) $serviceRequestId)
        ->where(fn ($query) => $query
            ->where('customer_id', $user->id)
            ->orWhere('professional_id', $user->id))
        ->exists();
});

Broadcast::channel('hire.profession.{profession}', function (User $user, string $profession) {
    if ($user->isBanned()) {
        return false;
    }

    return HireProfile::query()
        ->where('user_id', $user->id)
        ->where('profession', $profession)
        ->where('status', HireProfile::STATUS_APPROVED)
        ->exists();
});

/*
 * The second screen of a live show: the player, the crowd wall and the results all
 * ride this one channel. Authorisation mirrors the playback gate exactly, because a
 * ticket-holder-only stream whose tallies leak to everyone is not a gate at all.
 */
Broadcast::channel('event.{eventId}.live', function (User $user, string|int $eventId) {
    if ($user->isBanned()) {
        return false;
    }

    $event = BookingEvent::query()->find((int) $eventId);

    if ($event === null || ! $event->isPublished() || ! $event->hasLiveStream()) {
        return false;
    }

    return app(EventLiveService::class)->canSubscribe($user, $event);
});

/*
 * One match's live seconds — score line, state change, nothing else. The socket
 * authorises through the same door as playback, so a members-only feed cannot leak its
 * scoreboard to a guest who never cleared the gate.
 */
Broadcast::channel('live.{matchId}.air', function (User $user, string|int $matchId) {
    $match = LiveMatch::query()->find((int) $matchId);

    if ($match === null || ! $match->isPublished()) {
        return false;
    }

    return app(LiveMatchService::class)->canSubscribe($user, $match);
});

/*
 * A party room's live scroll: chat lines, seat changes, gifts. Anyone holding a seat may hear
 * it — a listener hears the room they are in — and a closed room stops broadcasting, so a member
 * who left cannot keep receiving a scroll they are no longer part of.
 */
Broadcast::channel('mate.room.{roomId}', function (User $user, string|int $roomId) {
    if ($user->isBanned()) {
        return false;
    }

    $room = MateRoom::query()->find((int) $roomId);

    if ($room === null) {
        return false;
    }

    return $room->members()->where('user_id', $user->id)->whereNull('left_at')->exists();
});
