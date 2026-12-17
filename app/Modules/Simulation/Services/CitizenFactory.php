<?php

namespace App\Modules\Simulation\Services;

use App\Modules\Bookings\Models\BookingEvent;
use App\Modules\Bookings\Models\BookingTicketType;
use App\Modules\Chat\Models\Conversation;
use App\Modules\Contacts\Models\Contact;
use App\Modules\Dining\Models\DiningTable;
use App\Modules\Dining\Models\DiningVenue;
use App\Modules\HireMe\Models\HireProfile;
use App\Modules\Shop\Models\Product;
use App\Modules\Shop\Models\Publisher;
use App\Modules\Shop\Models\Vendor;
use App\Modules\Simulation\Models\SimCitizen;
use App\Modules\Simulation\Models\SimEmployment;
use App\Modules\Simulation\Models\SimWorld;
use App\Modules\Simulation\Support\MoneyGuard;
use App\Modules\Simulation\Support\Needs;
use App\Modules\Simulation\Support\PersonaCatalog;
use App\Modules\Simulation\Support\Randomness;
use App\Modules\Simulation\Support\SimGuard;
use App\Modules\Taxi\Models\TaxiDriver;
use App\Modules\Taxi\Models\TaxiVehicleType;
use App\Modules\Tours\Models\Tour;
use App\Modules\Tours\Models\TourDeparture;
use App\Modules\Trade\Models\TradeOrganization;
use App\Modules\Trade\Models\TradeOrganizationMember;
use App\Modules\Users\Models\User;
use App\Modules\Wellness\Models\WellnessService;
use App\Modules\Wellness\Models\WellnessVenue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Builds the town: accounts, personalities, wallets, jobs and friendships.
 *
 * Every row is written the way the platform writes it — a real `User`, a real
 * `HireProfile`, contacts that match on E.164 phone numbers — because the engine
 * only looks convincing if the modules it drives find exactly what they expect to
 * find. The one difference is `is_simulated`, which is what lets the whole
 * population be switched off from analytics without deleting anything.
 *
 * Seeding is idempotent: phones come from a reserved block, an existing account is
 * claimed rather than overwritten, and a non-simulated number that happens to sit
 * in the block makes the factory skip that slot instead of hijacking a person.
 */
class CitizenFactory
{
    /** @var list<array{0: string, 1: int, 2: string}> */
    private const KITCHEN_MENU = [
        ['Mohinga with rice noodles', 2500, 'Fish and lemongrass broth, the way it is poured at dawn.'],
        ['Shan style noodles', 2000, 'Rice noodles with tomato, chicken and a squeeze of lime.'],
        ['Fried rice with chicken', 3000, 'Wok-high heat, spring onion and a fried egg on top.'],
        ['Tea leaf salad with chips', 1800, 'Fermented tea, peanuts, garlic and crisp fried beans.'],
        ['Grilled fish with turmeric', 4000, 'Whole fish in turmeric and charcoal, sweet tamarind dip.'],
        ['Ice milk tea', 1200, 'Strong Ceylon tea with condensed and evaporated milk.'],
    ];

    /** @var list<array{0: string, 1: int, 2: string}> */
    private const BAKERY_MENU = [
        ['Palm sugar cake', 800, 'Dark, sticky and cut in squares at the counter.'],
        ['Butter croissant', 1500, 'Laminated overnight, baked before opening.'],
        ['Coconut rice cake', 900, 'Steamed rice flour, coconut and a pinch of salt.'],
        ['Egg custard pie', 1200, 'Shortcrust with a set custard, eaten cold.'],
        ['Sourdough loaf', 2500, 'Twenty-four hours proved, crusted and sliced to order.'],
        ['Bread pudding with rum', 1800, 'Yesterday loaf, coconut milk and a spoon of raisins.'],
    ];

    /** @var list<array{0: string, 1: int, 2: string}> */
    private const SHOP_SHELF = [
        ['Jasmine rice 5kg', 9000, 'Pounded in the delta, sold by the bag.'],
        ['Cooking oil one litre', 3800, 'Groundnut oil for frying and for the curry pot.'],
        ['Laundry powder one kilo', 3500, 'Heavy scoop, hand-wash friendly.'],
        ['Pack of thirty tea bags', 2000, 'Strong black tea for the morning pot.'],
        ['Detergent bar, pair', 1200, 'Two bars, wrapped together.'],
        ['Candles and matches', 800, 'For the twenty minutes the power takes off.'],
    ];

    /** @var list<array{0: string, 1: int, 2: string}> */
    private const PHARMACY_SHELF = [
        ['Paracetamol 500mg strip', 1500, 'Ten tablets, blister packed.'],
        ['Oral rehydration salts', 900, 'Six sachets for a hot day or a bad stomach.'],
        ['Vitamin C tablets', 2500, 'Chewable, sixty to a bottle.'],
        ['Antiseptic liquid 100ml', 1800, 'Diluted for cuts and cleaned surfaces.'],
        ['Adhesive bandages', 1200, 'Twenty strips, assorted sizes.'],
        ['Hand sanitiser 60ml', 2000, 'Gel with a keyring clip.'],
    ];

    /** @var list<string> */
    private const PRESSES = [
        'Yangon Review Press',
        'Irrawaddy Ink',
        'Mingalar Books',
        'Monsoon Letter Press',
        'Shwe Poetry House',
    ];

    /** @var list<array{0: string, 1: int}> */
    private const DINING_TABLES = [
        ['Window table for two', 2],
        ['Counter table', 4],
        ['Long table by the fan', 6],
    ];

    /** @var list<array{0: string, 1: string, 2: string, 3: int, 4: int}> */
    private const TOWN_TOURS = [
        [
            'Shwedagon at sunrise',
            'Two hours before the heat: the four walkways, the zodiac altar and tea on the terrace.',
            Tour::CATEGORY_CULTURAL,
            150,
            25000,
        ],
        [
            'Old downtown on foot',
            'Colonial arcades, the morning market and the tailors who still work upstairs.',
            Tour::CATEGORY_DAY_TRIP,
            180,
            30000,
        ],
        [
            'Tea shop food crawl',
            'Six counters, six plates, and the story of why each one sits where it does.',
            Tour::CATEGORY_FOOD,
            210,
            35000,
        ],
        [
            'Inya Lake evening loop',
            'A slow walk the length of the east bank, with the library and the sunset in it.',
            Tour::CATEGORY_ADVENTURE,
            120,
            20000,
        ],
        [
            'Bogyoke market and the back lanes',
            'What to buy, what to avoid and where the porters take their break.',
            Tour::CATEGORY_CULTURAL,
            180,
            28000,
        ],
    ];

    public function __construct(private readonly MoneyGuard $money) {}

    /**
     * @return array{created: int, claimed: int, skipped: int, friends: int, jobs: int, funded: int}
     *
     * @throws SimulationRefusalException when the guard says the engine must not run
     */
    public function seed(?string $country = null, ?int $count = null, bool $force = false): array
    {
        $country = strtoupper((string) ($country ?: config('atutu.simulation.countries.0', 'MM')));

        if (($refusal = SimGuard::runnable($country, $force)) !== null) {
            throw new SimulationRefusalException($refusal);
        }

        $count = max(1, $count ?? (int) config('atutu.simulation.citizens.count', 48));
        $world = SimWorld::for($country);
        $clock = Carbon::parse($world->clock_at);

        $stats = ['created' => 0, 'claimed' => 0, 'skipped' => 0, 'friends' => 0, 'jobs' => 0, 'funded' => 0];
        $citizens = [];

        foreach (range(1, $count) as $slot) {
            try {
                // `$stats` is captured by reference: the tally is written inside the
                // transaction closure, and a by-value copy would throw it away.
                $citizen = DB::transaction(function () use ($slot, $country, $clock, &$stats): ?SimCitizen {
                    return $this->citizen($slot, $country, $clock, $stats);
                });
            } catch (Throwable $exception) {
                $stats['skipped']++;

                report($exception);

                continue;
            }

            if ($citizen !== null) {
                $citizens[] = $citizen;
            }
        }

        $citizens = $citizens === []
            ? SimCitizen::query()->where('status', SimCitizen::STATUS_ACTIVE)->with('user')->get()->all()
            : $citizens;

        $stats['friends'] = $this->makeFriends($citizens, $clock);
        $stats['jobs'] = $this->makeJobs($citizens, $clock);

        return $stats;
    }

    /**
     * Tops a simulated wallet back up when it has fallen under the starting floor.
     *
     * Without this a town runs dry after a few weeks of ticks and every citizen
     * spends its days idle, which reads as a broken engine rather than a poor one.
     * Money still enters through the ordinary top-up reason, so the ledger stays
     * balanced against the gateway account.
     */
    public function refill(int $floor): int
    {
        $refilled = 0;

        foreach (SimCitizen::query()->with('user')->where('status', SimCitizen::STATUS_ACTIVE)->cursor() as $citizen) {
            if ($citizen->user === null || ! SimGuard::claims($citizen->user)) {
                continue;
            }

            $balance = $this->money->balance($citizen);

            if ($balance >= $floor) {
                continue;
            }

            $top = Randomness::for((int) $citizen->seed, now()->toDateString());
            $amount = $floor - $balance + $top->between('refill', 0, max(0, $floor));

            if ($amount <= 0) {
                continue;
            }

            $this->money->fund($citizen, $amount, 'Supporting allowance');
            $refilled++;
        }

        return $refilled;
    }

    /**
     * @param  array<string, int>  $stats
     */
    private function citizen(int $slot, string $country, Carbon $clock, array &$stats): ?SimCitizen
    {
        $rng = Randomness::for($slot * 7919, $clock->toDateString());
        $phone = $this->phone($slot);
        $existing = User::query()->byPhone($phone)->first();

        if ($existing !== null && ! SimGuard::claims($existing)) {
            $stats['skipped']++;

            return null;
        }

        $occupation = $this->occupationFor($slot);
        $persona = $this->persona($rng, $occupation, $country, $clock);
        $username = 'sim'.str_pad((string) $slot, 5, '0', STR_PAD_LEFT);

        $user = $existing ?? new User;

        $user->forceFill([
            'name' => $persona['display_name'],
            'phone' => $phone,
            'username' => $user->username ?: $username,
            'account_type' => $occupation['account_type'],
            'country_code' => (string) config('atutu.default_country_code', '95'),
            'gender' => $persona['gender'],
            'about' => $persona['bio'],
            'location_city' => $persona['home_area'],
            'location' => $persona['home_area'],
            'location_lat' => $persona['home_lat'],
            'location_lng' => $persona['home_lng'],
            'location_updated_at' => $clock,
            'discoverable' => true,
            'read_receipts' => true,
            'push_notifications' => false,
            'last_seen_at' => $clock->copy()->subMinutes($rng->between('seen', 0, 120)),
            'is_simulated' => true,
        ])->save();

        // Re-seeding refreshes who a citizen is but never what they have accumulated:
        // wiping needs, assets or spend counters mid-run would throw away the state
        // the engine is acting on and make a town look like it restarted.
        $citizen = SimCitizen::query()->firstOrNew(['user_id' => $user->id]);
        $isFresh = ! $citizen->exists;

        $citizen->forceFill([
            'status' => $isFresh ? SimCitizen::STATUS_ACTIVE : $citizen->status,
            'seed' => $slot * 7919,
            'persona' => $persona,
            'routine' => $this->routine($rng, $persona),
        ]);

        if ($isFresh) {
            $citizen->forceFill([
                'needs' => $this->needs($rng, $persona),
                'assets' => ['home_area' => $persona['home_area'], 'rent_paid_until' => null],
                'stats' => ['created_on' => $clock->toDateString()],
            ]);
        }

        $citizen->save();

        if ($isFresh) {
            $this->money->fund($citizen, $this->openingBalance($rng, $occupation), 'Opening balance');
            $stats['funded']++;
            $stats['created']++;
        } else {
            $stats['claimed']++;
        }

        $citizen->setRelation('user', $user);

        $this->hireProfile($citizen, $occupation, $rng);
        $this->taxiProfile($citizen, $occupation, $rng);
        $this->wellnessClinic($citizen, $occupation, $rng);
        $this->hostedEvent($citizen, $occupation, $rng);
        $this->artistStudio($citizen, $occupation, $rng);
        $this->tradeDesk($citizen, $occupation, $rng);
        $this->kitchenMenu($citizen, $occupation, $rng);
        $this->shopShelves($citizen, $occupation, $rng);
        $this->publishingHouse($citizen, $occupation, $rng);
        $this->diningRoom($citizen, $occupation, $rng);
        $this->tourSchedule($citizen, $occupation, $rng);

        return $citizen;
    }

    /**
     * A singer persona holds an active artist studio with one released track,
     * so neighbours can tip real performances. Written straight to the table
     * like the taxi and clinic setups: the studio application is interactive
     * and charges nothing for a simulated artist.
     */
    private function artistStudio(SimCitizen $citizen, array $occupation, Randomness $rng): void
    {
        if ($citizen->user === null || (string) $occupation['profession'] !== 'singer') {
            return;
        }

        $genres = ['classic myanmar', 'country pop', 'hip hop', 'gospel', 'folk'];

        $vendor = Vendor::query()->updateOrCreate(
            ['user_id' => $citizen->user->id],
            [
                'name' => $citizen->user->displayName(),
                'slug' => 'sim-artist-'.str_pad((string) $citizen->user->id, 5, '0', STR_PAD_LEFT),
                'description' => 'Live at tea shops and weddings around '.((string) $citizen->personaValue('home_area', 'Yangon')).'.',
                'phone' => $citizen->user->phone,
                'viber' => $citizen->user->phone,
                'address' => (string) $citizen->personaValue('home_area', 'Yangon').', Yangon',
                'city' => 'Yangon',
                'vendor_type' => Vendor::TYPE_ARTIST,
                'artist_genre' => (string) $rng->pick('genre', $genres),
                'payout_method' => Vendor::PAYOUT_WALLET,
                'status' => Vendor::STATUS_ACTIVE,
                'seller_policy_accepted_at' => now(),
                'application_submitted_at' => now(),
                'approved_at' => now(),
            ],
        );

        Product::query()->firstOrCreate(
            ['vendor_id' => $vendor->id, 'product_type' => Product::TYPE_MUSIC],
            [
                'name' => 'Mingalarpar Street',
                'slug' => 'sim-track-'.str_pad((string) $citizen->user->id, 5, '0', STR_PAD_LEFT),
                'description' => 'A song about the neighbourhood — recorded at home, mixed by friends.',
                'price' => $rng->between('track-price', 1500, 4500),
                'currency' => (string) config('atutu.shop.currency', 'MMK'),
                'stock_quantity' => 0,
                'track_stock' => false,
                'duration_seconds' => $rng->between('track-length', 180, 300),
                'album_title' => 'Atutu Sessions, Vol. 1',
                'track_number' => 1,
                'release_date' => now()->toDateString(),
                'is_active' => true,
            ],
        );
    }

    /**
     * A trader persona runs a verified trading company so the desk can post
     * RFQs, quote tenders and award contracts. Verification is granted
     * directly like the taxi approval: no interactive KYB path exists for a
     * simulated house, and the Trade module refuses to trade unverified.
     */
    private function tradeDesk(SimCitizen $citizen, array $occupation, Randomness $rng): void
    {
        if ($citizen->user === null || (string) $occupation['profession'] !== 'trader') {
            return;
        }

        $organization = TradeOrganization::query()->firstOrNew(['created_by' => $citizen->user->id]);

        if (! $organization->exists) {
            $houses = [
                'Ayeyarwady Trading House',
                'Shwe Mingalar Trading Co.',
                'Golden Land Traders',
                'Thanlwin Commerce House',
                'Bagan Import-Export',
            ];

            $area = (string) $citizen->personaValue('home_area', 'Yangon');

            $organization->forceFill([
                'kind' => TradeOrganization::KIND_COMPANY,
                'name' => $rng->pick('house-name', $houses),
                'slug' => 'sim-trade-'.str_pad((string) $citizen->user->id, 5, '0', STR_PAD_LEFT),
                'legal_name' => $citizen->user->displayName().' Commerce Co., Ltd',
                'country_code' => 'MM',
                'registration_no' => 'REG-SIM-'.str_pad((string) $citizen->user->id, 5, '0', STR_PAD_LEFT),
                'description' => 'Commodity procurement and wholesale from '.$area.', trading pulses, '
                    .'rice, edible oils and local manufactures.',
                'address' => $area.', Yangon',
                'city' => 'Yangon',
                'region' => 'Yangon',
                'contact_name' => $citizen->user->displayName(),
                'contact_phone' => $citizen->user->phone,
                'employee_count_band' => '11-50',
                'annual_revenue_band' => 'under_500m',
                'verification_status' => TradeOrganization::VERIFICATION_VERIFIED,
                'verified_at' => now(),
                'tier' => TradeOrganization::TIER_VERIFIED,
                'status' => TradeOrganization::STATUS_ACTIVE,
                'created_by' => $citizen->user->id,
            ])->save();
        }

        TradeOrganizationMember::query()->updateOrCreate(
            ['organization_id' => $organization->id, 'user_id' => $citizen->user->id],
            [
                'role' => TradeOrganizationMember::ROLE_OWNER,
                'status' => TradeOrganizationMember::STATUS_ACTIVE,
                'joined_at' => now(),
            ],
        );
    }

    /**
     * A cook or a baker works behind a real counter: an active restaurant vendor
     * with a short menu, so the kitchen has tickets to take.
     */
    private function kitchenMenu(SimCitizen $citizen, array $occupation, Randomness $rng): void
    {
        $counters = [
            'chef' => ['kitchen', self::KITCHEN_MENU, 'Cooked to order, the way the neighbourhood eats.'],
            'baker' => ['bakery', self::BAKERY_MENU, 'Bread, cakes and tea-time things, out of the oven by eight.'],
        ];

        $counter = $counters[(string) $occupation['profession']] ?? null;

        if ($citizen->user === null || $counter === null) {
            return;
        }

        $vendor = $this->tradingPost(
            $citizen,
            Vendor::TYPE_RESTAURANT,
            $citizen->user->displayName().' '.($counter[0] === 'bakery' ? 'Bakery' : 'Kitchen'),
            $counter[2].' In '.((string) $citizen->personaValue('home_area', 'Yangon')).'.',
        );

        $this->stockShelves($vendor, $counter[1], $counter[0], $rng);
    }

    /**
     * A shop keeper or pharmacy clerk keeps shelves a neighbour can buy from.
     */
    private function shopShelves(SimCitizen $citizen, array $occupation, Randomness $rng): void
    {
        $counters = [
            'retailer' => ['store', self::SHOP_SHELF, 'Rice, oil, soap and the things that run out on a Sunday.'],
            'pharmacy assistant' => ['pharmacy', self::PHARMACY_SHELF, 'Over-the-counter medicine, first aid and vitamins.'],
        ];

        $counter = $counters[(string) $occupation['profession']] ?? null;

        if ($citizen->user === null || $counter === null) {
            return;
        }

        $vendor = $this->tradingPost(
            $citizen,
            Vendor::TYPE_SHOP,
            $citizen->user->displayName().' '.($counter[0] === 'pharmacy' ? 'Pharmacy' : 'Store'),
            $counter[2].' On the corner of '.((string) $citizen->personaValue('home_area', 'Yangon')).'.',
        );

        $this->stockShelves($vendor, $counter[1], $counter[0], $rng);
    }

    /**
     * A publisher or a writer has a press and a shopfront, which is all the
     * publishing activity needs to put a title out and sell a copy of it.
     */
    private function publishingHouse(SimCitizen $citizen, array $occupation, Randomness $rng): void
    {
        if ($citizen->user === null
            || ! in_array((string) $occupation['profession'], ['book publisher', 'writer'], true)) {
            return;
        }

        $area = (string) $citizen->personaValue('home_area', 'Yangon');

        $press = Publisher::query()->firstOrNew(['user_id' => $citizen->user->id]);

        if (! $press->exists) {
            $press->forceFill([
                'created_by' => $citizen->user->id,
                'name' => (string) ($rng->pick('press', self::PRESSES) ?? 'Yangon Review Press'),
                'slug' => 'sim-press-'.str_pad((string) $citizen->user->id, 5, '0', STR_PAD_LEFT),
                'description' => 'A small list of poetry, reportage and school readers from '.$area.'.',
                'status' => Publisher::STATUS_ACTIVE,
            ])->save();
        }

        $this->tradingPost(
            $citizen,
            Vendor::TYPE_SHOP,
            $press->name,
            'Titles from '.$press->name.', sold by the author and the editor in person.',
        );
    }

    /**
     * A tea shop owner keeps a dining room with tables of three sizes, so a
     * reservation for two and a reservation for a family both fit somewhere.
     */
    private function diningRoom(SimCitizen $citizen, array $occupation, Randomness $rng): void
    {
        if ($citizen->user === null || (string) $occupation['profession'] !== 'restaurateur') {
            return;
        }

        $area = (string) $citizen->personaValue('home_area', 'Yangon');

        $venue = DiningVenue::query()->updateOrCreate(
            ['provider_user_id' => $citizen->user->id],
            [
                'slug' => 'sim-teahouse-'.str_pad((string) $citizen->user->id, 5, '0', STR_PAD_LEFT),
                'name' => $area.' Tea Shop',
                'cuisine' => 'Myanmar',
                'description' => 'Tea leaf salad, fried noodles and ice milk tea until late. The town makes its plans here.',
                'address' => $area.', Yangon',
                'city' => 'Yangon',
                'area' => $area,
                'latitude' => $citizen->personaValue('home_lat'),
                'longitude' => $citizen->personaValue('home_lng'),
                'phone' => $citizen->user->phone,
                'deposit_amount' => $rng->between('deposit', 2000, 5000),
                'currency' => (string) config('atutu.dining.currency', 'MMK'),
                'status' => DiningVenue::STATUS_PUBLISHED,
                'published_at' => now(),
            ],
        );

        foreach (self::DINING_TABLES as $position => [$name, $capacity]) {
            DiningTable::query()->updateOrCreate(
                ['dining_venue_id' => $venue->id, 'name' => $name],
                [
                    'capacity' => $capacity,
                    'area' => 'Main room',
                    'is_active' => true,
                    'position' => $position + 1,
                ],
            );
        }
    }

    /**
     * A travel guide runs one published tour with a departure still ahead.
     *
     * The departure is measured against the server clock rather than the simulated
     * one, because the booking module calls a departure closed once its start time
     * has passed in real time; a replay that ran the town clock forward would
     * otherwise leave the guide with a coach that already left.
     */
    private function tourSchedule(SimCitizen $citizen, array $occupation, Randomness $rng): void
    {
        if ($citizen->user === null || (string) $occupation['profession'] !== 'tour guide') {
            return;
        }

        $trip = self::TOWN_TOURS[$rng->between('trip', 0, count(self::TOWN_TOURS) - 1)];
        [$title, $summary, $category, $minutes, $price] = $trip;

        $area = (string) $citizen->personaValue('home_area', 'Yangon');

        $tour = Tour::query()->updateOrCreate(
            ['provider_user_id' => $citizen->user->id],
            [
                'slug' => 'sim-tour-'.str_pad((string) $citizen->user->id, 5, '0', STR_PAD_LEFT),
                'title' => $title,
                'summary' => $summary,
                'description' => $summary.' Meets in '.$area.' and walks; comfortable shoes, hat and a bottle of water.',
                'category' => $category,
                'city' => 'Yangon',
                'meeting_point' => $area.' bus stop, by the pagoda gate.',
                'duration_minutes' => $minutes,
                'base_price' => $price,
                'currency' => (string) config('atutu.tours.currency', 'MMK'),
                'min_participants' => 1,
                'max_participants' => 10,
                'operator_name' => $citizen->user->displayName(),
                'status' => Tour::STATUS_PUBLISHED,
                'published_at' => now(),
            ],
        );

        $departure = TourDeparture::query()->where('tour_id', $tour->id)->latest('id')->first();

        if ($departure !== null && $departure->isOnSale()) {
            return;
        }

        $departs = now()->addDays($rng->between('trip-days', 1, 5))->setTime(9, 0);

        TourDeparture::query()->create([
            'tour_id' => $tour->id,
            'starts_at' => $departs,
            'ends_at' => $departs->copy()->addMinutes($minutes),
            'capacity' => 10,
            'participants' => 0,
            'price' => $price,
            'status' => TourDeparture::STATUS_SCHEDULED,
            'sales_start_at' => now()->subDay(),
            'sales_end_at' => $departs->copy()->subHour(),
        ]);
    }

    /**
     * The trading account a selling persona needs before anything can be bought.
     *
     * Written straight to the table like the artist studio: the vendor application is
     * an interactive, administrator-reviewed flow a simulated seller would wait in
     * forever. Pickup is on and delivery off, because the town collects over the
     * counter instead of paying a courier for every tin of tea.
     */
    private function tradingPost(SimCitizen $citizen, string $vendorType, string $name, string $description): Vendor
    {
        return Vendor::query()->updateOrCreate(
            ['user_id' => $citizen->user->id],
            [
                'name' => $name,
                'slug' => 'sim-'.$vendorType.'-'.str_pad((string) $citizen->user->id, 5, '0', STR_PAD_LEFT),
                'description' => $description,
                'phone' => $citizen->user->phone,
                'viber' => $citizen->user->phone,
                'address' => ((string) $citizen->personaValue('home_area', 'Yangon')).', Yangon',
                'city' => 'Yangon',
                'vendor_type' => $vendorType,
                'payout_method' => Vendor::PAYOUT_WALLET,
                'accepts_orders' => true,
                'pickup_enabled' => true,
                'delivery_enabled' => false,
                'status' => Vendor::STATUS_ACTIVE,
                'seller_policy_accepted_at' => now(),
                'application_submitted_at' => now(),
                'approved_at' => now(),
            ],
        );
    }

    /**
     * Put a catalogue on a counter, priced as listed and never running out.
     *
     * Stock is not tracked: a simulated town does not restock, and a shelf that only
     * empties would leave the seller idle by the end of the week — which reads as a
     * broken persona rather than a poor one.
     *
     * @param  list<array{0: string, 1: int, 2: string}>  $catalogue
     */
    private function stockShelves(Vendor $vendor, array $catalogue, string $prefix, Randomness $rng): void
    {
        $isKitchen = $vendor->isRestaurant();

        foreach ($catalogue as $position => [$name, $price, $note]) {
            Product::query()->updateOrCreate(
                ['slug' => 'sim-'.$prefix.'-'.$vendor->id.'-'.($position + 1)],
                [
                    'vendor_id' => $vendor->id,
                    'name' => $name,
                    'product_type' => Product::TYPE_PHYSICAL,
                    'description' => $note,
                    'sku' => strtoupper($prefix.'-'.$vendor->id.'-'.($position + 1)),
                    'price' => $price,
                    'currency' => (string) config('atutu.shop.currency', 'MMK'),
                    'stock_quantity' => 0,
                    'track_stock' => false,
                    'preparation_minutes' => $isKitchen ? $rng->between('prep:'.$vendor->id.'-'.$position, 8, 30) : null,
                    'is_active' => true,
                ],
            );
        }
    }

    /**
     * An event organizer keeps one published event on sale. When the last one
     * has finished, re-seeding gives them a fresh date and a fresh allocation,
     * so the next organiser tick always has tickets to sell.
     */
    private function hostedEvent(SimCitizen $citizen, array $occupation, Randomness $rng): void
    {
        if ($citizen->user === null || (string) $occupation['profession'] !== 'event organizer') {
            return;
        }

        $event = BookingEvent::query()->firstOrNew(['organizer_user_id' => $citizen->user->id]);

        if ($event->exists && $event->isPublished() && ! $event->hasEnded()) {
            return;
        }

        $area = (string) $citizen->personaValue('home_area', 'Yangon');
        $starts = now()->addDays($rng->between('event-days', 2, 6))->setTime(18, 0);

        $event->forceFill([
            'slug' => 'sim-event-'.str_pad((string) $citizen->user->id, 5, '0', STR_PAD_LEFT),
            'title' => $rng->chance('event-kind', 0.5) ? 'Mingalarpar Community Night' : 'Yangon Acoustic Sessions',
            'description' => 'An evening of live music and food stalls. Bring the family, doors open an hour before.',
            'category' => BookingEvent::CATEGORY_MUSIC,
            'venue_name' => $area.' Community Hall',
            'address' => $area.', Yangon',
            'city' => 'Yangon',
            'latitude' => $citizen->personaValue('home_lat'),
            'longitude' => $citizen->personaValue('home_lng'),
            'timezone' => 'Asia/Yangon',
            'starts_at' => $starts,
            'ends_at' => $starts->copy()->addHours(4),
            'doors_open_at' => $starts->copy()->subHour(),
            'organizer_name' => $citizen->user->displayName(),
            'status' => BookingEvent::STATUS_PUBLISHED,
            'sales_start_at' => now(),
            'sales_end_at' => $starts,
            'currency' => (string) config('atutu.wallet.currency', 'ATT'),
        ])->save();

        BookingTicketType::query()->updateOrCreate(
            ['booking_event_id' => $event->id, 'name' => 'General admission'],
            [
                'price' => $rng->between('ticket-price', 8000, 25000),
                'quantity_total' => 80,
                'quantity_sold' => 0,
                'min_per_order' => 1,
                'max_per_order' => 4,
                'sales_start_at' => now(),
                'sales_end_at' => $starts,
                'is_active' => true,
                'position' => 1,
            ],
        );
    }

    /**
     * A health or fitness persona owns a published practice with one bookable
     * service, so neighbours can make real appointments the way they would with
     * any other venue. Written straight to the table for the same reason as the
     * taxi profile: there is no service path a simulated provider can pass review-free.
     */
    private function wellnessClinic(SimCitizen $citizen, array $occupation, Randomness $rng): void
    {
        $trades = [
            'doctor' => [
                'prefix' => 'clinic', 'honorific' => 'Dr ', 'suffix' => 'Clinic',
                'venue' => WellnessVenue::TYPE_CLINIC, 'type' => 'consultation',
                'service' => 'General consultation', 'minutes' => 30, 'min' => 10000, 'max' => 25000,
                'notes' => 'Fever, cough, blood pressure and general check-ups.',
            ],
            'nurse' => [
                'prefix' => 'nursing', 'honorific' => '', 'suffix' => 'Nursing Practice',
                'venue' => WellnessVenue::TYPE_CLINIC, 'type' => 'nursing',
                'service' => 'Nursing care visit', 'minutes' => 30, 'min' => 6000, 'max' => 15000,
                'notes' => 'Dressings, injections, blood pressure and follow-up care.',
            ],
            'fitness trainer' => [
                'prefix' => 'gym', 'honorific' => '', 'suffix' => 'Fitness Studio',
                'venue' => WellnessVenue::TYPE_GYM, 'type' => 'training',
                'service' => 'Personal training hour', 'minutes' => 60, 'min' => 6000, 'max' => 18000,
                'notes' => 'Strength, conditioning and a programme written for you.',
            ],
            'yoga instructor' => [
                'prefix' => 'yoga', 'honorific' => '', 'suffix' => 'Yoga Studio',
                'venue' => WellnessVenue::TYPE_YOGA, 'type' => 'class',
                'service' => 'Hatha class', 'minutes' => 60, 'min' => 4000, 'max' => 12000,
                'notes' => 'Breath, posture and a slow morning stretch.',
            ],
        ];

        $trade = $trades[(string) $occupation['profession']] ?? null;

        if ($citizen->user === null || $trade === null) {
            return;
        }

        $area = (string) $citizen->personaValue('home_area', 'Yangon');
        $name = $trade['honorific'].$citizen->personaValue('first_name', 'Su')."'s ".$trade['suffix'];

        $venue = WellnessVenue::query()->updateOrCreate(
            ['provider_user_id' => $citizen->user->id],
            [
                'slug' => 'sim-'.$trade['prefix'].'-'.str_pad((string) $citizen->user->id, 5, '0', STR_PAD_LEFT),
                'name' => $name,
                'type' => $trade['venue'],
                'description' => $trade['notes'].' Walk-ins welcome in '.$area.'.',
                'address' => $area.', Yangon',
                'city' => 'Yangon',
                'area' => $area,
                'phone' => $citizen->user->phone,
                'latitude' => $citizen->personaValue('home_lat'),
                'longitude' => $citizen->personaValue('home_lng'),
                'open_time' => '08:00',
                'close_time' => '20:00',
                'currency' => (string) config('atutu.wallet.currency', 'ATT'),
                'status' => WellnessVenue::STATUS_PUBLISHED,
                'published_at' => now(),
            ],
        );

        WellnessService::query()->updateOrCreate(
            ['wellness_venue_id' => $venue->id, 'name' => $trade['service']],
            [
                'type' => $trade['type'],
                'description' => $trade['notes'],
                'duration_minutes' => $trade['minutes'],
                'price' => $rng->between('service-price', $trade['min'], $trade['max']),
                'capacity' => 6,
                'is_active' => true,
                'position' => 1,
            ],
        );
    }

    /**
     * Driver personas get an approved, online taxi profile so the dispatch can
     * actually offer them rides. Same rationale as the HireProfile row above:
     * the profile exists so other simulated citizens can ride with this one,
     * written straight to the table because there is no service path that skips
     * the administrator review a simulated driver must not be queued behind.
     */
    private function taxiProfile(SimCitizen $citizen, array $occupation, Randomness $rng): void
    {
        if ($citizen->user === null) {
            return;
        }

        $typeCode = match ((string) $occupation['profession']) {
            'ride hailing driver' => 'bike',
            'chauffeur' => 'economy',
            default => null,
        };

        if ($typeCode === null) {
            return;
        }

        $type = TaxiVehicleType::query()
            ->where('code', $typeCode)
            ->where('is_active', true)
            ->first();

        if ($type === null) {
            return;
        }

        TaxiDriver::query()->updateOrCreate(
            ['user_id' => $citizen->user->id],
            [
                'status' => TaxiDriver::STATUS_APPROVED,
                'online' => true,
                'vehicle_type_id' => $type->id,
                'vehicle_make' => $typeCode === 'bike' ? 'Honda' : 'Toyota',
                'vehicle_model' => $typeCode === 'bike' ? 'Wave' : 'Corolla',
                'vehicle_color' => $rng->chance('vehicle-color', 0.5) ? 'Red' : 'Silver',
                'vehicle_year' => $rng->between('vehicle-year', 2015, 2023),
                'plate_number' => 'YGN SIM-'.str_pad((string) $citizen->user->id, 4, '0', STR_PAD_LEFT),
                'license_number' => 'LIC-SIM-'.str_pad((string) $citizen->user->id, 6, '0', STR_PAD_LEFT),
                'service_area' => 'Yangon',
                'current_lat' => $citizen->personaValue('home_lat'),
                'current_lng' => $citizen->personaValue('home_lng'),
                'location_updated_at' => now(),
                'last_online_at' => now(),
                'approved_at' => now(),
            ],
        );
    }

    /**
     * Who this slot is, chosen so any town size has someone to hire people.
     *
     * Roughly every sixth citizen owns a business; the rest cycle through the
     * roles that answer job postings. Seeding ten people therefore still produces
     * an employer, while seeding four hundred keeps the ratio without anyone being
     * written into a job they cannot do.
     *
     * @return array<string, mixed>
     */
    private function occupationFor(int $slot): array
    {
        $employers = PersonaCatalog::employerRoles();

        if ($employers !== [] && $slot % 6 === 0) {
            return $employers[intdiv($slot, 6) % count($employers)];
        }

        $workers = array_values(array_filter(
            PersonaCatalog::occupations(),
            static fn (array $role): bool => $role['account_type'] !== 'business',
        ));

        // The trade is picked from the worker slots counted among themselves, not
        // from the raw slot number: every sixth slot belongs to an employer, so a
        // bare `$slot - 1` would land two citizens on one trade and leave another
        // trade — a painter, say — with nobody in town who does it.
        $workerSlot = $slot - intdiv($slot, 6) - 1;

        return $workers[$workerSlot % max(1, count($workers))];
    }

    /**
     * A reserved block: `+95 9700000 NNNN`. Real subscribers do not reach this
     * range, and anything that does is left alone rather than converted.
     */
    private function phone(int $slot): string
    {
        $block = (string) preg_replace('/\D/', '', (string) config('atutu.simulation.citizens.phone_block', '959700000'));

        return '+'.$block.str_pad((string) $slot, 4, '0', STR_PAD_LEFT);
    }

    /**
     * @param  array<string, mixed>  $occupation
     * @return array<string, mixed>
     */
    private function persona(Randomness $rng, array $occupation, string $country, Carbon $clock): array
    {
        $male = $rng->chance('gender', 0.5);
        $given = $male
            ? PersonaCatalog::GIVEN_NAMES[$rng->between('given', 0, 19)]
            : PersonaCatalog::GIVEN_NAMES[$rng->between('given', 20, 39)];
        $family = PersonaCatalog::FAMILY_NAMES[$rng->between('family', 0, count(PersonaCatalog::FAMILY_NAMES) - 1)];
        $age = $rng->between('age', 19, 58);
        $area = PersonaCatalog::HOME_AREAS[$rng->between('area', 0, count(PersonaCatalog::HOME_AREAS) - 1)];
        $salary = $occupation['salary_max'] > $occupation['salary_min']
            ? $rng->between('salary', (int) $occupation['salary_min'], (int) $occupation['salary_max'])
            : (int) $occupation['salary_min'];
        // A home within roughly a kilometre of the township centre, so distance-based
        // modules (HireMe matching, taxi, delivery) see a plausible spread.
        [$lat, $lng] = PersonaCatalog::coordinatesFor(
            $area,
            $rng->drift('home_lat') * 0.01,
            $rng->drift('home_lng') * 0.01,
        );

        return [
            'display_name' => $given.' '.$family,
            'first_name' => $given,
            'gender' => $male ? User::GENDER_MALE : User::GENDER_FEMALE,
            'age' => $age,
            'birth_year' => (int) $clock->format('Y') - $age,
            'country' => $country,
            'home_area' => $area,
            'home_lat' => $lat,
            'home_lng' => $lng,
            'occupation' => $occupation['occupation'],
            'profession' => $occupation['profession'],
            'hire_profession' => $occupation['hire_profession'],
            'account_type' => $occupation['account_type'],
            'salary' => $salary,
            'traits' => $this->traits($rng, (array) $occupation['traits']),
            'bio' => $occupation['occupation'].' living in '.$area.', trying to keep the lights on.',
        ];
    }

    /**
     * @param  array<string, float>  $bias
     * @return array<string, float>
     */
    private function traits(Randomness $rng, array $bias): array
    {
        $traits = [];

        foreach (PersonaCatalog::traitKeys() as $trait) {
            $centre = (float) ($bias[$trait] ?? 0.5);
            $traits[$trait] = round(min(1, max(0.05, $centre + ($rng->drift('trait:'.$trait) * 0.18))), 2);
        }

        return $traits;
    }

    /**
     * @param  array<string, mixed>  $persona
     * @return array<string, float>
     */
    private function needs(Randomness $rng, array $persona): array
    {
        $needs = Needs::defaults();
        $traits = (array) $persona['traits'];

        foreach (Needs::HOURLY_RISE as $need => $ignored) {
            $needs[$need] = Needs::clamp($needs[$need] + $rng->drift('need:'.$need) * 18);
        }

        $needs[Needs::SOCIAL] = Needs::clamp($needs[Needs::SOCIAL] * (0.6 + (float) ($traits['social'] ?? 0.5)));
        $needs[Needs::ENERGY] = Needs::clamp($needs[Needs::ENERGY] + (int) $persona['age'] * 0.2);

        return $needs;
    }

    /**
     * @param  array<string, mixed>  $persona
     * @return array<string, mixed>
     */
    private function routine(Randomness $rng, array $persona): array
    {
        $sleepStart = $rng->between('sleep_start', 22, 25) % 24;
        $sleepLength = $rng->between('sleep_length', 6, 9);
        $workStart = $rng->chance('night_shift', 0.15) ? $rng->between('night_start', 18, 22) : $rng->between('day_start', 7, 10);
        $shiftLength = $rng->between('shift_length', 6, 9);

        return [
            'sleep_start' => $sleepStart,
            'sleep_end' => ($sleepStart + $sleepLength) % 24,
            'work_days' => $rng->chance('six_day_week', 0.3) ? [1, 2, 3, 4, 5, 6] : [1, 2, 3, 4, 5],
            'work_start' => $workStart,
            'work_end' => ($workStart + $shiftLength) % 24,
            'lunch' => $rng->between('lunch', 11, 13),
            'dinner' => $rng->between('dinner', 18, 20),
            'stroll' => $rng->between('stroll', 16, 19),
            'pay_day' => $rng->between('pay_day', 1, 28),
            'home_area' => $persona['home_area'],
        ];
    }

    /**
     * @param  array<string, mixed>  $occupation
     */
    private function openingBalance(Randomness $rng, array $occupation): int
    {
        $min = max(0, (int) config('atutu.simulation.money.start_balance_min', 120000));
        $max = max($min, (int) config('atutu.simulation.money.start_balance_max', 900000));
        $balance = $rng->between('balance', $min, $max);

        // Employers hold a payroll float on top: salaries are paid out of one
        // simulated wallet into another, so an employer with no money cannot hire.
        return $occupation['account_type'] === User::ACCOUNT_TYPE_BUSINESS
            ? $balance + (2 * max($min, (int) $occupation['salary_max']))
            : $balance;
    }

    /**
     * @param  array<string, mixed>  $occupation
     */
    private function hireProfile(SimCitizen $citizen, array $occupation, Randomness $rng): void
    {
        if ($citizen->user === null) {
            return;
        }

        $type = (string) $occupation['hire_profession'];

        if ($type === '' || ! in_array($type, HireProfile::PROFESSIONS, true)) {
            return;
        }

        $business = $occupation['account_type'] === User::ACCOUNT_TYPE_BUSINESS;
        $area = (string) $citizen->personaValue('home_area', 'Yangon');
        $rate = max(1000, intdiv(max(1, (int) $citizen->personaValue('salary', $occupation['salary_min'])), 160));
        $headline = Str::limit(($business ? 'Owner — ' : $occupation['occupation'].' — ').$area, 120, '');

        HireProfile::query()->updateOrCreate(
            ['user_id' => $citizen->user->id],
            [
                'provider_type' => $business ? HireProfile::PROVIDER_BUSINESS : HireProfile::PROVIDER_INDIVIDUAL,
                'profession' => $type,
                'headline' => $headline,
                'bio' => $occupation['occupation'].' working around '.$area,
                'business_name' => $business ? $citizen->user->displayName().' & Co' : null,
                'hourly_rate' => $rate,
                'currency' => (string) config('atutu.wallet.currency', 'ATT'),
                'experience_years' => $rng->between('experience', 1, 18),
                'service_radius_km' => $rng->between('radius', 5, 20),
                'base_address' => $area.', Yangon',
                'latitude' => $citizen->personaValue('home_lat'),
                'longitude' => $citizen->personaValue('home_lng'),
                'location_updated_at' => now(),
                'is_online' => true,
                'available_now' => true,
                // Approved without review: the profile exists so that other
                // simulated citizens can hire this one, not so that a real member
                // mistakes it for a vetted professional.
                'status' => HireProfile::STATUS_APPROVED,
                'approved_at' => now(),
                'metadata' => ['source' => 'simulation'],
            ],
        );
    }

    /**
     * Mutual contacts, which is the only way this platform spells "friend".
     *
     * @param  array<int, SimCitizen>  $citizens
     */
    private function makeFriends(array $citizens, Carbon $clock): int
    {
        $edges = max(1, (int) config('atutu.simulation.citizens.friend_edges', 4));
        $pool = array_values(array_filter($citizens, static fn (SimCitizen $c): bool => $c->user !== null));

        if (count($pool) < 2) {
            return 0;
        }

        $linked = 0;

        foreach ($pool as $index => $citizen) {
            $rng = Randomness::for((int) $citizen->seed, $clock->toDateString());

            for ($step = 0; $step < $edges; $step++) {
                $other = $pool[($index + 1 + $rng->between('friend'.$step, 0, count($pool) - 2)) % count($pool)];

                if ($other->id === $citizen->id || $other->user === null) {
                    continue;
                }

                $this->link($citizen->user, $other->user);
                $this->link($other->user, $citizen->user);
                $this->openThread($citizen->user, $other->user, $rng);
                $linked++;
            }
        }

        return $linked;
    }

    private function link(User $owner, User $friend): void
    {
        $phone = (string) $friend->phone;

        if ($phone === '') {
            return;
        }

        Contact::query()->updateOrCreate(
            ['user_id' => $owner->id, 'phone' => $phone],
            ['name' => $friend->displayName(), 'matched_user_id' => $friend->id, 'last_synced_at' => now()],
        );
    }

    /**
     * A direct thread per friendship, opened with one ordinary message so the chat
     * list is not a wall of empty names.
     */
    private function openThread(User $me, User $peer, Randomness $rng): void
    {
        $key = Conversation::directKeyFor($me->id, $peer->id);
        $conversation = Conversation::query()->firstOrNew(['direct_key' => $key]);

        if (! $conversation->exists) {
            $conversation->forceFill(['type' => 'direct', 'created_by' => $me->id])->save();
            $conversation->participants()->attach([$me->id, $peer->id]);
        }

        if ($conversation->messages()->exists()) {
            return;
        }

        $line = ['Mingalarpar.', 'Are you free later?', 'Did you eat yet?', 'Send me that number again.'][$rng->between('greeting', 0, 3)];
        $message = $conversation->messages()->create(['user_id' => $me->id, 'body' => $line, 'type' => 'text']);

        $conversation->forceFill(['last_message_id' => $message->id, 'last_message_at' => $message->created_at])->save();
        $conversation->participants()->updateExistingPivot($me->id, ['last_read_message_id' => $message->id]);
    }

    /**
     * Pairs workers with the business citizens among them.
     *
     * Real hiring happens on the job board and through HireMe; this table only
     * records who pays whom, so payroll can move money wallet to wallet instead of
     * inventing it. Workers without an employer still earn through gigs.
     *
     * @param  array<int, SimCitizen>  $citizens
     */
    private function makeJobs(array $citizens, Carbon $clock): int
    {
        $employers = array_values(array_filter(
            $citizens,
            static fn (SimCitizen $c): bool => (string) $c->personaValue('account_type') === User::ACCOUNT_TYPE_BUSINESS && $c->user !== null,
        ));
        $workers = array_values(array_filter(
            $citizens,
            static fn (SimCitizen $c): bool => (string) $c->personaValue('account_type') !== User::ACCOUNT_TYPE_BUSINESS && $c->user !== null,
        ));

        if ($employers === [] || $workers === []) {
            return 0;
        }

        $jobs = 0;

        foreach ($workers as $index => $worker) {
            $rng = Randomness::for((int) $worker->seed, $clock->toDateString());

            // A slice stays self-employed: they take gigs on HireMe instead of a
            // salary, which is what keeps the freelance modules busy.
            if ($rng->chance('freelance', 0.25)) {
                continue;
            }

            $employer = $employers[($index * 3 + $rng->between('employer', 0, count($employers) - 1)) % count($employers)];

            if ($employer->id === $worker->id) {
                continue;
            }

            $salary = max(10000, (int) $worker->personaValue('salary', config('atutu.simulation.money.salary_min')));
            $cycle = $rng->chance('weekly', 0.4) ? SimEmployment::PAY_WEEKLY : SimEmployment::PAY_MONTHLY;
            $start = $rng->between('shift_start', 7, 11);

            SimEmployment::query()->updateOrCreate(
                ['citizen_id' => $worker->id],
                [
                    'employer_citizen_id' => $employer->id,
                    'job_title' => (string) $worker->personaValue('occupation', 'worker'),
                    'profession' => (string) $worker->personaValue('profession', 'general'),
                    'salary' => $salary,
                    'currency' => (string) config('atutu.wallet.currency', 'ATT'),
                    'pay_cycle' => $cycle,
                    'work_days' => (array) $worker->routineValue('work_days', [1, 2, 3, 4, 5]),
                    'shift_start' => sprintf('%02d:00', $start),
                    'shift_end' => sprintf('%02d:00', ($start + $rng->between('shift_length', 6, 9)) % 24),
                    'work_burn' => $rng->between('burn', 4, 12),
                    // Paid "now" so the first real payday lands a cycle later
                    // rather than the moment the town is created.
                    'last_paid_at' => $clock,
                    'started_at' => $clock,
                    'status' => SimEmployment::STATUS_ACTIVE,
                ],
            );

            $jobs++;
        }

        return $jobs;
    }
}
