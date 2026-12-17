<?php

namespace App\Modules\Awards\Services;

use App\Modules\Awards\Models\AwardNominee;
use App\Modules\Awards\Models\AwardRound;
use App\Modules\Awards\Models\AwardVote;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * One ballot action: spend what the member is owed for free, then buy the rest.
 *
 * Everything a vote touches — the ledger row, the wallet debit that pays for a boost,
 * the counter the ballot renders from — commits together or not at all. That is why
 * there is no refund path here: a failed vote rolls the money back with it, so a member
 * can never be charged for a ballot the show never counted.
 */
final class BallotService
{
    public function __construct(
        private readonly WalletService $wallets,
        private readonly VoteGuard $guard,
        private readonly VoteTallyService $tally,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function cast(AwardNominee $nominee, User $user, int $requested, ?Request $request = null, ?string $idempotencyKey = null): array
    {
        $round = $this->roundFor($nominee);
        $round->loadMissing('edition');
        $eventId = $round->edition?->booking_event_id === null ? null : (int) $round->edition->booking_event_id;

        $check = $this->guard->check($user, $this->guard->ipHash($request), $requested);

        if (! $check['allowed']) {
            throw ValidationException::withMessages(['vote' => [$check['message']]]);
        }

        $multiplier = max(1, (int) $round->weight_multiplier);
        $freeVotes = min($requested, $this->freeRemaining($round, $user, $nominee));
        $boostVotes = $requested - $freeVotes;
        $cost = $boostVotes > 0 ? $this->boostCost($round, $user, $nominee, $boostVotes) : 0;

        $ledger = DB::transaction(function () use ($round, $nominee, $user, $freeVotes, $boostVotes, $cost, $multiplier, $idempotencyKey, $request): array {
            $debit = $cost > 0
                ? $this->wallets->debit(
                    $user,
                    $cost,
                    WalletTransaction::REASON_AWARD_VOTE,
                    $nominee,
                    'Boosted vote for '.$nominee->name,
                    ['nominee_id' => (int) $nominee->id, 'round_id' => (int) $round->id, 'votes' => $boostVotes],
                )
                : null;

            $rows = [];

            if ($freeVotes > 0) {
                $rows[] = $this->record($round, $nominee, $user, AwardVote::SOURCE_FREE, $freeVotes * $multiplier, 0, null, $idempotencyKey, $request);
            }

            if ($boostVotes > 0) {
                $rows[] = $this->record($round, $nominee, $user, AwardVote::SOURCE_BOOST, $boostVotes * $multiplier, $cost, $debit?->id, $idempotencyKey, $request);
            }

            return $rows;
        });

        $weight = array_sum(array_map(fn (AwardVote $row): int => (int) $row->weight, $ledger));
        $total = $this->tally->refresh($nominee);

        if ($eventId !== null) {
            $this->tally->broadcast($nominee, $eventId);
        }

        return [
            'nominee_id' => (int) $nominee->id,
            'round_id' => (int) $round->id,
            'votes_cast' => $weight,
            'free_used' => $freeVotes,
            'boost_used' => $boostVotes,
            'amount_paid' => $cost,
            'currency' => (string) config('atutu.awards.currency', 'ATT'),
            'allowance' => $this->allowanceFor($round, $user, $nominee),
            'nominee_total' => $total,
        ];
    }

    /**
     * What a member still gets for nothing on this nominee, plus what a boost would
     * cost — the ballot has to show both before the vote, not explain them afterwards.
     *
     * @return array<string, mixed>
     */
    public function allowanceFor(AwardRound $round, User $user, AwardNominee $nominee): array
    {
        return [
            'free_total' => $round->freeAllowance(),
            'free_remaining' => $this->freeRemaining($round, $user, $nominee),
            'boost_cast' => $this->boostCastSoFar($round, $user, $nominee),
            'boost_max' => (int) $round->max_boost_per_member,
            'boost_allowed' => $round->pricesBoosts() && (bool) config('atutu.awards.boost.enabled', true),
            'votes_per_att' => (int) $round->votes_per_att,
        ];
    }

    /**
     * What a member has already spent in a round, nominee by nominee, in one query.
     *
     * A ballot screen renders a whole shortlist, so the per-nominee allowance has to
     * come from a single grouped read instead of one sum per card.
     *
     * @return array{free: array<int, int>, boost: array<int, int>} nominee id => votes
     */
    public function usageForRound(AwardRound $round, User $user): array
    {
        $multiplier = max(1, (int) $round->weight_multiplier);
        $today = Carbon::today()->toDateString();

        $rows = AwardVote::query()
            ->where('award_round_id', $round->id)
            ->where('user_id', $user->id)
            // Boost rows carry no vote_day: only the free allowance is day-boxed.
            ->when($round->free_votes_per_day > 0, fn (Builder $query) => $query->where(
                fn (Builder $inner) => $inner
                    ->where('source', '!=', AwardVote::SOURCE_FREE)
                    ->orWhere('vote_day', $today)
            ))
            ->selectRaw('award_nominee_id, source, SUM(weight) as weight')
            ->groupBy('award_nominee_id', 'source')
            ->get();

        $usage = ['free' => [], 'boost' => []];

        foreach ($rows as $row) {
            $key = $row->source === AwardVote::SOURCE_FREE ? 'free' : 'boost';
            $usage[$key][(int) $row->award_nominee_id] = intdiv((int) $row->weight, $multiplier);
        }

        return $usage;
    }

    /**
     * The round a vote lands in: a category's own if it is running one, otherwise the
     * edition-wide round. Either way it has to be open, or there is nothing to vote in.
     */
    public function roundFor(AwardNominee $nominee): AwardRound
    {
        $category = $nominee->category()->with('edition')->first();

        if ($category === null) {
            throw ValidationException::withMessages(['nominee' => ['This nominee has no award category.']]);
        }

        $edition = $category->edition;

        if ($edition === null) {
            throw ValidationException::withMessages(['nominee' => ['This award has no edition.']]);
        }

        if (! $edition->votingOpen()) {
            throw ValidationException::withMessages(['vote' => ['Voting is closed for this award.']]);
        }

        if (! $category->isPublished()) {
            throw ValidationException::withMessages(['vote' => ['This award is not open yet.']]);
        }

        if (! $category->acceptsFanVotes()) {
            throw ValidationException::withMessages(['vote' => ['This award is decided by a jury, not by fan vote.']]);
        }

        if (! $nominee->isVotable()) {
            throw ValidationException::withMessages(['nominee' => ['This nominee is no longer in the running.']]);
        }

        $round = $category->openRound()
            ?? AwardRound::query()
                ->with('edition')
                ->where('award_edition_id', $edition->id)
                ->whereNull('award_category_id')
                ->where('kind', AwardRound::KIND_VOTE)
                ->open()
                ->latest('id')
                ->first();

        if ($round === null || ! $round->isOpen()) {
            throw ValidationException::withMessages(['vote' => ['No voting round is open for this award right now.']]);
        }

        return $round;
    }

    /**
     * Free ballots left today (or left in total, when the round has no daily reset).
     *
     * Stored weight is already scaled by the round multiplier, so the allowance is
     * compared in the same unit rather than mixing votes with weighted votes.
     */
    public function freeRemaining(AwardRound $round, User $user, AwardNominee $nominee): int
    {
        $query = AwardVote::query()
            ->where('award_round_id', $round->id)
            ->where('user_id', $user->id)
            ->where('award_nominee_id', $nominee->id)
            ->where('source', AwardVote::SOURCE_FREE);

        if ($round->free_votes_per_day > 0) {
            $query->whereDate('vote_day', Carbon::today()->toDateString());
        }

        $multiplier = max(1, (int) $round->weight_multiplier);
        $usedVotes = intdiv((int) $query->sum('weight'), $multiplier);

        return max(0, $round->freeAllowance() - $usedVotes);
    }

    public function boostCastSoFar(AwardRound $round, User $user, AwardNominee $nominee): int
    {
        $multiplier = max(1, (int) $round->weight_multiplier);

        return intdiv((int) AwardVote::query()
            ->where('award_round_id', $round->id)
            ->where('user_id', $user->id)
            ->where('award_nominee_id', $nominee->id)
            ->where('source', AwardVote::SOURCE_BOOST)
            ->sum('weight'), $multiplier);
    }

    private function boostCost(AwardRound $round, User $user, AwardNominee $nominee, int $boostVotes): int
    {
        if (! $round->pricesBoosts() || ! (bool) config('atutu.awards.boost.enabled', true)) {
            throw ValidationException::withMessages(['vote' => ['Extra votes cannot be bought for this award.']]);
        }

        $already = $this->boostCastSoFar($round, $user, $nominee);
        $cap = (int) $round->max_boost_per_member;

        if ($cap > 0 && $already + $boostVotes > $cap) {
            throw ValidationException::withMessages([
                'votes' => ['At most '.$cap.' extra votes may be bought for one nominee in this round.'],
            ]);
        }

        $cost = (int) ceil($boostVotes / max(1, (int) $round->votes_per_att));
        $max = (int) config('atutu.awards.boost.max_amount', 100000);

        if ($cost > $max) {
            throw ValidationException::withMessages([
                'votes' => ['A single ballot cannot exceed '.$max.' ATT of boosted votes.'],
            ]);
        }

        return $cost;
    }

    /**
     * The database unique index is the allowance rule, so a violation here is not a
     * bug to surface as a 500 — it is a member who has already used this ballot.
     */
    /**
     * The ballot row's own idempotency key.
     *
     * One request writes two rows — the free slice and the bought slice — and they cannot
     * share a key on a unique column. Appending `:boost` and truncating to 80 looked harmless
     * and was not: a client that sent a key of 80 characters or more had its free row and its
     * boost row collapse onto the same stored value, so replaying either one was refused as a
     * duplicate of the other. A long key therefore keeps a prefix and gains a digest of the
     * full key plus its source, which cannot collide with the other half of the same request.
     */
    private function voteKey(?string $idempotencyKey, string $source): ?string
    {
        if ($idempotencyKey === null || trim($idempotencyKey) === '') {
            return null;
        }

        $key = trim($idempotencyKey).':'.$source;

        return strlen($key) <= 80
            ? $key
            : substr($key, 0, 63).':'.substr(hash('sha256', $key), 0, 16);
    }

    private function record(
        AwardRound $round,
        AwardNominee $nominee,
        User $user,
        string $source,
        int $weight,
        int $amount,
        ?int $walletTransactionId,
        ?string $idempotencyKey,
        ?Request $request,
    ): AwardVote {
        try {
            return AwardVote::query()->create([
                'award_round_id' => $round->id,
                'award_nominee_id' => $nominee->id,
                'user_id' => $user->id,
                'source' => $source,
                'weight' => $weight,
                'amount_paid' => $amount,
                'wallet_transaction_id' => $walletTransactionId,
                'vote_day' => $source === AwardVote::SOURCE_FREE && $round->free_votes_per_day > 0
                    ? Carbon::today()->toDateString()
                    : null,
                'idempotency_key' => $this->voteKey($idempotencyKey, $source),
                'device_label' => $this->guard->deviceLabel($request),
                'ip_hash' => $this->guard->ipHash($request),
            ]);
        } catch (Throwable $exception) {
            if ($this->isDuplicate($exception, 'award_votes_free_allowance_unique', 'award_votes.source')) {
                throw ValidationException::withMessages([
                    'vote' => ['You have already used this ballot for that nominee.'],
                ]);
            }

            if ($this->isDuplicate($exception, 'award_votes_idempotency_unique', 'award_votes.idempotency_key')) {
                throw ValidationException::withMessages([
                    'vote' => ['That ballot was already recorded.'],
                ]);
            }

            throw $exception;
        }
    }

    /**
     * Which ballot rule a unique violation tripped.
     *
     * The two engines report a clash differently: MySQL names the index
     * (`for key 'award_votes.award_votes_idempotency_unique'`) while SQLite names the
     * columns (`award_votes.user_id, award_votes.idempotency_key`). Matching only the index
     * name was not a style choice — it meant a member who replayed a ballot got a tidy 422
     * in production and a raw 500 everywhere the suite runs, so the branch that guards the
     * money stayed untested. Each rule is therefore matched both ways, on markers the other
     * rule cannot produce.
     *
     * @param  list<string>  $markers
     */
    private function isDuplicate(Throwable $exception, string ...$markers): bool
    {
        $message = (string) $exception->getMessage();

        $isClash = str_contains($message, 'SQLSTATE[23000]')
            || str_contains($message, 'UNIQUE constraint failed')
            || str_contains($message, 'Duplicate entry');

        if (! $isClash) {
            return false;
        }

        foreach ($markers as $marker) {
            if (str_contains($message, $marker)) {
                return true;
            }
        }

        return false;
    }
}
