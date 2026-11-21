<?php

namespace App\Modules\HireMe\Services;

use App\Modules\HireMe\Models\HireInvoice;
use App\Modules\HireMe\Models\HireJobSession;
use App\Modules\HireMe\Models\HireProfile;
use App\Modules\HireMe\Models\HireReview;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Services\WalletService;

/**
 * Read-only earnings, commission and payout summary for a professional.
 */
class HireEarningsService
{
    public function __construct(private readonly WalletService $wallets)
    {
    }

    /**
     * @return array<string, mixed>
     */
    public function summary(User $user): array
    {
        $profile = HireProfile::query()->where('user_id', $user->id)->first();
        $currency = (string) ($profile?->currency ?: config('atutu.hire_me.currency', 'MMK'));

        $paidInvoices = HireInvoice::query()
            ->where('professional_id', $user->id)
            ->where('status', HireInvoice::STATUS_PAID);

        $commissionPending = (int) HireInvoice::query()
            ->where('professional_id', $user->id)
            ->where('status', '!=', HireInvoice::STATUS_VOID)
            ->where('commission_status', HireInvoice::COMMISSION_PENDING)
            ->sum('platform_fee');

        $awaitingConfirmation = (int) HireInvoice::query()
            ->where('professional_id', $user->id)
            ->where('status', HireInvoice::STATUS_PAYMENT_SENT)
            ->sum('total');

        $awaitingPayment = (int) HireInvoice::query()
            ->where('professional_id', $user->id)
            ->whereIn('status', [HireInvoice::STATUS_ISSUED, HireInvoice::STATUS_OVERDUE])
            ->sum('total');

        $recentInvoices = HireInvoice::query()
            ->with('serviceRequest')
            ->where('professional_id', $user->id)
            ->latest('id')
            ->limit(8)
            ->get()
            ->map(fn (HireInvoice $invoice): array => [
                'id' => $invoice->id,
                'number' => $invoice->number,
                'status' => $invoice->status,
                'currency' => $invoice->currency,
                'total' => (int) $invoice->total,
                'platform_fee' => (int) $invoice->platform_fee,
                'professional_payout' => (int) $invoice->professional_payout,
                'commission_status' => $invoice->commission_status,
                'paid_at' => optional($invoice->paid_at)->toIso8601String(),
                'issued_at' => optional($invoice->issued_at)->toIso8601String(),
                'request' => $invoice->serviceRequest === null ? null : [
                    'id' => $invoice->serviceRequest->id,
                    'code' => $invoice->serviceRequest->code,
                    'title' => $invoice->serviceRequest->title,
                ],
            ])
            ->values()
            ->all();

        $recentReviews = HireReview::query()
            ->with('customer')
            ->where('professional_id', $user->id)
            ->whereNull('hidden_at')
            ->latest('id')
            ->limit(5)
            ->get()
            ->map(fn (HireReview $review): array => [
                'id' => $review->id,
                'rating' => (int) $review->rating,
                'comment' => $review->comment,
                'tags' => is_array($review->tags) ? array_values($review->tags) : [],
                'created_at' => optional($review->created_at)->toIso8601String(),
                'customer' => $review->customer === null ? null : [
                    'id' => $review->customer->id,
                    'name' => $review->customer->displayName(),
                    'avatar_url' => $review->customer->avatar_url,
                ],
            ])
            ->values()
            ->all();

        $monthBuckets = [];

        foreach (range(5, 0) as $offset) {
            $month = now()->startOfMonth()->subMonths($offset);
            $monthBuckets[$month->format('Y-m')] = [
                'month' => $month->format('Y-m'),
                'label' => $month->format('M'),
                'earnings' => 0,
                'commission' => 0,
                'invoices' => 0,
            ];
        }

        (clone $paidInvoices)
            ->where('paid_at', '>=', now()->startOfMonth()->subMonths(5))
            ->get(['paid_at', 'total', 'platform_fee', 'professional_payout'])
            ->each(function (HireInvoice $invoice) use (&$monthBuckets): void {
                $key = optional($invoice->paid_at)->format('Y-m');

                if ($key === null || ! isset($monthBuckets[$key])) {
                    return;
                }

                $monthBuckets[$key]['earnings'] += (int) $invoice->professional_payout;
                $monthBuckets[$key]['commission'] += (int) $invoice->platform_fee;
                $monthBuckets[$key]['invoices']++;
            });

        return [
            'has_profile' => $profile !== null,
            'profile' => $profile === null ? null : [
                'id' => $profile->id,
                'status' => $profile->status,
                'profession' => $profile->profession,
                'is_online' => (bool) $profile->is_online,
            ],
            'currency' => $currency,
            'wallet' => $this->wallets->summary($user),
            'blocked' => [
                'is_blocked' => $profile?->isJobsBlocked() ?? false,
                'blocked_at' => optional($profile?->jobs_blocked_at)->toIso8601String(),
                'reason' => $profile?->jobs_blocked_reason,
                'credit_limit' => (int) config('atutu.hire_me.commission_credit_limit', 50000),
                'commission_owed' => $commissionPending,
            ],
            'totals' => [
                'lifetime_earnings' => (int) (clone $paidInvoices)->sum('professional_payout'),
                'gross_settled' => (int) (clone $paidInvoices)->sum('total'),
                'commission_paid' => (int) (clone $paidInvoices)->sum('platform_fee'),
                'commission_pending' => $commissionPending,
                'awaiting_confirmation' => $awaitingConfirmation,
                'awaiting_payment' => $awaitingPayment,
                'jobs_completed' => (int) ($profile?->jobs_completed ?? 0),
                'rating_avg' => (float) ($profile?->rating_avg ?? 0),
                'ratings_count' => (int) ($profile?->ratings_count ?? 0),
                'settled_sessions' => HireJobSession::query()
                    ->where('professional_id', $user->id)
                    ->where('status', HireJobSession::STATUS_SETTLED)
                    ->count(),
                'total_sessions' => HireJobSession::query()
                    ->where('professional_id', $user->id)
                    ->count(),
            ],
            'monthly' => array_values($monthBuckets),
            'recent_invoices' => $recentInvoices,
            'recent_reviews' => $recentReviews,
        ];
    }
}
