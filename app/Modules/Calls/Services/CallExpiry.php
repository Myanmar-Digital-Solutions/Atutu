<?php

namespace App\Modules\Calls\Services;

use App\Modules\Calls\Events\CallEnded;
use App\Modules\Calls\Models\Call;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class CallExpiry
{
    public function expireStale(): int
    {
        $expired = $this->finish(
            Call::query()
                ->where('status', Call::STATUS_RINGING)
                ->where('created_at', '<', now()->subSeconds($this->timeoutSeconds()))
                ->get(),
            'timeout',
        );

        $maxMinutes = max(0, (int) config('atutu.calls.max_duration_minutes', 0));

        if ($maxMinutes > 0) {
            $expired += $this->finish(
                Call::query()
                    ->where('status', Call::STATUS_ACTIVE)
                    ->whereNotNull('answered_at')
                    ->where('answered_at', '<', now()->subMinutes($maxMinutes))
                    ->get(),
                'ended',
            );
        }

        return $expired;
    }

    /**
     * @param  Collection<int, Call>  $calls
     */
    private function finish(Collection $calls, string $reason): int
    {
        if ($calls->isEmpty()) {
            return 0;
        }

        $ids = $calls->pluck('id')->all();

        Call::query()
            ->whereKey($ids)
            ->update([
                'status' => Call::STATUS_ENDED,
                'ended_reason' => $reason,
                'ended_at' => now(),
                'updated_at' => now(),
            ]);

        DB::table('call_participants')
            ->whereIn('call_id', $ids)
            ->whereIn('status', [Call::PARTICIPANT_INVITED, Call::PARTICIPANT_JOINED])
            ->update([
                'status' => Call::PARTICIPANT_LEFT,
                'left_at' => now(),
                'updated_at' => now(),
            ]);

        foreach ($calls as $call) {
            $fresh = $call->fresh(['caller', 'callee', 'conversation', 'participants']);

            try {
                broadcast(new CallEnded($fresh, 0));
            } catch (\Throwable $exception) {
                Log::warning('Call expiry broadcast failed.', [
                    'call_id' => $call->id,
                    'error' => $exception->getMessage(),
                ]);
            }
        }

        return count($ids);
    }

    public function timeoutSeconds(): int
    {
        return max(10, (int) config('atutu.calls.ringing_timeout', 90));
    }
}
