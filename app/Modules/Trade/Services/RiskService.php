<?php

namespace App\Modules\Trade\Services;

use App\Modules\Trade\Models\TradeDispute;
use App\Modules\Trade\Models\TradeOrder;
use App\Modules\Trade\Models\TradeOrganization;
use App\Modules\Trade\Models\TradeRiskFlag;
use App\Modules\Trade\Models\TradeScreeningResult;
use App\Modules\Users\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Rule-based transaction risk. Flags are advisory records for the compliance
 * queue; they never mutate order state or money.
 */
class RiskService
{
    public function __construct(
        private readonly TradeAuditService $audit,
        private readonly SanctionsService $sanctions,
    ) {}

    /**
     * @return Collection<int, TradeRiskFlag>
     */
    public function evaluateOrder(User $actor, TradeOrder $order): Collection
    {
        $order->loadMissing(['buyerOrg', 'sellerOrg']);

        $organizations = array_filter([
            'buyer' => $order->buyerOrg,
            'seller' => $order->sellerOrg,
        ]);

        $created = collect();

        $highValue = max(0, (int) config('atutu.trades.risk.high_value_threshold', 50000000));

        if ($highValue > 0 && (int) $order->total >= $highValue) {
            $this->flag($actor, $order, TradeRiskFlag::SIGNAL_HIGH_VALUE, TradeRiskFlag::SEVERITY_HIGH, [
                'total' => (int) $order->total,
                'threshold' => $highValue,
                'currency' => $order->currency,
            ], $created);
        }

        $newThreshold = max(0, (int) config('atutu.trades.risk.new_counterparty_orders', 1));

        foreach ($organizations as $role => $organization) {
            if ($organization === null) {
                continue;
            }

            if (! $organization->canTrade()) {
                $this->flag($actor, $order, TradeRiskFlag::SIGNAL_UNVERIFIED_COUNTERPARTY, TradeRiskFlag::SEVERITY_MEDIUM, [
                    'role' => $role,
                    'organization_id' => $organization->id,
                    'verification_status' => $organization->verification_status,
                ], $created);
            }

            if ((int) $organization->orders_count < $newThreshold) {
                $this->flag($actor, $order, TradeRiskFlag::SIGNAL_NEW_COUNTERPARTY, TradeRiskFlag::SEVERITY_LOW, [
                    'role' => $role,
                    'organization_id' => $organization->id,
                    'orders_count' => (int) $organization->orders_count,
                ], $created);
            }

            $openDisputes = TradeDispute::query()
                ->whereIn('status', TradeDispute::OPEN_STATUSES)
                ->whereHas('order', fn (Builder $query) => $query
                    ->where('buyer_org_id', $organization->id)
                    ->orWhere('seller_org_id', $organization->id))
                ->count();

            if ($openDisputes > 0) {
                $this->flag($actor, $order, TradeRiskFlag::SIGNAL_OPEN_DISPUTES, TradeRiskFlag::SEVERITY_MEDIUM, [
                    'role' => $role,
                    'organization_id' => $organization->id,
                    'open_disputes' => $openDisputes,
                ], $created);
            }

            $screening = $this->sanctions->screenOrganization($actor, $organization);

            if ($screening->status === TradeScreeningResult::STATUS_POTENTIAL) {
                $this->flag($actor, $order, TradeRiskFlag::SIGNAL_SANCTIONS_MATCH, TradeRiskFlag::SEVERITY_HIGH, [
                    'role' => $role,
                    'organization_id' => $organization->id,
                    'screening_id' => $screening->id,
                    'score' => $screening->score,
                    'stage' => 'potential',
                ], $created);
            }
        }

        $rapidThreshold = max(2, (int) config('atutu.trades.risk.rapid_repeat_orders', 5));
        $rapidHours = max(1, (int) config('atutu.trades.risk.rapid_repeat_hours', 24));

        if ($order->buyer_org_id !== null && $order->seller_org_id !== null) {
            $recent = TradeOrder::query()
                ->where('buyer_org_id', $order->buyer_org_id)
                ->where('seller_org_id', $order->seller_org_id)
                ->where('created_at', '>=', now()->subHours($rapidHours))
                ->count();

            if ($recent >= $rapidThreshold) {
                $this->flag($actor, $order, TradeRiskFlag::SIGNAL_RAPID_REPEAT, TradeRiskFlag::SEVERITY_MEDIUM, [
                    'orders' => $recent,
                    'window_hours' => $rapidHours,
                ], $created);
            }
        }

        return $created;
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function queue(array $filters): LengthAwarePaginator
    {
        $limit = max(1, min((int) ($filters['limit'] ?? config('atutu.trades.list_limit', 30)), 100));

        return TradeRiskFlag::query()
            ->with(['organization', 'resolver'])
            ->when(! empty($filters['status']), fn (Builder $query) => $query->where('status', $filters['status']))
            ->when(! empty($filters['severity']), fn (Builder $query) => $query->where('severity', $filters['severity']))
            ->when(! empty($filters['signal']), fn (Builder $query) => $query->where('signal', $filters['signal']))
            ->when(! empty($filters['organization_id']), fn (Builder $query) => $query->where('organization_id', (int) $filters['organization_id']))
            ->orderByRaw("CASE severity WHEN 'critical' THEN 0 WHEN 'high' THEN 1 WHEN 'medium' THEN 2 ELSE 3 END")
            ->latest('id')
            ->paginate($limit);
    }

    public function resolve(User $actor, TradeRiskFlag $flag, string $status, ?string $note = null): TradeRiskFlag
    {
        if (! in_array($status, [TradeRiskFlag::STATUS_CLEARED, TradeRiskFlag::STATUS_CONFIRMED], true)) {
            throw ValidationException::withMessages([
                'status' => ['Choose cleared or confirmed.'],
            ]);
        }

        if (! $flag->isOpen()) {
            throw ValidationException::withMessages([
                'flag' => ['Only an open risk flag can be resolved.'],
            ]);
        }

        $flag->forceFill([
            'status' => $status,
            'resolved_by' => $actor->id,
            'resolved_at' => now(),
            'resolution_note' => $note,
        ])->save();

        $this->audit->record($flag, 'risk.resolved', $actor, $flag->organization_id, TradeRiskFlag::STATUS_OPEN, $status, $note);

        if ($status === TradeRiskFlag::STATUS_CONFIRMED && $flag->subject_type !== null) {
            TradeOrganization::query()
                ->whereKey($flag->organization_id)
                ->each(fn (TradeOrganization $organization) => $this->audit->record(
                    $organization,
                    'organization.risk_confirmed',
                    $actor,
                    (int) $organization->id,
                    null,
                    null,
                    $note,
                    ['signal' => $flag->signal, 'flag_id' => $flag->id],
                ));
        }

        return $flag->refresh()->load(['organization', 'resolver']);
    }

    /**
     * @return array{open: int, critical: int, high: int, confirmed_today: int}
     */
    public function summary(): array
    {
        return [
            'open' => TradeRiskFlag::query()->open()->count(),
            'critical' => TradeRiskFlag::query()->open()->where('severity', TradeRiskFlag::SEVERITY_CRITICAL)->count(),
            'high' => TradeRiskFlag::query()->open()->where('severity', TradeRiskFlag::SEVERITY_HIGH)->count(),
            'confirmed_today' => TradeRiskFlag::query()
                ->where('status', TradeRiskFlag::STATUS_CONFIRMED)
                ->where('resolved_at', '>=', now()->startOfDay())
                ->count(),
        ];
    }

    /**
     * @param  array<string, mixed>  $details
     * @param  Collection<int, TradeRiskFlag>  $created
     */
    private function flag(
        User $actor,
        TradeOrder $order,
        string $signal,
        string $severity,
        array $details,
        Collection $created,
    ): void {
        $exists = TradeRiskFlag::query()
            ->where('subject_type', $order->getMorphClass())
            ->where('subject_id', $order->getKey())
            ->where('signal', $signal)
            ->where('status', TradeRiskFlag::STATUS_OPEN)
            ->exists();

        if ($exists) {
            return;
        }

        $flag = TradeRiskFlag::query()->create([
            'subject_type' => $order->getMorphClass(),
            'subject_id' => $order->getKey(),
            'organization_id' => $order->seller_org_id,
            'signal' => $signal,
            'severity' => $severity,
            'status' => TradeRiskFlag::STATUS_OPEN,
            'details' => $details + ['order_number' => $order->number],
        ]);

        $this->audit->record($flag, 'risk.flagged', $actor, $order->seller_org_id, null, TradeRiskFlag::STATUS_OPEN, null, [
            'signal' => $signal,
            'severity' => $severity,
        ]);

        $created->push($flag);
    }
}
