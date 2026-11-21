<?php

namespace App\Modules\Trade\Services;

use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Trade\Models\TradeContract;
use App\Modules\Trade\Models\TradeG2gAgreement;
use App\Modules\Trade\Models\TradeOrder;
use App\Modules\Trade\Models\TradeOrganization;
use App\Modules\Trade\Models\TradeTender;
use App\Modules\Trade\Models\TradeTenderBid;
use App\Modules\Users\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Sales and framework contracts. Signing is recorded on the contract with an
 * integrity hash; a contract becomes active once both sides have signed.
 */
class ContractService
{
    public function __construct(
        private readonly TradeAccessService $access,
        private readonly TradeAuditService $audit,
        private readonly NotificationService $notifications,
    ) {}

    /**
     * Create the contract draft for an order when its value reaches the
     * configured threshold. Threshold 0 disables automatic contracts.
     */
    public function draftForOrder(User $actor, TradeOrder $order): ?TradeContract
    {
        $threshold = (int) config('atutu.trades.orders.contract_threshold', 0);

        if ($order->buyer_org_id === null || $threshold <= 0 || (int) $order->total < $threshold) {
            return null;
        }

        $number = $this->nextNumber('TRC');

        return DB::transaction(function () use ($actor, $order, $number): TradeContract {
            $contract = TradeContract::query()->create([
                'number' => $number,
                'type' => TradeContract::TYPE_SALES,
                'status' => TradeContract::STATUS_PENDING_SIGNATURE,
                'buyer_org_id' => $order->buyer_org_id,
                'seller_org_id' => $order->seller_org_id,
                'source_type' => 'order',
                'source_id' => $order->id,
                'currency' => $order->currency,
                'currency_exponent' => (int) $order->currency_exponent,
                'value' => (int) $order->total,
                'terms' => $this->defaultTerms($order),
                'created_by' => $actor->id,
            ]);

            $this->audit->record($contract, 'contract.created', $actor, $order->seller_org_id === null ? null : (int) $order->seller_org_id, null, $contract->status, null, [
                'order_id' => $order->id,
            ]);

            return $contract;
        });
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function create(User $actor, TradeOrganization $buyerOrg, TradeOrganization $sellerOrg, array $attributes): TradeContract
    {
        abort_if(
            ! $this->access->isAdmin($actor) && ! $this->isManager($actor, $buyerOrg),
            403,
            'Only a manager of the buying organization can create contracts.',
        );

        $number = $this->nextNumber('TRC');

        return DB::transaction(function () use ($actor, $buyerOrg, $sellerOrg, $attributes, $number): TradeContract {
            $contract = TradeContract::query()->create([
                'number' => $number,
                'type' => $attributes['type'] ?? TradeContract::TYPE_FRAMEWORK,
                'status' => TradeContract::STATUS_PENDING_SIGNATURE,
                'buyer_org_id' => $buyerOrg->id,
                'seller_org_id' => $sellerOrg->id,
                'source_type' => 'manual',
                'source_id' => null,
                'currency' => strtoupper((string) ($attributes['currency'] ?? config('atutu.trades.currency', 'MMK'))),
                'currency_exponent' => (int) ($attributes['currency_exponent'] ?? 0),
                'value' => max(0, (int) ($attributes['value'] ?? 0)),
                'starts_at' => $attributes['starts_at'] ?? null,
                'ends_at' => $attributes['ends_at'] ?? null,
                'terms' => $attributes['terms'] ?? null,
                'created_by' => $actor->id,
            ]);

            $this->audit->record($contract, 'contract.created', $actor, (int) $buyerOrg->id, null, $contract->status);

            $this->notifications->notifyMany(
                $this->organizationUserIds($sellerOrg),
                'trade.contract_created',
                'Contract shared for signature',
                $buyerOrg->name.' shared contract '.$contract->number.' for signature.',
                ['trade_contract_id' => $contract->id],
            );

            return $contract->refresh();
        });
    }

    public function createForTender(User $actor, TradeTender $tender, TradeTenderBid $bid): TradeContract
    {
        $sellerOrg = TradeOrganization::query()->find($bid->supplier_org_id);

        if ($sellerOrg === null) {
            throw ValidationException::withMessages([
                'seller' => ['The winning supplier is no longer available.'],
            ]);
        }

        $number = $this->nextNumber('TRC');

        $contract = TradeContract::query()->create([
            'number' => $number,
            'type' => TradeContract::TYPE_TENDER_AWARD,
            'status' => TradeContract::STATUS_PENDING_SIGNATURE,
            'buyer_org_id' => $tender->agency_org_id,
            'seller_org_id' => $sellerOrg->id,
            'source_type' => 'tender',
            'source_id' => $tender->id,
            'currency' => $tender->currency,
            'currency_exponent' => (int) $tender->currency_exponent,
            'value' => (int) $bid->total_amount,
            'starts_at' => now(),
            'terms' => implode("\n", array_filter([
                'Tender '.$tender->number.' — '.$tender->title,
                'Winning bid #'.$bid->id,
                'Contract value: '.$tender->currency.' '.$bid->total_amount,
            ])),
            'created_by' => $actor->id,
        ]);

        $this->audit->record($contract, 'contract.created', $actor, (int) $tender->agency_org_id, null, $contract->status, null, [
            'tender_id' => $tender->id,
            'tender_bid_id' => $bid->id,
        ]);

        return $contract;
    }

    public function createForG2g(User $actor, TradeG2gAgreement $agreement): TradeContract
    {
        $number = $this->nextNumber('TRC');

        $contract = TradeContract::query()->create([
            'number' => $number,
            'type' => TradeContract::TYPE_G2G,
            'status' => TradeContract::STATUS_PENDING_SIGNATURE,
            'buyer_org_id' => $agreement->buyer_agency_org_id,
            'seller_org_id' => $agreement->seller_agency_org_id,
            'source_type' => 'g2g_agreement',
            'source_id' => $agreement->id,
            'currency' => $agreement->currency,
            'currency_exponent' => (int) $agreement->currency_exponent,
            'value' => (int) $agreement->ceiling_amount,
            'starts_at' => $agreement->starts_at,
            'ends_at' => $agreement->ends_at,
            'terms' => implode("\n", array_filter([
                'Government-to-government agreement '.$agreement->number,
                $agreement->title,
                'Ceiling: '.$agreement->currency.' '.$agreement->ceiling_amount,
            ])),
            'created_by' => $actor->id,
        ]);

        $this->audit->record($contract, 'contract.created', $actor, (int) $agreement->buyer_agency_org_id, null, $contract->status, null, [
            'g2g_agreement_id' => $agreement->id,
        ]);

        return $contract;
    }

    public function sign(User $actor, TradeContract $contract, ?string $signerName = null): TradeContract
    {
        return DB::transaction(function () use ($actor, $contract, $signerName): TradeContract {
            $contract = TradeContract::query()->whereKey($contract->getKey())->lockForUpdate()->firstOrFail();

            if (in_array($contract->status, [TradeContract::STATUS_TERMINATED, TradeContract::STATUS_COMPLETED], true)) {
                throw ValidationException::withMessages([
                    'contract' => ['This contract can no longer be signed.'],
                ]);
            }

            $side = $this->sideFor($actor, $contract);

            if ($side === null) {
                abort(403, 'Only the contracting organizations can sign this contract.');
            }

            $name = trim((string) $signerName);

            if ($name === '') {
                $name = $actor->displayName();
            }

            $alreadySigned = $side === 'buyer'
                ? $contract->buyer_signed_at !== null
                : $contract->seller_signed_at !== null;

            if ($alreadySigned) {
                throw ValidationException::withMessages([
                    'contract' => ['Your organization has already signed this contract.'],
                ]);
            }

            $contract->forceFill($side === 'buyer' ? [
                'buyer_signer_name' => $name,
                'buyer_signed_at' => now(),
                'buyer_signed_by' => $actor->id,
            ] : [
                'seller_signer_name' => $name,
                'seller_signed_at' => now(),
                'seller_signed_by' => $actor->id,
            ])->save();

            $from = $contract->status;
            $activated = $contract->isFullySigned();

            if ($activated) {
                $contract->forceFill([
                    'status' => TradeContract::STATUS_ACTIVE,
                    'signature_hash' => $this->signatureHash($contract),
                ])->save();
            }

            $this->audit->record($contract, 'contract.signed', $actor, (int) $contract->{$side.'_org_id'}, $from, $contract->status, null, [
                'side' => $side,
            ]);

            $this->notifications->notifyMany(
                $this->organizationUserIds($contract->{$side === 'buyer' ? 'sellerOrg' : 'buyerOrg'}),
                'trade.contract_signed',
                'Contract signed',
                $name.' signed contract '.$contract->number.'.',
                ['trade_contract_id' => $contract->id],
            );

            return $contract->refresh();
        });
    }

    public function terminate(User $actor, TradeContract $contract, ?string $reason = null): TradeContract
    {
        $allowed = $this->access->isAdmin($actor)
            || $this->isManager($actor, $contract->buyerOrg)
            || $this->isManager($actor, $contract->sellerOrg);

        abort_if(! $allowed, 403, 'Only the contracting organizations can terminate this contract.');

        if ($contract->status === TradeContract::STATUS_TERMINATED) {
            throw ValidationException::withMessages([
                'contract' => ['This contract is already terminated.'],
            ]);
        }

        $from = $contract->status;

        $contract->forceFill([
            'status' => TradeContract::STATUS_TERMINATED,
            'ends_at' => $contract->ends_at ?? now(),
        ])->save();

        $this->audit->record($contract, 'contract.terminated', $actor, null, $from, $contract->status, $reason);

        return $contract->refresh();
    }

    private function sideFor(User $actor, TradeContract $contract): ?string
    {
        if ($this->access->isAdmin($actor)) {
            return 'buyer';
        }

        if ($contract->buyer_org_id !== null && $this->isManager($actor, $contract->buyerOrg)) {
            return 'buyer';
        }

        if ($contract->seller_org_id !== null && $this->isManager($actor, $contract->sellerOrg)) {
            return 'seller';
        }

        return null;
    }

    private function isManager(User $actor, ?TradeOrganization $organization): bool
    {
        return $organization !== null && $this->access->canManage($actor, $organization);
    }

    private function defaultTerms(TradeOrder $order): string
    {
        return implode("\n", array_filter([
            'Order '.$order->number,
            'Total: '.$order->currency.' '.$order->total,
            $order->incoterm === null ? null : 'Incoterm: '.$order->incoterm,
            $order->payment_terms === null ? null : 'Payment terms: '.$order->payment_terms,
            'Escrow is released only after buyer acceptance or dispute resolution.',
        ]));
    }

    private function signatureHash(TradeContract $contract): string
    {
        return hash('sha256', implode('|', [
            $contract->number,
            (string) $contract->buyer_org_id,
            (string) $contract->seller_org_id,
            (string) $contract->value,
            (string) $contract->buyer_signer_name,
            (string) $contract->buyer_signed_at?->toIso8601String(),
            (string) $contract->seller_signer_name,
            (string) $contract->seller_signed_at?->toIso8601String(),
        ]));
    }

    /**
     * @return Collection<int, int>
     */
    private function organizationUserIds(?TradeOrganization $organization): Collection
    {
        return $organization === null
            ? collect()
            : $this->access->activeUserIds($organization);
    }

    private function nextNumber(string $prefix): string
    {
        do {
            $number = $prefix.'-'.now()->format('ymd').'-'.strtoupper(Str::random(6));
        } while (TradeContract::query()->where('number', $number)->exists());

        return $number;
    }
}
