<?php

namespace App\Modules\Games\Services;

use App\Modules\Games\Models\Game;
use App\Modules\Games\Models\GameScore;
use App\Modules\Games\Models\GameSession;
use App\Modules\Memberships\Models\LoyaltyTransaction;
use App\Modules\Memberships\Services\LoyaltyService;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Rewards\Support\EarnProgram;
use App\Modules\Users\Models\User;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Scoreboard and payout.
 *
 * Atutu cannot see inside a game it does not host, so a number arrives here as a
 * claim, not a result. Two things keep that honest: a claim has to point at a real
 * play session that started early enough to have produced the number, and ATT is only
 * credited after a human has read it. A leaderboard built any other way is a queue of
 * the tallest lies of the day.
 */
final class GamesScoring
{
    public function __construct(
        private readonly LoyaltyService $loyalty,
        private readonly NotificationService $notifications,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     */
    public function claim(Game $game, User $member, array $input): GameScore
    {
        if (! $game->acceptsClaims()) {
            throw ValidationException::withMessages([
                'game' => [$game->hasBoard()
                    ? 'This game has no play address, so there is nothing to claim a score on yet.'
                    : 'This page has no scoreboard — it is here to be read, not played.'],
            ]);
        }

        $metric = $game->metricFor($input['metric'] ?? null);

        if ($metric !== (string) $game->score_metric) {
            throw ValidationException::withMessages([
                'metric' => ['This game keeps score of '.$game->score_metric.', not '.$metric.'.'],
            ]);
        }

        $value = round(max(0, min(10_000_000, (float) $input['value'])), 3);

        $this->guardQuota($member);

        $session = $this->evidence($game, $member);

        if ($session === null) {
            throw ValidationException::withMessages([
                'value' => ['Open the game through Atutu first — a score with no play session behind it cannot be checked.'],
            ]);
        }

        // A claim filed the same second the game was opened is a paste, not a play.
        if ($game->minPlaySeconds() > 0 && $session->created_at->gt(now()->subSeconds($game->minPlaySeconds()))) {
            throw ValidationException::withMessages([
                'value' => ['Give it '.ceil($game->minPlaySeconds() / 60).' minutes in the game before you claim a score.'],
            ]);
        }

        $duplicate = GameScore::query()
            ->where('game_id', $game->id)
            ->where('user_id', $member->id)
            ->where('metric', $metric)
            ->where('value', $value)
            ->pending()
            ->latest()
            ->first();

        if ($duplicate !== null) {
            return $duplicate;
        }

        $score = GameScore::query()->create([
            'game_id' => $game->id,
            'user_id' => $member->id,
            'game_session_id' => $session->id,
            'metric' => $metric,
            'value' => $value,
            'display' => $this->nullable($input['display'] ?? null),
            'evidence_url' => $this->nullable($input['evidence_url'] ?? null),
            'note' => $this->nullable($input['note'] ?? null),
            'status' => GameScore::STATUS_PENDING,
        ]);

        return $score;
    }

    /**
     * Verified best-per-player, ranked the way this game says is good.
     *
     * @return list<array<string, mixed>>
     */
    public function leaderboard(Game $game, ?string $metric = null, ?Carbon $at = null, int $limit = 10): array
    {
        if (! $game->hasBoard()) {
            return [];
        }

        $metric = $game->metricFor($metric);
        $higher = (bool) $game->higher_is_better;
        $pick = $higher ? 'MAX' : 'MIN';
        $order = $higher ? 'desc' : 'asc';

        $rows = GameScore::query()
            ->verified()
            ->where('game_id', $game->id)
            ->where('metric', $metric)
            ->groupBy('user_id')
            ->selectRaw("user_id, {$pick}(value) AS best, COUNT(*) AS claims, MAX(created_at) AS scored_at")
            ->orderByRaw("best {$order}")
            ->limit($limit)
            ->with('user:id,name,username')
            ->get();

        $board = [];

        foreach ($rows as $index => $row) {
            $scoredAt = $row->getAttribute('scored_at');

            $board[] = [
                'rank' => $index + 1,
                'user_id' => (int) $row->user_id,
                'name' => $row->user?->displayName() ?? 'Former member',
                'best' => (float) $row->getAttribute('best'),
                'best_text' => $this->figure((float) $row->getAttribute('best'), $game->score_unit),
                'claims' => (int) $row->getAttribute('claims'),
                'scored_at' => $scoredAt === null ? null : Carbon::parse($scoredAt)->toIso8601String(),
            ];
        }

        return $board;
    }

    /**
     * This member's own record on this board, verified only.
     */
    public function bestFor(Game $game, User $member, ?string $metric = null): ?GameScore
    {
        if (! $game->hasBoard()) {
            return null;
        }

        $higher = (bool) $game->higher_is_better;

        return GameScore::query()
            ->verified()
            ->where('game_id', $game->id)
            ->where('user_id', $member->id)
            ->where('metric', $game->metricFor($metric))
            ->when(
                $higher,
                fn ($query) => $query->orderByDesc('value'),
                fn ($query) => $query->orderBy('value'),
            )
            ->first();
    }

    /**
     * @return list<GameScore>
     */
    public function recent(Game $game, User $member, int $limit = 3): array
    {
        return GameScore::query()
            ->where('game_id', $game->id)
            ->where('user_id', $member->id)
            ->latest('id')
            ->limit($limit)
            ->get()
            ->all();
    }

    /**
     * A member's own recent claims, across every game — the shelf shows the ones a
     * human has not read yet so nobody re-files the same number twice.
     *
     * @return list<GameScore>
     */
    public function queueFor(User $member, int $limit = 10): array
    {
        return GameScore::query()
            ->where('user_id', $member->id)
            ->with('game:id,slug,name,score_unit')
            ->latest('id')
            ->limit($limit)
            ->get()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function quota(User $member): array
    {
        $limit = max(0, (int) config('atutu.games.claims_per_day', 5));

        $used = GameScore::query()
            ->where('user_id', $member->id)
            ->where('created_at', '>=', today())
            ->count();

        return [
            'limit' => $limit,
            'used' => $used,
            'left' => max(0, $limit - $used),
        ];
    }

    /**
     * The review desk: oldest first, because a claim a member is still waiting on is
     * the only one that matters; `id` breaks a tie inside the same second.
     */
    public function reviewQueue(string $status = GameScore::STATUS_PENDING, int $perPage = 100): LengthAwarePaginator
    {
        return GameScore::query()
            ->with(['game:id,name,slug,score_unit,score_metric,higher_is_better', 'user:id,name,username', 'session:id,created_at,game_id'])
            ->where('status', $status)
            ->orderBy('created_at')
            ->orderBy('id')
            ->paginate($perPage)
            ->withQueryString();
    }

    /**
     * Accept or refuse a claim. Only a verified one ever moves points.
     */
    public function review(GameScore $score, User $reviewer, bool $approve, ?string $note = null, ?int $points = null): GameScore
    {
        $reward = $approve ? max(0, $points ?? (int) config('atutu.games.reward_points', 10)) : 0;

        $score->update([
            'status' => $approve ? GameScore::STATUS_VERIFIED : GameScore::STATUS_REJECTED,
            'reviewed_by' => $reviewer->id,
            'reviewed_at' => now(),
            'review_note' => $this->nullable($note),
            'reward_points' => $reward,
        ]);

        if ($reward > 0 && EarnProgram::enabled(LoyaltyTransaction::SOURCE_GAMES_SCORE)) {
            $this->loyalty->creditWithSource(
                $score->user ?: User::query()->findOrFail($score->user_id),
                $reward,
                LoyaltyTransaction::REASON_EARNED,
                LoyaltyTransaction::SOURCE_GAMES_SCORE,
                (int) $score->id,
                mb_substr('Verified '.$score->line().' on '.($score->game?->name ?? 'a game'), 0, 255),
            );
        }

        $this->notifications->notify(
            $score->user_id,
            'game.score_reviewed',
            $approve ? 'Your score counted' : 'Your score was not verified',
            $approve
                ? $score->line().' on '.($score->game?->name ?? 'the game').' is on the leaderboard'.($reward > 0 ? " · {$reward} points added" : '').'.'
                : 'A reviewer could not confirm '.$score->line().'. '.($note !== null ? 'Note: '.$note : 'Claim it again with a screenshot next time.'),
            ['game_id' => (int) $score->game_id, 'slug' => $score->game?->slug, 'score_id' => (int) $score->id, 'status' => $score->status],
        );

        return $score->refresh();
    }

    /**
     * @return array<string, int>
     */
    public function overview(): array
    {
        return [
            'pending' => GameScore::query()->pending()->count(),
            'verified' => GameScore::query()->verified()->count(),
            'rejected' => GameScore::query()->where('status', GameScore::STATUS_REJECTED)->count(),
            'players' => (int) GameScore::query()->distinct('user_id')->count('user_id'),
            'paid' => (int) GameScore::query()->sum('reward_points'),
        ];
    }

    private function evidence(Game $game, User $member): ?GameSession
    {
        $window = max(1, (int) config('atutu.games.claim_window_hours', 24));

        return GameSession::query()
            ->where('game_id', $game->id)
            ->where('user_id', $member->id)
            ->where('created_at', '>=', now()->subHours($window))
            ->latest('id')
            ->first();
    }

    private function guardQuota(User $member): void
    {
        $quota = $this->quota($member);

        if ($quota['limit'] > 0 && $quota['used'] >= $quota['limit']) {
            throw ValidationException::withMessages([
                'value' => ["You can file {$quota['limit']} score claims a day. Come back tomorrow."],
            ]);
        }
    }

    private function figure(float $value, ?string $unit): string
    {
        $trimmed = rtrim(rtrim(number_format($value, 3), '0'), '.');

        return $trimmed.($unit !== null && $unit !== '' ? ' '.$unit : '');
    }

    private function nullable(mixed $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}
