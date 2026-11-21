<?php

namespace App\Modules\Shorts\Services;

use App\Modules\Shorts\Models\Short;
use App\Modules\Shorts\Models\ShortFollow;
use App\Modules\Shorts\Models\ShortViewEvent;
use App\Modules\Users\Models\User;
use Illuminate\Http\Request;

/**
 * The view ledger behind `views_count`.
 *
 * A swipe feed can fire a hundred watch pings a minute from one phone, so a count
 * taken straight from those pings would be worthless to a creator negotiating a post.
 * One member counts once per window; the `completed` flag is what the trending rail
 * actually cares about.
 */
final class ShortViews
{
    public function __construct(private readonly ShortBonuses $bonuses) {}

    /**
     * @return array{counted: bool, views_count: int}
     */
    public function record(Short $short, ?User $viewer, Request $request, bool $completed): array
    {
        $window = max(1, (int) config('atutu.shorts.view_window_minutes', 30));
        $since = now()->subMinutes($window);
        $ipHash = $this->ipHash($request);

        $existing = ShortViewEvent::query()
            ->where('short_id', $short->id)
            ->where('created_at', '>=', $since)
            ->when($viewer !== null, fn ($query) => $query->where('user_id', $viewer->id))
            ->when($viewer === null, fn ($query) => $query->where('ip_hash', $ipHash))
            ->first();

        if ($existing !== null) {
            // A viewer who came back and finished the clip is worth recording even
            // though the head count stays the same.
            if ($completed && ! $existing->completed) {
                $existing->forceFill(['completed' => true])->save();
            }

            return ['counted' => false, 'views_count' => (int) $short->views_count];
        }

        $event = ShortViewEvent::query()->create([
            'short_id' => $short->id,
            'user_id' => $viewer?->id,
            'ip_hash' => $ipHash,
            'completed' => $completed,
        ]);

        $short->increment('views_count');

        // The one place attention becomes money: a named viewer who finished the clip.
        $this->bonuses->accrue($short, $event, $viewer);

        return ['counted' => true, 'views_count' => (int) $short->views_count];
    }

    /**
     * @return array{clips: int, views: int, likes: int, comments: int, shares: int, followers: int, following: int}
     */
    public function creatorStats(User $creator): array
    {
        $counts = Short::query()
            ->fromCreator($creator)
            ->whereNull('hidden_at')
            ->selectRaw('COUNT(*) as clips')
            ->selectRaw('COALESCE(SUM(views_count), 0) as views')
            ->selectRaw('COALESCE(SUM(likes_count), 0) as likes')
            ->selectRaw('COALESCE(SUM(comments_count), 0) as comments')
            ->selectRaw('COALESCE(SUM(shares_count), 0) as shares')
            ->first();

        return [
            'clips' => (int) ($counts->clips ?? 0),
            'views' => (int) ($counts->views ?? 0),
            'likes' => (int) ($counts->likes ?? 0),
            'comments' => (int) ($counts->comments ?? 0),
            'shares' => (int) ($counts->shares ?? 0),
            'followers' => ShortFollow::query()->where('followed_id', $creator->id)->count(),
            'following' => ShortFollow::query()->where('follower_id', $creator->id)->count(),
        ];
    }

    private function ipHash(Request $request): ?string
    {
        $ip = $request->ip();

        return $ip === null ? null : hash('sha256', $ip.'|'.(string) config('app.key'));
    }
}
