<?php

namespace App\Modules\Trade\Services;

use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Trade\Models\TradeDispute;
use App\Modules\Trade\Models\TradeDisputeEvidence;
use App\Modules\Trade\Models\TradeEscrowHold;
use App\Modules\Trade\Models\TradeOrder;
use App\Modules\Users\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Trade disputes freeze escrow until an admin resolves them. Resolutions then
 * call EscrowService, so refunds and releases still post wallet-ledger entries.
 */
class DisputeService
{
    public function __construct(
        private readonly TradeAccessService $access,
        private readonly TradeAuditService $audit,
        private readonly EscrowService $escrow,
        private readonly NotificationService $notifications,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function open(User $actor, TradeOrder $order, array $attributes): TradeDispute
    {
        $isBuyer = $this->isBuyerMember($actor, $order);
        $isSeller = $this->isSellerMember($actor, $order);

        abort_if(! $isBuyer && ! $isSeller && ! $this->access->isAdmin($actor), 403, 'Only the buyer or seller can open a dispute.');

        $reason = (string) ($attributes['reason_code'] ?? TradeDispute::REASON_OTHER);

        if (! in_array($reason, TradeDispute::REASONS, true)) {
            throw ValidationException::withMessages([
                'reason_code' => ['Choose a valid dispute reason.'],
            ]);
        }

        if (! in_array($order->status, [
            TradeOrder::STATUS_FUNDED,
            TradeOrder::STATUS_PROCESSING,
            TradeOrder::STATUS_READY_TO_SHIP,
            TradeOrder::STATUS_SHIPPED,
            TradeOrder::STATUS_DELIVERED,
            TradeOrder::STATUS_ACCEPTED,
        ], true)) {
            throw ValidationException::withMessages([
                'order' => ['A dispute can only be opened on an active funded order.'],
            ]);
        }

        return DB::transaction(function () use ($actor, $order, $attributes, $reason, $isBuyer): TradeDispute {
            $order = TradeOrder::query()->whereKey($order->getKey())->lockForUpdate()->firstOrFail();
            $hold = TradeEscrowHold::query()->where('order_id', $order->id)->lockForUpdate()->first();

            if ($hold === null || ! in_array($hold->status, [
                TradeEscrowHold::STATUS_FUNDED,
                TradeEscrowHold::STATUS_PARTIALLY_RELEASED,
            ], true)) {
                throw ValidationException::withMessages([
                    'escrow' => ['This order has no active escrow to dispute.'],
                ]);
            }

            $claimed = array_key_exists('claimed_amount', $attributes) && $attributes['claimed_amount'] !== null
                ? (int) $attributes['claimed_amount']
                : null;

            if ($claimed !== null && ($claimed < 1 || $claimed > $hold->remaining())) {
                throw ValidationException::withMessages([
                    'claimed_amount' => ['The claimed amount must not exceed the escrow balance.'],
                ]);
            }

            try {
                $dispute = TradeDispute::query()->create([
                    'order_id' => $order->id,
                    'opened_by_user_id' => $actor->id,
                    'opened_by_org_id' => $isBuyer ? $order->buyer_org_id : $order->seller_org_id,
                    'against_org_id' => $isBuyer ? $order->seller_org_id : $order->buyer_org_id,
                    'reason_code' => $reason,
                    'description' => $attributes['description'] ?? null,
                    'claimed_amount' => $claimed,
                    'status' => TradeDispute::STATUS_OPEN,
                    'sla_due_at' => now()->addHours(max(1, (int) config('atutu.trades.orders.dispute_sla_hours', 72))),
                ]);

                $this->markOpen($dispute, $order);
            } catch (UniqueConstraintViolationException) {
                throw ValidationException::withMessages([
                    'order' => ['This order already has an open dispute.'],
                ]);
            }

            $this->escrow->freeze($order, 'Dispute opened: '.$reason, $actor);

            $dispute->forceFill(['escrow_frozen_at' => now()])->save();

            $this->audit->record($dispute, 'dispute.opened', $actor, $dispute->opened_by_org_id === null ? null : (int) $dispute->opened_by_org_id, null, $dispute->status, null, [
                'order_id' => $order->id,
                'reason_code' => $reason,
                'claimed_amount' => $claimed,
            ]);

            $this->notifications->notifyMany(
                $this->counterpartyUserIds($order, $isBuyer),
                'trade.dispute_opened',
                'Dispute opened',
                'A dispute was opened on order '.$order->number.'.',
                ['trade_order_id' => $order->id, 'trade_dispute_id' => $dispute->id],
            );

            return $dispute->refresh()->load('evidence');
        });
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function addEvidence(User $actor, TradeDispute $dispute, array $attributes): TradeDisputeEvidence
    {
        $dispute->loadMissing('order');
        $order = $dispute->order;

        $isParticipant = $this->isBuyerMember($actor, $order)
            || $this->isSellerMember($actor, $order)
            || $this->access->isAdmin($actor);

        abort_if(! $isParticipant, 403, 'Only the parties can add dispute evidence.');

        if (! $dispute->isOpen()) {
            throw ValidationException::withMessages([
                'dispute' => ['Evidence can only be added to an open dispute.'],
            ]);
        }

        $type = (string) ($attributes['type'] ?? 'text');

        if (! in_array($type, TradeDisputeEvidence::TYPES, true)) {
            throw ValidationException::withMessages([
                'type' => ['Choose a valid evidence type.'],
            ]);
        }

        $body = isset($attributes['body']) ? trim((string) $attributes['body']) : null;
        $filePath = $attributes['file_path'] ?? null;

        if (($body === null || $body === '') && $filePath === null) {
            throw ValidationException::withMessages([
                'body' => ['Add a description or attach a file.'],
            ]);
        }

        $evidence = $dispute->evidence()->create([
            'uploaded_by' => $actor->id,
            'type' => $type,
            'body' => $body === '' ? null : $body,
            'file_path' => $filePath,
        ]);

        $this->audit->record($dispute, 'dispute.evidence_added', $actor, $dispute->opened_by_org_id === null ? null : (int) $dispute->opened_by_org_id, null, $dispute->status, null, [
            'evidence_id' => $evidence->id,
            'type' => $type,
        ]);

        $isBuyer = $this->isBuyerMember($actor, $order);

        $this->notifications->notifyMany(
            $this->counterpartyUserIds($order, $isBuyer),
            'trade.dispute_evidence',
            'Dispute evidence added',
            'New evidence was added to the dispute on order '.$order->number.'.',
            ['trade_order_id' => $order->id, 'trade_dispute_id' => $dispute->id],
        );

        return $evidence;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function resolve(User $actor, TradeDispute $dispute, array $attributes): TradeDispute
    {
        abort_if(! $this->access->isAdmin($actor), 403, 'Only an admin can resolve a dispute.');

        $resolution = (string) ($attributes['resolution'] ?? '');

        if (! in_array($resolution, TradeDispute::RESOLUTIONS, true)) {
            throw ValidationException::withMessages([
                'resolution' => ['Choose refund, release or split.'],
            ]);
        }

        $note = isset($attributes['resolution_note']) ? (string) $attributes['resolution_note'] : null;

        return DB::transaction(function () use ($actor, $dispute, $resolution, $attributes, $note): TradeDispute {
            $dispute = TradeDispute::query()->whereKey($dispute->getKey())->lockForUpdate()->firstOrFail();
            $order = TradeOrder::query()->whereKey($dispute->order_id)->lockForUpdate()->firstOrFail();

            if (! $dispute->isOpen()) {
                throw ValidationException::withMessages([
                    'dispute' => ['This dispute is already closed.'],
                ]);
            }

            $hold = TradeEscrowHold::query()->where('order_id', $order->id)->lockForUpdate()->firstOrFail();
            $remaining = $hold->remaining();

            if ($remaining <= 0) {
                throw ValidationException::withMessages([
                    'escrow' => ['There is no escrow balance left to settle.'],
                ]);
            }

            $status = match ($resolution) {
                'refund' => TradeDispute::STATUS_RESOLVED_REFUND,
                'release' => TradeDispute::STATUS_RESOLVED_RELEASE,
                default => TradeDispute::STATUS_RESOLVED_SPLIT,
            };

            if ($resolution === 'refund') {
                $this->escrow->refund($actor, $order, null, true, $note ?? 'Dispute resolved: refund');
            } elseif ($resolution === 'release') {
                $this->escrow->release($actor, $order, null, null, true);
            } else {
                $refundAmount = (int) ($attributes['refund_amount'] ?? 0);

                if ($refundAmount < 1 || $refundAmount >= $remaining) {
                    throw ValidationException::withMessages([
                        'refund_amount' => ['The buyer refund must be less than the escrow balance.'],
                    ]);
                }

                $this->escrow->refund($actor, $order, $refundAmount, true, $note ?? 'Dispute resolved: split');
                $this->escrow->release($actor, $order->refresh(), null, null, true);
            }

            $dispute->forceFill([
                'status' => $status,
                'resolution' => $resolution,
                'resolution_note' => $note,
                'resolved_by' => $actor->id,
                'resolved_at' => now(),
            ])->save();

            $this->releaseOrderLock($dispute);

            $this->audit->record($dispute, 'dispute.resolved', $actor, $dispute->opened_by_org_id === null ? null : (int) $dispute->opened_by_org_id, null, $dispute->status, $note, [
                'order_id' => $order->id,
                'resolution' => $resolution,
                'refund_amount' => $attributes['refund_amount'] ?? null,
            ]);

            $this->notifications->notifyMany(
                $this->participantUserIds($order),
                'trade.dispute_resolved',
                'Dispute resolved',
                'The dispute on order '.$order->number.' was resolved ('.$resolution.').',
                ['trade_order_id' => $order->id, 'trade_dispute_id' => $dispute->id],
            );

            return $dispute->refresh();
        });
    }

    public function cancel(User $actor, TradeDispute $dispute, ?string $reason = null): TradeDispute
    {
        $allowed = $this->access->isAdmin($actor)
            || (int) $dispute->opened_by_user_id === (int) $actor->id;

        abort_if(! $allowed, 403, 'Only the opener or an admin can withdraw a dispute.');

        return DB::transaction(function () use ($actor, $dispute, $reason): TradeDispute {
            $dispute = TradeDispute::query()->whereKey($dispute->getKey())->lockForUpdate()->firstOrFail();
            $order = TradeOrder::query()->whereKey($dispute->order_id)->lockForUpdate()->firstOrFail();

            if (! $dispute->isOpen()) {
                throw ValidationException::withMessages([
                    'dispute' => ['This dispute is already closed.'],
                ]);
            }

            $hold = TradeEscrowHold::query()->where('order_id', $order->id)->lockForUpdate()->first();

            if ($hold !== null && $hold->status === TradeEscrowHold::STATUS_FROZEN) {
                $partiallyReleased = (int) $hold->released_amount > 0;

                $hold->forceFill([
                    'status' => $partiallyReleased
                        ? TradeEscrowHold::STATUS_PARTIALLY_RELEASED
                        : TradeEscrowHold::STATUS_FUNDED,
                    'frozen_at' => null,
                    'freeze_reason' => null,
                ])->save();

                $order->forceFill([
                    'escrow_status' => $partiallyReleased
                        ? TradeOrder::ESCROW_PARTIALLY_RELEASED
                        : TradeOrder::ESCROW_FUNDED,
                    'status' => $this->restoredStatus($order),
                ])->save();
            }

            $dispute->forceFill(['status' => TradeDispute::STATUS_CANCELLED])->save();
            $this->releaseOrderLock($dispute);

            $this->audit->record($dispute, 'dispute.cancelled', $actor, $dispute->opened_by_org_id === null ? null : (int) $dispute->opened_by_org_id, null, $dispute->status, $reason);

            $this->notifications->notifyMany(
                $this->participantUserIds($order),
                'trade.dispute_cancelled',
                'Dispute withdrawn',
                'The dispute on order '.$order->number.' was withdrawn.',
                ['trade_order_id' => $order->id, 'trade_dispute_id' => $dispute->id],
            );

            return $dispute->refresh();
        });
    }

    /**
     * SQLite has no generated columns, so the one-open-dispute sentinel is
     * maintained manually there. MySQL derives it from the status.
     */
    private function markOpen(TradeDispute $dispute, TradeOrder $order): void
    {
        if (DB::connection()->getDriverName() === 'mysql') {
            return;
        }

        $dispute->open_order_id = $order->id;
        $dispute->save();
    }

    private function releaseOrderLock(TradeDispute $dispute): void
    {
        if (DB::connection()->getDriverName() === 'mysql') {
            return;
        }

        $dispute->open_order_id = null;
        $dispute->save();
    }

    private function restoredStatus(TradeOrder $order): string
    {
        return match (true) {
            $order->accepted_at !== null => TradeOrder::STATUS_ACCEPTED,
            $order->delivered_at !== null => TradeOrder::STATUS_DELIVERED,
            $order->shipped_at !== null => TradeOrder::STATUS_SHIPPED,
            default => TradeOrder::STATUS_FUNDED,
        };
    }

    private function isBuyerMember(User $actor, TradeOrder $order): bool
    {
        return (int) $order->buyer_user_id === (int) $actor->id
            || ($order->buyer_org_id !== null && $this->access->canBuy($actor, $order->buyerOrg));
    }

    private function isSellerMember(User $actor, TradeOrder $order): bool
    {
        return (int) $order->seller_user_id === (int) $actor->id
            || ($order->seller_org_id !== null && $this->access->canSell($actor, $order->sellerOrg));
    }

    /**
     * @return Collection<int, int>
     */
    private function counterpartyUserIds(TradeOrder $order, bool $openedByBuyer): Collection
    {
        if ($openedByBuyer) {
            $ids = collect($order->seller_user_id === null ? [] : [(int) $order->seller_user_id]);

            if ($order->seller_org_id !== null) {
                $ids = $ids->merge($this->access->activeUserIds((int) $order->seller_org_id));
            }

            return $ids->map(fn ($id) => (int) $id)->filter(fn (int $id) => $id > 0)->unique()->values();
        }

        $ids = collect([(int) $order->buyer_user_id]);

        if ($order->buyer_org_id !== null) {
            $ids = $ids->merge($this->access->activeUserIds((int) $order->buyer_org_id));
        }

        return $ids->map(fn ($id) => (int) $id)->filter(fn (int $id) => $id > 0)->unique()->values();
    }

    /**
     * @return Collection<int, int>
     */
    private function participantUserIds(TradeOrder $order): Collection
    {
        $ids = collect([(int) $order->buyer_user_id]);

        if ($order->seller_user_id !== null) {
            $ids->push((int) $order->seller_user_id);
        }

        foreach ([$order->buyer_org_id, $order->seller_org_id] as $orgId) {
            if ($orgId !== null) {
                $ids = $ids->merge($this->access->activeUserIds((int) $orgId));
            }
        }

        return $ids->map(fn ($id) => (int) $id)->filter(fn (int $id) => $id > 0)->unique()->values();
    }
}
