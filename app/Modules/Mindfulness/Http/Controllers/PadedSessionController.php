<?php

namespace App\Modules\Mindfulness\Http\Controllers;

use App\Modules\Mindfulness\Http\Resources\PadedSessionResource;
use App\Modules\Mindfulness\Models\PadedSession;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Users\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class PadedSessionController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $sessions = PadedSession::query()
            ->where('user_id', $request->user()->id)
            ->orderByDesc('started_at')
            ->orderByDesc('id')
            ->limit((int) ($validated['limit'] ?? 50))
            ->get();

        return response()->json([
            'data' => PadedSessionResource::collection($sessions)->resolve($request),
            'stats' => $this->statsFor($request->user()),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $limit = max(1, (int) config('atutu.mindfulness.paded_sync_limit', 25));

        $validated = $request->validate([
            'sessions' => ['required', 'array', 'min:1', 'max:'.$limit],
            'sessions.*.client_uuid' => ['required', 'uuid'],
            'sessions.*.beads_per_round' => ['required', 'integer', Rule::in(PadedSession::BEADS_PER_ROUND)],
            'sessions.*.target_rounds' => ['required', 'integer', 'min:1', 'max:'.PadedSession::MAX_TARGET_ROUNDS],
            'sessions.*.completed_rounds' => ['required', 'integer', 'min:0', 'max:'.PadedSession::MAX_TARGET_ROUNDS],
            'sessions.*.bead_count' => ['required', 'integer', 'min:0', 'max:'.(max(PadedSession::BEADS_PER_ROUND) * PadedSession::MAX_TARGET_ROUNDS)],
            'sessions.*.duration_seconds' => ['required', 'integer', 'min:0', 'max:86400'],
            'sessions.*.is_completed' => ['required', 'boolean'],
            'sessions.*.note' => ['nullable', 'string', 'max:255'],
            'sessions.*.started_at' => ['required', 'date'],
            'sessions.*.ended_at' => ['nullable', 'date'],
        ]);

        $user = $request->user();
        $synced = 0;

        DB::transaction(function () use ($validated, $user, &$synced): void {
            foreach ($validated['sessions'] as $row) {
                PadedSession::query()->updateOrCreate(
                    [
                        'user_id' => $user->id,
                        'client_uuid' => $row['client_uuid'],
                    ],
                    [
                        'beads_per_round' => (int) $row['beads_per_round'],
                        'target_rounds' => (int) $row['target_rounds'],
                        'completed_rounds' => (int) $row['completed_rounds'],
                        'bead_count' => (int) $row['bead_count'],
                        'duration_seconds' => (int) $row['duration_seconds'],
                        'is_completed' => (bool) $row['is_completed'],
                        'note' => $row['note'] ?? null,
                        'started_at' => Carbon::parse($row['started_at']),
                        'ended_at' => isset($row['ended_at']) ? Carbon::parse($row['ended_at']) : null,
                    ],
                );

                $synced++;
            }
        });

        return response()->json([
            'synced' => $synced,
            'stats' => $this->statsFor($user),
            'sessions' => PadedSessionResource::collection(
                PadedSession::query()
                    ->where('user_id', $user->id)
                    ->orderByDesc('started_at')
                    ->limit(50)
                    ->get(),
            )->resolve($request),
        ]);
    }

    public function stats(Request $request): JsonResponse
    {
        return response()->json($this->statsFor($request->user()));
    }

    /**
     * @return array<string, mixed>
     */
    private function statsFor(User $user): array
    {
        $query = PadedSession::query()->where('user_id', $user->id);

        $totals = (clone $query)
            ->selectRaw('COUNT(*) as sessions, COALESCE(SUM(bead_count), 0) as beads, COALESCE(SUM(completed_rounds), 0) as rounds, COALESCE(SUM(duration_seconds), 0) as seconds')
            ->first();

        $today = (clone $query)
            ->whereBetween('started_at', [Carbon::today()->startOfDay(), Carbon::today()->endOfDay()])
            ->selectRaw('COUNT(*) as sessions, COALESCE(SUM(bead_count), 0) as beads, COALESCE(SUM(duration_seconds), 0) as seconds')
            ->first();

        $last = (clone $query)->orderByDesc('started_at')->first();
        $dayKeys = (clone $query)
            ->orderByDesc('started_at')
            ->limit(400)
            ->pluck('started_at')
            ->map(fn ($value) => Carbon::parse($value)->toDateString())
            ->unique()
            ->values();

        $cursor = Carbon::today();
        if (! $dayKeys->contains($cursor->toDateString())) {
            $cursor = $cursor->subDay();
        }

        $streak = 0;
        while ($dayKeys->contains($cursor->toDateString())) {
            $streak++;
            $cursor = $cursor->subDay();
        }

        return [
            'sessions' => (int) ($totals->sessions ?? 0),
            'beads' => (int) ($totals->beads ?? 0),
            'rounds' => (int) ($totals->rounds ?? 0),
            'minutes' => (int) round(((int) ($totals->seconds ?? 0)) / 60),
            'today' => [
                'sessions' => (int) ($today->sessions ?? 0),
                'beads' => (int) ($today->beads ?? 0),
                'minutes' => (int) round(((int) ($today->seconds ?? 0)) / 60),
            ],
            'streak_days' => $streak,
            'last_session_at' => $last?->started_at?->toIso8601String(),
        ];
    }
}
