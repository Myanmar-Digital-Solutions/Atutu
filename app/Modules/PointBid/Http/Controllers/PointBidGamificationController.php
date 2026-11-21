<?php

namespace App\Modules\PointBid\Http\Controllers;

use App\Modules\PointBid\Models\PointBidGamificationEvent;
use App\Modules\PointBid\Models\PointBidGamificationStat;
use App\Modules\PointBid\Services\GamificationService;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Shared\Support\AvatarStorage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PointBidGamificationController extends Controller
{
    public function show(Request $request, GamificationService $service): JsonResponse
    {
        $viewer = $request->user();
        $stat = $service->statsFor($viewer);

        return response()->json([
            'data' => [
                'stats' => $this->statPayload($stat),
                'rank' => $service->rankFor($stat),
                'recent_events' => $service->recentEvents($viewer)
                    ->map(fn (PointBidGamificationEvent $event) => [
                        'id' => $event->id,
                        'game_type' => $event->game_type,
                        'outcome' => $event->outcome,
                        'subject_type' => $event->subject_type,
                        'subject_id' => (int) $event->subject_id,
                        'points' => (int) $event->points,
                        'streak' => (int) $event->streak,
                        'metadata' => $event->metadata,
                        'created_at' => optional($event->created_at)->toIso8601String(),
                    ])
                    ->values()
                    ->all(),
            ],
        ]);
    }

    public function leaderboard(Request $request, GamificationService $service): JsonResponse
    {
        $validated = $request->validate([
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $viewer = $request->user();
        $limit = (int) ($validated['limit'] ?? config('atutu.pointbid.gamification.leaderboard_limit', 20));
        $avatarStorage = app(AvatarStorage::class);

        $rows = $service->leaderboard($limit)
            ->values()
            ->map(function (PointBidGamificationStat $stat, int $index) use ($viewer, $avatarStorage): array {
                $user = $stat->user;

                return [
                    'rank' => $index + 1,
                    'is_me' => $user !== null && (int) $user->id === (int) $viewer->id,
                    'user' => $user === null ? null : [
                        'id' => $user->id,
                        'name' => $user->displayName(),
                        'username' => $user->username,
                        'avatar_url' => $avatarStorage->visibleFor($user, $viewer),
                    ],
                    'stats' => $this->statPayload($stat),
                ];
            })
            ->all();

        $myStat = $service->statsFor($viewer);

        return response()->json([
            'data' => $rows,
            'me' => [
                'rank' => $service->rankFor($myStat),
                'stats' => $this->statPayload($myStat),
            ],
            'meta' => [
                'limit' => $limit,
            ],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function statPayload(PointBidGamificationStat $stat): array
    {
        $played = (int) $stat->wins + (int) $stat->losses;

        return [
            'score' => (int) $stat->score,
            'wins' => (int) $stat->wins,
            'losses' => (int) $stat->losses,
            'win_rate' => $played === 0 ? 0.0 : round((int) $stat->wins / $played * 100, 1),
            'prediction_wins' => (int) $stat->prediction_wins,
            'prediction_losses' => (int) $stat->prediction_losses,
            'auction_wins' => (int) $stat->auction_wins,
            'auction_losses' => (int) $stat->auction_losses,
            'current_streak' => (int) $stat->current_streak,
            'best_streak' => (int) $stat->best_streak,
            'last_outcome' => $stat->last_outcome,
            'last_played_at' => optional($stat->last_played_at)->toIso8601String(),
        ];
    }
}
