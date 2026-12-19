<?php

namespace App\Modules\Economy\Services;

use App\Modules\Bookings\Models\BookingEvent;
use App\Modules\Bookings\Models\BookingProperty;
use App\Modules\Bookings\Models\BookingStay;
use App\Modules\Bookings\Models\BookingTicket;
use App\Modules\Delivery\Models\CourierPartner;
use App\Modules\Delivery\Models\Delivery;
use App\Modules\HireMe\Models\HireProfile;
use App\Modules\HireMe\Models\HireServiceRequest;
use App\Modules\Jobs\Models\Gig;
use App\Modules\Jobs\Models\JobApplication;
use App\Modules\Jobs\Models\JobPosting;
use App\Modules\Jobs\Services\GigBoardService;
use App\Modules\Legal\Models\LegalMatter;
use App\Modules\Marketplace\Models\MarketplaceListing;
use App\Modules\Marketplace\Models\MarketplaceOffer;
use App\Modules\Shop\Models\OrderItem;
use App\Modules\Shop\Models\Product;
use App\Modules\Shop\Models\Publisher;
use App\Modules\Shop\Models\Vendor;
use App\Modules\Shop\Models\VendorOrder;
use App\Modules\Taxi\Models\TaxiDriver;
use App\Modules\Taxi\Models\TaxiRide;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\WalletWithdrawal;
use App\Modules\Wallet\Services\WalletService;
use Illuminate\Database\Eloquent\Builder;

/**
 * The on-the-go cockpit: what a member can act on right now, answered in one call.
 *
 * Income answers what already settled; this answers what is waiting. Every row is a
 * count over the member's own records that points at the screen which clears it, so
 * the hub routes into each module instead of re-implementing its workflow.
 */
class GoService
{
    public function __construct(
        private readonly IncomeService $income,
        private readonly WalletService $wallets,
        private readonly GigBoardService $gigs,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function overview(User $user): array
    {
        $roles = $this->roles($user);
        $wallet = $this->wallets->wallet($user);
        $today = $this->netTotals($this->income->categoryTotals($user, today()));
        $month = $this->netTotals($this->income->categoryTotals($user, now()->startOfMonth()));
        $withdrawals = $this->pendingWithdrawals($user);

        return [
            'generated_at' => now()->toIso8601String(),
            'currency' => (string) $wallet->currency,
            'balance' => (int) $wallet->balance,
            'roles' => $roles,
            'money' => [
                'today' => $today['amount'],
                'today_payouts' => $today['count'],
                'this_month' => $month['amount'],
                'this_month_payouts' => $month['count'],
                'pending_payout' => $this->pendingVendorPayout($user),
                'withdrawals_pending' => $withdrawals['count'],
                'withdrawals_amount' => $withdrawals['amount'],
            ],
            'actions' => $this->actions($user, $roles),
            'quick' => $this->quickActions($roles),
            'streams' => $this->income->opportunities($user),
        ];
    }

    /**
     * Which money-making hats the member actually wears, so the hub offers the counter
     * for a hat instead of an empty module.
     *
     * @return array{seller: bool, professional: bool, employer: bool, trader: bool, courier: bool, gig_poster: bool, driver: bool, host: bool, author: bool, lawyer: bool, organizer: bool}
     */
    public function roles(User $user): array
    {
        $hire = HireProfile::query()->where('user_id', $user->id)->first();

        return [
            'seller' => $this->vendor($user) !== null,
            'professional' => $hire !== null && $hire->isApproved(),
            'employer' => $this->postings($user)->exists(),
            'trader' => $this->listings($user)->exists(),
            'gig_poster' => Gig::query()->forUser($user->id)->live()->exists(),
            'courier' => CourierPartner::query()
                ->where('user_id', $user->id)
                ->where('status', CourierPartner::STATUS_ACTIVE)
                ->exists(),
            'driver' => TaxiDriver::query()
                ->where('user_id', $user->id)
                ->where('status', TaxiDriver::STATUS_APPROVED)
                ->exists(),
            'host' => BookingProperty::query()
                ->where('provider_user_id', $user->id)
                ->exists(),
            'author' => $this->authoredBooks($user)->exists()
                || Publisher::query()->where('user_id', $user->id)->exists(),
            'lawyer' => $hire !== null
                && $hire->isApproved()
                && $hire->profession === HireProfile::PROFESSION_LAWYER,
            'organizer' => BookingEvent::query()
                ->where('organizer_user_id', $user->id)
                ->exists(),
        ];
    }

    /**
     * Everything waiting on the member, for the launcher tile badge.
     */
    public function queue(User $user): int
    {
        return array_sum(array_column($this->actions($user, $this->roles($user)), 'count'));
    }

    /**
     * Net earnings since the first of the month — the figure the tile shows when the
     * member has nothing pending.
     */
    public function monthEarned(User $user): int
    {
        return $this->netTotals($this->income->categoryTotals($user, now()->startOfMonth()))['amount'];
    }

    /**
     * Work that is waiting on the member, most urgent first.
     *
     * @param  array<string, bool>  $roles
     * @return list<array<string, mixed>>
     */
    private function actions(User $user, array $roles): array
    {
        $actions = [];

        if ($roles['professional']) {
            $actions[] = $this->action(
                'hire_jobs',
                'Jobs you accepted',
                'Start, finish or chase payment on work already yours.',
                'handyman',
                HireServiceRequest::query()
                    ->where('professional_id', $user->id)
                    ->whereIn('status', [
                        HireServiceRequest::STATUS_ASSIGNED,
                        HireServiceRequest::STATUS_EN_ROUTE,
                        HireServiceRequest::STATUS_ARRIVED,
                        HireServiceRequest::STATUS_IN_PROGRESS,
                        HireServiceRequest::STATUS_WORK_COMPLETED,
                    ])
                    ->count(),
                'hireme-jobs',
                95,
            );
        }

        if ($roles['seller']) {
            $actions[] = $this->action(
                'shop_orders',
                'Orders to prepare',
                'Paid orders waiting on you to pack, ship or hand over.',
                'storefront',
                VendorOrder::query()
                    ->where('vendor_id', $this->vendor($user)?->id)
                    ->whereIn('status', [VendorOrder::STATUS_PENDING, VendorOrder::STATUS_PROCESSING])
                    ->count(),
                'seller-hub',
                90,
            );
        }

        if ($roles['gig_poster']) {
            $actions[] = $this->action(
                'gig_pay',
                'Gig work to pay',
                'Day workers who finished and are waiting on the wage you held.',
                'work',
                $this->gigs->releasesWaiting($user) + $this->gigs->applicationsWaiting($user),
                'gig-mine',
                88,
            );
        }

        if ($roles['courier']) {
            $partnerIds = CourierPartner::query()
                ->where('user_id', $user->id)
                ->select('id');

            $actions[] = $this->action(
                'courier_runs',
                'Parcels on your hands',
                'Pickups and drop-offs still moving through your fleet.',
                'local_shipping',
                Delivery::query()
                    ->where(fn (Builder $query) => $query->where('driver_user_id', $user->id)->orWhereIn('courier_partner_id', $partnerIds))
                    ->whereIn('status', [
                        Delivery::STATUS_ASSIGNED,
                        Delivery::STATUS_PICKED_UP,
                        Delivery::STATUS_OUT_FOR_DELIVERY,
                    ])
                    ->count(),
                'delivery-partner',
                85,
            );
        }

        if ($roles['trader']) {
            $actions[] = $this->action(
                'market_offers',
                'Offers to answer',
                'Buyers who priced your listings and are waiting for a yes or no.',
                'sell',
                MarketplaceOffer::query()
                    ->whereIn('marketplace_listing_id', $this->listings($user)->select('id'))
                    ->where('status', MarketplaceOffer::STATUS_PENDING)
                    ->count(),
                'market-mine',
                80,
            );
        }

        if ($roles['driver']) {
            $driver = TaxiDriver::query()
                ->where('user_id', $user->id)
                ->where('status', TaxiDriver::STATUS_APPROVED)
                ->first();

            if ($driver !== null) {
                $actions[] = $this->action(
                    'taxi_rides',
                    'Rides to drive',
                    'Passengers you accepted who have not been dropped off yet.',
                    'local_taxi',
                    TaxiRide::query()
                        ->where('driver_id', $driver->id)
                        ->whereIn('status', [
                            TaxiRide::STATUS_ASSIGNED,
                            TaxiRide::STATUS_ARRIVED,
                            TaxiRide::STATUS_IN_PROGRESS,
                        ])
                        ->count(),
                    'taxi-driver',
                    92,
                );
            }
        }

        if ($roles['host']) {
            $actions[] = $this->action(
                'stay_bookings',
                'Guests arriving',
                'Confirmed stays that have not checked out yet.',
                'bed',
                BookingStay::query()
                    ->where('provider_user_id', $user->id)
                    ->where('status', BookingStay::STATUS_CONFIRMED)
                    ->whereDate('check_out', '>=', today()->toDateString())
                    ->count(),
                'stays',
                82,
            );
        }

        if ($roles['lawyer']) {
            $actions[] = $this->action(
                'legal_matters',
                'Client matters in hand',
                'Matters you hold whose retainer waits on a hearing or a close.',
                'gavel',
                LegalMatter::query()
                    ->where('lawyer_id', $user->id)
                    ->whereIn('status', [LegalMatter::STATUS_OPEN, LegalMatter::STATUS_HEARING])
                    ->count(),
                'legal',
                86,
            );
        }

        if ($roles['organizer']) {
            $actions[] = $this->action(
                'event_tickets',
                'Tickets to check in',
                'Valid tickets for the events you organize that are not scanned yet.',
                'ticket',
                BookingTicket::query()
                    ->whereIn('booking_event_id', BookingEvent::query()
                        ->where('organizer_user_id', $user->id)
                        ->select('id'))
                    ->where('status', BookingTicket::STATUS_VALID)
                    ->count(),
                'events',
                78,
            );
        }

        if ($roles['author']) {
            $actions[] = $this->action(
                'author_books',
                'Books to resubmit',
                'Submissions that came back for changes before they can earn.',
                'menu_book',
                $this->authoredBooks($user)
                    ->where('submission_status', Product::SUBMISSION_REJECTED)
                    ->count(),
                'author-studio',
                68,
            );
        }

        if ($roles['employer']) {
            $actions[] = $this->action(
                'job_applicants',
                'Applicants to review',
                'People who asked for the work you posted.',
                'work',
                JobApplication::query()
                    ->whereIn('job_posting_id', $this->postings($user)->select('id'))
                    ->whereIn('status', [JobApplication::STATUS_SUBMITTED, JobApplication::STATUS_REVIEWING])
                    ->count(),
                'jobs',
                70,
                ['tab' => 'received'],
            );
        }

        usort($actions, static fn (array $a, array $b): int => [$b['priority'], $b['count']] <=> [$a['priority'], $a['count']]);

        return $actions;
    }

    /**
     * Doors into money, opened in one tap.
     *
     * @param  array<string, bool>  $roles
     * @return list<array{key: string, label: string, body: string, icon: string, screen: string}>
     */
    private function quickActions(array $roles): array
    {
        return [
            [
                'key' => 'sell_item',
                'label' => 'Sell something',
                'body' => 'Put one of your things in front of buyers nearby.',
                'icon' => 'sell',
                'screen' => 'market-create',
            ],
            [
                'key' => 'offer_service',
                'label' => 'Offer a service',
                'body' => $roles['professional']
                    ? 'Your profile is live — take the next request.'
                    : 'Publish what you can do and take live requests.',
                'icon' => 'handyman',
                'screen' => $roles['professional'] ? 'hireme-jobs' : 'hireme-create',
            ],
            [
                'key' => 'find_work',
                'label' => 'Find work today',
                'body' => 'Open requests near you, from trades to tasks.',
                'icon' => 'work',
                'screen' => 'hireme-open-requests',
            ],
            [
                'key' => 'gigs',
                'label' => 'Day work for pay',
                'body' => 'Take a posted gig whose wage is already held, or pay someone for today.',
                'icon' => 'handyman',
                'screen' => 'gig-board',
            ],
            [
                'key' => 'resell',
                'label' => 'Sell for a cut',
                'body' => 'Share a product you rate and the shop pays you when it sells.',
                'icon' => 'sell',
                'screen' => 'resell',
            ],
            [
                'key' => 'my_shop',
                'label' => $roles['seller'] ? 'Run my shop' : 'Open a shop',
                'body' => 'List products, take paid orders and track payouts.',
                'icon' => 'storefront',
                'screen' => 'seller-hub',
            ],
            [
                'key' => 'post_work',
                'label' => 'Post work',
                'body' => 'Put a job in front of people who can do it.',
                'icon' => 'campaign',
                'screen' => 'job-create',
            ],
            [
                'key' => 'cash_out',
                'label' => 'Cash out',
                'body' => 'Move wallet money to your bank or wallet provider.',
                'icon' => 'bolt',
                'screen' => 'wallet-withdraw',
            ],
            [
                'key' => 'drive',
                'label' => $roles['driver'] ? 'Open driver hub' : 'Drive and earn',
                'body' => 'Take ride offers as an approved taxi driver.',
                'icon' => 'local_taxi',
                'screen' => 'taxi-driver',
            ],
            [
                'key' => 'host',
                'label' => $roles['host'] ? 'Run my stays' : 'Host a stay',
                'body' => 'List a room, homestay or hotel and take paid bookings.',
                'icon' => 'bed',
                'screen' => 'stays',
            ],
            [
                'key' => 'publish',
                'label' => $roles['author'] ? 'Open author studio' : 'Publish a book',
                'body' => 'Submit an eBook and earn royalties when it sells or is borrowed.',
                'icon' => 'menu_book',
                'screen' => 'author-studio',
            ],
            [
                'key' => 'legal',
                'label' => $roles['lawyer'] ? 'Open my matters' : 'Take legal matters',
                'body' => 'Approved lawyers hold client retainers and release them on close.',
                'icon' => 'gavel',
                'screen' => 'legal',
            ],
            [
                'key' => 'organize',
                'label' => $roles['organizer'] ? 'Run my events' : 'Organize an event',
                'body' => 'Sell tickets or run an award edition and keep the organizer share.',
                'icon' => 'calendar',
                'screen' => 'events',
            ],
        ];
    }

    /**
     * @return array{amount: int, count: int}
     */
    private function netTotals(array $categories): array
    {
        $amount = 0;
        $count = 0;

        foreach ($categories as $row) {
            $amount += (int) ($row['amount'] ?? 0);
            $count += (int) ($row['count'] ?? 0);
        }

        return ['amount' => $amount, 'count' => $count];
    }

    private function pendingVendorPayout(User $user): int
    {
        $vendor = $this->vendor($user);

        if ($vendor === null) {
            return 0;
        }

        return (int) OrderItem::query()
            ->where('vendor_id', $vendor->id)
            ->where('payout_status', OrderItem::PAYOUT_PENDING)
            ->sum('vendor_amount');
    }

    /**
     * @return array{count: int, amount: int}
     */
    private function pendingWithdrawals(User $user): array
    {
        $rows = WalletWithdrawal::query()
            ->where('user_id', $user->id)
            ->where('status', WalletWithdrawal::STATUS_PENDING)
            ->get(['amount']);

        return ['count' => $rows->count(), 'amount' => (int) $rows->sum('amount')];
    }

    private function vendor(User $user): ?Vendor
    {
        return Vendor::query()
            ->where('user_id', $user->id)
            ->where('status', Vendor::STATUS_ACTIVE)
            ->first();
    }

    private function postings(User $user): Builder
    {
        return JobPosting::query()
            ->where('user_id', $user->id)
            ->where('is_active', true);
    }

    private function listings(User $user): Builder
    {
        return MarketplaceListing::query()
            ->where('user_id', $user->id)
            ->whereIn('status', [MarketplaceListing::STATUS_ACTIVE, MarketplaceListing::STATUS_RESERVED]);
    }

    private function authoredBooks(User $user): Builder
    {
        return Product::query()
            ->where('product_type', Product::TYPE_EBOOK)
            ->where(function (Builder $query) use ($user): void {
                $query->where('contributor_id', $user->id)
                    ->orWhereIn('vendor_id', Vendor::query()->where('user_id', $user->id)->select('id'));
            });
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function action(string $key, string $label, string $body, string $icon, int $count, string $screen, int $priority, array $params = []): array
    {
        return [
            'key' => $key,
            'label' => $label,
            'body' => $body,
            'icon' => $icon,
            'count' => $count,
            'waiting' => $count > 0,
            'screen' => $screen,
            'params' => $params,
            'priority' => $priority,
        ];
    }
}
