<?php

namespace App\Modules\Calls\Events\Concerns;

use App\Modules\Calls\Models\Call;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Support\Collection;

trait BroadcastsToCallParticipants
{
    /**
     * @return array<int, PrivateChannel>
     */
    protected function callChannels(Call $call, ?int $exceptUserId = null): array
    {
        $ids = $call->participants()->pluck('users.id');

        if ($ids->isEmpty()) {
            $ids = collect([$call->caller_id, $call->callee_id]);
        } else {
            $ids->push($call->caller_id);

            if ($call->callee_id !== null) {
                $ids->push($call->callee_id);
            }
        }

        /** @var Collection<int, int> $ids */
        return $ids
            ->unique()
            ->reject(fn ($id) => $id === $exceptUserId)
            ->map(fn ($id) => new PrivateChannel('user.'.$id))
            ->values()
            ->all();
    }
}
