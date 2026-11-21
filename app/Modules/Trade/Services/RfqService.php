<?php

namespace App\Modules\Trade\Services;

use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Trade\Models\TradeOrganization;
use App\Modules\Trade\Models\TradeRfq;
use App\Modules\Trade\Models\TradeRfqInvite;
use App\Modules\Trade\Support\TradeMoney;
use App\Modules\Users\Models\User;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RfqService
{
    /**
     * @var list<string>
     */
    private const RFQ_FIELDS = [
        'trade_category_id',
        'title',
        'description',
        'category',
        'currency',
        'destination_country',
        'destination_city',
        'incoterm',
        'required_certifications',
        'sample_required',
        'required_lead_days',
        'visibility',
        'deadline_at',
        'source_listing_id',
    ];

    public function __construct(
        private readonly TradeAccessService $access,
        private readonly TradeAuditService $audit,
        private readonly TradeConversationService $conversations,
        private readonly CatalogService $catalog,
        private readonly NotificationService $notifications,
    ) {}

    public function maxItems(): int
    {
        return max(1, (int) config('atutu.trades.rfq.max_items', 20));
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function create(User $buyer, TradeOrganization $organization, array $attributes): TradeRfq
    {
        $items = $this->normalizeItems($attributes['items'] ?? []);
        $currency = TradeMoney::currency($attributes['currency'] ?? null);

        return DB::transaction(function () use ($buyer, $organization, $attributes, $items, $currency): TradeRfq {
            $rfq = TradeRfq::query()->create([
                ...Arr::only($attributes, self::RFQ_FIELDS),
                'buyer_org_id' => $organization->id,
                'buyer_user_id' => $buyer->id,
                'trade_category_id' => $attributes['trade_category_id']
                    ?? $this->catalog->categoryIdFor($attributes['category'] ?? null),
                'category' => $attributes['category'] ?? 'other',
                'currency' => $currency,
                'currency_exponent' => TradeMoney::exponent($currency),
                'visibility' => $attributes['visibility'] ?? TradeRfq::VISIBILITY_PUBLIC,
                'status' => TradeRfq::STATUS_DRAFT,
            ]);

            $this->writeItems($rfq, $items);

            $this->audit->record($rfq, 'rfq.created', $buyer, (int) $organization->id, null, $rfq->status);

            return $rfq->refresh()->load(['items', 'categoryRef']);
        });
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function update(User $actor, TradeRfq $rfq, array $attributes): TradeRfq
    {
        $this->assertBuyer($actor, $rfq);

        if (! $rfq->isEditable()) {
            throw ValidationException::withMessages([
                'rfq' => ['Only a draft RFQ can be edited.'],
            ]);
        }

        if (isset($attributes['currency'])) {
            $currency = TradeMoney::currency($attributes['currency']);
            $attributes['currency'] = $currency;
            $attributes['currency_exponent'] = TradeMoney::exponent($currency);
        }

        $rfq->fill(Arr::only($attributes, self::RFQ_FIELDS));

        if (isset($attributes['currency_exponent'])) {
            $rfq->currency_exponent = (int) $attributes['currency_exponent'];
        }

        if (array_key_exists('category', $attributes)) {
            $rfq->trade_category_id = $attributes['trade_category_id']
                ?? $this->catalog->categoryIdFor((string) $attributes['category']);
        }

        $rfq->save();

        if (array_key_exists('items', $attributes)) {
            $items = $this->normalizeItems($attributes['items']);
            DB::transaction(fn () => $this->writeItems($rfq, $items));
        }

        $this->audit->record($rfq, 'rfq.updated', $actor, $this->organizationId($rfq));

        return $rfq->refresh()->load(['items', 'categoryRef']);
    }

    public function publish(User $actor, TradeRfq $rfq): TradeRfq
    {
        $this->assertBuyer($actor, $rfq);

        if ($rfq->status !== TradeRfq::STATUS_DRAFT) {
            throw ValidationException::withMessages([
                'rfq' => ['Only a draft RFQ can be published.'],
            ]);
        }

        if ($rfq->items()->count() === 0) {
            throw ValidationException::withMessages([
                'items' => ['Add at least one item before publishing.'],
            ]);
        }

        $buyerOrganization = $rfq->buyerOrg()->first();

        if ($buyerOrganization === null || ! $buyerOrganization->canTrade()) {
            throw ValidationException::withMessages([
                'organization' => ['Verify your organization before publishing an RFQ.'],
            ]);
        }

        $deadline = $rfq->deadline_at
            ?? now()->addDays(max(1, (int) config('atutu.trades.rfq.ttl_days', 30)));

        if (Carbon::parse($deadline)->isPast()) {
            throw ValidationException::withMessages([
                'deadline_at' => ['The RFQ deadline must be in the future.'],
            ]);
        }

        $from = $rfq->status;

        $rfq->forceFill([
            'status' => TradeRfq::STATUS_OPEN,
            'deadline_at' => $deadline,
        ])->save();

        $this->conversations->forRfq($rfq);

        $this->audit->record($rfq, 'rfq.published', $actor, $this->organizationId($rfq), $from, $rfq->status);

        return $rfq->refresh()->load(['items', 'conversation']);
    }

    /**
     * @param  list<int>  $supplierOrganizationIds
     * @return Collection<int, TradeRfqInvite>
     */
    public function invite(User $actor, TradeRfq $rfq, array $supplierOrganizationIds): Collection
    {
        $this->assertBuyer($actor, $rfq);

        if (! $rfq->isAcceptingQuotes()) {
            throw ValidationException::withMessages([
                'rfq' => ['This RFQ is no longer accepting supplier invitations.'],
            ]);
        }

        $ids = collect($supplierOrganizationIds)
            ->map(fn ($id) => (int) $id)
            ->filter(fn (int $id) => $id > 0)
            ->unique()
            ->reject(fn (int $id) => $id === (int) $rfq->buyer_org_id)
            ->values();

        if ($ids->isEmpty()) {
            throw ValidationException::withMessages([
                'supplier_org_ids' => ['Choose at least one supplier organization to invite.'],
            ]);
        }

        $max = max(1, (int) config('atutu.trades.rfq.max_invites', 20));
        $existing = $rfq->invites()->count();

        if ($existing + $ids->count() > $max) {
            throw ValidationException::withMessages([
                'supplier_org_ids' => ['You can invite at most '.$max.' suppliers per RFQ.'],
            ]);
        }

        $suppliers = TradeOrganization::query()
            ->active()
            ->verified()
            ->whereKey($ids->all())
            ->get();

        if ($suppliers->count() !== $ids->count()) {
            throw ValidationException::withMessages([
                'supplier_org_ids' => ['One or more suppliers are not verified or available.'],
            ]);
        }

        $invites = DB::transaction(function () use ($actor, $rfq, $suppliers): Collection {
            $created = collect();

            foreach ($suppliers as $supplier) {
                $invite = $rfq->invites()->firstOrCreate(
                    ['supplier_org_id' => $supplier->id],
                    [
                        'invited_by' => $actor->id,
                        'status' => TradeRfqInvite::STATUS_INVITED,
                    ],
                );

                if ($invite->wasRecentlyCreated) {
                    $created->push($invite);
                }
            }

            if ($created->isNotEmpty()) {
                $this->conversations->addMembers(
                    $rfq,
                    $created->flatMap(fn (TradeRfqInvite $invite) => $this->access->activeUserIds((int) $invite->supplier_org_id)),
                );
            }

            $this->audit->record($rfq, 'rfq.suppliers_invited', $actor, $this->organizationId($rfq), null, $rfq->status, null, [
                'supplier_org_ids' => $created->pluck('supplier_org_id')->all(),
            ]);

            return $created;
        });

        foreach ($invites as $invite) {
            $this->notifications->notifyMany(
                $this->access->activeUserIds((int) $invite->supplier_org_id),
                'trade.rfq_invited',
                'New RFQ invitation',
                $rfq->title.' — review the request and submit a quotation.',
                [
                    'trade_rfq_id' => $rfq->id,
                    'trade_organization_id' => $invite->supplier_org_id,
                ],
            );
        }

        return $invites;
    }

    public function declineInvite(User $actor, TradeRfq $rfq, TradeOrganization $supplier, ?string $reason = null): TradeRfqInvite
    {
        $this->access->member($actor, $supplier);

        $invite = $rfq->invites()->where('supplier_org_id', $supplier->id)->firstOrFail();

        if ($invite->status !== TradeRfqInvite::STATUS_INVITED && $invite->status !== TradeRfqInvite::STATUS_VIEWED) {
            throw ValidationException::withMessages([
                'invite' => ['This invitation can no longer be declined.'],
            ]);
        }

        $invite->forceFill([
            'status' => TradeRfqInvite::STATUS_DECLINED,
            'responded_at' => now(),
        ])->save();

        $this->audit->record($invite, 'rfq.invite_declined', $actor, (int) $supplier->id, TradeRfqInvite::STATUS_INVITED, $invite->status, $reason);

        if ($rfq->buyer_user_id !== null) {
            $this->notifications->notify(
                (int) $rfq->buyer_user_id,
                'trade.rfq_invite_declined',
                'Supplier declined an RFQ',
                $supplier->name.' declined the invitation for '.$rfq->title.'.',
                ['trade_rfq_id' => $rfq->id],
            );
        }

        return $invite->refresh();
    }

    public function markUnderReview(User $actor, TradeRfq $rfq): TradeRfq
    {
        $this->assertBuyer($actor, $rfq);

        if (! in_array($rfq->status, [TradeRfq::STATUS_OPEN, TradeRfq::STATUS_QUOTING], true)) {
            throw ValidationException::withMessages([
                'rfq' => ['This RFQ cannot move to review from its current status.'],
            ]);
        }

        $from = $rfq->status;
        $rfq->forceFill(['status' => TradeRfq::STATUS_UNDER_REVIEW])->save();

        $this->audit->record($rfq, 'rfq.under_review', $actor, $this->organizationId($rfq), $from, $rfq->status);

        return $rfq->refresh();
    }

    public function close(User $actor, TradeRfq $rfq, ?string $reason = null): TradeRfq
    {
        $this->assertBuyer($actor, $rfq);

        if (in_array($rfq->status, [TradeRfq::STATUS_AWARDED, TradeRfq::STATUS_CLOSED, TradeRfq::STATUS_CANCELLED], true)) {
            throw ValidationException::withMessages([
                'rfq' => ['This RFQ is already closed.'],
            ]);
        }

        $from = $rfq->status;

        $rfq->forceFill([
            'status' => TradeRfq::STATUS_CLOSED,
            'closed_at' => now(),
            'closed_by' => $actor->id,
            'close_reason' => $reason,
        ])->save();

        $this->audit->record($rfq, 'rfq.closed', $actor, $this->organizationId($rfq), $from, $rfq->status, $reason);

        return $rfq->refresh();
    }

    public function cancel(User $actor, TradeRfq $rfq, ?string $reason = null): TradeRfq
    {
        $this->assertBuyer($actor, $rfq);

        if ($rfq->status === TradeRfq::STATUS_AWARDED) {
            throw ValidationException::withMessages([
                'rfq' => ['An awarded RFQ cannot be cancelled.'],
            ]);
        }

        $from = $rfq->status;

        $rfq->forceFill([
            'status' => TradeRfq::STATUS_CANCELLED,
            'closed_at' => now(),
            'closed_by' => $actor->id,
            'close_reason' => $reason,
        ])->save();

        $this->audit->record($rfq, 'rfq.cancelled', $actor, $this->organizationId($rfq), $from, $rfq->status, $reason);

        return $rfq->refresh();
    }

    public function markQuoting(User $actor, TradeRfq $rfq): void
    {
        if ($rfq->status === TradeRfq::STATUS_OPEN) {
            $rfq->forceFill(['status' => TradeRfq::STATUS_QUOTING])->save();
            $this->audit->record($rfq, 'rfq.quoting', $actor, $this->organizationId($rfq), TradeRfq::STATUS_OPEN, $rfq->status);
        }
    }

    public function hasOpenInvite(TradeRfq $rfq, int $supplierOrganizationId): bool
    {
        return $rfq->invites()
            ->where('supplier_org_id', $supplierOrganizationId)
            ->whereIn('status', [TradeRfqInvite::STATUS_INVITED, TradeRfqInvite::STATUS_VIEWED])
            ->exists();
    }

    public function markInviteQuoted(TradeRfq $rfq, int $supplierOrganizationId): void
    {
        $rfq->invites()
            ->where('supplier_org_id', $supplierOrganizationId)
            ->whereIn('status', [TradeRfqInvite::STATUS_INVITED, TradeRfqInvite::STATUS_VIEWED])
            ->update([
                'status' => TradeRfqInvite::STATUS_QUOTED,
                'responded_at' => now(),
                'updated_at' => now(),
            ]);
    }

    public function organizationId(TradeRfq $rfq): ?int
    {
        return $rfq->buyer_org_id === null ? null : (int) $rfq->buyer_org_id;
    }

    public function assertBuyer(User $actor, TradeRfq $rfq): void
    {
        if ((int) $rfq->buyer_user_id === (int) $actor->id) {
            return;
        }

        if ($rfq->buyer_org_id !== null) {
            $organization = TradeOrganization::query()->find($rfq->buyer_org_id);

            if ($organization !== null && $this->access->canBuy($actor, $organization)) {
                return;
            }
        }

        abort(403, 'Only the buying organization can manage this RFQ.');
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    private function normalizeItems(array $items): array
    {
        if ($items === []) {
            throw ValidationException::withMessages([
                'items' => ['Add at least one item to the RFQ.'],
            ]);
        }

        if (count($items) > $this->maxItems()) {
            throw ValidationException::withMessages([
                'items' => ['An RFQ can contain at most '.$this->maxItems().' items.'],
            ]);
        }

        $normalized = [];

        foreach (array_values($items) as $index => $item) {
            $name = trim((string) ($item['name'] ?? ''));
            $quantity = (int) ($item['quantity'] ?? 0);

            if ($name === '') {
                throw ValidationException::withMessages([
                    "items.$index.name" => ['Each item needs a name.'],
                ]);
            }

            if ($quantity < 1) {
                throw ValidationException::withMessages([
                    "items.$index.quantity" => ['Each item needs a quantity of at least 1.'],
                ]);
            }

            $normalized[] = [
                'line_no' => $index + 1,
                'name' => $name,
                'description' => $item['description'] ?? null,
                'quantity' => $quantity,
                'unit' => $item['unit'] ?? null,
                'target_unit_price' => isset($item['target_unit_price']) ? (int) $item['target_unit_price'] : null,
                'specs' => $item['specs'] ?? null,
            ];
        }

        return $normalized;
    }

    /**
     * @param  list<array<string, mixed>>  $items
     */
    private function writeItems(TradeRfq $rfq, array $items): void
    {
        $rfq->items()->delete();

        foreach ($items as $item) {
            $rfq->items()->create($item);
        }
    }
}
