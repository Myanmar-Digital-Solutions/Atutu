<?php

namespace App\Modules\Trade\Services;

use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Trade\Models\TradeContract;
use App\Modules\Trade\Models\TradeOrder;
use App\Modules\Trade\Models\TradeOrganization;
use App\Modules\Trade\Models\TradeTender;
use App\Modules\Trade\Models\TradeTenderBid;
use App\Modules\Users\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Awarding closes a tender. The winning bid is snapshotted into one contract
 * and one purchase order inside a single transaction.
 */
class AwardService
{
    public function __construct(
        private readonly TradeAccessService $access,
        private readonly TradeAuditService $audit,
        private readonly EvaluationService $evaluations,
        private readonly ContractService $contracts,
        private readonly OrderService $orders,
        private readonly NotificationService $notifications,
    ) {}

    /**
     * @return array{tender: TradeTender, contract: TradeContract, order: TradeOrder}
     */
    public function award(User $actor, TradeTender $tender, TradeTenderBid $bid, ?string $overrideReason = null): array
    {
        $organization = TradeOrganization::query()->find($tender->agency_org_id);

        abort_if($organization === null, 422, 'The procuring agency is no longer available.');

        abort_if(
            ! $this->access->canApprove($actor, $organization) && ! $this->access->isAdmin($actor),
            403,
            'Only an agency approver can award a tender.',
        );

        if ((int) $bid->tender_id !== (int) $tender->id) {
            abort(404);
        }

        if (! in_array($tender->status, [TradeTender::STATUS_EVALUATING, TradeTender::STATUS_CLOSED], true)) {
            throw ValidationException::withMessages([
                'tender' => ['Open the tender and finish evaluation before awarding it.'],
            ]);
        }

        if ($tender->awarded_bid_id !== null) {
            throw ValidationException::withMessages([
                'tender' => ['This tender has already been awarded.'],
            ]);
        }

        if ((int) $tender->created_by === (int) $actor->id && ! $this->access->isAdmin($actor)) {
            throw ValidationException::withMessages([
                'approver' => ['The tender creator cannot also sign the award.'],
            ]);
        }

        $ranked = $this->rankedBids($tender);

        if ($ranked->isEmpty()) {
            throw ValidationException::withMessages([
                'bid' => ['There are no compliant bids to award.'],
            ]);
        }

        $winner = $ranked->first();

        if ($winner === null || (int) $winner->id !== (int) $bid->id) {
            if ($overrideReason === null || trim($overrideReason) === '') {
                throw ValidationException::withMessages([
                    'bid' => ['Award the highest ranked bid, or record an override reason.'],
                ]);
            }
        }

        return DB::transaction(function () use ($actor, $tender, $bid, $overrideReason, $winner): array {
            $tender = TradeTender::query()->whereKey($tender->getKey())->lockForUpdate()->firstOrFail();
            $bid = TradeTenderBid::query()->whereKey($bid->getKey())->lockForUpdate()->firstOrFail();

            if ($tender->awarded_bid_id !== null) {
                throw ValidationException::withMessages([
                    'tender' => ['Another award was recorded for this tender.'],
                ]);
            }

            if (! in_array($bid->status, [TradeTenderBid::STATUS_SUBMITTED, TradeTenderBid::STATUS_SHORTLISTED], true)) {
                throw ValidationException::withMessages([
                    'bid' => ['This bid cannot be awarded in its current state.'],
                ]);
            }

            $from = $tender->status;
            $winnerId = (int) ($winner?->id ?? $bid->id);

            $contract = $this->contracts->createForTender($actor, $tender, $bid);
            $order = $this->orders->createFromTender($actor, $tender, $bid, $contract);

            $tender->forceFill([
                'status' => TradeTender::STATUS_AWARDED,
                'awarded_bid_id' => $bid->id,
                'awarded_at' => now(),
                'awarded_by' => $actor->id,
            ])->save();

            $bid->forceFill(['status' => TradeTenderBid::STATUS_WON])->save();

            $tender->bids()
                ->whereKeyNot($bid->id)
                ->whereIn('status', [TradeTenderBid::STATUS_SUBMITTED, TradeTenderBid::STATUS_SHORTLISTED])
                ->update(['status' => TradeTenderBid::STATUS_LOST, 'updated_at' => now()]);

            $this->audit->record($tender, 'tender.awarded', $actor, (int) $tender->agency_org_id, $from, $tender->status, $overrideReason, [
                'bid_id' => $bid->id,
                'top_bid_id' => $winnerId,
                'contract_id' => $contract->id,
                'order_id' => $order->id,
                'override' => $overrideReason !== null,
            ]);

            $this->notifications->notifyMany(
                $this->access->activeUserIds((int) $bid->supplier_org_id),
                'trade.tender_awarded',
                'Tender awarded',
                'Your organization won tender '.$tender->number.' — '.$tender->title.'.',
                ['trade_tender_id' => $tender->id, 'trade_tender_bid_id' => $bid->id, 'trade_order_id' => $order->id],
            );

            return [
                'tender' => $tender->refresh(),
                'contract' => $contract->refresh(),
                'order' => $order->refresh()->load(['items', 'contract']),
            ];
        });
    }

    public function fail(User $actor, TradeTender $tender, string $reason): TradeTender
    {
        $organization = TradeOrganization::query()->find($tender->agency_org_id);

        abort_if($organization === null, 422, 'The procuring agency is no longer available.');

        abort_if(
            ! $this->access->canApprove($actor, $organization) && ! $this->access->isAdmin($actor),
            403,
            'Only an agency approver can fail a tender.',
        );

        if (in_array($tender->status, [TradeTender::STATUS_AWARDED, TradeTender::STATUS_CANCELLED, TradeTender::STATUS_FAILED], true)) {
            throw ValidationException::withMessages([
                'tender' => ['This tender is already finalised.'],
            ]);
        }

        $reason = trim($reason);

        if ($reason === '') {
            throw ValidationException::withMessages([
                'reason' => ['Record why the tender failed.'],
            ]);
        }

        $from = $tender->status;

        $tender = DB::transaction(function () use ($actor, $tender, $reason, $from): TradeTender {
            $tender->forceFill([
                'status' => TradeTender::STATUS_FAILED,
                'closed_at' => $tender->closed_at ?? now(),
            ])->save();

            $tender->bids()
                ->whereIn('status', [TradeTenderBid::STATUS_SUBMITTED, TradeTenderBid::STATUS_SHORTLISTED])
                ->update(['status' => TradeTenderBid::STATUS_LOST, 'updated_at' => now()]);

            $this->audit->record($tender, 'tender.failed', $actor, (int) $tender->agency_org_id, $from, $tender->status, $reason);

            return $tender;
        });

        return $tender->refresh();
    }

    /**
     * @return Collection<int, TradeTenderBid>
     */
    public function rankedBids(TradeTender $tender): Collection
    {
        $this->evaluations->recalculate($tender);

        $bids = $tender->bids()
            ->whereIn('status', [TradeTenderBid::STATUS_SUBMITTED, TradeTenderBid::STATUS_SHORTLISTED])
            ->get();

        if ($tender->evaluation_method === TradeTender::EVALUATION_LOWEST_PRICE) {
            return $bids->sortBy(fn (TradeTenderBid $bid) => (int) $bid->total_amount)->values();
        }

        $scored = $bids->filter(fn (TradeTenderBid $bid) => $bid->total_score !== null);

        if ($scored->isEmpty()) {
            throw ValidationException::withMessages([
                'bid' => ['No committee scores have been submitted yet.'],
            ]);
        }

        return $scored->sortByDesc(fn (TradeTenderBid $bid) => (float) $bid->total_score)->values();
    }
}
