<?php

namespace App\Modules\Economy\Services;

use App\Modules\Bookings\Models\BookingEvent;
use App\Modules\Bookings\Models\BookingProperty;
use App\Modules\Cinema\Models\CinemaVenue;
use App\Modules\Delivery\Models\CourierPartner;
use App\Modules\Dining\Models\DiningVenue;
use App\Modules\Economy\Models\IncomeProfile;
use App\Modules\HireMe\Models\HireProfile;
use App\Modules\Jobs\Models\GigApplication;
use App\Modules\Jobs\Models\JobTeam;
use App\Modules\Jobs\Models\JobTeamMember;
use App\Modules\Learning\Models\Course;
use App\Modules\Savings\Models\SavingsAccount;
use App\Modules\Shop\Models\Product;
use App\Modules\Shop\Models\Publisher;
use App\Modules\Shop\Models\ResellerEarning;
use App\Modules\Shop\Models\ResellerLink;
use App\Modules\Shop\Models\Vendor;
use App\Modules\Tours\Models\Tour;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use App\Modules\Wellness\Models\WellnessVenue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The income universe: one ledger-backed view over every way a member earns.
 *
 * Every figure is derived from wallet transactions, so the hub always agrees
 * with the money. Categories only group reasons; they never invent balances.
 */
class IncomeService
{
    /**
     * Income streams and the wallet reasons that fund them. Reversal reasons
     * are debits and are subtracted so a refunded payout does not inflate the
     * member's lifetime income.
     *
     * @var array<string, array{label: string, description: string, icon: string, reasons: list<string>, reversals: list<string>}>
     */
    public const CATEGORIES = [
        'work' => [
            'label' => 'Work & HireMe',
            'description' => 'Jobs, day work and professional services settled through Atutu.',
            'icon' => 'work',
            'reasons' => [WalletTransaction::REASON_HIRE_EARNING, WalletTransaction::REASON_GIG_EARNING],
            'reversals' => [],
        ],
        'crew' => [
            'label' => 'Crew payouts',
            'description' => 'Your share when a crew job settles.',
            'icon' => 'users',
            'reasons' => [WalletTransaction::REASON_TEAM_EARNING],
            'reversals' => [WalletTransaction::REASON_TEAM_EARNING_REVERSAL],
        ],
        'business' => [
            'label' => 'Business sales',
            'description' => 'Shop orders, trade releases and private sales.',
            'icon' => 'storefront',
            'reasons' => [
                WalletTransaction::REASON_VENDOR_SALE,
                WalletTransaction::REASON_RESELLER_EARNING,
                WalletTransaction::REASON_TRADE_ESCROW_RELEASE,
                WalletTransaction::REASON_POINTBID_SALE,
            ],
            'reversals' => [
                WalletTransaction::REASON_VENDOR_REVERSAL,
                WalletTransaction::REASON_RESELLER_REVERSAL,
                WalletTransaction::REASON_POINTBID_SALE_REVERSAL,
            ],
        ],
        'creator' => [
            'label' => 'Creator income',
            'description' => 'Royalties, tips, courses, music and eBooks.',
            'icon' => 'sparkles',
            'reasons' => [
                WalletTransaction::REASON_ROYALTY_EARNING,
                WalletTransaction::REASON_MUSIC_ROYALTY,
                WalletTransaction::REASON_MUSIC_TIP_IN,
                WalletTransaction::REASON_COURSE_EARNING,
                WalletTransaction::REASON_EBOOK_RENTAL_EARNING,
                WalletTransaction::REASON_SHORT_TIP_IN,
                WalletTransaction::REASON_SHORT_PLAY_BONUS,
            ],
            'reversals' => [
                WalletTransaction::REASON_ROYALTY_REVERSAL,
                WalletTransaction::REASON_EBOOK_RENTAL_REVERSAL,
            ],
        ],
        'services' => [
            'label' => 'Services & gigs',
            'description' => 'Stays, tickets, dining, tours, wellness, rides and rewards for returns.',
            'icon' => 'handshake',
            'reasons' => [
                WalletTransaction::REASON_STAY_EARNING,
                WalletTransaction::REASON_TICKET_EARNING,
                WalletTransaction::REASON_DINING_EARNING,
                WalletTransaction::REASON_CINEMA_EARNING,
                WalletTransaction::REASON_TOUR_EARNING,
                WalletTransaction::REASON_WELLNESS_EARNING,
                WalletTransaction::REASON_TAXI_EARNING,
                WalletTransaction::REASON_TAXI_TIP,
                WalletTransaction::REASON_TAXI_COMPENSATION,
                WalletTransaction::REASON_FOUND_LOST_REWARD_PAID,
            ],
            'reversals' => [],
        ],
        'rewards' => [
            'label' => 'Rewards & referrals',
            'description' => 'Platform rewards for sharing work and growing the network.',
            'icon' => 'gift',
            'reasons' => [WalletTransaction::REASON_JOB_REFERRAL_REWARD],
            'reversals' => [],
        ],
        'investment' => [
            'label' => 'Savings & interest',
            'description' => 'Interest earned on Atutu savings.',
            'icon' => 'bank',
            'reasons' => [WalletTransaction::REASON_SAVINGS_INTEREST],
            'reversals' => [],
        ],
        'awards' => [
            'label' => 'Awards & prizes',
            'description' => 'Organizer payouts from award editions and boosted votes.',
            'icon' => 'trophy',
            'reasons' => [WalletTransaction::REASON_AWARD_EARNING],
            'reversals' => [],
        ],
        'legal' => [
            'label' => 'Legal practice',
            'description' => 'Legal fees released to lawyers when a client matter closes.',
            'icon' => 'gavel',
            'reasons' => [WalletTransaction::REASON_LEGAL_FEE_PAID],
            'reversals' => [],
        ],
    ];

    /**
     * Human labels for the fine-grained ledger reasons.
     *
     * @var array<string, string>
     */
    private const REASON_LABELS = [
        WalletTransaction::REASON_HIRE_EARNING => 'HireMe job settled',
        WalletTransaction::REASON_GIG_EARNING => 'Gig wage paid',
        WalletTransaction::REASON_TEAM_EARNING => 'Crew payout',
        WalletTransaction::REASON_TEAM_EARNING_REVERSAL => 'Crew payout reversed',
        WalletTransaction::REASON_VENDOR_SALE => 'Shop sale',
        WalletTransaction::REASON_VENDOR_REVERSAL => 'Shop sale reversed',
        WalletTransaction::REASON_RESELLER_EARNING => 'Reseller commission',
        WalletTransaction::REASON_RESELLER_REVERSAL => 'Reseller commission reversed',
        WalletTransaction::REASON_TRADE_ESCROW_RELEASE => 'Trade escrow released',
        WalletTransaction::REASON_POINTBID_SALE => 'Private sale',
        WalletTransaction::REASON_ROYALTY_EARNING => 'Royalty',
        WalletTransaction::REASON_ROYALTY_REVERSAL => 'Royalty reversed',
        WalletTransaction::REASON_EBOOK_RENTAL_EARNING => 'eBook rental earning',
        WalletTransaction::REASON_EBOOK_RENTAL_REVERSAL => 'eBook rental earning reversed',
        WalletTransaction::REASON_MUSIC_ROYALTY => 'Music royalty',
        WalletTransaction::REASON_MUSIC_TIP_IN => 'Music tip',
        WalletTransaction::REASON_SHORT_TIP_IN => 'Short tip',
        WalletTransaction::REASON_SHORT_PLAY_BONUS => 'Short play bonus',
        WalletTransaction::REASON_COURSE_EARNING => 'Course earning',
        WalletTransaction::REASON_STAY_EARNING => 'Stay payout',
        WalletTransaction::REASON_TICKET_EARNING => 'Ticket payout',
        WalletTransaction::REASON_DINING_EARNING => 'Dining payout',
        WalletTransaction::REASON_CINEMA_EARNING => 'Cinema payout',
        WalletTransaction::REASON_TOUR_EARNING => 'Tour payout',
        WalletTransaction::REASON_WELLNESS_EARNING => 'Wellness payout',
        WalletTransaction::REASON_TAXI_EARNING => 'Ride earning',
        WalletTransaction::REASON_TAXI_TIP => 'Ride tip',
        WalletTransaction::REASON_TAXI_COMPENSATION => 'Ride compensation',
        WalletTransaction::REASON_FOUND_LOST_REWARD_PAID => 'Returned item reward',
        WalletTransaction::REASON_JOB_REFERRAL_REWARD => 'Referral reward',
        WalletTransaction::REASON_SAVINGS_INTEREST => 'Savings interest',
        WalletTransaction::REASON_AWARD_EARNING => 'Award earning',
        WalletTransaction::REASON_LEGAL_FEE_PAID => 'Legal fee earned',
    ];

    public function __construct(private readonly WalletService $wallets) {}

    /**
     * @return list<array{key: string, label: string, description: string, icon: string}>
     */
    public function catalog(): array
    {
        return collect(self::CATEGORIES)
            ->map(fn (array $category, string $key): array => [
                'key' => $key,
                'label' => $category['label'],
                'description' => $category['description'],
                'icon' => $category['icon'],
            ])
            ->values()
            ->all();
    }

    /**
     * @return list<string>
     */
    public function categoryKeys(): array
    {
        return array_keys(self::CATEGORIES);
    }

    /**
     * @return array<string, mixed>
     */
    public function summary(User $user): array
    {
        $wallet = $this->wallets->wallet($user);
        $currency = (string) $wallet->currency;

        $monthStart = now()->startOfMonth();
        $lastMonthStart = $monthStart->copy()->subMonth();
        $lastMonthEnd = $monthStart->copy()->subSecond();

        $lifetime = $this->net($this->incomeQuery($user));
        $thisMonth = $this->net($this->incomeQuery($user, $monthStart));
        $lastMonth = $this->net($this->incomeQuery($user, $lastMonthStart, $lastMonthEnd));
        $last30 = $this->net($this->incomeQuery($user, now()->subDays(30)));
        $trailing12 = $this->net($this->incomeQuery($user, now()->subMonths(12)));

        $categories = $this->categoryTotals($user, null, null);
        $recent30 = $this->categoryTotals($user, now()->subDays(30), null);

        $rows = collect($this->catalog())
            ->map(function (array $category) use ($categories, $recent30, $lifetime): array {
                $amount = (int) ($categories[$category['key']]['amount'] ?? 0);
                $count = (int) ($categories[$category['key']]['count'] ?? 0);

                return $category + [
                    'amount' => $amount,
                    'count' => $count,
                    'last_30_days' => (int) ($recent30[$category['key']]['amount'] ?? 0),
                    'share_bps' => $lifetime > 0 ? (int) min(10000, round(($amount / $lifetime) * 10000)) : 0,
                ];
            })
            ->filter(fn (array $row): bool => $row['amount'] !== 0 || $row['count'] > 0)
            ->sortByDesc('amount')
            ->values();

        $tier = $this->tierFor($trailing12);
        $profile = $this->profile($user);

        return [
            'currency' => $currency,
            'balance' => (int) $wallet->balance,
            'profile' => $profile,
            'totals' => [
                'lifetime' => $lifetime,
                'this_month' => $thisMonth,
                'last_month' => $lastMonth,
                'last_30_days' => $last30,
                'trailing_12_months' => $trailing12,
                'growth_bps' => $lastMonth > 0
                    ? (int) max(-10000, min(100000, round((($thisMonth - $lastMonth) / $lastMonth) * 10000)))
                    : null,
                'income_sources' => $rows->count(),
                'payouts' => (int) $rows->sum('count'),
                'monthly_goal' => $profile['monthly_goal'],
                'goal_progress_bps' => $profile['monthly_goal'] > 0
                    ? (int) min(10000, round(($thisMonth / $profile['monthly_goal']) * 10000))
                    : null,
                'tier' => $tier,
            ],
            'categories' => $rows->all(),
            'monthly' => $this->monthlySeries($user, 6),
            'recent' => $this->recentIncome($user),
        ];
    }

    /**
     * Public leaderboard. Amounts are only exposed when the member opted in;
     * rank and tier are still useful when the amount is hidden.
     *
     * @return array{entries: list<array<string, mixed>>, me: array<string, mixed>|null, period: string, category: ?string, limit: int}
     */
    public function leaderboard(User $viewer, string $period = '12m', ?string $category = null, ?int $limit = null): array
    {
        $limit = max(1, min(50, $limit ?? (int) config('atutu.economy.leaderboard_limit', 20)));
        [$from, $to] = $this->periodRange($period);

        $net = $this->netByUser($from, $to, $category, true);
        $trailing = $this->netByUser(now()->subMonths(12), null, null, true);

        $top = $net->sortDesc()->take($limit);
        $userIds = $top->keys()->map(fn ($id): int => (int) $id)->all();

        $users = User::query()->whereIn('id', $userIds)->get()->keyBy('id');
        $profiles = IncomeProfile::query()->whereIn('user_id', $userIds)->get()->keyBy('user_id');
        $hireProfiles = HireProfile::query()->whereIn('user_id', $userIds)->get()->keyBy('user_id');

        $entries = [];
        $rank = 0;

        foreach ($top as $userId => $amount) {
            $user = $users->get((int) $userId);

            if ($user === null) {
                continue;
            }

            $profile = $profiles->get((int) $userId);
            $hire = $hireProfiles->get((int) $userId);
            $rank++;

            $entries[] = [
                'rank' => $rank,
                'user' => [
                    'id' => $user->id,
                    // Public board: never fall back to the phone number.
                    'name' => $user->name ?: ($user->username ? '@'.$user->username : 'Atutu member'),
                    'username' => $user->username,
                    'avatar_url' => $user->avatar_url,
                ],
                'headline' => $profile?->headline ?: $hire?->headline,
                'profession' => $hire?->profession,
                'categories' => collect($profile?->categories ?? [])
                    ->filter(fn ($key): bool => isset(self::CATEGORIES[$key]))
                    ->values()
                    ->all(),
                'amount' => $profile?->show_amounts || $user->id === $viewer->id ? (int) $amount : null,
                'currency' => $profile?->currency ?: (string) config('atutu.economy.currency', 'ATT'),
                'tier' => $this->tierFor((int) ($trailing->get($user->id) ?? 0)),
                'is_me' => $user->id === $viewer->id,
            ];
        }

        $me = null;

        if ($viewer->id !== null) {
            $mine = $net->get($viewer->id);

            if ($mine !== null) {
                $me = [
                    'rank' => $net->filter(fn ($value): bool => (int) $value > (int) $mine)->count() + 1,
                    'amount' => (int) $mine,
                    'tier' => $this->tierFor((int) ($trailing->get($viewer->id) ?? 0)),
                ];
            }
        }

        return [
            'entries' => $entries,
            'me' => $me,
            'period' => $period,
            'category' => $category,
            'limit' => $limit,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function profile(User $user): array
    {
        $profile = IncomeProfile::query()->firstOrNew(['user_id' => $user->id]);
        $hire = HireProfile::query()->where('user_id', $user->id)->first();
        $wallet = $this->wallets->wallet($user);

        return [
            'exists' => $profile->exists,
            'display_name' => $user->displayName(),
            'username' => $user->username,
            'avatar_url' => $user->avatar_url,
            'headline' => $profile->headline,
            'categories' => collect($profile->categories ?? [])
                ->filter(fn ($key): bool => isset(self::CATEGORIES[$key]))
                ->values()
                ->all(),
            'is_public' => (bool) $profile->is_public,
            'show_amounts' => (bool) $profile->show_amounts,
            'monthly_goal' => $profile->monthly_goal === null ? null : (int) $profile->monthly_goal,
            'currency' => $profile->currency ?: (string) $wallet->currency,
            'profession' => $hire?->profession,
            'catalog' => $this->catalog(),
        ];
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    public function updateProfile(User $user, array $attributes): array
    {
        $profile = IncomeProfile::query()->firstOrNew(['user_id' => $user->id]);

        if (array_key_exists('headline', $attributes)) {
            $profile->headline = $attributes['headline'];
        }
        if (array_key_exists('categories', $attributes)) {
            $profile->categories = collect((array) $attributes['categories'])
                ->filter(fn ($key): bool => is_string($key) && isset(self::CATEGORIES[$key]))
                ->unique()
                ->values()
                ->all() ?: null;
        }
        if (array_key_exists('is_public', $attributes)) {
            $profile->is_public = (bool) $attributes['is_public'];
        }
        if (array_key_exists('show_amounts', $attributes)) {
            $profile->show_amounts = (bool) $attributes['show_amounts'];
        }
        if (array_key_exists('monthly_goal', $attributes)) {
            $profile->monthly_goal = $attributes['monthly_goal'] === null ? null : max(0, (int) $attributes['monthly_goal']);
        }
        if (array_key_exists('currency', $attributes) && is_string($attributes['currency'])) {
            $profile->currency = strtoupper($attributes['currency']);
        }
        if ($profile->currency === null) {
            $profile->currency = (string) $this->wallets->wallet($user)->currency;
        }

        $profile->save();

        return $this->profile($user);
    }

    /**
     * Ways to earn, with the member's current setup state and recent income
     * for that stream. The web app maps `action` to its own screens.
     *
     * @return list<array<string, mixed>>
     */
    public function opportunities(User $user): array
    {
        $recent = $this->categoryTotals($user, now()->subDays(30), null);
        $hire = HireProfile::query()->where('user_id', $user->id)->first();
        $crews = JobTeamMember::query()
            ->where('user_id', $user->id)
            ->where('status', JobTeam::STATUS_ACTIVE)
            ->count();
        $vendor = Vendor::query()->where('user_id', $user->id)->first();
        $artist = Vendor::query()
            ->where('user_id', $user->id)
            ->where('vendor_type', Vendor::TYPE_ARTIST)
            ->first();
        $courses = Course::query()->where('user_id', $user->id)->count();
        $resellLinks = ResellerLink::query()
            ->where('user_id', $user->id)
            ->where('status', ResellerLink::STATUS_ACTIVE)
            ->count();
        $reselling = ResellerEarning::query()
            ->where('user_id', $user->id)
            ->where('status', ResellerEarning::STATUS_PAID)
            ->where('paid_at', '>=', now()->subDays(30))
            ->selectRaw('COALESCE(SUM(amount), 0) as total, COUNT(*) as entries')
            ->first();
        $gigs = GigApplication::query()
            ->where('worker_user_id', $user->id)
            ->where('status', GigApplication::STATUS_RELEASED)
            ->where('released_at', '>=', now()->subDays(30))
            ->selectRaw('COALESCE(SUM(payout_amount), 0) as total, COUNT(*) as entries')
            ->first();
        $gigHeld = GigApplication::query()
            ->where('worker_user_id', $user->id)
            ->whereIn('status', GigApplication::WAITING_STATUSES)
            ->count();
        $serviceVenue = BookingProperty::query()
            ->where('provider_user_id', $user->id)
            ->where('status', BookingProperty::STATUS_PUBLISHED)
            ->exists()
            || DiningVenue::query()
                ->where('provider_user_id', $user->id)
                ->where('status', DiningVenue::STATUS_PUBLISHED)
                ->exists()
            || CinemaVenue::query()
                ->where('provider_user_id', $user->id)
                ->where('status', CinemaVenue::STATUS_PUBLISHED)
                ->exists()
            || WellnessVenue::query()
                ->where('provider_user_id', $user->id)
                ->where('status', WellnessVenue::STATUS_PUBLISHED)
                ->exists()
            || Tour::query()
                ->where('provider_user_id', $user->id)
                ->where('status', Tour::STATUS_PUBLISHED)
                ->exists();
        $savings = SavingsAccount::query()
            ->where('user_id', $user->id)
            ->where('status', SavingsAccount::STATUS_ACTIVE)
            ->exists();
        $organizer = BookingEvent::query()
            ->where('organizer_user_id', $user->id)
            ->exists();
        $legalProfile = HireProfile::query()
            ->where('user_id', $user->id)
            ->where('profession', HireProfile::PROFESSION_LAWYER)
            ->first();
        $books = Product::query()
            ->where('product_type', Product::TYPE_EBOOK)
            ->where(function (Builder $query) use ($user): void {
                $query->where('contributor_id', $user->id)
                    ->orWhereIn('vendor_id', Vendor::query()->where('user_id', $user->id)->select('id'));
            })
            ->count();
        $publisher = Publisher::query()->where('user_id', $user->id)->exists();
        $courier = CourierPartner::query()->where('user_id', $user->id)->first();

        $earned = fn (string $category, string $field = 'amount'): int => (int) ($recent[$category][$field] ?? 0);

        return [
            [
                'key' => 'work',
                'label' => 'Take work from the job board',
                'description' => 'Apply to open jobs, or let employers find your profile.',
                'status' => 'open',
                'action' => 'jobs',
                'earned_30d' => $earned('work'),
                'payouts_30d' => $earned('work', 'count'),
            ],
            [
                'key' => 'gig',
                'label' => 'Do a day work gig',
                'description' => 'Take a posted job for a stated wage; the money is held before you turn up.',
                'status' => ((int) ($gigs->entries ?? 0)) > 0 || $gigHeld > 0 ? 'active' : 'open',
                'action' => 'gigs',
                'earned_30d' => (int) ($gigs->total ?? 0),
                'payouts_30d' => (int) ($gigs->entries ?? 0),
            ],
            [
                'key' => 'professional',
                'label' => 'Offer professional services',
                'description' => 'Publish a HireMe! profile and receive live requests.',
                'status' => $hire === null
                    ? 'setup'
                    : ($hire->isApproved() ? 'active' : ($hire->status === HireProfile::STATUS_PENDING ? 'pending' : 'setup')),
                'action' => 'hireme',
                'earned_30d' => $earned('work'),
                'payouts_30d' => $earned('work', 'count'),
            ],
            [
                'key' => 'crew',
                'label' => 'Earn with a crew',
                'description' => 'Join a crew, share big jobs and split every payout automatically.',
                'status' => $crews > 0 ? 'active' : 'setup',
                'action' => 'job-teams',
                'earned_30d' => $earned('crew'),
                'payouts_30d' => $earned('crew', 'count'),
            ],
            [
                'key' => 'business',
                'label' => 'Sell through a shop',
                'description' => 'List products, take orders and get paid from your wallet.',
                'status' => $vendor === null ? 'setup' : ($vendor->status === Vendor::STATUS_ACTIVE ? 'active' : 'pending'),
                'action' => 'seller-hub',
                'earned_30d' => $earned('business'),
                'payouts_30d' => $earned('business', 'count'),
            ],
            [
                'key' => 'resell',
                'label' => 'Sell for other shops',
                'description' => 'Share a product you rate and keep a cut of every sale it brings.',
                'status' => $resellLinks > 0 ? 'active' : 'open',
                'action' => 'resell',
                'earned_30d' => (int) ($reselling->total ?? 0),
                'payouts_30d' => (int) ($reselling->entries ?? 0),
            ],
            [
                'key' => 'creator',
                'label' => 'Create and publish',
                'description' => 'Release music, eBooks and courses and collect royalties and tips.',
                'status' => $artist !== null || $courses > 0 ? 'active' : 'setup',
                'action' => 'music-studio',
                'earned_30d' => $earned('creator'),
                'payouts_30d' => $earned('creator', 'count'),
            ],
            [
                'key' => 'rewards',
                'label' => 'Grow the network',
                'description' => 'Share jobs and invites; earn when people you bring get hired.',
                'status' => 'open',
                'action' => 'jobs',
                'earned_30d' => $earned('rewards'),
                'payouts_30d' => $earned('rewards', 'count'),
            ],
            [
                'key' => 'services',
                'label' => 'Host and offer services',
                'description' => 'Open a stay, restaurant, cinema, tour or wellness venue and earn when guests book.',
                'status' => $serviceVenue ? 'active' : 'setup',
                'action' => 'stays',
                'earned_30d' => $earned('services'),
                'payouts_30d' => $earned('services', 'count'),
            ],
            [
                'key' => 'savings',
                'label' => 'Grow savings and earn interest',
                'description' => 'Keep money in a savings plan and collect interest without lifting a finger.',
                'status' => $savings ? 'active' : 'open',
                'action' => 'savings',
                'earned_30d' => $earned('investment'),
                'payouts_30d' => $earned('investment', 'count'),
            ],
            [
                'key' => 'awards',
                'label' => 'Organize an award edition',
                'description' => 'Run an award ceremony and keep the organizer share of boosted votes.',
                'status' => $organizer ? 'active' : 'setup',
                'action' => 'awards',
                'earned_30d' => $earned('awards'),
                'payouts_30d' => $earned('awards', 'count'),
            ],
            [
                'key' => 'legal',
                'label' => 'Practise law',
                'description' => 'Approved lawyers take client matters and are paid when the retainer is released.',
                'status' => $legalProfile === null
                    ? 'setup'
                    : ($legalProfile->isApproved() ? 'active' : ($legalProfile->status === HireProfile::STATUS_PENDING ? 'pending' : 'setup')),
                'action' => 'legal',
                'earned_30d' => $earned('legal'),
                'payouts_30d' => $earned('legal', 'count'),
            ],
            [
                'key' => 'publishing',
                'label' => 'Publish eBooks',
                'description' => 'Submit books and reading series and earn royalties when they sell or are borrowed.',
                'status' => $books > 0 || $publisher ? 'active' : 'setup',
                'action' => 'author-studio',
                'earned_30d' => $earned('creator'),
                'payouts_30d' => $earned('creator', 'count'),
            ],
            [
                'key' => 'delivery',
                'label' => 'Deliver parcels',
                'description' => 'Join as a courier partner and earn on every parcel you move.',
                'status' => $courier === null
                    ? 'open'
                    : ($courier->status === CourierPartner::STATUS_ACTIVE ? 'active' : ($courier->status === CourierPartner::STATUS_PENDING ? 'pending' : 'open')),
                'action' => 'delivery-partner',
                'earned_30d' => 0,
                'payouts_30d' => 0,
            ],
        ];
    }

    /**
     * @return array{key: string, label: string, min: int, next: array{key: string, label: string, min: int}|null, next_remaining: int, progress_bps: int}
     */
    public function tierFor(int $amount): array
    {
        $amount = max(0, $amount);

        /** @var list<array{key: string, label: string, min: int}> $tiers */
        $tiers = collect(config('atutu.economy.tiers', []))
            ->filter(fn ($tier): bool => is_array($tier) && isset($tier['key'], $tier['label'], $tier['min']))
            ->map(fn (array $tier): array => [
                'key' => (string) $tier['key'],
                'label' => (string) $tier['label'],
                'min' => (int) $tier['min'],
            ])
            ->sortBy('min')
            ->values()
            ->all();

        if ($tiers === []) {
            $tiers = [['key' => 'starter', 'label' => 'Starter', 'min' => 0]];
        }

        $current = $tiers[0];
        $next = null;

        foreach ($tiers as $index => $tier) {
            if ($amount >= $tier['min']) {
                $current = $tier;
                $next = $tiers[$index + 1] ?? null;
            }
        }

        $progress = 10000;
        $remaining = 0;

        if ($next !== null) {
            $span = max(1, $next['min'] - $current['min']);
            $progress = (int) max(0, min(10000, round((($amount - $current['min']) / $span) * 10000)));
            $remaining = max(0, $next['min'] - $amount);
        }

        return [
            'key' => $current['key'],
            'label' => $current['label'],
            'min' => $current['min'],
            'next' => $next,
            'next_remaining' => $remaining,
            'progress_bps' => $progress,
        ];
    }

    /**
     * Net income per stream for a period.
     *
     * @return array<string, array{amount: int, count: int}>
     */
    public function categoryTotals(User $user, ?Carbon $from = null, ?Carbon $to = null): array
    {
        $rows = $this->incomeQuery($user, $from, $to)
            ->get(['reason', 'type', 'amount']);

        $totals = [];

        foreach ($rows as $row) {
            $category = $this->categoryForReason((string) $row->reason);

            if ($category === null) {
                continue;
            }

            $totals[$category] ??= ['amount' => 0, 'count' => 0];
            $totals[$category]['amount'] += $row->type === WalletTransaction::TYPE_CREDIT
                ? (int) $row->amount
                : -(int) $row->amount;

            if ($row->type === WalletTransaction::TYPE_CREDIT) {
                $totals[$category]['count']++;
            }
        }

        return $totals;
    }

    /**
     * @return list<array{month: string, label: string, amount: int}>
     */
    public function monthlySeries(User $user, int $months = 6): array
    {
        $months = max(1, min(24, $months));
        $start = now()->startOfMonth()->subMonths($months - 1);

        $rows = $this->incomeQuery($user, $start)->get(['type', 'reason', 'amount', 'created_at']);
        $buckets = [];

        for ($offset = 0; $offset < $months; $offset++) {
            $month = $start->copy()->addMonths($offset);
            $buckets[$month->format('Y-m')] = [
                'month' => $month->format('Y-m'),
                'label' => $month->format('M'),
                'amount' => 0,
            ];
        }

        foreach ($rows as $row) {
            $key = optional($row->created_at)->format('Y-m');

            if ($key === null || ! isset($buckets[$key])) {
                continue;
            }

            $buckets[$key]['amount'] += $row->type === WalletTransaction::TYPE_CREDIT
                ? (int) $row->amount
                : -(int) $row->amount;
        }

        return array_values($buckets);
    }

    /**
     * Latest settled income entries.
     *
     * @return list<array<string, mixed>>
     */
    public function recentIncome(User $user, int $limit = 6): array
    {
        return $this->incomeQuery($user)
            ->where('type', WalletTransaction::TYPE_CREDIT)
            ->latest('id')
            ->limit(max(1, min(20, $limit)))
            ->get()
            ->map(function (WalletTransaction $transaction): array {
                $category = $this->categoryForReason((string) $transaction->reason);

                return [
                    'id' => $transaction->id,
                    'reason' => $transaction->reason,
                    'label' => self::REASON_LABELS[$transaction->reason] ?? ucfirst(str_replace('_', ' ', (string) $transaction->reason)),
                    'category' => $category,
                    'category_label' => $category === null ? null : self::CATEGORIES[$category]['label'],
                    'amount' => (int) $transaction->amount,
                    'currency' => $transaction->currency,
                    'description' => $transaction->description,
                    'created_at' => optional($transaction->created_at)->toIso8601String(),
                ];
            })
            ->values()
            ->all();
    }

    public function categoryForReason(string $reason): ?string
    {
        foreach (self::CATEGORIES as $key => $category) {
            if (in_array($reason, $category['reasons'], true) || in_array($reason, $category['reversals'], true)) {
                return $key;
            }
        }

        return null;
    }

    /**
     * Platform-wide economy health for the admin console.
     *
     * @return array<string, int>
     */
    public function platformStats(): array
    {
        $year = $this->netByUser(now()->subMonths(12), null, null, false)
            ->filter(fn ($value): bool => (int) $value > 0);
        $month = $this->netByUser(now()->startOfMonth(), null, null, false)
            ->filter(fn ($value): bool => (int) $value > 0);
        $recent = $this->netByUser(now()->subDays(30), null, null, false)
            ->filter(fn ($value): bool => (int) $value > 0);

        $profiles = IncomeProfile::query();
        $payouts = $this->platformIncomeQuery(now()->subDays(30))
            ->where('type', WalletTransaction::TYPE_CREDIT)
            ->count();

        return [
            'earners' => $year->count(),
            'lifetime_12m' => (int) $year->sum(),
            'this_month' => (int) $month->sum(),
            'last_30_days' => (int) $recent->sum(),
            'avg_12m' => $year->count() > 0 ? (int) round($year->sum() / $year->count()) : 0,
            'payouts_30d' => $payouts,
            'profiles' => (clone $profiles)->count(),
            'public_profiles' => (clone $profiles)->where('is_public', true)->count(),
            'amounts_shown' => (clone $profiles)->where('show_amounts', true)->count(),
        ];
    }

    /**
     * Platform income by stream for the admin console.
     *
     * @return list<array{key: string, label: string, icon: string, amount: int, count: int, share_bps: int}>
     */
    public function platformCategories(?Carbon $from = null, ?Carbon $to = null): array
    {
        $rows = $this->platformIncomeQuery($from, $to)->get(['reason', 'type', 'amount']);
        $totals = [];

        foreach ($rows as $row) {
            $category = $this->categoryForReason((string) $row->reason);

            if ($category === null) {
                continue;
            }

            $totals[$category] ??= ['amount' => 0, 'count' => 0];
            $totals[$category]['amount'] += $row->type === WalletTransaction::TYPE_CREDIT
                ? (int) $row->amount
                : -(int) $row->amount;

            if ($row->type === WalletTransaction::TYPE_CREDIT) {
                $totals[$category]['count']++;
            }
        }

        $gross = max(0, array_sum(array_column($totals, 'amount')));

        return collect($this->catalog())
            ->map(fn (array $category): array => [
                'key' => $category['key'],
                'label' => $category['label'],
                'icon' => $category['icon'],
                'amount' => (int) ($totals[$category['key']]['amount'] ?? 0),
                'count' => (int) ($totals[$category['key']]['count'] ?? 0),
                'share_bps' => $gross > 0
                    ? (int) min(10000, round(((int) ($totals[$category['key']]['amount'] ?? 0) / $gross) * 10000))
                    : 0,
            ])
            ->sortByDesc('amount')
            ->values()
            ->all();
    }

    /**
     * Admin leaderboard across every member, including private profiles.
     *
     * @return list<array<string, mixed>>
     */
    public function platformLeaderboard(string $period = '30d', ?string $category = null, int $limit = 25): array
    {
        $limit = max(1, min(100, $limit));
        [$from, $to] = $this->periodRange($period);

        $net = $this->netByUser($from, $to, $category, false)->filter(fn ($value): bool => (int) $value > 0);
        $trailing = $this->netByUser(now()->subMonths(12), null, null, false);

        $top = $net->sortDesc()->take($limit);
        $userIds = $top->keys()->map(fn ($id): int => (int) $id)->all();

        $users = User::query()->whereIn('id', $userIds)->get()->keyBy('id');
        $profiles = IncomeProfile::query()->whereIn('user_id', $userIds)->get()->keyBy('user_id');

        $entries = [];
        $rank = 0;

        foreach ($top as $userId => $amount) {
            $user = $users->get((int) $userId);

            if ($user === null) {
                continue;
            }

            $profile = $profiles->get((int) $userId);
            $rank++;

            $entries[] = [
                'rank' => $rank,
                'user' => [
                    'id' => $user->id,
                    'name' => $user->displayName(),
                    'username' => $user->username,
                    'phone' => $user->phone,
                ],
                'amount' => (int) $amount,
                'tier' => $this->tierFor((int) ($trailing->get($user->id) ?? 0)),
                'is_public' => (bool) $profile?->is_public,
                'show_amounts' => (bool) $profile?->show_amounts,
                'profile_id' => $profile?->id,
                'categories' => collect($profile?->categories ?? [])
                    ->filter(fn ($key): bool => isset(self::CATEGORIES[$key]))
                    ->values()
                    ->all(),
            ];
        }

        return $entries;
    }

    /**
     * Where one member sits on the platform leaderboard, even when their
     * profile is private.
     *
     * @return array{rank: int, earners: int, amount: int, tier: array<string, mixed>}|null
     */
    public function platformRank(User $user, string $period = 'all'): ?array
    {
        [$from, $to] = $this->periodRange($period);

        $net = $this->netByUser($from, $to, null, false);
        $mine = $net->get($user->id);

        if ($mine === null || (int) $mine <= 0) {
            return null;
        }

        $earners = $net->filter(fn ($value): bool => (int) $value > 0)->count();
        $trailing = (int) ($this->netByUser(now()->subMonths(12), null, null, false)->get($user->id) ?? 0);

        return [
            'rank' => $net->filter(fn ($value): bool => (int) $value > (int) $mine)->count() + 1,
            'earners' => $earners,
            'amount' => (int) $mine,
            'tier' => $this->tierFor($trailing),
        ];
    }

    /**
     * @return array<string, float|int|string>
     */
    private function netByUser(?Carbon $from, ?Carbon $to, ?string $category, bool $publicOnly): Collection
    {
        [$creditReasons, $debitReasons] = $this->reasonsFor($category);

        $credits = WalletTransaction::query()
            ->whereNotNull('user_id')
            ->where('type', WalletTransaction::TYPE_CREDIT)
            ->whereIn('reason', $creditReasons)
            ->when($from !== null, fn (Builder $query) => $query->where('created_at', '>=', $from))
            ->when($to !== null, fn (Builder $query) => $query->where('created_at', '<=', $to))
            ->selectRaw('user_id, SUM(amount) as total')
            ->groupBy('user_id');

        $debits = WalletTransaction::query()
            ->whereNotNull('user_id')
            ->where('type', WalletTransaction::TYPE_DEBIT)
            ->whereIn('reason', $debitReasons)
            ->when($from !== null, fn (Builder $query) => $query->where('created_at', '>=', $from))
            ->when($to !== null, fn (Builder $query) => $query->where('created_at', '<=', $to))
            ->selectRaw('user_id, SUM(amount) as total')
            ->groupBy('user_id');

        $query = DB::query()
            ->fromSub($credits, 'credits')
            ->leftJoinSub($debits, 'debits', 'debits.user_id', '=', 'credits.user_id')
            ->selectRaw('credits.user_id as user_id, credits.total - COALESCE(debits.total, 0) as net');

        if ($publicOnly) {
            $query->whereIn('credits.user_id', IncomeProfile::query()->where('is_public', true)->select('user_id'));
        }

        return $query->get()
            ->mapWithKeys(fn ($row): array => [(int) $row->user_id => (int) $row->net]);
    }

    private function net(Builder $query): int
    {
        $credits = (int) (clone $query)->where('type', WalletTransaction::TYPE_CREDIT)->sum('amount');
        $debits = (int) (clone $query)->where('type', WalletTransaction::TYPE_DEBIT)->sum('amount');

        return $credits - $debits;
    }

    private function incomeQuery(User $user, ?Carbon $from = null, ?Carbon $to = null): Builder
    {
        return $this->platformIncomeQuery($from, $to)->where('user_id', $user->id);
    }

    private function platformIncomeQuery(?Carbon $from = null, ?Carbon $to = null): Builder
    {
        [$creditReasons, $debitReasons] = $this->reasonsFor(null);

        return WalletTransaction::query()
            ->whereNotNull('user_id')
            ->where(function (Builder $query) use ($creditReasons, $debitReasons): void {
                $query->where(fn (Builder $query) => $query
                    ->where('type', WalletTransaction::TYPE_CREDIT)
                    ->whereIn('reason', $creditReasons))
                    ->orWhere(fn (Builder $query) => $query
                        ->where('type', WalletTransaction::TYPE_DEBIT)
                        ->whereIn('reason', $debitReasons));
            })
            ->when($from !== null, fn (Builder $query) => $query->where('created_at', '>=', $from))
            ->when($to !== null, fn (Builder $query) => $query->where('created_at', '<=', $to));
    }

    /**
     * @return array{0: list<string>, 1: list<string>}
     */
    private function reasonsFor(?string $category): array
    {
        $categories = $category === null
            ? self::CATEGORIES
            : array_intersect_key(self::CATEGORIES, [$category => true]);

        $credits = [];
        $debits = [];

        foreach ($categories as $definition) {
            $credits = array_merge($credits, $definition['reasons']);
            $debits = array_merge($debits, $definition['reversals']);
        }

        return [array_values(array_unique($credits)), array_values(array_unique($debits))];
    }

    /**
     * @return array{0: Carbon, 1: Carbon}
     */
    private function periodRange(string $period): array
    {
        $to = now();

        return match ($period) {
            '30d' => [now()->subDays(30), $to],
            '90d' => [now()->subDays(90), $to],
            'all' => [now()->subYears(50), $to],
            default => [now()->subMonths(12), $to],
        };
    }
}
