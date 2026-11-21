<?php

namespace App\Modules\Calls\Policies;

use App\Modules\Calls\Models\Call;
use App\Modules\Users\Models\User;

class CallPolicy
{
    public function view(User $user, Call $call): bool
    {
        return $call->hasParticipant($user->id);
    }

    public function respond(User $user, Call $call): bool
    {
        // Retries after the call leaves ringing/active must still reach the
        // controller so accept/reject can answer idempotently.
        if ($call->isGroup()) {
            return $call->hasParticipant($user->id);
        }

        return $call->callee_id === $user->id;
    }

    public function signal(User $user, Call $call): bool
    {
        if ($call->isGroup()) {
            return $call->isActive() && $call->hasJoined($user->id);
        }

        return $call->hasParticipant($user->id) && $call->isActive();
    }

    public function end(User $user, Call $call): bool
    {
        return $call->hasParticipant($user->id);
    }
}
