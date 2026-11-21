<?php

namespace App\Modules\Trade\Services;

use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Trade\Models\TradeG2gAgreement;
use App\Modules\Trade\Models\TradeOrder;
use App\Modules\Trade\Models\TradeOrganization;
use App\Modules\Trade\Support\TradeMoney;
use App\Modules\Users\Models\User;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Government-to-government ceiling agreements. Draw-down orders reserve part
 * of the ceiling under a row lock; no wallet or escrow movement is involved.
 */
class G2gAgreementService
{
    /**
     * @var list<string>
     */
    private const EDITABLE_FIELDS = [
        'title',
        'description',
        'ceiling_amount',
    ];

    public function __construct(
        private readonly TradeAccessService $access,
        private readonly TradeAuditService $audit,
        private readonly ContractService $contracts,
        private readonly OrderService $orders,
        private readonly NotificationService $notifications,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function create(User $actor, TradeOrganization $buyer, array $attributes): TradeG2gAgreement
    {
        abort_if(! $this->access->isGovernmentOrg($buyer), 422, 'Only government agencies can sign G2G agreements.');
        abort_if(! $this->access->canBuy($actor, $buyer) && ! $this->access->isAdmin($actor), 403, 'Only buyer agency procurement staff can create agreements.');

        $seller = TradeOrganization::query()->find((int) ($attributes['seller_agency_org_id'] ?? 0));

        if ($seller === null || ! $this->access->isGovernmentOrg($seller)) {
            throw ValidationException::withMessages([
                'seller_agency_org_id' => ['Choose a government seller agency.'],
            ]);
        }

        if ((int) $seller->id === (int) $buyer->id) {
            throw ValidationException::withMessages([
                'seller_agency_org_id' => ['The buying and selling agencies must be different.'],
            ]);
        }

        if (! $seller->canTrade()) {
            throw ValidationException::withMessages([
                'seller_agency_org_id' => ['The selling agency must be verified and active.'],
            ]);
        }

        $ceiling = (int) ($attributes['ceiling_amount'] ?? 0);

        if ($ceiling < 1) {
            throw ValidationException::withMessages([
                'ceiling_amount' => ['Set a ceiling amount greater than zero.'],
            ]);
        }

        $starts = isset($attributes['starts_at']) ? Carbon::parse($attributes['starts_at']) : now();
        $ends = isset($attributes['ends_at']) ? Carbon::parse($attributes['ends_at']) : null;

        if ($ends === null || $ends->lte($starts)) {
            throw ValidationException::withMessages([
                'ends_at' => ['The agreement must end after it starts.'],
            ]);
        }

        $title = trim((string) ($attributes['title'] ?? ''));

        if ($title === '') {
            throw ValidationException::withMessages([
                'title' => ['Give the agreement a title.'],
            ]);
        }

        $currency = TradeMoney::currency($attributes['currency'] ?? null);

        return DB::transaction(function () use ($actor, $buyer, $seller, $attributes, $ceiling, $starts, $ends, $title, $currency): TradeG2gAgreement {
            $agreement = TradeG2gAgreement::query()->create([
                ...Arr::only($attributes, self::EDITABLE_FIELDS),
                'number' => $this->nextNumber(),
                'buyer_agency_org_id' => $buyer->id,
                'seller_agency_org_id' => $seller->id,
                'title' => $title,
                'currency' => $currency,
                'currency_exponent' => TradeMoney::exponent($currency),
                'ceiling_amount' => $ceiling,
                'consumed_amount' => 0,
                'starts_at' => $starts,
                'ends_at' => $ends,
                'status' => TradeG2gAgreement::STATUS_DRAFT,
                'version' => 1,
                'created_by' => $actor->id,
            ]);

            $this->audit->record($agreement, 'g2g.created', $actor, (int) $buyer->id, null, $agreement->status, null, [
                'ceiling_amount' => $ceiling,
                'seller_agency_org_id' => $seller->id,
            ]);

            $this->notifications->notifyMany(
                $this->access->activeUserIds((int) $seller->id),
                'trade.g2g_created',
                'G2G agreement shared',
                $buyer->name.' shared agreement '.$agreement->number.' for approval.',
                ['trade_g2g_agreement_id' => $agreement->id],
            );

            return $agreement->refresh()->load(['buyerAgency', 'sellerAgency']);
        });
    }

    public function approve(User $actor, TradeG2gAgreement $agreement): TradeG2gAgreement
    {
        if (! in_array($agreement->status, [TradeG2gAgreement::STATUS_DRAFT, TradeG2gAgreement::STATUS_ACTIVE], true)) {
            throw ValidationException::withMessages([
                'agreement' => ['This agreement is not waiting for approval.'],
            ]);
        }

        $buyer = TradeOrganization::query()->find((int) $agreement->buyer_agency_org_id);
        $seller = TradeOrganization::query()->find((int) $agreement->seller_agency_org_id);

        abort_if($buyer === null || $seller === null, 422, 'The contracting agencies are no longer available.');

        $side = $this->access->isAdmin($actor)
            ? null
            : ($this->access->canApprove($actor, $buyer) ? 'buyer' : ($this->access->canApprove($actor, $seller) ? 'seller' : null));

        abort_if($side === null && ! $this->access->isAdmin($actor), 403, 'Only an agency approver can approve this agreement.');

        if ((int) $agreement->created_by === (int) $actor->id && ! $this->access->isAdmin($actor)) {
            throw ValidationException::withMessages([
                'approver' => ['The officer who drafted the agreement cannot approve it.'],
            ]);
        }

        if ($side !== null && $agreement->{$side.'_approved_at'} !== null) {
            throw ValidationException::withMessages([
                'agreement' => ['Your agency already approved this agreement.'],
            ]);
        }

        return DB::transaction(function () use ($actor, $agreement, $buyer, $seller, $side): TradeG2gAgreement {
            $agreement = TradeG2gAgreement::query()->whereKey($agreement->getKey())->lockForUpdate()->firstOrFail();

            $sides = $side === null ? ['buyer', 'seller'] : [$side];
            $attributes = [];

            foreach ($sides as $value) {
                $attributes[$value.'_approved_at'] = $agreement->{$value.'_approved_at'} ?? now();
                $attributes[$value.'_approved_by'] = $agreement->{$value.'_approved_by'} ?? $actor->id;
            }

            $fullyApproved = ($attributes['buyer_approved_at'] ?? $agreement->buyer_approved_at) !== null
                && ($attributes['seller_approved_at'] ?? $agreement->seller_approved_at) !== null;

            if ($fullyApproved) {
                $attributes['status'] = TradeG2gAgreement::STATUS_ACTIVE;
            }

            $from = $agreement->status;
            $agreement->forceFill($attributes)->save();

            if ($fullyApproved && $agreement->contract_id === null) {
                $contract = $this->contracts->createForG2g($actor, $agreement);
                $agreement->forceFill(['contract_id' => $contract->id])->save();
            }

            $this->audit->record($agreement, 'g2g.approved', $actor, $side === 'seller' ? (int) $seller->id : (int) $buyer->id, $from, $agreement->status, null, [
                'side' => $side,
                'fully_approved' => $fullyApproved,
            ]);

            $this->notifications->notifyMany(
                $this->access->activeUserIds((int) $buyer->id)->merge($this->access->activeUserIds((int) $seller->id))->unique()->values(),
                'trade.g2g_approved',
                $fullyApproved ? 'G2G agreement active' : 'G2G agreement approved',
                $fullyApproved
                    ? 'Agreement '.$agreement->number.' is active and available for draw-down orders.'
                    : 'Agreement '.$agreement->number.' was approved by one agency and awaits the other.',
                ['trade_g2g_agreement_id' => $agreement->id],
            );

            return $agreement->refresh()->load(['buyerAgency', 'sellerAgency', 'contract']);
        });
    }

    public function suspend(User $actor, TradeG2gAgreement $agreement, ?string $reason = null): TradeG2gAgreement
    {
        return $this->transition($actor, $agreement, TradeG2gAgreement::STATUS_SUSPENDED, $reason, 'g2g.suspended');
    }

    public function resume(User $actor, TradeG2gAgreement $agreement): TradeG2gAgreement
    {
        $this->assertAgencyApprover($actor, $agreement);

        if ($agreement->status !== TradeG2gAgreement::STATUS_SUSPENDED) {
            throw ValidationException::withMessages([
                'agreement' => ['Only a suspended agreement can be reinstated.'],
            ]);
        }

        $from = $agreement->status;
        $agreement->forceFill(['status' => TradeG2gAgreement::STATUS_ACTIVE])->save();

        $this->audit->record($agreement, 'g2g.resumed', $actor, null, $from, $agreement->status);

        return $agreement->refresh();
    }

    public function terminate(User $actor, TradeG2gAgreement $agreement, ?string $reason = null): TradeG2gAgreement
    {
        if ($reason === null || trim($reason) === '') {
            throw ValidationException::withMessages([
                'reason' => ['Record why the agreement is terminated.'],
            ]);
        }

        return $this->transition($actor, $agreement, TradeG2gAgreement::STATUS_TERMINATED, $reason, 'g2g.terminated');
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function drawDown(User $actor, TradeG2gAgreement $agreement, array $attributes): TradeOrder
    {
        $buyer = TradeOrganization::query()->find((int) $agreement->buyer_agency_org_id);

        abort_if($buyer === null, 422, 'The buying agency is no longer available.');

        abort_if(
            ! $this->access->canBuy($actor, $buyer) && ! $this->access->isAdmin($actor),
            403,
            'Only buyer agency procurement staff can raise draw-down orders.',
        );

        if (! $agreement->isActive()) {
            throw ValidationException::withMessages([
                'agreement' => ['This agreement is not active.'],
            ]);
        }

        if ($agreement->starts_at !== null && $agreement->starts_at->isFuture()) {
            throw ValidationException::withMessages([
                'agreement' => ['This agreement has not started yet.'],
            ]);
        }

        return DB::transaction(function () use ($actor, $agreement, $attributes): TradeOrder {
            $locked = TradeG2gAgreement::query()->whereKey($agreement->getKey())->lockForUpdate()->firstOrFail();

            if (! $locked->isActive()) {
                throw ValidationException::withMessages([
                    'agreement' => ['This agreement is no longer active.'],
                ]);
            }

            $order = $this->orders->createFromAgreement($actor, $locked, $attributes);
            $total = (int) $order->total;

            if ($locked->remaining() < $total) {
                throw ValidationException::withMessages([
                    'ceiling_amount' => ['The draw-down exceeds the remaining agreement ceiling.'],
                ]);
            }

            $locked->forceFill([
                'consumed_amount' => (int) $locked->consumed_amount + $total,
            ])->save();

            $this->audit->record($locked, 'g2g.drawdown', $actor, (int) $locked->buyer_agency_org_id, null, $locked->status, null, [
                'order_id' => $order->id,
                'amount' => $total,
                'consumed_amount' => (int) $locked->consumed_amount,
            ]);

            return $order->refresh()->load(['items', 'contract']);
        });
    }

    public function expire(TradeG2gAgreement $agreement): bool
    {
        if ($agreement->status !== TradeG2gAgreement::STATUS_ACTIVE) {
            return false;
        }

        if ($agreement->ends_at === null || $agreement->ends_at->isFuture()) {
            return false;
        }

        $agreement->forceFill(['status' => TradeG2gAgreement::STATUS_EXPIRED])->save();

        $this->audit->record($agreement, 'g2g.expired', null, null, TradeG2gAgreement::STATUS_ACTIVE, $agreement->status);

        return true;
    }

    private function transition(User $actor, TradeG2gAgreement $agreement, string $to, ?string $reason, string $action): TradeG2gAgreement
    {
        $this->assertAgencyApprover($actor, $agreement);

        $allowedFrom = $to === TradeG2gAgreement::STATUS_SUSPENDED
            ? [TradeG2gAgreement::STATUS_ACTIVE, TradeG2gAgreement::STATUS_SUSPENDED]
            : [TradeG2gAgreement::STATUS_ACTIVE, TradeG2gAgreement::STATUS_SUSPENDED, TradeG2gAgreement::STATUS_DRAFT];

        if (! in_array($agreement->status, $allowedFrom, true)) {
            throw ValidationException::withMessages([
                'agreement' => ['This agreement cannot move to '.$to.' from its current status.'],
            ]);
        }

        $from = $agreement->status;
        $agreement->forceFill(['status' => $to])->save();

        $this->audit->record($agreement, $action, $actor, null, $from, $agreement->status, $reason);

        return $agreement->refresh();
    }

    private function assertAgencyApprover(User $actor, TradeG2gAgreement $agreement): void
    {
        if ($this->access->isAdmin($actor)) {
            return;
        }

        foreach ([$agreement->buyer_agency_org_id, $agreement->seller_agency_org_id] as $organizationId) {
            $organization = TradeOrganization::query()->find((int) $organizationId);

            if ($organization !== null && $this->access->canApprove($actor, $organization)) {
                return;
            }
        }

        abort(403, 'Only an agency approver can manage this agreement.');
    }

    private function nextNumber(): string
    {
        do {
            $number = 'G2G-'.now()->format('ymd').'-'.strtoupper(Str::random(6));
        } while (TradeG2gAgreement::query()->where('number', $number)->exists());

        return $number;
    }
}
