<?php

namespace App\Modules\Trade\Services;

use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Trade\Models\TradeOrganization;
use App\Modules\Trade\Models\TradeProduct;
use App\Modules\Trade\Models\TradeSampleRequest;
use App\Modules\Users\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Sample requests are a logistics workflow only. The sample price is copied
 * from the product card and never charged here, so no wallet balance moves.
 */
class SampleService
{
    public function __construct(
        private readonly TradeAccessService $access,
        private readonly TradeAuditService $audit,
        private readonly NotificationService $notifications,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function request(User $actor, TradeOrganization $buyer, TradeProduct $product, array $attributes): TradeSampleRequest
    {
        $this->access->member($actor, $buyer);

        if ($product->status !== TradeProduct::STATUS_ACTIVE) {
            throw ValidationException::withMessages([
                'product' => ['Only published products can be sampled.'],
            ]);
        }

        $supplierId = (int) $product->organization_id;

        if ($supplierId === (int) $buyer->id) {
            throw ValidationException::withMessages([
                'product' => ['You cannot request a sample of your own product.'],
            ]);
        }

        $supplier = TradeOrganization::query()->find($supplierId);

        if ($supplier === null || $supplier->status !== TradeOrganization::STATUS_ACTIVE) {
            throw ValidationException::withMessages([
                'product' => ['The supplier is not accepting sample requests.'],
            ]);
        }

        $max = max(1, (int) config('atutu.trades.samples.max_quantity', 1000));
        $quantity = (int) ($attributes['quantity'] ?? 0);

        if ($quantity < 1 || $quantity > $max) {
            throw ValidationException::withMessages([
                'quantity' => ['Sample quantity must be between 1 and '.$max.'.'],
            ]);
        }

        $sample = DB::transaction(function () use ($actor, $buyer, $product, $supplier, $attributes, $quantity): TradeSampleRequest {
            $sample = TradeSampleRequest::query()->create([
                'number' => $this->nextNumber(),
                'buyer_org_id' => $buyer->id,
                'supplier_org_id' => $supplier->id,
                'product_id' => $product->id,
                'requested_by' => $actor->id,
                'title' => $attributes['title'] ?? $product->title,
                'quantity' => $quantity,
                'unit' => $attributes['unit'] ?? $product->unit,
                'sample_price' => (int) ($product->sample_price ?? 0),
                'currency' => $product->currency,
                'currency_exponent' => (int) $product->currency_exponent,
                'status' => TradeSampleRequest::STATUS_REQUESTED,
                'shipping_address' => $attributes['shipping_address'] ?? null,
                'notes' => $attributes['notes'] ?? null,
            ]);

            $this->audit->record($sample, 'sample.requested', $actor, (int) $buyer->id, null, $sample->status, null, [
                'product_id' => $product->id,
                'quantity' => $quantity,
            ]);

            return $sample;
        });

        $this->notifications->notifyMany(
            $this->access->activeUserIds($supplier),
            'trade.sample_requested',
            'New sample request',
            $buyer->name.' requested a sample of '.$product->title.'.',
            ['trade_sample_request_id' => $sample->id],
        );

        return $sample->refresh()->load(['buyerOrg', 'supplierOrg', 'product']);
    }

    public function decide(User $actor, TradeSampleRequest $sample, string $decision, ?string $note = null): TradeSampleRequest
    {
        if (! in_array($decision, [TradeSampleRequest::STATUS_APPROVED, TradeSampleRequest::STATUS_REJECTED], true)) {
            throw ValidationException::withMessages([
                'status' => ['Choose approved or rejected.'],
            ]);
        }

        $supplier = $sample->supplierOrg()->firstOrFail();
        $this->access->member($actor, $supplier);

        if ($sample->status !== TradeSampleRequest::STATUS_REQUESTED) {
            throw ValidationException::withMessages([
                'sample' => ['Only a requested sample can be decided.'],
            ]);
        }

        return $this->transition($actor, $sample, $decision, 'sample.decided', $note, function (TradeSampleRequest $sample) use ($actor, $decision, $note): void {
            $sample->forceFill([
                'status' => $decision,
                'decided_by' => $actor->id,
                'decided_at' => now(),
                'decision_note' => $note,
            ])->save();
        });
    }

    public function ship(User $actor, TradeSampleRequest $sample, ?string $carrier, ?string $tracking): TradeSampleRequest
    {
        $this->access->member($actor, $sample->supplierOrg()->firstOrFail());

        if ($sample->status !== TradeSampleRequest::STATUS_APPROVED) {
            throw ValidationException::withMessages([
                'sample' => ['Approve the sample before shipping it.'],
            ]);
        }

        return $this->transition($actor, $sample, TradeSampleRequest::STATUS_SHIPPED, 'sample.shipped', null, function (TradeSampleRequest $sample) use ($carrier, $tracking): void {
            $sample->forceFill([
                'status' => TradeSampleRequest::STATUS_SHIPPED,
                'carrier' => $carrier,
                'tracking_number' => $tracking,
                'shipped_at' => now(),
            ])->save();
        });
    }

    public function deliver(User $actor, TradeSampleRequest $sample): TradeSampleRequest
    {
        $this->access->member($actor, $sample->buyerOrg()->firstOrFail());

        if ($sample->status !== TradeSampleRequest::STATUS_SHIPPED) {
            throw ValidationException::withMessages([
                'sample' => ['Only a shipped sample can be marked delivered.'],
            ]);
        }

        return $this->transition($actor, $sample, TradeSampleRequest::STATUS_DELIVERED, 'sample.delivered', null, function (TradeSampleRequest $sample): void {
            $sample->forceFill([
                'status' => TradeSampleRequest::STATUS_DELIVERED,
                'delivered_at' => now(),
            ])->save();
        });
    }

    public function accept(User $actor, TradeSampleRequest $sample): TradeSampleRequest
    {
        $this->access->member($actor, $sample->buyerOrg()->firstOrFail());

        if ($sample->status !== TradeSampleRequest::STATUS_DELIVERED) {
            throw ValidationException::withMessages([
                'sample' => ['Only a delivered sample can be accepted.'],
            ]);
        }

        return $this->transition($actor, $sample, TradeSampleRequest::STATUS_ACCEPTED, 'sample.accepted', null, function (TradeSampleRequest $sample): void {
            $sample->forceFill([
                'status' => TradeSampleRequest::STATUS_ACCEPTED,
                'accepted_at' => now(),
            ])->save();
        });
    }

    public function cancel(User $actor, TradeSampleRequest $sample, ?string $reason = null): TradeSampleRequest
    {
        $this->access->member($actor, $sample->buyerOrg()->firstOrFail());

        if (! in_array($sample->status, [TradeSampleRequest::STATUS_REQUESTED, TradeSampleRequest::STATUS_APPROVED], true)) {
            throw ValidationException::withMessages([
                'sample' => ['Only a pending sample can be cancelled.'],
            ]);
        }

        return $this->transition($actor, $sample, TradeSampleRequest::STATUS_CANCELLED, 'sample.cancelled', $reason, function (TradeSampleRequest $sample) use ($reason): void {
            $sample->forceFill([
                'status' => TradeSampleRequest::STATUS_CANCELLED,
                'cancelled_at' => now(),
                'cancel_reason' => $reason,
            ])->save();
        });
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function paginate(User $actor, array $filters): LengthAwarePaginator
    {
        $organizationIds = $this->access->organizations($actor)->pluck('id')->map(fn ($id) => (int) $id)->all();
        $limit = max(1, min((int) ($filters['limit'] ?? config('atutu.trades.list_limit', 30)), 100));

        return TradeSampleRequest::query()
            ->with(['buyerOrg', 'supplierOrg', 'product'])
            ->when($organizationIds !== [], fn (Builder $query) => $query->where(fn (Builder $inner) => $inner
                ->whereIn('buyer_org_id', $organizationIds)
                ->orWhereIn('supplier_org_id', $organizationIds)))
            ->when(! empty($filters['status']), fn (Builder $query) => $query->where('status', $filters['status']))
            ->when(! empty($filters['organization_id']), fn (Builder $query) => $query->where(fn (Builder $inner) => $inner
                ->where('buyer_org_id', (int) $filters['organization_id'])
                ->orWhere('supplier_org_id', (int) $filters['organization_id'])))
            ->latest('id')
            ->paginate($limit);
    }

    public function assertCanView(User $actor, TradeSampleRequest $sample): void
    {
        abort_if(! $this->canView($actor, $sample), 403, 'You cannot view this sample request.');
    }

    public function canView(User $actor, TradeSampleRequest $sample): bool
    {
        if ($this->access->isAdmin($actor)) {
            return true;
        }

        foreach ([$sample->buyer_org_id, $sample->supplier_org_id] as $organizationId) {
            if ($organizationId !== null && $this->access->memberForOrg($actor, (int) $organizationId) !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  callable(TradeSampleRequest): void  $mutate
     */
    private function transition(
        User $actor,
        TradeSampleRequest $sample,
        string $to,
        string $action,
        ?string $reason,
        callable $mutate,
    ): TradeSampleRequest {
        $from = $sample->status;

        DB::transaction(function () use ($actor, $sample, $from, $to, $action, $reason, $mutate): void {
            $mutate($sample);

            $this->audit->record($sample, $action, $actor, (int) $sample->buyer_org_id, $from, $to, $reason);
        });

        $this->notifications->notifyMany(
            $this->access->activeUserIds((int) $sample->supplier_org_id)
                ->merge($this->access->activeUserIds((int) $sample->buyer_org_id))
                ->unique()
                ->values(),
            'trade.sample_'.$to,
            'Sample request updated',
            'Sample '.$sample->number.' is now '.$to.'.',
            ['trade_sample_request_id' => $sample->id],
        );

        return $sample->refresh()->load(['buyerOrg', 'supplierOrg', 'product']);
    }

    private function nextNumber(): string
    {
        do {
            $number = 'TSM-'.now()->format('ymd').'-'.strtoupper(Str::random(6));
        } while (TradeSampleRequest::query()->where('number', $number)->exists());

        return $number;
    }
}
