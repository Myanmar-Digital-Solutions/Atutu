<?php

namespace App\Modules\Trade\Services;

use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Trade\Models\TradeInspection;
use App\Modules\Trade\Models\TradeInspectionProvider;
use App\Modules\Trade\Models\TradeOrder;
use App\Modules\Users\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Third-party inspection workflow tied to an order. The provider fee is
 * snapshotted from the provider record and stays informational: settlement
 * remains the sole responsibility of EscrowService.
 */
class InspectionService
{
    public function __construct(
        private readonly TradeAccessService $access,
        private readonly TradeAuditService $audit,
        private readonly NotificationService $notifications,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function request(User $actor, TradeOrder $order, TradeInspectionProvider $provider, array $attributes): TradeInspection
    {
        $this->access->assertCanViewOrder($actor, $order);

        if ($provider->is_active !== true) {
            throw ValidationException::withMessages([
                'provider' => ['This inspection provider is not accepting requests.'],
            ]);
        }

        if (! $provider->covers($order->destination_country)) {
            throw ValidationException::withMessages([
                'provider' => ['This provider does not cover the order destination.'],
            ]);
        }

        $scope = trim((string) ($attributes['scope'] ?? ''));

        if ($scope === '') {
            throw ValidationException::withMessages([
                'scope' => ['Describe what the inspection should cover.'],
            ]);
        }

        $scheduledAt = $attributes['scheduled_at'] ?? null;

        if ($scheduledAt !== null) {
            $scheduledAt = $this->assertScheduleWindow((string) $scheduledAt);
        }

        $inspection = DB::transaction(function () use ($actor, $order, $provider, $scope, $scheduledAt): TradeInspection {
            $inspection = TradeInspection::query()->create([
                'number' => $this->nextNumber(),
                'order_id' => $order->id,
                'provider_id' => $provider->id,
                'requested_by' => $actor->id,
                'scope' => $scope,
                'status' => $scheduledAt === null ? TradeInspection::STATUS_REQUESTED : TradeInspection::STATUS_SCHEDULED,
                'fee' => (int) $provider->base_fee,
                'currency' => $provider->currency,
                'currency_exponent' => (int) $provider->currency_exponent,
                'scheduled_at' => $scheduledAt,
                'notes' => $attributes['notes'] ?? null,
            ]);

            $this->audit->record($inspection, 'inspection.requested', $actor, (int) $order->seller_org_id, null, $inspection->status, null, [
                'order_id' => $order->id,
                'provider_id' => $provider->id,
                'fee' => (int) $provider->base_fee,
            ]);

            return $inspection;
        });

        $this->notifications->notifyMany(
            $this->access->activeUserIds((int) $provider->organization_id),
            'trade.inspection_requested',
            'Inspection requested',
            'Order '.$order->number.' requested an inspection: '.$scope,
            ['trade_inspection_id' => $inspection->id],
        );

        return $inspection->refresh()->load(['order', 'provider']);
    }

    public function schedule(User $actor, TradeInspection $inspection, string $scheduledAt): TradeInspection
    {
        $this->assertProviderActor($actor, $inspection);

        if (! in_array($inspection->status, [TradeInspection::STATUS_REQUESTED, TradeInspection::STATUS_SCHEDULED], true)) {
            throw ValidationException::withMessages([
                'inspection' => ['Only a requested inspection can be scheduled.'],
            ]);
        }

        $at = $this->assertScheduleWindow($scheduledAt);

        $from = $inspection->status;

        $inspection->forceFill([
            'status' => TradeInspection::STATUS_SCHEDULED,
            'scheduled_at' => $at,
        ])->save();

        $this->audit->record($inspection, 'inspection.scheduled', $actor, (int) $inspection->order->buyer_org_id, $from, $inspection->status, null, [
            'scheduled_at' => $at->toIso8601String(),
        ]);

        return $inspection->refresh()->load(['order', 'provider']);
    }

    public function start(User $actor, TradeInspection $inspection): TradeInspection
    {
        $this->assertProviderActor($actor, $inspection);

        if ($inspection->status !== TradeInspection::STATUS_SCHEDULED) {
            throw ValidationException::withMessages([
                'inspection' => ['Schedule the inspection before starting it.'],
            ]);
        }

        $inspection->forceFill([
            'status' => TradeInspection::STATUS_IN_PROGRESS,
            'started_at' => now(),
        ])->save();

        $this->audit->record($inspection, 'inspection.started', $actor, (int) $inspection->order->buyer_org_id, TradeInspection::STATUS_SCHEDULED, $inspection->status);

        return $inspection->refresh()->load(['order', 'provider']);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function complete(User $actor, TradeInspection $inspection, array $attributes): TradeInspection
    {
        $this->assertProviderActor($actor, $inspection);

        if (! $inspection->isOpen()) {
            throw ValidationException::withMessages([
                'inspection' => ['This inspection is already closed.'],
            ]);
        }

        $result = (string) ($attributes['result'] ?? '');

        if (! in_array($result, TradeInspection::RESULTS, true)) {
            throw ValidationException::withMessages([
                'result' => ['Choose a valid inspection result.'],
            ]);
        }

        $documentId = isset($attributes['report_document_id']) ? (int) $attributes['report_document_id'] : null;
        $from = $inspection->status;

        $inspection->forceFill([
            'status' => $result === TradeInspection::RESULT_FAIL
                ? TradeInspection::STATUS_FAILED
                : TradeInspection::STATUS_PASSED,
            'result' => $result,
            'completed_at' => now(),
            'report_document_id' => $documentId,
            'notes' => $attributes['notes'] ?? $inspection->notes,
        ])->save();

        $this->audit->record($inspection, 'inspection.completed', $actor, (int) $inspection->order->buyer_org_id, $from, $inspection->status, null, [
            'result' => $result,
        ]);

        $order = $inspection->order;

        $this->notifications->notifyMany(
            $this->access->activeUserIds((int) $order->buyer_org_id)
                ->merge($this->access->activeUserIds((int) $order->seller_org_id))
                ->unique()
                ->values(),
            'trade.inspection_completed',
            'Inspection completed',
            'Inspection '.$inspection->number.' finished with result '.$result.'.',
            ['trade_inspection_id' => $inspection->id],
        );

        return $inspection->refresh()->load(['order', 'provider', 'reportDocument']);
    }

    public function cancel(User $actor, TradeInspection $inspection, ?string $reason = null): TradeInspection
    {
        $this->access->assertCanViewOrder($actor, $inspection->order);

        if (! $inspection->isOpen()) {
            throw ValidationException::withMessages([
                'inspection' => ['This inspection is already closed.'],
            ]);
        }

        $from = $inspection->status;

        $inspection->forceFill([
            'status' => TradeInspection::STATUS_CANCELLED,
            'completed_at' => now(),
            'notes' => $reason ?? $inspection->notes,
        ])->save();

        $this->audit->record($inspection, 'inspection.cancelled', $actor, (int) $inspection->order->buyer_org_id, $from, $inspection->status, $reason);

        return $inspection->refresh()->load(['order', 'provider']);
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function paginate(User $actor, array $filters): LengthAwarePaginator
    {
        $organizationIds = $this->access->organizations($actor)->pluck('id')->map(fn ($id) => (int) $id)->all();
        $limit = max(1, min((int) ($filters['limit'] ?? config('atutu.trades.list_limit', 30)), 100));

        return TradeInspection::query()
            ->with(['order', 'provider.organization', 'requester'])
            ->when(! empty($filters['status']), fn (Builder $query) => $query->where('status', $filters['status']))
            ->when(! empty($filters['order_id']), fn (Builder $query) => $query->where('order_id', (int) $filters['order_id']))
            ->when($organizationIds !== [], fn (Builder $query) => $query->whereHas('order', fn (Builder $inner) => $inner
                ->whereIn('buyer_org_id', $organizationIds)
                ->orWhereIn('seller_org_id', $organizationIds)))
            ->latest('id')
            ->paginate($limit);
    }

    /**
     * @return Collection<int, TradeInspectionProvider>
     */
    public function providers(?string $countryCode = null)
    {
        return TradeInspectionProvider::query()
            ->active()
            ->with('organization')
            ->when($countryCode !== null && $countryCode !== '', function (Builder $query) use ($countryCode): void {
                $country = strtoupper($countryCode);
                $query->where(fn (Builder $inner) => $inner
                    ->whereNull('coverage')
                    ->orWhereJsonContains('coverage', $country));
            })
            ->orderBy('name')
            ->get();
    }

    public function assertCanView(User $actor, TradeInspection $inspection): void
    {
        $this->access->assertCanViewOrder($actor, $inspection->order);
    }

    private function assertProviderActor(User $actor, TradeInspection $inspection): void
    {
        if ($this->access->isAdmin($actor)) {
            return;
        }

        $provider = $inspection->provider()->firstOrFail();
        $this->access->member($actor, $provider->organization()->firstOrFail());
    }

    private function assertScheduleWindow(string $value): Carbon
    {
        try {
            $at = Carbon::parse($value);
        } catch (\Throwable) {
            throw ValidationException::withMessages([
                'scheduled_at' => ['Enter a valid inspection date.'],
            ]);
        }

        $maxDays = max(0, (int) config('atutu.trades.inspections.max_schedule_days', 60));

        if ($at->isPast()) {
            throw ValidationException::withMessages([
                'scheduled_at' => ['Schedule the inspection in the future.'],
            ]);
        }

        if ($maxDays > 0 && $at->greaterThan(now()->addDays($maxDays))) {
            throw ValidationException::withMessages([
                'scheduled_at' => ['Inspections can be scheduled at most '.$maxDays.' days ahead.'],
            ]);
        }

        return $at;
    }

    private function nextNumber(): string
    {
        do {
            $number = 'TIN-'.now()->format('ymd').'-'.strtoupper(Str::random(6));
        } while (TradeInspection::query()->where('number', $number)->exists());

        return $number;
    }
}
