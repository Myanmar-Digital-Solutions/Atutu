<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\InteractsWithAdminPanel;
use App\Modules\HireMe\Models\HireInvoice;
use App\Modules\HireMe\Models\HireJobSession;
use App\Modules\HireMe\Models\HireOffer;
use App\Modules\HireMe\Models\HireProfession;
use App\Modules\HireMe\Models\HireProfile;
use App\Modules\HireMe\Models\HireRequestEvent;
use App\Modules\HireMe\Models\HireReview;
use App\Modules\HireMe\Models\HireServiceRequest;
use App\Modules\HireMe\Services\HireAdminMetrics;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminHireMeController extends Controller
{
    use InteractsWithAdminPanel;

    public function index(Request $request, HireAdminMetrics $metrics): View
    {
        $status = (string) $request->query('status', '');
        $profession = (string) $request->query('profession', '');
        $search = trim((string) $request->query('q', ''));

        $profiles = HireProfile::query()
            ->with('user')
            ->when(
                in_array($status, HireProfile::STATUSES, true),
                fn (Builder $query) => $query->where('status', $status),
            )
            ->when($profession !== '', fn (Builder $query) => $query->where('profession', $profession))
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $query) use ($search): void {
                    $query->where('profession', 'like', '%'.$search.'%')
                        ->orWhere('headline', 'like', '%'.$search.'%')
                        ->orWhere('business_name', 'like', '%'.$search.'%')
                        ->orWhere('license_number', 'like', '%'.$search.'%')
                        ->orWhereHas('user', fn (Builder $user) => $user
                            ->where('name', 'like', '%'.$search.'%')
                            ->orWhere('phone', 'like', '%'.$search.'%'));
                });
            })
            ->orderByRaw("case when status = 'pending' then 0 else 1 end")
            ->latest('id')
            ->paginate(100)
            ->withQueryString();

        $overview = $metrics->overview();

        $pendingProfiles = HireProfile::query()
            ->with('user')
            ->where('status', HireProfile::STATUS_PENDING)
            ->oldest('id')
            ->limit(5)
            ->get();

        $disputedInvoices = HireInvoice::query()
            ->with(['serviceRequest', 'customer', 'professional'])
            ->where('status', HireInvoice::STATUS_DISPUTED)
            ->latest('disputed_at')
            ->limit(5)
            ->get();

        $overdueInvoices = HireInvoice::query()
            ->with(['serviceRequest', 'customer', 'professional'])
            ->overdue()
            ->orderBy('due_at')
            ->limit(5)
            ->get();

        $blockedProfiles = HireProfile::query()
            ->with('user')
            ->whereNotNull('jobs_blocked_at')
            ->latest('jobs_blocked_at')
            ->limit(5)
            ->get();

        $expiringOffers = HireOffer::query()
            ->with(['request', 'professional', 'profile'])
            ->expiringSoon(120)
            ->orderBy('expires_at')
            ->limit(5)
            ->get();

        $recentRequests = HireServiceRequest::query()
            ->with(['customer', 'professional', 'profile.user'])
            ->latest('id')
            ->limit(8)
            ->get();

        $recentEvents = HireRequestEvent::query()
            ->with(['actor', 'serviceRequest'])
            ->latest('id')
            ->limit(8)
            ->get();

        $requestSeries = $this->dailySeries($request, 'hire_service_requests', 'created_at', 'COUNT(*)', 14);
        $invoiceSeries = $this->dailySeries(
            $request,
            'hire_invoices',
            'paid_at',
            'COALESCE(SUM(total), 0)',
            14,
            fn ($query) => $query->where('status', HireInvoice::STATUS_PAID),
        );

        return view('admin.hireme.index', [
            'profiles' => $profiles,
            'stats' => $overview,
            'status' => $status,
            'profession' => $profession,
            'search' => $search,
            'professions' => HireProfession::query()->ordered()->get(),
            'pendingProfiles' => $pendingProfiles,
            'disputedInvoices' => $disputedInvoices,
            'overdueInvoices' => $overdueInvoices,
            'blockedProfiles' => $blockedProfiles,
            'expiringOffers' => $expiringOffers,
            'recentRequests' => $recentRequests,
            'recentEvents' => $recentEvents,
            'professionBreakdown' => $metrics->professionBreakdown(8),
            'ratingDistribution' => $metrics->ratingDistribution(),
            'requestSeries' => $requestSeries,
            'invoiceSeries' => $invoiceSeries,
            'config' => [
                'commission_bps' => (int) config('atutu.hire_me.commission_bps', 1000),
                'commission_credit_limit' => (int) config('atutu.hire_me.commission_credit_limit', 50000),
                'invoice_due_days' => (int) config('atutu.hire_me.invoice_due_days', 7),
                'review_window_days' => (int) config('atutu.hire_me.review_window_days', 30),
                'payment_channels' => (array) config('atutu.hire_me.payment_channels', []),
            ],
        ]);
    }

    public function requests(Request $request): View
    {
        $filters = $this->requestFilters($request);

        $requests = $this->requestQuery($request)
            ->with(['customer', 'professional', 'profile.user'])
            ->withCount(['offers', 'sessions', 'invoices'])
            ->latest('id')
            ->paginate(100)
            ->withQueryString();

        $metrics = app(HireAdminMetrics::class);

        return view('admin.hireme.requests', [
            'requests' => $requests,
            'stats' => $metrics->overview(),
            'filters' => $filters,
            'status' => $filters['status'],
            'payment' => $filters['payment'],
            'profession' => $filters['profession'],
            'search' => $filters['search'],
            'professions' => HireProfession::query()->ordered()->get(),
        ]);
    }

    public function exportRequests(Request $request): StreamedResponse
    {
        $rows = $this->requestQuery($request)
            ->with(['customer', 'professional'])
            ->latest('id')
            ->limit(5000)
            ->cursor()
            ->map(fn (HireServiceRequest $serviceRequest): array => [
                $serviceRequest->code,
                $serviceRequest->title,
                $serviceRequest->profession,
                $serviceRequest->status,
                $serviceRequest->payment_status,
                $serviceRequest->urgency,
                (int) $serviceRequest->agreed_amount,
                $serviceRequest->currency,
                $serviceRequest->customer?->displayName(),
                $serviceRequest->customer?->phone,
                $serviceRequest->professional?->displayName(),
                optional($serviceRequest->created_at)->toDateTimeString(),
            ]);

        return $this->csvDownload('hireme-requests-'.now()->format('Ymd-His').'.csv', [
            'Code',
            'Title',
            'Profession',
            'Status',
            'Payment',
            'Urgency',
            'Agreed amount',
            'Currency',
            'Customer',
            'Customer phone',
            'Professional',
            'Created at',
        ], $rows);
    }

    public function showRequest(HireServiceRequest $serviceRequest): View
    {
        $serviceRequest->load([
            'customer',
            'professional',
            'profile.user',
            'professionDefinition',
            'conversation',
            'bids.professional',
            'bids.profile',
            'acceptedBid.professional',
            'acceptedOffer.professional',
            'acceptedOffer.profile',
            'offers.professional',
            'offers.profile',
            'offers.creator',
            'events.actor',
            'events.session',
            'invoices.sessions',
            'invoices.review',
            'invoices.payment',
            'sessions.offer',
            'sessions.professional',
            'sessions.invoices',
            'reviews.customer',
            'reviews.invoice',
            'reviews.hiddenBy',
        ]);

        return view('admin.hireme.request', [
            'serviceRequest' => $serviceRequest,
            'config' => [
                'commission_bps' => (int) config('atutu.hire_me.commission_bps', 1000),
                'invoice_due_days' => (int) config('atutu.hire_me.invoice_due_days', 7),
            ],
        ]);
    }

    public function showProfile(HireProfile $profile): View
    {
        $profile->load(['user', 'professionDefinition']);

        $recentJobs = HireServiceRequest::query()
            ->with(['customer'])
            ->where('hire_profile_id', $profile->id)
            ->latest('id')
            ->limit(10)
            ->get();

        $recentSessions = HireJobSession::query()
            ->with(['request', 'invoices'])
            ->where('professional_id', $profile->user_id)
            ->latest('id')
            ->limit(10)
            ->get();

        $recentInvoices = HireInvoice::query()
            ->with(['serviceRequest', 'customer'])
            ->where('professional_id', $profile->user_id)
            ->latest('id')
            ->limit(10)
            ->get();

        $recentReviews = HireReview::query()
            ->with(['customer', 'invoice', 'hiddenBy'])
            ->where('professional_id', $profile->user_id)
            ->latest('id')
            ->limit(10)
            ->get();

        $summary = [
            'requests' => HireServiceRequest::query()->where('hire_profile_id', $profile->id)->count(),
            'open' => HireServiceRequest::query()
                ->where('hire_profile_id', $profile->id)
                ->where('status', HireServiceRequest::STATUS_OPEN)
                ->count(),
            'completed' => HireServiceRequest::query()
                ->where('hire_profile_id', $profile->id)
                ->where('status', HireServiceRequest::STATUS_COMPLETED)
                ->count(),
            'payouts' => (int) HireInvoice::query()
                ->where('professional_id', $profile->user_id)
                ->where('status', HireInvoice::STATUS_PAID)
                ->sum('professional_payout'),
            'invoices' => HireInvoice::query()
                ->where('professional_id', $profile->user_id)
                ->where('status', '!=', HireInvoice::STATUS_VOID)
                ->count(),
            'outstanding' => (int) HireInvoice::query()
                ->where('professional_id', $profile->user_id)
                ->open()
                ->sum('total'),
            'commission_owed' => (int) HireInvoice::query()
                ->where('professional_id', $profile->user_id)
                ->where('status', '!=', HireInvoice::STATUS_VOID)
                ->where('commission_status', HireInvoice::COMMISSION_PENDING)
                ->sum('platform_fee'),
            'sessions' => HireJobSession::query()
                ->where('professional_id', $profile->user_id)
                ->count(),
            'reviews' => HireReview::query()
                ->where('professional_id', $profile->user_id)
                ->whereNull('hidden_at')
                ->count(),
        ];

        $wallet = null;
        $walletTransactions = collect();

        if ($profile->user !== null) {
            $wallets = app(WalletService::class);
            $wallet = $wallets->summary($profile->user);
            $walletTransactions = WalletTransaction::query()
                ->where('wallet_id', $wallets->wallet($profile->user)->id)
                ->latest('id')
                ->limit(6)
                ->get();
        }

        return view('admin.hireme.profile', [
            'profile' => $profile,
            'recentJobs' => $recentJobs,
            'recentSessions' => $recentSessions,
            'recentInvoices' => $recentInvoices,
            'recentReviews' => $recentReviews,
            'summary' => $summary,
            'wallet' => $wallet,
            'walletTransactions' => $walletTransactions,
            'professions' => HireProfession::query()->ordered()->get(),
        ]);
    }

    public function updateProfile(
        Request $request,
        HireProfile $profile,
        AuditLogger $audit,
        NotificationService $notifications,
    ): RedirectResponse {
        $validated = $request->validate([
            'provider_type' => ['required', Rule::in(HireProfile::PROVIDER_TYPES)],
            'profession' => ['required', Rule::exists('hire_professions', 'code')],
            'headline' => ['required', 'string', 'max:120'],
            'bio' => ['nullable', 'string', 'max:4000'],
            'business_name' => ['nullable', 'string', 'max:160'],
            'license_number' => ['nullable', 'string', 'max:80'],
            'credentials' => ['nullable', 'string', 'max:4000'],
            'hourly_rate' => ['required', 'integer', 'min:0', 'max:10000000'],
            'currency' => ['required', 'string', 'size:3'],
            'experience_years' => ['required', 'integer', 'min:0', 'max:70'],
            'service_radius_km' => ['required', 'integer', 'min:1', 'max:100'],
            'base_address' => ['nullable', 'string', 'max:255'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90', 'required_with:longitude'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180', 'required_with:latitude'],
            'is_online' => ['nullable', 'boolean'],
            'available_now' => ['nullable', 'boolean'],
            'status' => ['required', Rule::in(HireProfile::STATUSES)],
            'rejection_reason' => [
                'nullable',
                'string',
                'max:255',
                Rule::requiredIf($request->input('status') === HireProfile::STATUS_REJECTED),
            ],
            'commission_bps' => ['nullable', 'integer', 'min:0', 'max:5000'],
            'jobs_blocked_at' => ['nullable', 'date'],
            'jobs_blocked_reason' => ['nullable', 'string', 'max:191'],
            'rating_avg' => ['required', 'numeric', 'min:0', 'max:5'],
            'ratings_count' => ['required', 'integer', 'min:0'],
            'jobs_completed' => ['required', 'integer', 'min:0'],
            'cancelled_jobs' => ['required', 'integer', 'min:0'],
            'total_earnings' => ['required', 'integer', 'min:0'],
            'metadata' => ['nullable', 'json'],
        ]);

        $beforeStatus = $profile->status;
        $latitude = isset($validated['latitude']) ? (float) $validated['latitude'] : null;
        $longitude = isset($validated['longitude']) ? (float) $validated['longitude'] : null;
        $isOnline = $validated['status'] === HireProfile::STATUS_APPROVED
            && filter_var($validated['is_online'] ?? false, FILTER_VALIDATE_BOOLEAN);

        $attributes = [
            'provider_type' => $validated['provider_type'],
            'profession' => $validated['profession'],
            'headline' => $validated['headline'],
            'bio' => $validated['bio'] ?? null,
            'business_name' => $validated['business_name'] ?? null,
            'license_number' => $validated['license_number'] ?? null,
            'credentials' => $validated['credentials'] ?? null,
            'hourly_rate' => (int) $validated['hourly_rate'],
            'currency' => strtoupper($validated['currency']),
            'experience_years' => (int) $validated['experience_years'],
            'service_radius_km' => (int) $validated['service_radius_km'],
            'base_address' => $validated['base_address'] ?? null,
            'latitude' => $latitude,
            'longitude' => $longitude,
            'is_online' => $isOnline,
            'available_now' => $isOnline && filter_var($validated['available_now'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'status' => $validated['status'],
            'commission_bps' => isset($validated['commission_bps']) ? (int) $validated['commission_bps'] : null,
            'jobs_blocked_at' => $validated['jobs_blocked_at'] ?? null,
            'jobs_blocked_reason' => $validated['jobs_blocked_reason'] ?? null,
            'rating_avg' => round((float) $validated['rating_avg'], 2),
            'ratings_count' => (int) $validated['ratings_count'],
            'jobs_completed' => (int) $validated['jobs_completed'],
            'cancelled_jobs' => (int) $validated['cancelled_jobs'],
            'total_earnings' => (int) $validated['total_earnings'],
            'metadata' => filled($validated['metadata'] ?? null)
                ? json_decode($validated['metadata'], true)
                : null,
        ];

        $attributes += match ($validated['status']) {
            HireProfile::STATUS_APPROVED => [
                'approved_at' => $profile->approved_at ?? now(),
                'rejected_at' => null,
                'suspended_at' => null,
                'rejection_reason' => null,
            ],
            HireProfile::STATUS_REJECTED => [
                'rejected_at' => now(),
                'rejection_reason' => $validated['rejection_reason'] ?? null,
            ],
            HireProfile::STATUS_SUSPENDED => [
                'suspended_at' => now(),
                'rejection_reason' => $validated['rejection_reason'] ?? null,
            ],
            default => [
                'approved_at' => null,
                'rejected_at' => null,
                'suspended_at' => null,
                'rejection_reason' => null,
            ],
        };

        if ($isOnline) {
            $attributes['last_online_at'] = now();
        }

        if ($latitude !== $profile->latitude || $longitude !== $profile->longitude) {
            $attributes['location_updated_at'] = now();
        }

        $profile->forceFill($attributes)->save();

        $changes = array_keys($profile->getChanges());

        $audit->log('admin.hire_profile_updated', $request->user(), $profile, [
            'before_status' => $beforeStatus,
            'after_status' => $profile->status,
            'changed_fields' => $changes,
        ]);

        if ($beforeStatus !== $profile->status) {
            [$type, $title, $body] = match ($profile->status) {
                HireProfile::STATUS_APPROVED => [
                    'hire.profile_approved',
                    'Your HireMe! profile is live',
                    'You can now go online and receive '.$profile->profession.' requests.',
                ],
                HireProfile::STATUS_REJECTED => [
                    'hire.profile_rejected',
                    'Your HireMe! application needs changes',
                    $profile->rejection_reason ?? 'Contact support for details.',
                ],
                HireProfile::STATUS_SUSPENDED => [
                    'hire.profile_suspended',
                    'Your HireMe! profile was suspended',
                    'Contact support if you think this is a mistake.',
                ],
                default => [
                    'hire.profile_pending',
                    'Your HireMe! profile is under review',
                    'We will update you once the review is complete.',
                ],
            };

            $notifications->notify($profile->user_id, $type, $title, $body, ['profile_id' => $profile->id]);
        }

        return back()->with('status', 'Professional profile updated.');
    }

    public function approve(
        Request $request,
        HireProfile $profile,
        AuditLogger $audit,
        NotificationService $notifications,
    ): RedirectResponse {
        $before = $profile->status;

        $profile->forceFill([
            'status' => HireProfile::STATUS_APPROVED,
            'approved_at' => now(),
            'rejected_at' => null,
            'suspended_at' => null,
            'rejection_reason' => null,
        ])->save();

        $audit->log('admin.hire_profile_approved', $request->user(), $profile, [
            'before' => $before,
            'after' => $profile->status,
        ]);

        $notifications->notify(
            $profile->user_id,
            'hire.profile_approved',
            'Your HireMe! profile is live',
            'You can now go online and receive '.$profile->profession.' requests.',
            ['profile_id' => $profile->id],
        );

        return back()->with('status', 'Professional approved. They can go online in the HireMe! app.');
    }

    public function reject(
        Request $request,
        HireProfile $profile,
        AuditLogger $audit,
        NotificationService $notifications,
    ): RedirectResponse {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:255'],
        ]);

        $before = $profile->status;

        $profile->forceFill([
            'status' => HireProfile::STATUS_REJECTED,
            'is_online' => false,
            'available_now' => false,
            'rejected_at' => now(),
            'rejection_reason' => $validated['reason'],
        ])->save();

        $audit->log('admin.hire_profile_rejected', $request->user(), $profile, [
            'before' => $before,
            'reason' => $validated['reason'],
        ]);

        $notifications->notify(
            $profile->user_id,
            'hire.profile_rejected',
            'Your HireMe! application needs changes',
            $validated['reason'],
            ['profile_id' => $profile->id],
        );

        return back()->with('status', 'Professional application rejected.');
    }

    public function suspend(
        Request $request,
        HireProfile $profile,
        AuditLogger $audit,
        NotificationService $notifications,
    ): RedirectResponse {
        $profile->forceFill([
            'status' => HireProfile::STATUS_SUSPENDED,
            'is_online' => false,
            'available_now' => false,
            'suspended_at' => now(),
        ])->save();

        $audit->log('admin.hire_profile_suspended', $request->user(), $profile, [
            'reason' => $request->input('reason'),
        ]);

        $notifications->notify(
            $profile->user_id,
            'hire.profile_suspended',
            'Your HireMe! profile was suspended',
            'Contact support if you think this is a mistake.',
            ['profile_id' => $profile->id],
        );

        return back()->with('status', 'Professional suspended and taken offline.');
    }

    public function unblock(
        Request $request,
        HireProfile $profile,
        AuditLogger $audit,
        NotificationService $notifications,
    ): RedirectResponse {
        if ($profile->jobs_blocked_at === null) {
            return back()->with('status', 'This professional is not blocked.');
        }

        $reason = trim((string) $request->input('reason', ''));

        $profile->forceFill([
            'jobs_blocked_at' => null,
            'jobs_blocked_reason' => null,
        ])->save();

        $audit->log('admin.hire_profile_unblocked', $request->user(), $profile, [
            'reason' => $reason !== '' ? $reason : null,
        ]);

        $notifications->notify(
            $profile->user_id,
            'hire.profile_unblocked',
            'Your HireMe! jobs are unblocked',
            'Support lifted the block on accepting new jobs. Keep your commission balance current to avoid another block.',
            ['profile_id' => $profile->id],
        );

        return back()->with('status', 'Professional unblocked. They can accept jobs again.');
    }

    public function adjustWallet(
        Request $request,
        HireProfile $profile,
        WalletService $wallets,
        AuditLogger $audit,
        NotificationService $notifications,
    ): RedirectResponse {
        if ($profile->user === null) {
            throw ValidationException::withMessages([
                'amount' => ['This professional has no member account to adjust.'],
            ]);
        }

        $validated = $request->validate([
            'type' => ['required', Rule::in([WalletTransaction::TYPE_CREDIT, WalletTransaction::TYPE_DEBIT])],
            'amount' => ['required', 'integer', 'min:1', 'max:100000000'],
            'description' => ['required', 'string', 'max:255'],
        ]);

        $metadata = [
            'admin_id' => $request->user()->id,
            'admin_email' => $request->user()->email,
            'source' => 'hire_admin_console',
            'hire_profile_id' => $profile->id,
        ];

        try {
            $transaction = $validated['type'] === WalletTransaction::TYPE_CREDIT
                ? $wallets->credit(
                    $profile->user,
                    (int) $validated['amount'],
                    WalletTransaction::REASON_ADJUSTMENT,
                    $profile,
                    $validated['description'],
                    $metadata,
                )
                : $wallets->debit(
                    $profile->user,
                    (int) $validated['amount'],
                    WalletTransaction::REASON_ADJUSTMENT,
                    $profile,
                    $validated['description'],
                    $metadata,
                );
        } catch (ValidationException $exception) {
            return back()->withErrors($exception->errors())->withInput();
        }

        $audit->log('admin.hire_profile_wallet_adjusted', $request->user(), $profile, [
            'type' => $validated['type'],
            'amount' => (int) $validated['amount'],
            'description' => $validated['description'],
            'balance_after' => (int) $transaction->balance_after,
        ]);

        $notifications->notify(
            $profile->user_id,
            'wallet.adjusted',
            'Wallet updated',
            $validated['description'],
            ['wallet_transaction_id' => $transaction->id, 'amount' => (int) $validated['amount']],
        );

        return back()->with('status', 'Wallet adjusted.');
    }

    /**
     * @return array{status: string, payment: string, profession: string, search: string, from: string, to: string}
     */
    private function requestFilters(Request $request): array
    {
        $status = (string) $request->query('status', '');
        $payment = (string) $request->query('payment', '');

        return [
            'status' => in_array($status, HireServiceRequest::STATUSES, true) ? $status : '',
            'payment' => in_array($payment, HireServiceRequest::PAYMENT_STATUSES, true) ? $payment : '',
            'profession' => trim((string) $request->query('profession', '')),
            'search' => trim((string) $request->query('q', '')),
            'from' => trim((string) $request->query('from', '')),
            'to' => trim((string) $request->query('to', '')),
        ];
    }

    private function requestQuery(Request $request): Builder
    {
        $filters = $this->requestFilters($request);

        return $this->applyDateRange(
            HireServiceRequest::query()
                ->when($filters['status'] !== '', fn (Builder $query) => $query->where('status', $filters['status']))
                ->when($filters['payment'] !== '', fn (Builder $query) => $query->where('payment_status', $filters['payment']))
                ->when($filters['profession'] !== '', fn (Builder $query) => $query->where('profession', $filters['profession']))
                ->when($filters['search'] !== '', function (Builder $query) use ($filters): void {
                    $search = $filters['search'];

                    $query->where(function (Builder $query) use ($search): void {
                        $query->where('code', 'like', '%'.$search.'%')
                            ->orWhere('title', 'like', '%'.$search.'%')
                            ->orWhere('address', 'like', '%'.$search.'%')
                            ->orWhere('profession', 'like', '%'.$search.'%')
                            ->orWhereHas('customer', fn (Builder $user) => $user
                                ->where('name', 'like', '%'.$search.'%')
                                ->orWhere('phone', 'like', '%'.$search.'%'))
                            ->orWhereHas('professional', fn (Builder $user) => $user
                                ->where('name', 'like', '%'.$search.'%')
                                ->orWhere('phone', 'like', '%'.$search.'%'));
                    });
                }),
            $request,
        );
    }
}
