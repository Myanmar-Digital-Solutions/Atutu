<?php

namespace App\Modules\Trade\Services;

use App\Modules\Trade\Models\TradeTender;
use App\Modules\Trade\Models\TradeTenderBid;
use App\Modules\Trade\Models\TradeTenderEvaluation;
use App\Modules\Users\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Committee scoring. Each member scores once per bid; totals are recomputed
 * from the tender criteria so a client can never submit a final score.
 */
class EvaluationService
{
    public function __construct(
        private readonly TradeAccessService $access,
        private readonly TradeAuditService $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function submit(User $actor, TradeTender $tender, TradeTenderBid $bid, array $attributes): TradeTenderEvaluation
    {
        if ((int) $bid->tender_id !== (int) $tender->id) {
            abort(404);
        }

        if (! $this->access->canEvaluateBid($actor, $tender)) {
            abort(403, 'Only committee members can evaluate tender bids.');
        }

        if ($tender->status !== TradeTender::STATUS_EVALUATING) {
            throw ValidationException::withMessages([
                'tender' => ['Bids can only be evaluated after the tender has been opened.'],
            ]);
        }

        if ($tender->evaluation_deadline_at !== null && $tender->evaluation_deadline_at->isPast()) {
            $grace = max(0, (int) config('atutu.trades.tenders.evaluation_grace_hours', 0));

            if ($tender->evaluation_deadline_at->copy()->addHours($grace)->isPast()) {
                throw ValidationException::withMessages([
                    'tender' => ['The evaluation window for this tender has closed.'],
                ]);
            }
        }

        if (! in_array($bid->status, [TradeTenderBid::STATUS_SUBMITTED, TradeTenderBid::STATUS_SHORTLISTED], true)) {
            throw ValidationException::withMessages([
                'bid' => ['This bid is not available for evaluation.'],
            ]);
        }

        $existing = $tender->evaluations()
            ->where('bid_id', $bid->id)
            ->where('committee_user_id', $actor->id)
            ->first();

        if ($existing !== null && $existing->submitted_at !== null) {
            throw ValidationException::withMessages([
                'bid' => ['You have already submitted an evaluation for this bid.'],
            ]);
        }

        $conflict = (bool) ($attributes['conflict_declared'] ?? false);
        $technical = $this->score($attributes['technical_score'] ?? null, 'technical_score');
        $financial = $this->score($attributes['financial_score'] ?? null, 'financial_score');

        if ($tender->evaluation_method === TradeTender::EVALUATION_WEIGHTED) {
            $criteria = (array) ($tender->evaluation_criteria ?? []);

            if ($technical === null) {
                throw ValidationException::withMessages([
                    'technical_score' => ['Enter a technical score for this bid.'],
                ]);
            }

            if ((int) ($criteria['price'] ?? 0) > 0 && $financial === null) {
                throw ValidationException::withMessages([
                    'financial_score' => ['Enter a price score for this bid.'],
                ]);
            }
        } elseif ($technical === null) {
            throw ValidationException::withMessages([
                'technical_score' => ['Enter a technical score for this bid.'],
            ]);
        }

        $evaluation = DB::transaction(function () use ($actor, $tender, $bid, $attributes, $existing, $conflict, $technical, $financial): TradeTenderEvaluation {
            $evaluation = $existing
                ?? $tender->evaluations()->make([
                    'bid_id' => $bid->id,
                    'committee_user_id' => $actor->id,
                ]);

            $evaluation->forceFill([
                'technical_score' => $conflict ? 0 : (float) $technical,
                'financial_score' => $conflict ? null : $financial,
                'comments' => $attributes['comments'] ?? null,
                'conflict_declared' => $conflict,
                'submitted_at' => now(),
            ]);

            if (! $evaluation->exists) {
                $evaluation->tender_id = $tender->id;
            }

            $evaluation->save();

            $this->recalculate($tender);

            $this->audit->record($tender, 'tender.evaluation_submitted', $actor, (int) $tender->agency_org_id, null, $tender->status, null, [
                'bid_id' => $bid->id,
                'evaluation_id' => $evaluation->id,
                'conflict_declared' => $conflict,
            ]);

            return $evaluation;
        });

        return $evaluation->refresh();
    }

    public function disqualify(User $actor, TradeTender $tender, TradeTenderBid $bid, string $reason): TradeTenderBid
    {
        $this->assertCommitteeAction($actor, $tender);

        if ((int) $bid->tender_id !== (int) $tender->id) {
            abort(404);
        }

        if (in_array($bid->status, [TradeTenderBid::STATUS_WON, TradeTenderBid::STATUS_LOST], true)) {
            throw ValidationException::withMessages([
                'bid' => ['The evaluation for this bid is already final.'],
            ]);
        }

        $reason = trim($reason);

        if ($reason === '') {
            throw ValidationException::withMessages([
                'reason' => ['Record why the bid is disqualified.'],
            ]);
        }

        $from = $bid->status;
        $bid->forceFill(['status' => TradeTenderBid::STATUS_DISQUALIFIED])->save();

        $this->audit->record($bid, 'tender.bid_disqualified', $actor, (int) $tender->agency_org_id, $from, $bid->status, $reason, [
            'tender_id' => $tender->id,
        ]);

        return $bid->refresh();
    }

    public function shortlist(User $actor, TradeTender $tender, TradeTenderBid $bid): TradeTenderBid
    {
        $this->assertCommitteeAction($actor, $tender);

        if ($bid->status !== TradeTenderBid::STATUS_SUBMITTED) {
            throw ValidationException::withMessages([
                'bid' => ['Only a submitted bid can be shortlisted.'],
            ]);
        }

        $from = $bid->status;
        $bid->forceFill(['status' => TradeTenderBid::STATUS_SHORTLISTED])->save();

        $this->audit->record($bid, 'tender.bid_shortlisted', $actor, (int) $tender->agency_org_id, $from, $bid->status, null, [
            'tender_id' => $tender->id,
        ]);

        return $bid->refresh();
    }

    /**
     * Recompute each bid's technical, financial and total score from the
     * committee evaluations. Weighted price scores are min-max normalised
     * against the lowest priced compliant bid.
     *
     * @return Collection<int, TradeTenderBid>
     */
    public function recalculate(TradeTender $tender): Collection
    {
        $bids = $tender->bids()
            ->whereIn('status', [
                TradeTenderBid::STATUS_SUBMITTED,
                TradeTenderBid::STATUS_SHORTLISTED,
                TradeTenderBid::STATUS_WON,
                TradeTenderBid::STATUS_LOST,
            ])
            ->get();

        $criteria = (array) ($tender->evaluation_criteria ?? []);
        $technicalWeight = (int) ($criteria['technical'] ?? 0);
        $priceWeight = (int) ($criteria['price'] ?? 0);

        $floor = $bids->min('total_amount');

        foreach ($bids as $bid) {
            $evaluations = $tender->evaluations()
                ->where('bid_id', $bid->id)
                ->where('conflict_declared', false)
                ->whereNotNull('submitted_at')
                ->get();

            $technical = $evaluations->isEmpty()
                ? null
                : round((float) $evaluations->avg('technical_score'), 2);

            $financial = $evaluations
                ->whereNotNull('financial_score')
                ->avg('financial_score');
            $financial = $financial === null ? null : round((float) $financial, 2);

            if ($tender->evaluation_method === TradeTender::EVALUATION_LOWEST_PRICE) {
                $total = $floor !== null && (int) $bid->total_amount > 0
                    ? round(min(100, ((float) $floor / (float) $bid->total_amount) * 100), 2)
                    : null;
            } else {
                $financial = $this->normalizedPriceScore($bid, $floor, $financial);
                $total = $technical === null || $financial === null
                    ? null
                    : round(($technical * $technicalWeight + $financial * $priceWeight) / 100, 2);
            }

            $bid->forceFill([
                'technical_score' => $technical,
                'financial_score' => $financial,
                'total_score' => $total,
            ])->save();
        }

        return $bids;
    }

    private function normalizedPriceScore(TradeTenderBid $bid, ?int $floor, ?float $declared): ?float
    {
        if ($declared !== null) {
            return $declared;
        }

        if ($floor === null || (int) $bid->total_amount < 1) {
            return null;
        }

        return round(min(100, ((float) $floor / (float) $bid->total_amount) * 100), 2);
    }

    private function score(mixed $value, string $field): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }

        $score = (float) $value;

        if ($score < 0 || $score > 100) {
            throw ValidationException::withMessages([
                $field => ['Scores must be between 0 and 100.'],
            ]);
        }

        return round($score, 2);
    }

    private function assertCommitteeAction(User $actor, TradeTender $tender): void
    {
        abort_if(
            ! $this->access->canEvaluateBid($actor, $tender) && ! $this->access->isAdmin($actor),
            403,
            'Only committee members can manage tender evaluations.',
        );

        if (! in_array($tender->status, [TradeTender::STATUS_EVALUATING, TradeTender::STATUS_CLOSED], true)) {
            throw ValidationException::withMessages([
                'tender' => ['The tender is not in evaluation.'],
            ]);
        }
    }
}
