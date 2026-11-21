<?php

namespace App\Modules\Mindfulness\Http\Controllers;

use App\Modules\Mindfulness\Http\Resources\MeditationSessionResource;
use App\Modules\Mindfulness\Models\MeditationSession;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Users\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class MeditationSessionController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'type' => ['nullable', Rule::in(MeditationSession::TYPES)],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $sessions = MeditationSession::query()
            ->where('user_id', $request->user()->id)
            ->when(isset($validated['type']), fn ($query) => $query->ofType($validated['type']))
            ->with('item:id,type,slug,title,title_myanmar,cover_path,duration_seconds')
            ->orderByDesc('started_at')
            ->orderByDesc('id')
            ->limit((int) ($validated['limit'] ?? 50))
            ->get();

        return response()->json([
            'data' => MeditationSessionResource::collection($sessions)->resolve($request),
            'stats' => $this->statsFor($request->user()),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $limit = max(1, (int) config('atutu.mindfulness.meditation_sync_limit', 25));

        $validated = $request->validate([
            'sessions' => ['required', 'array', 'min:1', 'max:'.$limit],
            'sessions.*.client_uuid' => ['required', 'uuid'],
            'sessions.*.meditation_type' => ['required', Rule::in(MeditationSession::TYPES)],
            'sessions.*.item_id' => ['nullable', 'integer', 'exists:mindfulness_items,id'],
            'sessions.*.duration_seconds' => ['required', 'integer', 'min:0', 'max:86400'],
            'sessions.*.is_completed' => ['required', 'boolean'],
            'sessions.*.mood_note' => ['nullable', 'string', 'max:255'],
            'sessions.*.started_at' => ['required', 'date'],
            'sessions.*.ended_at' => ['nullable', 'date'],
        ]);

        $user = $request->user();
        $synced = 0;

        DB::transaction(function () use ($validated, $user, &$synced): void {
            foreach ($validated['sessions'] as $row) {
                MeditationSession::query()->updateOrCreate(
                    [
                        'user_id' => $user->id,
                        'client_uuid' => $row['client_uuid'],
                    ],
                    [
                        'meditation_type' => $row['meditation_type'],
                        'item_id' => $row['item_id'] ?? null,
                        'duration_seconds' => (int) $row['duration_seconds'],
                        'is_completed' => (bool) $row['is_completed'],
                        'mood_note' => $row['mood_note'] ?? null,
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
            'sessions' => MeditationSessionResource::collection(
                MeditationSession::query()
                    ->where('user_id', $user->id)
                    ->with('item:id,type,slug,title,title_myanmar,cover_path,duration_seconds')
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
        $query = MeditationSession::query()->where('user_id', $user->id);

        $totals = (clone $query)
            ->selectRaw('COUNT(*) as sessions, COALESCE(SUM(duration_seconds), 0) as seconds')
            ->first();

        $today = (clone $query)
            ->whereBetween('started_at', [Carbon::today()->startOfDay(), Carbon::today()->endOfDay()])
            ->selectRaw('COUNT(*) as sessions, COALESCE(SUM(duration_seconds), 0) as seconds')
            ->first();

        $byType = (clone $query)
            ->selectRaw('meditation_type, COUNT(*) as sessions, COALESCE(SUM(duration_seconds), 0) as seconds')
            ->groupBy('meditation_type')
            ->get()
            ->map(fn ($row) => [
                'meditation_type' => (string) $row->meditation_type,
                'sessions' => (int) $row->sessions,
                'minutes' => (int) round(((int) $row->seconds) / 60),
            ])
            ->keyBy('meditation_type');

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

        $bestStreak = 0;
        $run = 0;
        $previousDay = null;
        foreach ($dayKeys->sort()->values() as $day) {
            if ($previousDay !== null && Carbon::parse($previousDay)->addDay()->isSameDay(Carbon::parse($day))) {
                $run++;
            } else {
                $run = 1;
            }
            $bestStreak = max($bestStreak, $run);
            $previousDay = $day;
        }

        return [
            'sessions' => (int) ($totals->sessions ?? 0),
            'minutes' => (int) round(((int) ($totals->seconds ?? 0)) / 60),
            'today' => [
                'sessions' => (int) ($today->sessions ?? 0),
                'minutes' => (int) round(((int) ($today->seconds ?? 0)) / 60),
            ],
            'by_type' => collect(MeditationSession::TYPES)
                ->map(fn (string $type) => [
                    'meditation_type' => $type,
                    'sessions' => (int) ($byType[$type]['sessions'] ?? 0),
                    'minutes' => (int) ($byType[$type]['minutes'] ?? 0),
                ])
                ->values()
                ->all(),
            'streak_days' => $streak,
            'best_streak_days' => $bestStreak,
        ];
    }
}
