<?php

namespace App\Modules\HireMe\Services;

use App\Modules\HireMe\Models\HireInvoice;
use App\Modules\HireMe\Models\HireJobSession;
use App\Modules\HireMe\Models\HireOffer;
use App\Modules\HireMe\Models\HireProfession;
use App\Modules\HireMe\Models\HireProfile;
use App\Modules\HireMe\Models\HireReview;
use App\Modules\HireMe\Models\HireServiceRequest;

/**
 * Aggregate counters used by the HireMe administration console.
 *
 * Money fields are only summed from non-void invoices so voided paperwork
 * never inflates revenue, receivables or payouts.
 */
class HireAdminMetrics
{
    /**
     * @return array<string, int|float>
     */
    public function overview(): array
    {
        $today = now()->startOfDay();

        return [
            'profiles' => HireProfile::query()->count(),
            'approved_profiles' => HireProfile::query()
                ->where('status', HireProfile::STATUS_APPROVED)
                ->count(),
            'pending_profiles' => HireProfile::query()
                ->where('status', HireProfile::STATUS_PENDING)
                ->count(),
            'suspended_profiles' => HireProfile::query()
                ->where('status', HireProfile::STATUS_SUSPENDED)
                ->count(),
            'online_profiles' => HireProfile::query()->where('is_online', true)->count(),
            'available_profiles' => HireProfile::query()
                ->where('status', HireProfile::STATUS_APPROVED)
                ->where('is_online', true)
                ->where('available_now', true)
                ->count(),
            'blocked_profiles' => HireProfile::query()->whereNotNull('jobs_blocked_at')->count(),

            'open_requests' => HireServiceRequest::query()->open()->count(),
            'active_jobs' => HireServiceRequest::query()
                ->whereIn('status', [
                    HireServiceRequest::STATUS_ASSIGNED,
                    HireServiceRequest::STATUS_EN_ROUTE,
                    HireServiceRequest::STATUS_ARRIVED,
                    HireServiceRequest::STATUS_IN_PROGRESS,
                ])
                ->count(),
            'work_completed_requests' => HireServiceRequest::query()
                ->whereIn('status', [
                    HireServiceRequest::STATUS_WORK_COMPLETED,
                    HireServiceRequest::STATUS_AWAITING_PAYMENT,
                    HireServiceRequest::STATUS_PAYMENT_PENDING,
                ])
                ->count(),
            'disputed_requests' => HireServiceRequest::query()
                ->where('status', HireServiceRequest::STATUS_DISPUTED)
                ->count(),
            'completed_requests' => HireServiceRequest::query()
                ->where('status', HireServiceRequest::STATUS_COMPLETED)
                ->count(),
            'cancelled_requests' => HireServiceRequest::query()
                ->where('status', HireServiceRequest::STATUS_CANCELLED)
                ->count(),
            'expired_requests' => HireServiceRequest::query()
                ->where('status', HireServiceRequest::STATUS_EXPIRED)
                ->count(),
            'requests_today' => HireServiceRequest::query()
                ->where('created_at', '>=', $today)
                ->count(),

            'offers_total' => HireOffer::query()->count(),
            'pending_offers' => HireOffer::query()
                ->where('status', HireOffer::STATUS_PENDING)
                ->where(fn ($query) => $query
                    ->whereNull('expires_at')
                    ->orWhere('expires_at', '>', now()))
                ->count(),
            'expiring_offers' => HireOffer::query()->expiringSoon()->count(),
            'accepted_offers' => HireOffer::query()
                ->where('status', HireOffer::STATUS_ACCEPTED)
                ->count(),
            'offer_acceptance_rate' => $this->acceptanceRate(),

            'sessions_total' => HireJobSession::query()->count(),
            'scheduled_sessions' => HireJobSession::query()
                ->where('status', HireJobSession::STATUS_SCHEDULED)
                ->count(),
            'live_sessions' => HireJobSession::query()
                ->whereIn('status', [
                    HireJobSession::STATUS_IN_PROGRESS,
                    HireJobSession::STATUS_REWORK_REQUESTED,
                ])
                ->count(),
            'sessions_awaiting_approval' => HireJobSession::query()
                ->where('status', HireJobSession::STATUS_WORK_COMPLETED)
                ->count(),
            'sessions_awaiting_payment' => HireJobSession::query()
                ->whereIn('status', [
                    HireJobSession::STATUS_APPROVED,
                    HireJobSession::STATUS_PAYMENT_PENDING,
                ])
                ->count(),
            'settled_sessions' => HireJobSession::query()
                ->where('status', HireJobSession::STATUS_SETTLED)
                ->count(),
            'sessions_today' => HireJobSession::query()
                ->whereBetween('scheduled_start_at', [$today, $today->copy()->endOfDay()])
                ->count(),

            'invoices_total' => HireInvoice::query()
                ->where('status', '!=', HireInvoice::STATUS_VOID)
                ->count(),
            'open_invoices' => HireInvoice::query()->open()->count(),
            'overdue_invoices' => HireInvoice::query()->overdue()->count(),
            'disputed_invoices' => HireInvoice::query()
                ->where('status', HireInvoice::STATUS_DISPUTED)
                ->count(),
            'paid_invoices' => HireInvoice::query()
                ->where('status', HireInvoice::STATUS_PAID)
                ->count(),
            'void_invoices' => HireInvoice::query()
                ->where('status', HireInvoice::STATUS_VOID)
                ->count(),

            'gross_invoiced' => $this->invoiceSum('total'),
            'gross_collected' => $this->invoiceSum('total', HireInvoice::STATUS_PAID),
            'outstanding' => $this->outstanding(),
            'commission_earned' => $this->invoiceSum('platform_fee', HireInvoice::STATUS_PAID),
            'commission_pending' => (int) HireInvoice::query()
                ->where('status', '!=', HireInvoice::STATUS_VOID)
                ->where('commission_status', HireInvoice::COMMISSION_PENDING)
                ->sum('platform_fee'),
            'commission_waived' => (int) HireInvoice::query()
                ->where('status', '!=', HireInvoice::STATUS_VOID)
                ->where('commission_status', HireInvoice::COMMISSION_WAIVED)
                ->sum('platform_fee'),
            'payouts' => $this->invoiceSum('professional_payout', HireInvoice::STATUS_PAID),
            'posting_fees' => (int) HireServiceRequest::query()->sum('posting_fee'),
            'escrow_held' => (int) HireServiceRequest::query()
                ->where('payment_timing', HireServiceRequest::PAYMENT_TIMING_ESCROW)
                ->where('payment_status', HireServiceRequest::PAYMENT_HELD)
                ->sum('agreed_amount'),

            'reviews_total' => HireReview::query()->count(),
            'reviews_hidden' => HireReview::query()->whereNotNull('hidden_at')->count(),
            'reviews_public' => HireReview::query()
                ->where('is_public', true)
                ->whereNull('hidden_at')
                ->count(),
            'rating_avg' => round((float) HireReview::query()->whereNull('hidden_at')->avg('rating'), 2),
        ];
    }

    /**
     * @return list<array{profession: string, label: string, total: int}>
     */
    public function professionBreakdown(int $limit = 8): array
    {
        $rows = HireProfile::query()
            ->selectRaw('profession, COUNT(*) as total')
            ->where('status', HireProfile::STATUS_APPROVED)
            ->groupBy('profession')
            ->orderByDesc('total')
            ->limit($limit)
            ->pluck('total', 'profession');

        $labels = HireProfession::query()->pluck('name_en', 'code');

        return $rows
            ->map(fn ($total, string $code): array => [
                'profession' => $code,
                'label' => (string) ($labels[$code] ?? ucfirst(str_replace('_', ' ', $code))),
                'total' => (int) $total,
            ])
            ->values()
            ->all();
    }

    /**
     * @return list<array{rating: int, total: int}>
     */
    public function ratingDistribution(): array
    {
        $counts = HireReview::query()
            ->whereNull('hidden_at')
            ->selectRaw('rating, COUNT(*) as total')
            ->groupBy('rating')
            ->pluck('total', 'rating');

        return collect([5, 4, 3, 2, 1])
            ->map(fn (int $rating): array => [
                'rating' => $rating,
                'total' => (int) ($counts[$rating] ?? 0),
            ])
            ->all();
    }

    private function invoiceSum(string $column, ?string $status = null): int
    {
        return (int) HireInvoice::query()
            ->when(
                $status !== null,
                fn ($query) => $query->where('status', $status),
                fn ($query) => $query->where('status', '!=', HireInvoice::STATUS_VOID),
            )
            ->sum($column);
    }

    private function outstanding(): int
    {
        return (int) HireInvoice::query()
            ->whereIn('status', [
                HireInvoice::STATUS_ISSUED,
                HireInvoice::STATUS_PAYMENT_SENT,
                HireInvoice::STATUS_OVERDUE,
                HireInvoice::STATUS_DISPUTED,
            ])
            ->sum('total');
    }

    private function acceptanceRate(): float
    {
        $decided = HireOffer::query()
            ->whereIn('status', [
                HireOffer::STATUS_ACCEPTED,
                HireOffer::STATUS_REJECTED,
                HireOffer::STATUS_WITHDRAWN,
                HireOffer::STATUS_EXPIRED,
                HireOffer::STATUS_SUPERSEDED,
            ])
            ->count();

        if ($decided === 0) {
            return 0.0;
        }

        $accepted = HireOffer::query()
            ->where('status', HireOffer::STATUS_ACCEPTED)
            ->count();

        return round(($accepted / $decided) * 100, 1);
    }
}
