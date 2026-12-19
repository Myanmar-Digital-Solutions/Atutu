<?php

namespace App\Modules\Mate\Support;

use App\Modules\Mate\Events\MateMatched;
use App\Modules\Mate\Models\MateMatch;
use App\Modules\Mate\Models\MateProfile;
use App\Modules\Mate\Models\MateSwipe;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Users\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The soul game: TEXT, LIKE, CONNECT.
 *
 * A card is a stranger with no name and no photo — a handle, an avatar built from cosmetics, a
 * few interests and a voice intro. Two people who both tap like become a match, and a match is
 * the only thing in Mate that turns a handle back into a person.
 *
 * The deck is generated per request rather than dealt from a persistent queue. A queue needs a
 * worker to refill it and goes stale the moment someone hides themselves; an honest query is
 * boring, self-healing, and returns nobody the viewer is blocked by or has already judged.
 */
final class MateSoul
{
    public function __construct(
        private readonly MateAccess $access,
        private readonly MateThreads $threads,
        private readonly NotificationService $notifications,
    ) {}

    /**
     * The next faces, anonymous until they are matched.
     *
     * @return list<array<string, mixed>>
     */
    public function deck(User $viewer, string $deck = 'soul', int $size = 10): array
    {
        $this->access->assertAvailable();
        $deck = in_array($deck, MateSwipe::DECKS, true) ? $deck : 'soul';
        $seen = MateSwipe::decidedUserIds($viewer->id, $deck);
        $hidden = $this->access->terms()['swipes'];

        $peers = MateProfile::query()
            ->with('user:id,name,avatar_url')
            ->where('is_discoverable', true)
            ->where('user_id', '!=', $viewer->id)
            ->when($seen !== [], fn ($query) => $query->whereNotIn('user_id', $seen))
            ->when($this->mineInterestTags($viewer) !== [], function ($query) use ($viewer): void {
                $tags = $this->mineInterestTags($viewer);
                $query->where(function ($inner) use ($tags): void {
                    foreach ($tags as $tag) {
                        $inner->orWhere('interests', 'like', '%'.$tag.'%');
                    }
                });
            })
            ->orderByDesc('last_seen_at')
            ->orderByDesc('likes_received')
            ->limit(max(1, min(30, $size)) * 3)
            ->get()
            ->filter(fn (MateProfile $profile): bool => $this->mayReach($viewer, (int) $profile->user_id))
            ->values();

        $remaining = max(0, $hidden['limit'] - MateSwipe::query()
            ->where('from_user_id', $viewer->id)
            ->where('created_at', '>=', now()->subDay())
            ->count());

        return $peers
            ->take(max(1, min(30, $size)))
            ->map(fn (MateProfile $profile): array => $profile->toStrangerCard(false) + [
                'shared_interests' => $this->shared($viewer, $profile),
                'you_liked' => false,
                'remaining_today' => $remaining,
            ])
            ->values()
            ->all();
    }

    /**
     * One decision. Returns whether it made a match, and the thread if it did.
     *
     * @return array{action: string, matched: bool, match_id: int|null, conversation_id: int|null, peer_handle: string|null}
     */
    public function decide(User $viewer, int $targetId, string $action, string $deck = 'soul'): array
    {
        $this->access->assertAvailable();

        if (! in_array($action, MateSwipe::ACTIONS, true)) {
            throw ValidationException::withMessages(['action' => ['That is not a choice.']]);
        }

        $deck = in_array($deck, MateSwipe::DECKS, true) ? $deck : 'soul';

        if ($action !== 'pass') {
            $terms = $this->access->terms()['swipes'];
            $this->access->reserve($viewer, 'swipe', $terms['limit'], $terms['window'], 'You have used today\'s passes.');
        }

        $target = User::query()->find($targetId);

        if ($target === null || ! $this->mayReach($viewer, $target->id)) {
            throw ValidationException::withMessages(['user' => ['That person is not available.']]);
        }

        $profile = MateProfile::forUser($targetId);

        $result = DB::transaction(function () use ($viewer, $targetId, $action, $deck, $profile): array {
            $already = MateSwipe::query()
                ->where('from_user_id', $viewer->id)
                ->where('to_user_id', $targetId)
                ->where('deck', $deck)
                ->first();

            $swipe = MateSwipe::query()->updateOrCreate(
                ['from_user_id' => $viewer->id, 'to_user_id' => $targetId, 'deck' => $deck],
                ['action' => $action],
            );

            // Only the first yes counts a like. Changing your mind from pass to like still
            // scores, which is honest: the other person's tally grew by one real decision.
            $firstLike = $action !== 'pass'
                && ($already === null || ! in_array($already->action, MateSwipe::LIKES, true));

            if ($firstLike) {
                $profile->increment('likes_received');
            }

            $reciprocal = $firstLike && MateSwipe::hasLiked($targetId, $viewer->id, $deck);
            $match = $reciprocal ? $this->createMatch($viewer, $targetId, $deck) : null;

            return ['matched' => $match !== null, 'row' => $swipe, 'match' => $match];
        });

        $match = $result['match'] ?? null;

        if (! $match instanceof MateMatch) {
            return [
                'action' => $action,
                'matched' => false,
                'match_id' => null,
                'conversation_id' => null,
                'peer_handle' => $profile->handle,
            ];
        }

        $peer = MateProfile::query()->find($targetId, ['user_id', 'handle']);

        return [
            'action' => $action,
            'matched' => true,
            'match_id' => (int) $match->id,
            'conversation_id' => $match->conversation_id === null ? null : (int) $match->conversation_id,
            'peer_handle' => $peer?->handle,
        ];
    }

    /**
     * Everyone who liked me, still anonymous, newest first.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function admirers(User $viewer, int $limit = 20): Collection
    {
        return MateProfile::query()
            ->whereIn('user_id', MateSwipe::query()
                ->where('to_user_id', $viewer->id)
                ->whereIn('action', MateSwipe::LIKES)
                ->orderByDesc('id')
                ->limit(max(1, min(50, $limit)))
                ->pluck('from_user_id'))
            ->with('user:id,name,avatar_url')
            ->get()
            ->map(fn (MateProfile $profile): array => $profile->toStrangerCard(false) + [
                'liked_you' => true,
                'you_liked' => MateSwipe::hasLiked($viewer->id, (int) $profile->user_id, 'soul'),
            ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function matches(User $viewer, int $limit = 50): array
    {
        $peerIds = MateMatch::peerIds($viewer->id);

        return MateProfile::query()
            ->whereIn('user_id', $peerIds)
            ->with('user:id,name,avatar_url')
            ->get()
            ->sortBy([fn (MateProfile $a, MateProfile $b): int => array_search($b->user_id, $peerIds) <=> array_search($a->user_id, $peerIds)])
            ->take(max(1, min(100, $limit)))
            ->map(fn (MateProfile $profile): array => $profile->toStrangerCard(true) + [
                'match_id' => (int) MateMatch::between($viewer->id, (int) $profile->user_id)?->id,
                'conversation_id' => MateMatch::between($viewer->id, (int) $profile->user_id)?->conversation_id,
            ])
            ->values()
            ->all();
    }

    private function createMatch(User $viewer, int $targetId, string $deck): ?MateMatch
    {
        $pair = MateMatch::pairKey($viewer->id, $targetId);
        $existing = MateMatch::query()->where('pair_key', $pair)->first();

        if ($existing !== null) {
            return $existing;
        }

        $match = MateMatch::query()->create([
            'lower_user_id' => min($viewer->id, $targetId),
            'higher_user_id' => max($viewer->id, $targetId),
            'pair_key' => $pair,
            'source' => $deck === 'voice' ? 'voice' : 'soul',
        ]);

        $peer = User::query()->find($targetId);
        $conversation = $peer === null ? null : $this->threads->open(
            $viewer,
            $peer,
            'You matched in Mate. Say something — the handle is all either of you chose to show.',
        );

        if ($conversation !== null) {
            $match->forceFill(['conversation_id' => $conversation->id])->save();
        }

        foreach ([$viewer->id, $targetId] as $id) {
            MateProfile::query()->where('user_id', $id)->increment('matches_count');
        }

        event(new MateMatched($match, $viewer->id));

        try {
            $this->notifications->notify(
                $targetId,
                'mate.matched',
                'You have a new match',
                $viewer->displayName().' matched with you in Mate.',
                ['match_id' => (int) $match->id, 'conversation_id' => $match->conversation_id],
                'mate.matched.'.$match->id,
            );
        } catch (\Throwable $exception) {
            report($exception);
        }

        return $match;
    }

    /**
     * @param  int|User  $target
     */
    private function mayReach(User $viewer, int|User $target): bool
    {
        $user = $target instanceof User ? $target : User::query()->find($target);

        return $user !== null && $this->access->maySee($viewer, $user);
    }

    /**
     * @return list<string>
     */
    private function mineInterestTags(User $viewer): array
    {
        $mine = MateProfile::query()->where('user_id', $viewer->id)->first();
        $tags = array_map('strval', (array) ($mine?->interests ?? []));

        return array_slice(array_values(array_filter($tags)), 0, 4);
    }

    /**
     * @return list<string>
     */
    private function shared(User $viewer, MateProfile $profile): array
    {
        $mine = MateProfile::query()->where('user_id', $viewer->id)->first();
        $theirs = array_map('strtolower', array_map('strval', (array) ($profile->interests ?? [])));

        return array_values(array_intersect(
            array_map('strtolower', array_map('strval', (array) ($mine?->interests ?? []))),
            $theirs,
        ));
    }
}
