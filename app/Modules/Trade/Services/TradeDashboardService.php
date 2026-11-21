<?php

namespace App\Modules\Trade\Services;

use App\Modules\Trade\Models\TradeAuditEvent;
use App\Modules\Trade\Models\TradeFavorite;
use App\Modules\Trade\Models\TradeNegotiation;
use App\Modules\Trade\Models\TradeOrganization;
use App\Modules\Trade\Models\TradeProduct;
use App\Modules\Trade\Models\TradeQuote;
use App\Modules\Trade\Models\TradeRfq;
use App\Modules\Trade\Models\TradeRfqInvite;
use App\Modules\Trade\Support\TradeMoney;
use App\Modules\Users\Models\User;

class TradeDashboardService
{
    public function overview(User $user, ?TradeOrganization $organization): array
    {
        return [
            'organization' => $organization === null ? null : [
                'id' => $organization->id,
                'name' => $organization->name,
                'slug' => $organization->slug,
                'verification_status' => $organization->verification_status,
                'tier' => $organization->tier,
                'is_verified' => $organization->isVerified(),
            ],
            'currency' => TradeMoney::currency(),
            'currency_exponent' => TradeMoney::exponent(),
            'buyer' => $this->buyerSummary($organization),
            'supplier' => $this->supplierSummary($organization),
            'favorites_count' => TradeFavorite::query()->where('user_id', $user->id)->count(),
            'recent_activity' => $this->recentActivity($organization),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function buyerSummary(?TradeOrganization $organization): array
    {
        if ($organization === null) {
            return $this->emptyBuyerSummary();
        }

        $rfqIds = TradeRfq::query()
            ->where('buyer_org_id', $organization->id)
            ->pluck('id');

        $openStatuses = [TradeRfq::STATUS_OPEN, TradeRfq::STATUS_QUOTING, TradeRfq::STATUS_NEGOTIATING];

        $quotes = TradeQuote::query()->whereIn('rfq_id', $rfqIds);

        return [
            'rfqs_total' => $rfqIds->count(),
            'rfqs_open' => TradeRfq::query()
                ->where('buyer_org_id', $organization->id)
                ->whereIn('status', $openStatuses)
                ->count(),
            'rfqs_under_review' => TradeRfq::query()
                ->where('buyer_org_id', $organization->id)
                ->where('status', TradeRfq::STATUS_UNDER_REVIEW)
                ->count(),
            'rfqs_awarded' => TradeRfq::query()
                ->where('buyer_org_id', $organization->id)
                ->where('status', TradeRfq::STATUS_AWARDED)
                ->count(),
            'quotes_received' => (clone $quotes)
                ->whereIn('status', [TradeQuote::STATUS_SENT, TradeQuote::STATUS_REVISED])
                ->count(),
            'negotiations_active' => TradeNegotiation::query()
                ->where('buyer_org_id', $organization->id)
                ->whereIn('status', [TradeNegotiation::STATUS_OPEN, TradeNegotiation::STATUS_COUNTER_OFFERED])
                ->count(),
            'awarded_value' => $this->valueByCurrency(
                (clone $quotes)
                    ->where('status', TradeQuote::STATUS_ACCEPTED)
                    ->selectRaw('currency, SUM(total_amount) as total')
                    ->groupBy('currency')
                    ->get(),
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function supplierSummary(?TradeOrganization $organization): array
    {
        if ($organization === null) {
            return $this->emptySupplierSummary();
        }

        $quotes = TradeQuote::query()->where('supplier_org_id', $organization->id);

        return [
            'invitations_pending' => TradeRfqInvite::query()
                ->where('supplier_org_id', $organization->id)
                ->whereIn('status', [TradeRfqInvite::STATUS_INVITED, TradeRfqInvite::STATUS_VIEWED])
                ->count(),
            'quotes_sent' => (clone $quotes)
                ->whereIn('status', [TradeQuote::STATUS_SENT, TradeQuote::STATUS_REVISED])
                ->count(),
            'quotes_accepted' => (clone $quotes)
                ->where('status', TradeQuote::STATUS_ACCEPTED)
                ->count(),
            'negotiations_active' => TradeNegotiation::query()
                ->where('supplier_org_id', $organization->id)
                ->whereIn('status', [TradeNegotiation::STATUS_OPEN, TradeNegotiation::STATUS_COUNTER_OFFERED])
                ->count(),
            'products_active' => TradeProduct::query()
                ->where('organization_id', $organization->id)
                ->where('status', TradeProduct::STATUS_ACTIVE)
                ->count(),
            'won_value' => $this->valueByCurrency(
                (clone $quotes)
                    ->where('status', TradeQuote::STATUS_ACCEPTED)
                    ->selectRaw('currency, SUM(total_amount) as total')
                    ->groupBy('currency')
                    ->get(),
            ),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function recentActivity(?TradeOrganization $organization, int $limit = 12): array
    {
        if ($organization === null) {
            return [];
        }

        return TradeAuditEvent::query()
            ->with('actor')
            ->where('organization_id', $organization->id)
            ->latest('id')
            ->limit(max(1, $limit))
            ->get()
            ->map(fn (TradeAuditEvent $event) => [
                'id' => $event->id,
                'action' => $event->action,
                'from_status' => $event->from_status,
                'to_status' => $event->to_status,
                'actor' => $event->actor === null ? null : [
                    'id' => $event->actor->id,
                    'name' => $event->actor->displayName(),
                ],
                'created_at' => optional($event->created_at)->toIso8601String(),
            ])
            ->all();
    }

    /**
     * @return array<string, int>
     */
    private function valueByCurrency(iterable $rows): array
    {
        $values = [];

        foreach ($rows as $row) {
            $currency = (string) ($row->currency ?? TradeMoney::currency());
            $values[$currency] = (int) ($row->total ?? 0);
        }

        return $values;
    }

    /**
     * @return array<string, mixed>
     */
    private function emptyBuyerSummary(): array
    {
        return [
            'rfqs_total' => 0,
            'rfqs_open' => 0,
            'rfqs_under_review' => 0,
            'rfqs_awarded' => 0,
            'quotes_received' => 0,
            'negotiations_active' => 0,
            'awarded_value' => [],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function emptySupplierSummary(): array
    {
        return [
            'invitations_pending' => 0,
            'quotes_sent' => 0,
            'quotes_accepted' => 0,
            'negotiations_active' => 0,
            'products_active' => 0,
            'won_value' => [],
        ];
    }
}
