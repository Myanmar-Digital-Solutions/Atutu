<?php

namespace App\Modules\PointBid\Services;

use App\Modules\PointBid\Models\PointBidAuction;
use App\Modules\PointBid\Models\PointBidGamificationEvent;
use App\Modules\PointBid\Models\PointBidGamificationStat;
use App\Modules\PointBid\Models\PointBidPrediction;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class GamificationService
{
    public function recordPrediction(User $user, PointBidPrediction $prediction, bool $won): PointBidGamificationStat
    {
        return $this->record(
            $user,
            PointBidGamificationEvent::GAME_PREDICTION,
            $won ? PointBidGamificationEvent::OUTCOME_WIN : PointBidGamificationEvent::OUTCOME_LOSS,
            $prediction,
            ['marketplace_listing_id' => $prediction->marketplace_listing_id],
        );
    }

    public function recordAuction(User $user, PointBidAuction $auction, bool $won): PointBidGamificationStat
    {
        return $this->record(
            $user,
            PointBidGamificationEvent::GAME_AUCTION,
            $won ? PointBidGamificationEvent::OUTCOME_WIN : PointBidGamificationEvent::OUTCOME_LOSS,
            $auction,
            ['marketplace_listing_id' => $auction->marketplace_listing_id],
        );
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    public function record(
        User $user,
        string $gameType,
        string $outcome,
        Model $subject,
        array $metadata = [],
    ): PointBidGamificationStat {
        $sourceKey = sprintf(
            '%s:%d:user:%d',
            $subject->getMorphClass(),
            (int) $subject->getKey(),
            (int) $user->id,
        );

        return DB::transaction(function () use ($user, $gameType, $outcome, $subject, $metadata, $sourceKey): PointBidGamificationStat {
            $existing = PointBidGamificationEvent::query()
                ->where('source_key', $sourceKey)
                ->first();

            $stat = PointBidGamificationStat::query()
                ->lockForUpdate()
                ->firstOrCreate(
                    ['user_id' => $user->id],
                    [
                        'score' => 0,
                        'wins' => 0,
                        'losses' => 0,
                        'prediction_wins' => 0,
                        'prediction_losses' => 0,
                        'auction_wins' => 0,
                        'auction_losses' => 0,
                        'current_streak' => 0,
                        'best_streak' => 0,
                    ],
                );

            if ($existing !== null) {
                return $stat;
            }

            $won = $outcome === PointBidGamificationEvent::OUTCOME_WIN;
            $config = (array) config('atutu.pointbid.gamification', []);

            $basePoints = $won
                ? (int) ($gameType === PointBidGamificationEvent::GAME_AUCTION
                    ? ($config['auction_win_points'] ?? 100)
                    : ($config['prediction_win_points'] ?? 50))
                : (int) ($gameType === PointBidGamificationEvent::GAME_AUCTION
                    ? ($config['auction_loss_points'] ?? 5)
                    : ($config['prediction_loss_points'] ?? 5));

            $streak = $won ? (int) $stat->current_streak + 1 : 0;
            $bonusPerWin = max(0, (int) ($config['streak_bonus_points'] ?? 10));
            $maxBonus = max(0, (int) ($config['max_streak_bonus'] ?? 50));
            $bonus = $won ? min(max(0, $streak - 1) * $bonusPerWin, $maxBonus) : 0;

            $points = max(0, $basePoints + $bonus);

            PointBidGamificationEvent::query()->create([
                'user_id' => $user->id,
                'game_type' => $gameType,
                'outcome' => $outcome,
                'subject_type' => $subject->getMorphClass(),
                'subject_id' => (int) $subject->getKey(),
                'points' => $points,
                'streak' => $streak,
                'source_key' => $sourceKey,
                'metadata' => $metadata === [] ? null : $metadata,
                'created_at' => now(),
            ]);

            $stat->forceFill([
                'score' => (int) $stat->score + $points,
                'wins' => (int) $stat->wins + ($won ? 1 : 0),
                'losses' => (int) $stat->losses + ($won ? 0 : 1),
                'prediction_wins' => (int) $stat->prediction_wins
                    + ($won && $gameType === PointBidGamificationEvent::GAME_PREDICTION ? 1 : 0),
                'prediction_losses' => (int) $stat->prediction_losses
                    + (! $won && $gameType === PointBidGamificationEvent::GAME_PREDICTION ? 1 : 0),
                'auction_wins' => (int) $stat->auction_wins
                    + ($won && $gameType === PointBidGamificationEvent::GAME_AUCTION ? 1 : 0),
                'auction_losses' => (int) $stat->auction_losses
                    + (! $won && $gameType === PointBidGamificationEvent::GAME_AUCTION ? 1 : 0),
                'current_streak' => $streak,
                'best_streak' => max((int) $stat->best_streak, $streak),
                'last_outcome' => $outcome,
                'last_played_at' => now(),
            ])->save();

            return $stat->refresh();
        });
    }

    public function statsFor(User $user): PointBidGamificationStat
    {
        return PointBidGamificationStat::query()->firstOrCreate(
            ['user_id' => $user->id],
            [
                'score' => 0,
                'wins' => 0,
                'losses' => 0,
                'prediction_wins' => 0,
                'prediction_losses' => 0,
                'auction_wins' => 0,
                'auction_losses' => 0,
                'current_streak' => 0,
                'best_streak' => 0,
            ],
        );
    }

    public function rankFor(PointBidGamificationStat $stat): int
    {
        return PointBidGamificationStat::query()
            ->where(function ($query) use ($stat): void {
                $query->where('score', '>', $stat->score)
                    ->orWhere(function ($query) use ($stat): void {
                        $query->where('score', $stat->score)->where('wins', '>', $stat->wins);
                    })
                    ->orWhere(function ($query) use ($stat): void {
                        $query->where('score', $stat->score)
                            ->where('wins', $stat->wins)
                            ->where('id', '<', $stat->id);
                    });
            })
            ->count() + 1;
    }

    /**
     * @return Collection<int, PointBidGamificationStat>
     */
    public function leaderboard(int $limit): Collection
    {
        return PointBidGamificationStat::query()
            ->with('user')
            ->where(function ($query): void {
                $query->where('wins', '>', 0)->orWhere('losses', '>', 0);
            })
            ->orderByDesc('score')
            ->orderByDesc('wins')
            ->orderBy('id')
            ->limit(max(1, $limit))
            ->get();
    }

    /**
     * @return Collection<int, PointBidGamificationEvent>
     */
    public function recentEvents(User $user, int $limit = 20): Collection
    {
        return PointBidGamificationEvent::query()
            ->where('user_id', $user->id)
            ->latest('id')
            ->limit(max(1, $limit))
            ->get();
    }
}
