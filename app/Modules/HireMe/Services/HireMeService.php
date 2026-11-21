<?php

namespace App\Modules\HireMe\Services;

use App\Modules\HireMe\Events\HireRequestUpdated;
use App\Modules\HireMe\Models\HireBid;
use App\Modules\HireMe\Models\HireInvoice;
use App\Modules\HireMe\Models\HireJobSession;
use App\Modules\HireMe\Models\HireOffer;
use App\Modules\HireMe\Models\HireProfession;
use App\Modules\HireMe\Models\HireProfile;
use App\Modules\HireMe\Models\HireRequestEvent;
use App\Modules\HireMe\Models\HireReview;
use App\Modules\HireMe\Models\HireServiceRequest;
use App\Modules\Jobs\Services\TeamEconomyService;
use App\Modules\Memberships\Models\LoyaltyTransaction;
use App\Modules\Memberships\Services\LoyaltyService;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Shared\Http\Concerns\BroadcastsSafely;
use App\Modules\Shared\Support\GeoService;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use App\Modules\Wallet\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class HireMeService
{
    use BroadcastsSafely;

    private const NEARBY_NOTIFY_LIMIT = 20;

    private const NEARBY_NOTIFY_RADIUS_KM = 25.0;

    public function __construct(
        private readonly WalletService $wallets,
        private readonly PaymentService $payments,
        private readonly NotificationService $notifications,
        private readonly HireConversationService $conversations,
        private readonly HireReviewService $reviews,
        private readonly GeoService $geo,
        private readonly LoyaltyService $loyalty,
        private readonly TeamEconomyService $teamEconomy,
    ) {}

    public function currency(): string
    {
        return (string) config('atutu.hire_me.currency', 'MMK');
    }

    public function commissionPercent(): int
    {
        return min(50, max(0, (int) config('atutu.hire_me.commission_percent', 10)));
    }

    public function commissionFor(int $amount): int
    {
        return (int) round($amount * $this->commissionPercent() / 100);
    }

    public function minBudget(): int
    {
        return max(1, (int) config('atutu.hire_me.min_budget', 1000));
    }

    public function maxBudget(): int
    {
        return max($this->minBudget(), (int) config('atutu.hire_me.max_budget', 5000000));
    }

    public function biddingWindowMinutes(): int
    {
        return max(5, (int) config('atutu.hire_me.bidding_window_minutes', 120));
    }

    public function maxOpenRequests(): int
    {
        return max(1, (int) config('atutu.hire_me.max_open_requests', 3));
    }

    public function maxServiceRadiusKm(): int
    {
        return max(1, (int) config('atutu.hire_me.max_service_radius_km', 100));
    }

    public function reviewWindowDays(): int
    {
        return max(1, (int) config('atutu.hire_me.review_window_days', 30));
    }

    public function postingFee(): int
    {
        return max(0, (int) config('atutu.hire_me.posting_fee', 0));
    }

    public function requestTtlMinutes(): int
    {
        return max(60, (int) config('atutu.hire_me.request_ttl_minutes', 1440));
    }

    public function postingFeeRefundWindowMinutes(): int
    {
        return max(0, (int) config('atutu.hire_me.posting_fee_refund_window_minutes', 0));
    }

    public function autoApprovesProfiles(): bool
    {
        return (bool) config('atutu.hire_me.auto_approve_profiles', false);
    }

    /**
     * @return array<string, mixed>
     */
    public function meta(User $user): array
    {
        $profile = HireProfile::query()->where('user_id', $user->id)->first();

        return [
            'currency' => $this->currency(),
            'commission_percent' => $this->commissionPercent(),
            'min_budget' => $this->minBudget(),
            'max_budget' => $this->maxBudget(),
            'bidding_window_minutes' => $this->biddingWindowMinutes(),
            'max_open_requests' => $this->maxOpenRequests(),
            'max_service_radius_km' => $this->maxServiceRadiusKm(),
            'auto_approve_profiles' => $this->autoApprovesProfiles(),
            'posting_fee' => $this->postingFee(),
            'posting_fee_refund_window_minutes' => $this->postingFeeRefundWindowMinutes(),
            'offer_ttl_minutes' => max(5, (int) config('atutu.hire_me.offer_ttl_minutes', 1440)),
            'offer_min_lead_minutes' => max(0, (int) config('atutu.hire_me.offer_min_lead_minutes', 30)),
            'max_sessions_per_offer' => max(1, (int) config('atutu.hire_me.max_sessions_per_offer', 52)),
            'max_hours_per_session' => max(1, (int) config('atutu.hire_me.max_hours_per_session', 12)),
            'invoice_due_days' => max(1, (int) config('atutu.hire_me.invoice_due_days', 7)),
            'payment_channels' => array_values((array) config(
                'atutu.hire_me.payment_channels',
                ['cash', 'kpay', 'wave_money', 'wallet'],
            )),
            'review_tags' => (array) config('atutu.hire_me.review_tags', []),
            'rating_required' => (bool) config('atutu.hire_me.rating_required', true),
            'review_window_days' => max(1, (int) config('atutu.hire_me.review_window_days', 30)),
            'job_types' => HireServiceRequest::JOB_TYPES,
            'payment_timings' => HireServiceRequest::PAYMENT_TIMINGS,
            'settlement_plans' => HireOffer::SETTLEMENT_PLANS,
            'features' => [
                'offer_cards' => true,
                'postpaid_settlement' => true,
                'per_session_reviews' => true,
                'commission_debt' => true,
            ],
            'wallet' => $this->wallets->summary($user),
            'professions' => HireProfession::options(),
            'profession_groups' => HireProfession::GROUPS,
            'provider_types' => array_map(
                fn (string $type) => ['value' => $type, 'label' => Str::headline($type)],
                HireProfile::PROVIDER_TYPES,
            ),
            'budget_types' => HireServiceRequest::BUDGET_TYPES,
            'urgencies' => HireServiceRequest::URGENCIES,
            'request_statuses' => HireServiceRequest::STATUSES,
            'payment_statuses' => HireServiceRequest::PAYMENT_STATUSES,
            'profile_status' => $profile?->status,
        ];
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function upsertProfile(User $user, array $attributes): HireProfile
    {
        $profession = (string) $attributes['profession'];
        $providerType = (string) ($attributes['provider_type'] ?? HireProfile::PROVIDER_INDIVIDUAL);

        $profile = HireProfile::query()->firstOrNew(['user_id' => $user->id]);
        $professionDefinition = HireProfession::query()->where('code', $profession)->first();

        $keepsExistingProfession = $profile->exists && $profile->profession === $profession;

        if ($professionDefinition === null || (! $professionDefinition->is_active && ! $keepsExistingProfession)) {
            throw ValidationException::withMessages([
                'profession' => ['Choose an available profession.'],
            ]);
        }

        if ($professionDefinition->requires_license && blank($attributes['license_number'] ?? null)) {
            throw ValidationException::withMessages([
                'license_number' => ['A licence number is required for '.$professionDefinition->name_en.'.'],
            ]);
        }

        if (! in_array($providerType, HireProfile::PROVIDER_TYPES, true)) {
            throw ValidationException::withMessages([
                'provider_type' => ['Choose individual, freelance or business.'],
            ]);
        }

        if ($profile->exists && in_array($profile->status, [
            HireProfile::STATUS_SUSPENDED,
        ], true)) {
            throw ValidationException::withMessages([
                'profile' => ['This professional profile is suspended. Contact support.'],
            ]);
        }

        $wasNew = ! $profile->exists;
        $autoApprove = $this->autoApprovesProfiles();

        $profile->fill([
            'provider_type' => $providerType,
            'profession' => $profession,
            'headline' => (string) $attributes['headline'],
            'bio' => $attributes['bio'] ?? null,
            'business_name' => $attributes['business_name'] ?? null,
            'license_number' => $attributes['license_number'] ?? null,
            'credentials' => $attributes['credentials'] ?? null,
            'hourly_rate' => (int) ($attributes['hourly_rate'] ?? 0),
            'currency' => $this->currency(),
            'experience_years' => (int) ($attributes['experience_years'] ?? 0),
            'service_radius_km' => min(
                $this->maxServiceRadiusKm(),
                max(1, (int) ($attributes['service_radius_km'] ?? 10)),
            ),
            'base_address' => $attributes['base_address'] ?? null,
        ]);

        if (array_key_exists('latitude', $attributes) && array_key_exists('longitude', $attributes)) {
            $profile->fill([
                'latitude' => (float) $attributes['latitude'],
                'longitude' => (float) $attributes['longitude'],
                'location_updated_at' => now(),
            ]);
        }

        if ($wasNew) {
            $profile->status = $autoApprove
                ? HireProfile::STATUS_APPROVED
                : HireProfile::STATUS_PENDING;
            $profile->approved_at = $autoApprove ? now() : null;
        } elseif ($profile->status === HireProfile::STATUS_REJECTED && array_key_exists('resubmit', $attributes)) {
            $profile->status = $autoApprove
                ? HireProfile::STATUS_APPROVED
                : HireProfile::STATUS_PENDING;
            $profile->rejection_reason = null;
            $profile->rejected_at = null;
            $profile->approved_at = $autoApprove ? now() : null;
        }

        $profile->save();

        return $profile->refresh()->load('user');
    }

    public function updateAvailability(
        User $user,
        bool $online,
        ?float $latitude = null,
        ?float $longitude = null,
    ): HireProfile {
        $profile = $this->requireApprovedProfile($user);

        $profile->is_online = $online;
        $profile->available_now = $online;
        $profile->last_online_at = $online ? now() : $profile->last_online_at;

        if ($latitude !== null && $longitude !== null) {
            $profile->latitude = $latitude;
            $profile->longitude = $longitude;
            $profile->location_updated_at = now();
        }

        $profile->save();

        return $profile->refresh()->load('user');
    }

    public function requireProfile(User $user): HireProfile
    {
        $profile = HireProfile::query()->where('user_id', $user->id)->first();

        if ($profile === null) {
            throw ValidationException::withMessages([
                'profile' => ['Create a professional profile before using HireMe!.'],
            ]);
        }

        return $profile;
    }

    public function viewerProfile(User $user): ?HireProfile
    {
        return HireProfile::query()
            ->with('professionDefinition')
            ->where('user_id', $user->id)
            ->first();
    }

    /**
     * Strict same-profession discovery: only approved profiles whose profession
     * matches the viewer's own profile. The profession is always taken from the
     * viewer, so this surface cannot be pointed at another trade.
     *
     * @param  array<string, mixed>  $filters
     * @return Collection<int, HireProfile>
     */
    public function matchProfessionals(User $viewer, array $filters): Collection
    {
        $viewerProfile = $this->viewerProfile($viewer);

        if ($viewerProfile === null || blank($viewerProfile->profession)) {
            return collect();
        }

        $filters['profession'] = $viewerProfile->profession;
        unset($filters['provider_type']);

        return $this->browseProfessionals($filters, $viewer);
    }

    public function requireApprovedProfile(User $user): HireProfile
    {
        $profile = $this->requireProfile($user);

        if (! $profile->isApproved()) {
            throw ValidationException::withMessages([
                'profile' => ['Your professional profile is awaiting approval.'],
            ]);
        }

        return $profile;
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Collection<int, HireProfile>
     */
    public function browseProfessionals(array $filters, User $viewer): Collection
    {
        $limit = min(100, max(1, (int) ($filters['limit'] ?? config('atutu.hire_me.list_limit', 40))));

        $query = HireProfile::query()
            ->approved()
            ->with(['user', 'professionDefinition'])
            ->where('user_id', '!=', $viewer->id);

        if (! empty($filters['profession'])) {
            $query->where('profession', $filters['profession']);
        }

        if (! empty($filters['provider_type'])) {
            $query->where('provider_type', $filters['provider_type']);
        }

        if (! empty($filters['q'])) {
            $term = '%'.addcslashes(trim((string) $filters['q']), '%_\\').'%';
            $query->where(function (Builder $query) use ($term): void {
                $query->where('headline', 'like', $term)
                    ->orWhere('bio', 'like', $term)
                    ->orWhere('business_name', 'like', $term);
            });
        }

        if (array_key_exists('online', $filters) && $filters['online'] !== null) {
            $query->where('is_online', filter_var($filters['online'], FILTER_VALIDATE_BOOLEAN));
        }

        if (isset($filters['min_rating'])) {
            $query->where('rating_avg', '>=', (float) $filters['min_rating']);
        }

        $latitude = isset($filters['latitude']) ? (float) $filters['latitude'] : null;
        $longitude = isset($filters['longitude']) ? (float) $filters['longitude'] : null;
        $radius = isset($filters['radius_km'])
            ? min((float) config('atutu.hire_me.max_radius_km', 50), max(1.0, (float) $filters['radius_km']))
            : null;

        $profiles = $query->limit(300)->get();

        if ($latitude !== null && $longitude !== null) {
            $profiles = $profiles
                ->map(function (HireProfile $profile) use ($latitude, $longitude): HireProfile {
                    $profile->setAttribute(
                        'distance_km',
                        $profile->hasLocation()
                            ? $this->distanceKm($latitude, $longitude, $profile->latitude, $profile->longitude)
                            : null,
                    );

                    return $profile;
                })
                ->filter(fn (HireProfile $profile) => $radius === null
                    || ($profile->distance_km !== null && $profile->distance_km <= $radius))
                ->values();
        }

        $sort = (string) ($filters['sort'] ?? 'rating');

        $profiles = match ($sort) {
            'distance' => $profiles->sortBy(fn (HireProfile $profile) => $profile->distance_km ?? 9999)->values(),
            'price_low' => $profiles->sortBy(fn (HireProfile $profile) => $profile->hourly_rate ?: PHP_INT_MAX)->values(),
            'price_high' => $profiles->sortByDesc('hourly_rate')->values(),
            'experience' => $profiles->sortByDesc('experience_years')->values(),
            default => $profiles->sortByDesc(fn (HireProfile $profile) => $profile->rating_avg * 100000 + min(999, $profile->jobs_completed))->values(),
        };

        return $profiles->take($limit)->values();
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Collection<int, HireServiceRequest>
     */
    public function browseRequests(HireProfile $profile, array $filters): Collection
    {
        $limit = min(100, max(1, (int) ($filters['limit'] ?? config('atutu.hire_me.list_limit', 40))));

        $query = HireServiceRequest::query()
            ->open()
            ->with(['customer', 'professionDefinition', 'bids' => fn ($query) => $query->where('hire_profile_id', $profile->id)])
            ->withCount('bids')
            ->where('customer_id', '!=', $profile->user_id);

        if (($filters['profession'] ?? null) !== 'all') {
            $query->where('profession', $filters['profession'] ?? $profile->profession);
        }

        if (isset($filters['urgency'])) {
            $query->where('urgency', $filters['urgency']);
        }

        $requests = $query->limit(300)->latest('id')->get();

        if ($profile->hasLocation()) {
            $requests = $requests
                ->map(function (HireServiceRequest $serviceRequest) use ($profile): HireServiceRequest {
                    $serviceRequest->setAttribute('distance_km', $this->distanceKm(
                        $profile->latitude,
                        $profile->longitude,
                        $serviceRequest->latitude,
                        $serviceRequest->longitude,
                    ));

                    return $serviceRequest;
                })
                ->filter(fn (HireServiceRequest $serviceRequest) => $serviceRequest->distance_km <= $profile->service_radius_km)
                ->values();
        }

        $sort = (string) ($filters['sort'] ?? 'distance');

        if ($sort === 'distance' && $profile->hasLocation()) {
            $requests = $requests->sortBy('distance_km')->values();
        } elseif ($sort === 'budget') {
            $requests = $requests->sortByDesc(fn (HireServiceRequest $request) => $request->budget_max ?? $request->budget_min ?? 0)->values();
        }

        return $requests->take($limit)->values();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function createRequest(User $customer, array $attributes): HireServiceRequest
    {
        $this->requireApprovedProfileOrCustomer($customer);
        $this->reviews->assertCanStartNewJob($customer, 'posting a new request');

        $openCount = HireServiceRequest::query()
            ->where('customer_id', $customer->id)
            ->whereIn('status', [
                HireServiceRequest::STATUS_OPEN,
                HireServiceRequest::STATUS_ASSIGNED,
                HireServiceRequest::STATUS_IN_PROGRESS,
                HireServiceRequest::STATUS_WORK_COMPLETED,
                HireServiceRequest::STATUS_AWAITING_PAYMENT,
                HireServiceRequest::STATUS_PAYMENT_PENDING,
            ])
            ->count();

        if ($openCount >= $this->maxOpenRequests()) {
            throw ValidationException::withMessages([
                'request' => ['You already have the maximum number of active HireMe! requests.'],
            ]);
        }

        $budgetMin = (int) $attributes['budget_min'];
        $budgetMax = isset($attributes['budget_max']) ? (int) $attributes['budget_max'] : null;

        if ($budgetMin < $this->minBudget() || $budgetMin > $this->maxBudget()) {
            throw ValidationException::withMessages([
                'budget_min' => ['The budget must be between '.$this->minBudget().' and '.$this->maxBudget().' '.$this->currency().'.'],
            ]);
        }

        if ($budgetMax !== null && ($budgetMax < $budgetMin || $budgetMax > $this->maxBudget())) {
            throw ValidationException::withMessages([
                'budget_max' => ['The maximum budget must be at least the minimum budget.'],
            ]);
        }

        $jobType = $attributes['job_type'] ?? null;

        if ($jobType !== null && ! in_array($jobType, HireServiceRequest::JOB_TYPES, true)) {
            throw ValidationException::withMessages([
                'job_type' => ['Choose one_off, recurring_session or hourly.'],
            ]);
        }

        $paymentTiming = $jobType === null
            ? HireServiceRequest::PAYMENT_TIMING_ESCROW
            : HireServiceRequest::PAYMENT_TIMING_POSTPAID;
        $postingFee = $this->postingFee();
        $closesAt = now()->addMinutes($this->biddingWindowMinutes());

        $serviceRequest = DB::transaction(function () use (
            $customer,
            $attributes,
            $budgetMin,
            $budgetMax,
            $jobType,
            $paymentTiming,
            $postingFee,
            $closesAt,
        ): HireServiceRequest {
            $serviceRequest = HireServiceRequest::query()->create([
                'code' => $this->uniqueCode(),
                'customer_id' => $customer->id,
                'profession' => $attributes['profession'],
                'title' => $attributes['title'],
                'description' => $attributes['description'],
                'budget_type' => $attributes['budget_type'] ?? HireServiceRequest::BUDGET_FIXED,
                'budget_min' => $budgetMin,
                'budget_max' => $budgetMax,
                'currency' => $this->currency(),
                'urgency' => $attributes['urgency'] ?? HireServiceRequest::URGENCY_FLEXIBLE,
                'scheduled_at' => $attributes['scheduled_at'] ?? null,
                'address' => $attributes['address'],
                'latitude' => (float) $attributes['latitude'],
                'longitude' => (float) $attributes['longitude'],
                'status' => HireServiceRequest::STATUS_OPEN,
                'bidding_closes_at' => $closesAt,
                'expires_at' => $closesAt,
                'payment_status' => HireServiceRequest::PAYMENT_UNPAID,
                'payment_timing' => $paymentTiming,
                'job_type' => $jobType,
                'posting_fee' => $postingFee,
                'last_activity_at' => now(),
            ]);

            if ($postingFee > 0) {
                $this->wallets->debit(
                    $customer,
                    $postingFee,
                    WalletTransaction::REASON_HIRE_POSTING,
                    $serviceRequest,
                    'HireMe! posting fee: '.$serviceRequest->title,
                    [
                        'purpose' => 'hire_me_posting_fee',
                        'service_request_id' => $serviceRequest->id,
                    ],
                );

                $payment = $this->payments->recordWalletCharge(
                    $customer,
                    $postingFee,
                    'HireMe! posting fee: '.$serviceRequest->title,
                    $serviceRequest,
                    [
                        'purpose' => 'hire_me_posting_fee',
                        'service_request_id' => $serviceRequest->id,
                    ],
                );

                $serviceRequest->forceFill(['posting_fee_payment_id' => $payment->id])->save();

                $this->recordEvent(
                    $serviceRequest,
                    $customer,
                    HireRequestEvent::TYPE_POSTING_FEE_PAID,
                    'Posting fee of '.Money::format($postingFee, $this->currency()).' paid from wallet.',
                    null,
                    null,
                    ['payment_id' => $payment->id, 'fee' => $postingFee],
                );
            }

            $this->recordEvent($serviceRequest, $customer, HireRequestEvent::TYPE_REQUEST_CREATED, 'Request published to nearby professionals.');

            return $serviceRequest;
        });

        $this->notifyNearbyProfessionals($serviceRequest);

        $this->broadcastSafely(new HireRequestUpdated($serviceRequest->refresh(), 'request.created'));

        return $serviceRequest->refresh()->load(['customer', 'bids', 'events', 'postingFeePayment']);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function placeBid(User $professionalUser, HireServiceRequest $serviceRequest, array $attributes): HireBid
    {
        $profile = $this->requireApprovedProfile($professionalUser);

        if ($serviceRequest->customer_id === $professionalUser->id) {
            throw ValidationException::withMessages([
                'request' => ['You cannot bid on your own request.'],
            ]);
        }

        if ($serviceRequest->profession !== $profile->profession) {
            throw ValidationException::withMessages([
                'request' => ['This request is for '.$serviceRequest->profession.' professionals.'],
            ]);
        }

        if (! $serviceRequest->isOpen()) {
            throw ValidationException::withMessages([
                'request' => ['This request is no longer accepting bids.'],
            ]);
        }

        if ($serviceRequest->bidding_closes_at !== null && $serviceRequest->bidding_closes_at->isPast()) {
            throw ValidationException::withMessages([
                'request' => ['The bidding window for this request has closed.'],
            ]);
        }

        $amount = (int) $attributes['amount'];

        if ($amount < $this->minBudget() || $amount > $this->maxBudget()) {
            throw ValidationException::withMessages([
                'amount' => ['The bid must be between '.$this->minBudget().' and '.$this->maxBudget().' '.$this->currency().'.'],
            ]);
        }

        $bid = HireBid::query()
            ->where('service_request_id', $serviceRequest->id)
            ->where('hire_profile_id', $profile->id)
            ->first();

        if ($bid !== null && ! $bid->isPending()) {
            throw ValidationException::withMessages([
                'bid' => ['You can only revise a pending bid.'],
            ]);
        }

        $bid ??= new HireBid([
            'service_request_id' => $serviceRequest->id,
            'hire_profile_id' => $profile->id,
            'professional_id' => $professionalUser->id,
        ]);

        $bid->fill([
            'amount' => $amount,
            'currency' => $this->currency(),
            'eta_minutes' => isset($attributes['eta_minutes']) ? (int) $attributes['eta_minutes'] : null,
            'message' => $attributes['message'] ?? null,
            'status' => HireBid::STATUS_PENDING,
            'expires_at' => $serviceRequest->bidding_closes_at,
        ])->save();

        $conversation = $this->conversations->between($professionalUser, $serviceRequest->customer);

        $bid->forceFill([
            'conversation_id' => $conversation->id,
            'source' => $attributes['source'] ?? HireBid::SOURCE_REQUEST_FEED,
        ])->save();

        if ($serviceRequest->conversation_id === null) {
            $serviceRequest->forceFill(['conversation_id' => $conversation->id])->save();
        }

        $this->recordEvent(
            $serviceRequest,
            $professionalUser,
            HireRequestEvent::TYPE_BID_PLACED,
            $professionalUser->displayName().' offered '.Money::format($amount, $this->currency()).'.',
            null,
            null,
            ['bid_id' => $bid->id, 'amount' => $amount, 'conversation_id' => $conversation->id],
        );

        $this->notifications->notify(
            $serviceRequest->customer_id,
            'hire.bid_received',
            'New HireMe! offer',
            $professionalUser->displayName().' offered '.Money::format($amount, $this->currency()).' for '.$serviceRequest->title.'.',
            [
                'service_request_id' => $serviceRequest->id,
                'bid_id' => $bid->id,
                'conversation_id' => $conversation->id,
            ],
        );

        $this->broadcastSafely(new HireRequestUpdated($serviceRequest->refresh(), 'bid.placed'));

        return $bid->refresh()->load(['profile.user', 'professional']);
    }

    public function withdrawBid(User $professionalUser, HireBid $bid): HireBid
    {
        if ($bid->professional_id !== $professionalUser->id) {
            abort(403);
        }

        if (! $bid->isPending()) {
            throw ValidationException::withMessages([
                'bid' => ['Only a pending bid can be withdrawn.'],
            ]);
        }

        $bid->forceFill([
            'status' => HireBid::STATUS_WITHDRAWN,
            'responded_at' => now(),
        ])->save();

        $serviceRequest = $bid->serviceRequest;

        $this->recordEvent(
            $serviceRequest,
            $professionalUser,
            HireRequestEvent::TYPE_BID_WITHDRAWN,
            $professionalUser->displayName().' withdrew their offer.',
            null,
            null,
            ['bid_id' => $bid->id],
        );

        $this->broadcastSafely(new HireRequestUpdated($serviceRequest->refresh(), 'bid.withdrawn'));

        return $bid->refresh();
    }

    public function acceptBid(User $customer, HireServiceRequest $serviceRequest, HireBid $bid): HireServiceRequest
    {
        if (! $serviceRequest->isOwnedBy($customer)) {
            abort(403);
        }

        $this->reviews->assertCanStartNewJob($customer, 'accepting a new job');

        if ($bid->service_request_id !== $serviceRequest->id) {
            abort(404);
        }

        $this->assertCanAccept($serviceRequest, $bid);

        $escrowPayment = DB::transaction(function () use ($customer, $serviceRequest, $bid) {
            /** @var HireServiceRequest $locked */
            $locked = HireServiceRequest::query()
                ->whereKey($serviceRequest->id)
                ->lockForUpdate()
                ->firstOrFail();

            /** @var HireBid $lockedBid */
            $lockedBid = HireBid::query()
                ->whereKey($bid->id)
                ->lockForUpdate()
                ->firstOrFail();

            $this->assertCanAccept($locked, $lockedBid);

            $amount = (int) $lockedBid->amount;

            $this->wallets->debit(
                $customer,
                $amount,
                WalletTransaction::REASON_HIRE_FARE,
                $locked,
                'HireMe! escrow: '.$locked->title,
                [
                    'purpose' => 'hire_me',
                    'service_request_id' => $locked->id,
                    'bid_id' => $bid->id,
                ],
            );

            $payment = $this->payments->recordWalletCharge(
                $customer,
                $amount,
                'HireMe! escrow: '.$locked->title,
                $locked,
                [
                    'purpose' => 'hire_me',
                    'service_request_id' => $locked->id,
                    'bid_id' => $bid->id,
                ],
            );

            $lockedBid->forceFill([
                'status' => HireBid::STATUS_ACCEPTED,
                'responded_at' => now(),
            ])->save();

            HireBid::query()
                ->where('service_request_id', $locked->id)
                ->whereKeyNot($lockedBid->id)
                ->where('status', HireBid::STATUS_PENDING)
                ->update([
                    'status' => HireBid::STATUS_REJECTED,
                    'responded_at' => now(),
                ]);

            $locked->forceFill([
                'professional_id' => $lockedBid->professional_id,
                'hire_profile_id' => $lockedBid->hire_profile_id,
                'accepted_bid_id' => $lockedBid->id,
                'agreed_amount' => $amount,
                'status' => HireServiceRequest::STATUS_ASSIGNED,
                'payment_status' => HireServiceRequest::PAYMENT_HELD,
                'metadata' => [
                    ...($locked->metadata ?? []),
                    'escrow_payment_id' => $payment->id,
                ],
            ])->save();

            $this->recordEvent(
                $locked,
                $customer,
                HireRequestEvent::TYPE_BID_ACCEPTED,
                'Offer accepted. Payment is held in escrow until the job is completed.',
                null,
                null,
                ['bid_id' => $lockedBid->id, 'amount' => $amount],
            );

            return $payment;
        });

        $serviceRequest = $serviceRequest->refresh()->load(['customer', 'professional', 'profile.user', 'bids', 'events', 'invoice']);

        $this->teamEconomy->onBidAccepted($serviceRequest, $bid->refresh());

        $this->notifications->notify(
            (int) $serviceRequest->professional_id,
            'hire.bid_accepted',
            'Your HireMe! offer was accepted',
            'You have been hired for '.$serviceRequest->title.'. Head to '.$serviceRequest->address.'.',
            [
                'service_request_id' => $serviceRequest->id,
                'bid_id' => $bid->id,
                'payment_id' => $escrowPayment->id,
            ],
        );

        $this->broadcastSafely(new HireRequestUpdated($serviceRequest, 'bid.accepted'));

        return $serviceRequest;
    }

    public function transition(
        User $actor,
        HireServiceRequest $serviceRequest,
        string $status,
        ?float $latitude = null,
        ?float $longitude = null,
        ?string $reason = null,
    ): HireServiceRequest {
        if (! $serviceRequest->isParticipant($actor)) {
            abort(403);
        }

        if ($serviceRequest->isPostpaid()) {
            abort(409, 'use_offer_flow');
        }

        if ($status === HireServiceRequest::STATUS_CANCELLED) {
            return $this->cancel($actor, $serviceRequest, $reason);
        }

        $eventType = match ($status) {
            HireServiceRequest::STATUS_EN_ROUTE => HireRequestEvent::TYPE_PRO_EN_ROUTE,
            HireServiceRequest::STATUS_ARRIVED => HireRequestEvent::TYPE_PRO_ARRIVED,
            HireServiceRequest::STATUS_IN_PROGRESS => HireRequestEvent::TYPE_WORK_STARTED,
            HireServiceRequest::STATUS_COMPLETED => HireRequestEvent::TYPE_WORK_COMPLETED,
            default => null,
        };

        if ($eventType === null) {
            throw ValidationException::withMessages([
                'status' => ['Choose a valid next status.'],
            ]);
        }

        // The customer can only confirm the final completion; every earlier
        // working-step transition belongs to the assigned professional.
        if ($status !== HireServiceRequest::STATUS_COMPLETED && ! $serviceRequest->isAssignedTo($actor)) {
            abort(403);
        }

        if ($status === HireServiceRequest::STATUS_COMPLETED) {
            if (! $serviceRequest->isAssignedTo($actor) && ! $serviceRequest->isOwnedBy($actor)) {
                abort(403);
            }
        }

        $this->assertTransition($serviceRequest->status, $status);

        if ($status === HireServiceRequest::STATUS_COMPLETED) {
            return $this->complete($actor, $serviceRequest);
        }

        $serviceRequest->forceFill([
            'status' => $status,
            'started_at' => $status === HireServiceRequest::STATUS_IN_PROGRESS && $serviceRequest->started_at === null
                ? now()
                : $serviceRequest->started_at,
        ])->save();

        $this->recordEvent(
            $serviceRequest,
            $actor,
            $eventType,
            match ($status) {
                HireServiceRequest::STATUS_EN_ROUTE => 'Professional is on the way.',
                HireServiceRequest::STATUS_ARRIVED => 'Professional has arrived.',
                default => 'Work has started.',
            },
            $latitude,
            $longitude,
        );

        if ($latitude !== null && $longitude !== null && $serviceRequest->professional_id !== null) {
            HireProfile::query()
                ->where('user_id', $serviceRequest->professional_id)
                ->update([
                    'latitude' => $latitude,
                    'longitude' => $longitude,
                    'location_updated_at' => now(),
                ]);
        }

        $this->notifications->notify(
            $serviceRequest->isOwnedBy($actor) ? (int) $serviceRequest->professional_id : $serviceRequest->customer_id,
            'hire.request_status',
            'HireMe! job update',
            $serviceRequest->title.' is now '.str_replace('_', ' ', $status).'.',
            [
                'service_request_id' => $serviceRequest->id,
                'status' => $status,
            ],
        );

        $serviceRequest = $serviceRequest->refresh()->load(['customer', 'professional', 'profile.user', 'bids', 'events', 'invoice']);

        $this->broadcastSafely(new HireRequestUpdated($serviceRequest, $eventType, [
            'latitude' => $latitude,
            'longitude' => $longitude,
        ]));

        return $serviceRequest;
    }

    public function cancel(User $actor, HireServiceRequest $serviceRequest, ?string $reason = null): HireServiceRequest
    {
        if (! $serviceRequest->isParticipant($actor)) {
            abort(403);
        }

        $refunded = DB::transaction(function () use ($actor, $serviceRequest, $reason): bool {
            // Lock and re-check so concurrent cancels (customer + professional)
            // cannot credit the refund and posting fee twice.
            $serviceRequest = HireServiceRequest::query()->lockForUpdate()->findOrFail($serviceRequest->getKey());

            $cancellable = [
                HireServiceRequest::STATUS_OPEN,
                HireServiceRequest::STATUS_ASSIGNED,
                HireServiceRequest::STATUS_EN_ROUTE,
                HireServiceRequest::STATUS_ARRIVED,
            ];

            if ($serviceRequest->isPostpaid()) {
                $cancellable[] = HireServiceRequest::STATUS_IN_PROGRESS;
            }

            if (! in_array($serviceRequest->status, $cancellable, true)) {
                throw ValidationException::withMessages([
                    'status' => ['This job can no longer be cancelled.'],
                ]);
            }

            $refunded = $serviceRequest->payment_status === HireServiceRequest::PAYMENT_HELD
                && $serviceRequest->agreed_amount !== null;
            $refundWindow = $this->postingFeeRefundWindowMinutes();
            $feeRefund = (int) $serviceRequest->posting_fee > 0
                && $serviceRequest->posting_fee_refunded_at === null
                && $refundWindow > 0
                && $serviceRequest->created_at !== null
                && $serviceRequest->created_at->gte(now()->subMinutes($refundWindow));

            $serviceRequest->forceFill([
                'status' => HireServiceRequest::STATUS_CANCELLED,
                'cancelled_at' => now(),
                'cancelled_by' => $actor->id === $serviceRequest->customer_id ? 'customer' : 'professional',
                'cancellation_reason' => $reason,
                'active_session_id' => null,
                'rating_due' => false,
                'last_activity_at' => now(),
                'payment_status' => $refunded
                    ? HireServiceRequest::PAYMENT_REFUNDED
                    : $serviceRequest->payment_status,
            ])->save();

            HireBid::query()
                ->where('service_request_id', $serviceRequest->id)
                ->where('status', HireBid::STATUS_PENDING)
                ->update([
                    'status' => HireBid::STATUS_REJECTED,
                    'responded_at' => now(),
                    'rejected_reason' => 'Request cancelled.',
                ]);

            HireOffer::query()
                ->where('request_id', $serviceRequest->id)
                ->where('status', HireOffer::STATUS_PENDING)
                ->update([
                    'status' => HireOffer::STATUS_REJECTED,
                    'rejected_at' => now(),
                    'rejection_reason' => 'Request cancelled.',
                ]);

            HireJobSession::query()
                ->where('request_id', $serviceRequest->id)
                ->whereIn('status', [
                    HireJobSession::STATUS_SCHEDULED,
                    HireJobSession::STATUS_IN_PROGRESS,
                    HireJobSession::STATUS_WORK_COMPLETED,
                    HireJobSession::STATUS_REWORK_REQUESTED,
                    HireJobSession::STATUS_APPROVED,
                ])
                ->update([
                    'status' => HireJobSession::STATUS_CANCELLED,
                    'cancelled_at' => now(),
                    'cancelled_by' => $actor->id,
                    'cancellation_reason' => $reason,
                ]);

            if ($refunded) {
                $this->wallets->credit(
                    $serviceRequest->customer,
                    (int) $serviceRequest->agreed_amount,
                    WalletTransaction::REASON_HIRE_REFUND,
                    $serviceRequest,
                    'HireMe! refund: '.$serviceRequest->title,
                    [
                        'purpose' => 'hire_me_refund',
                        'service_request_id' => $serviceRequest->id,
                    ],
                );
            }

            if ($feeRefund) {
                $this->wallets->credit(
                    $serviceRequest->customer,
                    (int) $serviceRequest->posting_fee,
                    WalletTransaction::REASON_HIRE_POSTING_REFUND,
                    $serviceRequest,
                    'HireMe! posting fee refund: '.$serviceRequest->title,
                    [
                        'purpose' => 'hire_me_posting_fee_refund',
                        'service_request_id' => $serviceRequest->id,
                    ],
                );

                $serviceRequest->forceFill(['posting_fee_refunded_at' => now()])->save();

                $this->recordEvent(
                    $serviceRequest,
                    $actor,
                    HireRequestEvent::TYPE_POSTING_FEE_REFUNDED,
                    'Posting fee refunded to the customer wallet.',
                    null,
                    null,
                    ['fee' => (int) $serviceRequest->posting_fee],
                );
            }

            if ($serviceRequest->hire_profile_id !== null
                && $serviceRequest->professional_id !== null
                && $serviceRequest->cancelled_by === 'professional') {
                HireProfile::query()->whereKey($serviceRequest->hire_profile_id)->increment('cancelled_jobs');
            }

            $this->recordEvent(
                $serviceRequest,
                $actor,
                HireRequestEvent::TYPE_REQUEST_CANCELLED,
                $reason !== null && $reason !== ''
                    ? 'Request cancelled: '.$reason
                    : 'Request cancelled.',
                null,
                null,
                ['refunded' => $refunded, 'posting_fee_refunded' => $feeRefund],
            );

            return $refunded;
        });

        $serviceRequest = $serviceRequest->refresh()->load(['customer', 'professional', 'profile.user', 'bids', 'events', 'invoice']);

        $counterpartyId = $serviceRequest->isOwnedBy($actor)
            ? $serviceRequest->professional_id
            : $serviceRequest->customer_id;

        if ($counterpartyId !== null) {
            $this->notifications->notify(
                (int) $counterpartyId,
                'hire.request_cancelled',
                'HireMe! request cancelled',
                $serviceRequest->title.' was cancelled.',
                [
                    'service_request_id' => $serviceRequest->id,
                    'refunded' => $refunded,
                ],
            );
        }

        $this->broadcastSafely(new HireRequestUpdated($serviceRequest, 'request.cancelled'));

        return $serviceRequest;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function review(User $customer, HireServiceRequest $serviceRequest, array $attributes): HireReview
    {
        if (! $serviceRequest->isOwnedBy($customer)) {
            abort(403);
        }

        if (! $serviceRequest->isCompleted() || $serviceRequest->professional_id === null) {
            throw ValidationException::withMessages([
                'request' => ['You can only review a completed job.'],
            ]);
        }

        if ($serviceRequest->completed_at !== null
            && $serviceRequest->completed_at->lt(now()->subDays($this->reviewWindowDays()))) {
            throw ValidationException::withMessages([
                'request' => ['The review window for this job has closed.'],
            ]);
        }

        if (HireReview::query()->where('service_request_id', $serviceRequest->id)->exists()) {
            throw ValidationException::withMessages([
                'request' => ['You have already reviewed this job.'],
            ]);
        }

        $review = DB::transaction(function () use ($customer, $serviceRequest, $attributes): HireReview {
            $review = HireReview::query()->create([
                'service_request_id' => $serviceRequest->id,
                'customer_id' => $customer->id,
                'professional_id' => $serviceRequest->professional_id,
                'rating' => (int) $attributes['rating'],
                'comment' => $attributes['comment'] ?? null,
            ]);

            $profile = HireProfile::query()
                ->where('user_id', $serviceRequest->professional_id)
                ->lockForUpdate()
                ->first();

            if ($profile !== null) {
                $count = (int) $profile->ratings_count;
                $average = (($profile->rating_avg * $count) + (int) $attributes['rating']) / ($count + 1);

                $profile->forceFill([
                    'rating_avg' => round($average, 2),
                    'ratings_count' => $count + 1,
                ])->save();
            }

            $this->recordEvent(
                $serviceRequest,
                $customer,
                HireRequestEvent::TYPE_REVIEW_RECEIVED,
                'Customer rated the job '.$attributes['rating'].'/5.',
                null,
                null,
                ['rating' => (int) $attributes['rating']],
            );

            return $review;
        });

        $this->notifications->notify(
            (int) $serviceRequest->professional_id,
            'hire.review_received',
            'New HireMe! review',
            'You received a '.$attributes['rating'].'/5 rating for '.$serviceRequest->title.'.',
            [
                'service_request_id' => $serviceRequest->id,
                'review_id' => $review->id,
            ],
        );

        $this->broadcastSafely(new HireRequestUpdated($serviceRequest->refresh(), 'review.received'));

        return $review->refresh()->load(['customer']);
    }

    public function distanceKm(float $fromLat, float $fromLng, float $toLat, float $toLng): float
    {
        return round($this->geo->distanceKm($fromLat, $fromLng, $toLat, $toLng), 2);
    }

    private function complete(User $actor, HireServiceRequest $serviceRequest): HireServiceRequest
    {
        if (! $serviceRequest->isParticipant($actor)) {
            abort(403);
        }

        if ($serviceRequest->status !== HireServiceRequest::STATUS_IN_PROGRESS) {
            throw ValidationException::withMessages([
                'status' => ['The job must be in progress before it can be completed.'],
            ]);
        }

        if ($serviceRequest->professional_id === null || $serviceRequest->agreed_amount === null) {
            throw ValidationException::withMessages([
                'request' => ['This job has no assigned professional.'],
            ]);
        }

        if ($serviceRequest->payment_status !== HireServiceRequest::PAYMENT_HELD) {
            throw ValidationException::withMessages([
                'request' => ['The escrow payment for this job is not held.'],
            ]);
        }

        $invoice = DB::transaction(function () use ($actor, $serviceRequest): HireInvoice {
            $total = (int) $serviceRequest->agreed_amount;
            $profile = $serviceRequest->hire_profile_id === null
                ? null
                : HireProfile::query()
                    ->whereKey($serviceRequest->hire_profile_id)
                    ->lockForUpdate()
                    ->first();
            $commissionBps = $profile?->effectiveCommissionBps()
                ?? (int) config('atutu.hire_me.commission_bps', 1000);
            $fee = (int) round($total * $commissionBps / 10000);
            $payout = $total - $fee;

            $invoice = HireInvoice::query()->create([
                'number' => 'HINV-'.str_pad((string) $serviceRequest->id, 6, '0', STR_PAD_LEFT),
                'service_request_id' => $serviceRequest->id,
                'team_id' => $serviceRequest->team_id,
                'customer_id' => $serviceRequest->customer_id,
                'professional_id' => (int) $serviceRequest->professional_id,
                'payment_id' => $serviceRequest->metadata['escrow_payment_id'] ?? null,
                'currency' => $serviceRequest->currency,
                'items' => [[
                    'description' => $serviceRequest->title,
                    'quantity' => 1,
                    'unit_amount' => $total,
                    'amount' => $total,
                ]],
                'subtotal' => $total,
                'platform_fee' => $fee,
                'total' => $total,
                'professional_payout' => $payout,
                'status' => HireInvoice::STATUS_PAID,
                'issued_at' => now(),
                'paid_at' => now(),
                'metadata' => [
                    'service_request_code' => $serviceRequest->code,
                    'profession' => $serviceRequest->profession,
                ],
            ]);

            $teamSettlement = $this->teamEconomy->settleInvoiceTeam($invoice, $payout, true);

            if ($teamSettlement === null) {
                $this->wallets->credit(
                    $serviceRequest->professional,
                    $payout,
                    WalletTransaction::REASON_HIRE_EARNING,
                    $invoice,
                    'HireMe! payout: '.$serviceRequest->title,
                    [
                        'purpose' => 'hire_me_payout',
                        'service_request_id' => $serviceRequest->id,
                        'invoice_id' => $invoice->id,
                    ],
                );
            }

            $this->wallets->recordHireFee(
                $fee,
                $invoice,
                'HireMe! commission: '.$serviceRequest->title,
                ['service_request_id' => $serviceRequest->id, 'invoice_id' => $invoice->id],
            );

            $serviceRequest->forceFill([
                'status' => HireServiceRequest::STATUS_COMPLETED,
                'payment_status' => HireServiceRequest::PAYMENT_PAID,
                'completed_at' => now(),
            ])->save();

            if ($profile !== null) {
                $leadEarnings = $teamSettlement !== null
                    ? (int) ($teamSettlement['lead_amount'] ?? 0)
                    : $payout;

                $profile->forceFill([
                    'jobs_completed' => $profile->jobs_completed + 1,
                    'total_earnings' => $profile->total_earnings + $leadEarnings,
                ])->save();
            }

            $this->recordEvent(
                $serviceRequest,
                $actor,
                HireRequestEvent::TYPE_WORK_COMPLETED,
                'Job completed and payment released from escrow.',
                null,
                null,
                ['invoice_id' => $invoice->id, 'total' => $total],
            );

            $this->recordEvent(
                $serviceRequest,
                $actor,
                HireRequestEvent::TYPE_INVOICE_ISSUED,
                'Invoice '.$invoice->number.' issued.',
                null,
                null,
                ['invoice_id' => $invoice->id, 'number' => $invoice->number],
            );

            if ($serviceRequest->customer !== null) {
                $this->loyalty->awardSpend(
                    $serviceRequest->customer,
                    $total,
                    LoyaltyTransaction::SOURCE_HIRE_INVOICE,
                    (int) $invoice->id,
                    'HireMe invoice '.$invoice->number,
                );
            }

            return $invoice;
        });

        $serviceRequest = $serviceRequest->refresh()->load(['customer', 'professional', 'profile.user', 'bids', 'events', 'invoice']);

        $this->notifications->notify(
            $serviceRequest->customer_id,
            'hire.invoice_issued',
            'HireMe! invoice ready',
            'Invoice '.$invoice->number.' for '.Money::format($invoice->total, $invoice->currency).' is ready.',
            [
                'service_request_id' => $serviceRequest->id,
                'invoice_id' => $invoice->id,
            ],
        );

        $this->notifications->notify(
            (int) $serviceRequest->professional_id,
            'hire.payment_released',
            'HireMe! payment released',
            $invoice->team_id !== null
                ? 'The crew payout for '.$serviceRequest->title.' was split into member wallets.'
                : Money::format($invoice->professional_payout, $invoice->currency).' was added to your Atutu wallet.',
            [
                'service_request_id' => $serviceRequest->id,
                'invoice_id' => $invoice->id,
            ],
        );

        $this->broadcastSafely(new HireRequestUpdated($serviceRequest, 'work.completed', [
            'invoice_id' => $invoice->id,
        ]));

        return $serviceRequest;
    }

    private function assertCanAccept(HireServiceRequest $serviceRequest, HireBid $bid): void
    {
        if (! $serviceRequest->isOpen()) {
            throw ValidationException::withMessages([
                'request' => ['This request is no longer open.'],
            ]);
        }

        if (! $bid->isPending()) {
            throw ValidationException::withMessages([
                'bid' => ['This offer is no longer available.'],
            ]);
        }

        if ($bid->expires_at !== null && $bid->expires_at->isPast()) {
            throw ValidationException::withMessages([
                'bid' => ['This offer has expired.'],
            ]);
        }
    }

    private function assertTransition(string $from, string $to): void
    {
        $allowed = [
            HireServiceRequest::STATUS_ASSIGNED => [HireServiceRequest::STATUS_EN_ROUTE],
            HireServiceRequest::STATUS_EN_ROUTE => [HireServiceRequest::STATUS_ARRIVED],
            HireServiceRequest::STATUS_ARRIVED => [HireServiceRequest::STATUS_IN_PROGRESS],
            HireServiceRequest::STATUS_IN_PROGRESS => [HireServiceRequest::STATUS_COMPLETED],
        ];

        if (! in_array($to, $allowed[$from] ?? [], true)) {
            throw ValidationException::withMessages([
                'status' => ['The job cannot move from '.str_replace('_', ' ', $from).' to '.str_replace('_', ' ', $to).'.'],
            ]);
        }
    }

    private function requireApprovedProfileOrCustomer(User $user): void
    {
        $profile = HireProfile::query()->where('user_id', $user->id)->first();

        if ($profile !== null && $profile->status === HireProfile::STATUS_SUSPENDED) {
            throw ValidationException::withMessages([
                'profile' => ['Your account is suspended from HireMe!.'],
            ]);
        }
    }

    private function notifyNearbyProfessionals(HireServiceRequest $serviceRequest): void
    {
        $profiles = HireProfile::query()
            ->approved()
            ->where('profession', $serviceRequest->profession)
            ->where('is_online', true)
            ->whereNotNull('latitude')
            ->whereNotNull('longitude')
            ->where('user_id', '!=', $serviceRequest->customer_id)
            ->limit(100)
            ->get()
            ->map(fn (HireProfile $profile) => [
                'profile' => $profile,
                'distance' => $this->distanceKm(
                    $serviceRequest->latitude,
                    $serviceRequest->longitude,
                    $profile->latitude,
                    $profile->longitude,
                ),
            ])
            ->filter(fn (array $row) => $row['distance'] <= self::NEARBY_NOTIFY_RADIUS_KM)
            ->sortBy(fn (array $row) => $row['distance'])
            ->take(self::NEARBY_NOTIFY_LIMIT)
            ->pluck('profile.user_id')
            ->all();

        if ($profiles === []) {
            return;
        }

        $this->notifications->notifyMany(
            $profiles,
            'hire.request_nearby',
            'New HireMe! request near you',
            $serviceRequest->title.' · '.Money::format((int) $serviceRequest->budget_min, $serviceRequest->currency).' budget.',
            [
                'service_request_id' => $serviceRequest->id,
                'profession' => $serviceRequest->profession,
            ],
        );
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function recordEvent(
        HireServiceRequest $serviceRequest,
        ?User $actor,
        string $type,
        ?string $message = null,
        ?float $latitude = null,
        ?float $longitude = null,
        array $data = [],
    ): HireRequestEvent {
        return HireRequestEvent::query()->create([
            'service_request_id' => $serviceRequest->id,
            'actor_id' => $actor?->id,
            'type' => $type,
            'message' => $message === null ? null : mb_substr($message, 0, 255),
            'latitude' => $latitude,
            'longitude' => $longitude,
            'data' => $data === [] ? null : $data,
        ]);
    }

    private function uniqueCode(): string
    {
        do {
            $code = 'HM-'.Str::upper(Str::random(8));
        } while (HireServiceRequest::query()->where('code', $code)->exists());

        return $code;
    }
}
