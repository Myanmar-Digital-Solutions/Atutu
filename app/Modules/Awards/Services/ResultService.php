<?php

namespace App\Modules\Awards\Services;

use App\Modules\Awards\Events\AwardRevealed;
use App\Modules\Awards\Models\AwardCategory;
use App\Modules\Awards\Models\AwardEdition;
use App\Modules\Awards\Models\AwardJuryScore;
use App\Modules\Awards\Models\AwardNominee;
use App\Modules\Awards\Models\AwardResult;
use App\Modules\Awards\Models\AwardRound;
use App\Modules\Awards\Models\AwardVote;
use App\Modules\Bookings\Models\BookingEvent;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Turns votes into a winner, and a winner into a payout.
 *
 * Sealing and revealing are separate calls on purpose. The arithmetic runs while the
 * vote is closed and the answer is written as `sealed` rows the API will not serve;
 * an operator then reveals one category at a time to match what the presenter is
 * saying on stage. A ceremony whose result leaks from a JSON endpoint is not a
 * ceremony, so nothing here ever publishes a row implicitly.
 */
final class ResultService
{
    public function __construct(
        private readonly VoteTallyService $tally,
        private readonly WalletService $wallets,
        private readonly NotificationService $notifications,
        private readonly ApplicationProcessingService $processing,
    ) {}

    /**
     * Compute and seal the standings for one category.
     *
     * @return Collection<int, AwardResult>
     */
    public function seal(AwardCategory $category, ?AwardRound $round = null, ?User $operator = null): Collection
    {
        $edition = $category->edition;

        if ($edition === null) {
            throw ValidationException::withMessages(['category' => ['This category has no edition.']]);
        }

        $round ??= $category->rounds()->whereIn('kind', [AwardRound::KIND_VOTE, AwardRound::KIND_FINAL])->latest('id')->first();

        $nominees = $category->nominees()->whereIn('status', [AwardNominee::STATUS_SHORTLISTED, AwardNominee::STATUS_WINNER])->get();

        if ($nominees->isEmpty()) {
            throw ValidationException::withMessages(['category' => ['Seal a category with nominees on it.']]);
        }

        $nominees->each(fn (AwardNominee $nominee) => $this->tally->refresh($nominee));

        $jury = $this->juryAverages($category, $round, $nominees);
        $topVotes = max(1, $nominees->max(fn (AwardNominee $nominee) => (int) $nominee->votes_count));
        $weight = $category->juryWeight();

        $scored = $nominees
            ->map(function (AwardNominee $nominee) use ($jury, $topVotes, $weight) {
                $fan = ((int) $nominee->votes_count) / $topVotes * 100;
                $panel = (float) ($jury[(int) $nominee->id] ?? 0);

                return (object) [
                    'nominee' => $nominee,
                    'fan' => round($fan, 2),
                    'jury' => round($panel, 2),
                    'final' => round($fan * (1 - $weight) + $panel * $weight, 2),
                ];
            })
            // Negated ascending sort is a descending sort that can carry a tiebreak:
            // score first, then the raw vote, then id so a re-seal is reproducible.
            ->sortBy(fn (object $row) => [
                -$row->final,
                -(int) $row->nominee->votes_count,
                (int) $row->nominee->id,
            ])
            ->values();

        $results = DB::transaction(function () use ($scored, $category, $edition, $round, $operator): Collection {
            $rows = collect();

            $scored->each(function (object $row, int $index) use ($category, $edition, $round, $operator, $rows): void {
                $rows->push(AwardResult::query()->updateOrCreate(
                    [
                        'award_category_id' => $category->id,
                        'award_nominee_id' => $row->nominee->id,
                    ],
                    [
                        'award_edition_id' => $edition->id,
                        'award_round_id' => $round?->id,
                        'placement' => $index + 1,
                        'votes_total' => (int) $row->nominee->votes_count,
                        'jury_score' => $row->jury,
                        'final_score' => $row->final,
                        'is_winner' => $index === 0,
                        'status' => AwardResult::STATUS_SEALED,
                        'sealed_by' => $operator?->id,
                        'revealed_at' => null,
                        'revealed_by' => null,
                    ],
                ));
            });

            $category->result()->whereNotIn('award_nominee_id', $rows->pluck('award_nominee_id'))->delete();

            if ($round !== null) {
                $round->forceFill(['status' => AwardRound::STATUS_LOCKED, 'results_locked_at' => now()])->save();
            }

            if ($edition->status !== AwardEdition::STATUS_REVEALED) {
                $edition->forceFill(['status' => AwardEdition::STATUS_SEALED])->save();
            }

            return $rows;
        });

        return $results;
    }

    /**
     * Open one sealed envelope.
     */
    public function reveal(AwardResult $result, User $operator): AwardResult
    {
        if ($result->isRevealed()) {
            return $result;
        }

        DB::transaction(function () use ($result, $operator): void {
            $result->forceFill([
                'status' => AwardResult::STATUS_REVEALED,
                'revealed_at' => now(),
                'revealed_by' => $operator->id,
            ])->save();

            if ($result->is_winner) {
                $result->nominee?->forceFill(['status' => AwardNominee::STATUS_WINNER])->save();
            }
        });

        $category = $result->category;
        $edition = $result->edition;

        // The envelope is open, so every filing in this category now has an answer to give
        // its owner — including the ones that did not win. Placed before the broadcast and
        // the notifications so a member polling their entry reads a decided status rather
        // than watching the winner announced on a second screen while their own record
        // still says "approved".
        try {
            $this->processing->announce(
                AwardResult::query()->where('award_category_id', (int) $result->award_category_id)->with('nominee.application')->get(),
                $operator,
            );
        } catch (Throwable $exception) {
            // An entry that never learned its result is a record to repair; a reveal that
            // fails halfway because of it loses the ceremony for the whole room.
            Log::warning('Awards result could not be written back to the filings.', [
                'award_result_id' => (int) $result->id,
                'error' => $exception->getMessage(),
            ]);
        }

        if ($edition !== null && $edition->status !== AwardEdition::STATUS_REVEALED) {
            $edition->forceFill(['status' => AwardEdition::STATUS_REVEALED])->save();
        }

        if ($category !== null && $edition?->booking_event_id !== null) {
            // The winner is written and the night is marked revealed before this line,
            // so a realtime channel that cannot be reached has lost the applause on the
            // second screen, not the result. A presenter must not be told the envelope
            // failed to open because a socket was down.
            try {
                event(new AwardRevealed($result, $category, (int) $edition->booking_event_id));
            } catch (Throwable $exception) {
                Log::warning('Awards reveal broadcast failed.', [
                    'award_result_id' => (int) $result->id,
                    'event_id' => (int) $edition->booking_event_id,
                    'error' => $exception->getMessage(),
                ]);
            }
        }

        // The winner is who the award is about, not whoever typed the name into the form.
        // `user_id` on a ballot line is the member who raised or filed it, so congratulating
        // it told the fan they had won and never mentioned the artist. Older rows carry no
        // subject, so those still fall back rather than going silent.
        $winner = $result->nominee?->subject_user_id ?? $result->nominee?->user_id;

        if ($category !== null && $result->is_winner && $winner !== null) {
            $this->notifications->notify(
                $winner,
                'award.won',
                $category->name,
                $result->nominee->name.' won '.$category->name.'.',
                ['edition_id' => $edition?->id, 'category_id' => $category->id, 'nominee_id' => $result->award_nominee_id],
            );
        }

        return $result->refresh();
    }

    /**
     * Reveal a whole edition, for the archive pass after the night is over.
     */
    public function revealEdition(AwardEdition $edition, User $operator): int
    {
        $count = 0;

        $edition->results()
            ->where('status', AwardResult::STATUS_SEALED)
            ->with(['category', 'nominee'])
            ->orderBy('placement')
            ->each(function (AwardResult $result) use ($operator, &$count): void {
                $this->reveal($result, $operator);
                $count++;
            });

        return $count;
    }

    /**
     * Pay the organizer their share of what the boosted votes took.
     *
     * Mirror of ticket settlement: the money already sits in the award clearing account
     * because a ballot is only recorded once its debit commits, so this only moves
     * already-collected funds and can never create money.
     *
     * @return array{collected: int, organizer: int, platform: int}
     */
    public function settle(AwardEdition $edition, User $operator): array
    {
        if ($edition->settled_at !== null) {
            return [
                'collected' => (int) $edition->boost_revenue,
                'organizer' => 0,
                'platform' => 0,
            ];
        }

        $nomineeIds = AwardNominee::query()
            ->whereIn('award_category_id', $edition->categories()->pluck('award_categories.id'))
            ->pluck('id');

        $collected = $nomineeIds->isEmpty()
            ? 0
            : (int) AwardVote::query()->whereIn('award_nominee_id', $nomineeIds)->sum('amount_paid');

        if ($collected <= 0) {
            $edition->forceFill(['boost_revenue' => 0, 'settled_at' => now()])->save();

            return ['collected' => 0, 'organizer' => 0, 'platform' => 0];
        }

        $event = $edition->booking_event_id === null ? null : BookingEvent::query()->find($edition->booking_event_id);
        $organizer = $event?->organizer_user_id === null ? null : User::query()->find($event->organizer_user_id);
        $share = (int) config('atutu.awards.organizer_share_bps', 7000);
        $payout = $organizer === null ? 0 : (int) floor($collected * $share / 10_000);
        $fee = max(0, $collected - $payout);

        DB::transaction(function () use ($edition, $collected, $payout, $fee, $organizer, $event): void {
            if ($organizer !== null) {
                $this->wallets->recordAwardFee($fee, $edition, 'Platform share of '.$edition->title.' votes');

                if ($payout > 0) {
                    $this->wallets->credit(
                        $organizer,
                        $payout,
                        WalletTransaction::REASON_AWARD_EARNING,
                        $edition,
                        'Boosted-vote payout for '.$edition->title,
                        ['edition_id' => $edition->id, 'event_id' => $event?->id],
                    );
                }

                return;
            }

            $this->wallets->recordAwardRevenue($collected, $edition, 'Boosted-vote revenue '.$edition->title);
        });

        $edition->forceFill(['boost_revenue' => $collected, 'settled_at' => now()])->save();

        if ($event !== null && $organizer !== null) {
            $this->notifications->notify(
                $organizer->id,
                'award.settled',
                'Award voting settled',
                'Boosted-vote revenue for '.$edition->title.' was credited to your wallet.',
                ['edition_id' => $edition->id, 'event_id' => $event->id, 'amount' => $payout],
            );
        }

        return ['collected' => $collected, 'organizer' => $payout, 'platform' => $fee];
    }

    /**
     * @param  Collection<int, AwardNominee>  $nominees
     * @return array<int, float> nominee id => average jury score
     */
    private function juryAverages(AwardCategory $category, ?AwardRound $round, Collection $nominees): array
    {
        if ($category->juryWeight() <= 0 || $round === null) {
            return [];
        }

        return AwardJuryScore::query()
            ->where('award_round_id', $round->id)
            ->whereIn('award_nominee_id', $nominees->pluck('id'))
            ->groupBy('award_nominee_id')
            ->selectRaw('award_nominee_id, AVG(score) as average')
            ->pluck('average', 'award_nominee_id')
            ->map(fn ($average) => (float) $average)
            ->all();
    }
}
