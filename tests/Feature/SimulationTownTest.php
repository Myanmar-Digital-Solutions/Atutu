<?php

namespace Tests\Feature;

use App\Modules\Bookings\Models\BookingEvent;
use App\Modules\Bookings\Models\BookingTicket;
use App\Modules\Delivery\Models\CourierPartner;
use App\Modules\Delivery\Models\Delivery;
use App\Modules\Dining\Models\DiningReservation;
use App\Modules\Donations\Models\Donation;
use App\Modules\Donations\Models\DonationCampaign;
use App\Modules\Learning\Models\CourseEnrollment;
use App\Modules\Legal\Models\LegalMatter;
use App\Modules\Marketplace\Models\MarketplaceListing;
use App\Modules\MarketPrices\Models\MarketPriceCategory;
use App\Modules\MarketPrices\Models\MarketPriceItem;
use App\Modules\MarketPrices\Models\MarketPriceQuote;
use App\Modules\Savings\Models\SavingsAccount;
use App\Modules\Shop\Models\MusicTip;
use App\Modules\Shop\Models\Order;
use App\Modules\Shop\Models\Product;
use App\Modules\Shop\Models\Vendor;
use App\Modules\Shop\Models\VendorShipment;
use App\Modules\Simulation\Activities\AttendClass;
use App\Modules\Simulation\Activities\CareVisit;
use App\Modules\Simulation\Activities\DeliverParcel;
use App\Modules\Simulation\Activities\DriveRide;
use App\Modules\Simulation\Activities\HostEvent;
use App\Modules\Simulation\Activities\LeadTour;
use App\Modules\Simulation\Activities\ParkSavings;
use App\Modules\Simulation\Activities\PerformMusic;
use App\Modules\Simulation\Activities\PublishBook;
use App\Modules\Simulation\Activities\RepresentClient;
use App\Modules\Simulation\Activities\RunDonationDrive;
use App\Modules\Simulation\Activities\RunTeahouse;
use App\Modules\Simulation\Activities\RunTradeDesk;
use App\Modules\Simulation\Activities\SeatTable;
use App\Modules\Simulation\Activities\SeePatient;
use App\Modules\Simulation\Activities\SellArtwork;
use App\Modules\Simulation\Activities\SellCounter;
use App\Modules\Simulation\Activities\ServeKitchen;
use App\Modules\Simulation\Activities\TakeToMarket;
use App\Modules\Simulation\Activities\TeachClass;
use App\Modules\Simulation\Activities\TrainClient;
use App\Modules\Simulation\Models\SimAction;
use App\Modules\Simulation\Models\SimCitizen;
use App\Modules\Simulation\Models\SimRun;
use App\Modules\Simulation\Models\SimWorld;
use App\Modules\Simulation\Services\CitizenFactory;
use App\Modules\Simulation\Services\SimulationEngine;
use App\Modules\Simulation\Support\ActivityOutcome;
use App\Modules\Simulation\Support\MoneyGuard;
use App\Modules\Simulation\Support\PersonaCatalog;
use App\Modules\Simulation\Support\Randomness;
use App\Modules\Simulation\Support\SimContext;
use App\Modules\Taxi\Models\TaxiDriver;
use App\Modules\Taxi\Models\TaxiRide;
use App\Modules\Tours\Models\TourBooking;
use App\Modules\Trade\Models\TradeOrder;
use App\Modules\Trade\Models\TradeOrganization;
use App\Modules\Trade\Models\TradeOrganizationMember;
use App\Modules\Trade\Models\TradeQuote;
use App\Modules\Trade\Models\TradeRfq;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wellness\Models\WellnessAppointment;
use App\Modules\Wellness\Models\WellnessVenue;
use Database\Seeders\DeliverySeeder;
use Database\Seeders\SavingsPlansSeeder;
use Database\Seeders\TaxiSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class SimulationTownTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'atutu.simulation.enabled' => true,
            'atutu.simulation.day.ticks' => 144,
        ]);

        $this->seed([TaxiSeeder::class, DeliverySeeder::class, SavingsPlansSeeder::class]);
        Carbon::setTestNow('2026-11-16 09:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_seeding_prepares_profession_profiles(): void
    {
        $this->seedTown();

        $this->assertSame(66, SimCitizen::query()->count());
        $this->assertTrue(TaxiDriver::query()->where('status', TaxiDriver::STATUS_APPROVED)->exists());
        $this->assertTrue(WellnessVenue::query()->where('status', WellnessVenue::STATUS_PUBLISHED)->exists());
        $this->assertTrue(BookingEvent::query()->where('status', BookingEvent::STATUS_PUBLISHED)->exists());
        $this->assertTrue(Product::query()->where('product_type', Product::TYPE_MUSIC)->where('is_active', true)->exists());
        $this->assertTrue(Vendor::query()->where('vendor_type', Vendor::TYPE_ARTIST)->where('status', Vendor::STATUS_ACTIVE)->exists());
        $this->assertTrue(
            TradeOrganization::query()
                ->where('verification_status', TradeOrganization::VERIFICATION_VERIFIED)
                ->where('status', TradeOrganization::STATUS_ACTIVE)
                ->exists()
        );

        // Every trade the catalogue knows must be practised by somebody in town, or
        // a citizen would advertise a service nobody can provide.
        $practised = SimCitizen::query()->get()
            ->map(fn (SimCitizen $citizen): string => (string) $citizen->personaValue('profession'))
            ->unique()
            ->values()
            ->all();

        $this->assertSame(
            [],
            array_values(array_diff(array_column(PersonaCatalog::occupations(), 'profession'), $practised)),
            'Trades with nobody in town who does them.',
        );

        // Fitness and yoga personas own a studio, not a clinic, so a neighbour can
        // book a class the same way they book a consultation.
        $this->assertSame(2, WellnessVenue::query()
            ->whereIn('type', [WellnessVenue::TYPE_GYM, WellnessVenue::TYPE_YOGA])
            ->where('status', WellnessVenue::STATUS_PUBLISHED)
            ->count());
    }

    public function test_each_profession_activity_acts_against_its_module(): void
    {
        $this->seedTown();
        $this->openMarketBoard();

        $this->openCampaign('flood-relief-baskets');

        $this->drive(DriveRide::class, 'ride hailing driver');
        $this->drive(DeliverParcel::class, 'courier');
        $this->drive(SeePatient::class, 'doctor');
        $brief = $this->drive(RepresentClient::class, 'lawyer');
        $this->drive(RepresentClient::class, 'lawyer');
        $this->drive(RepresentClient::class, 'lawyer');
        $verdict = $this->drive(RepresentClient::class, 'lawyer');
        $this->drive(SellArtwork::class, 'painter');
        $this->drive(PerformMusic::class, 'singer');
        $this->drive(RunDonationDrive::class, 'social worker');
        $this->drive(ParkSavings::class, 'financier');
        $this->drive(HostEvent::class, 'event organizer');
        $this->drive(TeachClass::class, 'teacher');
        $this->drive(RunTradeDesk::class, 'trader');
        $gym = $this->drive(TrainClient::class, 'fitness trainer');
        $this->drive(TrainClient::class, 'yoga instructor');
        $basket = $this->drive(TakeToMarket::class, 'farmer');
        $this->drive(TakeToMarket::class, 'fisherman');

        $this->assertSame(TaxiRide::STATUS_COMPLETED, TaxiRide::query()->latest('id')->firstOrFail()->status);
        $this->assertSame(Delivery::STATUS_DELIVERED, Delivery::query()->latest('id')->firstOrFail()->status);
        $this->assertTrue(WellnessAppointment::query()->exists());
        $this->assertSame(MarketplaceListing::STATUS_SOLD, MarketplaceListing::query()->latest('id')->firstOrFail()->status);
        $this->assertTrue(MusicTip::query()->exists());
        $this->assertTrue(Donation::query()->exists());
        $this->assertTrue(SavingsAccount::query()->exists());
        $this->assertGreaterThan(0, BookingTicket::query()->count());
        $this->assertTrue(CourseEnrollment::query()->exists());
        $this->assertSame(TradeRfq::STATUS_OPEN, TradeRfq::query()->latest('id')->firstOrFail()->status);

        // The trainer sells a session on the same booking rail the clinic uses, and
        // the grower's morning leaves a real report on the price board.
        $this->assertGreaterThan(0, (int) $gym->metadata['fee']);
        $this->assertTrue(WellnessVenue::query()
            ->whereIn('type', [WellnessVenue::TYPE_GYM, WellnessVenue::TYPE_YOGA])
            ->exists());
        $this->assertSame(2, MarketPriceQuote::query()->where('source', MarketPriceQuote::SOURCE_USER)->count());
        $this->assertGreaterThan(0, (int) $basket->metadata['cash_in_hand']);
        $this->assertGreaterThan(0, (int) $this->citizenOf('farmer')->asset('cash_in_hand', 0));

        // The lawyer takes the retainer into the platform's keeping, works the file
        // and pockets it only when the matter ends.
        $this->assertGreaterThan(0, (int) $brief->metadata['retainer']);
        $this->assertContains(
            LegalMatter::query()->latest('id')->firstOrFail()->status,
            LegalMatter::FINAL_STATUSES,
        );
        $this->assertSame((int) $brief->metadata['retainer'], (int) $verdict->amount);
        $this->assertTrue(
            WalletTransaction::query()->where('reason', WalletTransaction::REASON_LEGAL_FEE_PAID)->exists(),
        );

        // Nineteen trades moved real money through their own modules, so the books
        // have to close: no balance floats, no leg is missing a contra.
        $this->artisan('ledger:verify')->assertExitCode(0);
    }

    public function test_the_shopfloor_and_care_personas_work_their_own_trades(): void
    {
        $this->seedTown();

        $kitchen = $this->drive(ServeKitchen::class, 'chef');
        $this->drive(ServeKitchen::class, 'baker');
        $counter = $this->drive(SellCounter::class, 'retailer');
        $this->drive(SellCounter::class, 'pharmacy assistant');
        $this->drive(PublishBook::class, 'book publisher');
        $this->drive(PublishBook::class, 'writer');
        $clinic = $this->drive(CareVisit::class, 'nurse');
        $teahouse = $this->drive(RunTeahouse::class, 'restaurateur');
        $floor = $this->drive(SeatTable::class, 'waiter');
        $trail = $this->drive(LeadTour::class, 'tour guide');

        // The student pays for a seat in a class that has to exist first.
        $this->drive(TeachClass::class, 'teacher');
        $class = $this->drive(AttendClass::class, 'student');

        $this->assertSame(VendorShipment::STATUS_COMPLETED, VendorShipment::query()->latest('id')->firstOrFail()->status);
        $this->assertSame(Order::PAYMENT_PAID, Order::query()->latest('id')->firstOrFail()->payment_status);
        $this->assertSame(DiningReservation::STATUS_COMPLETED, DiningReservation::query()->latest('id')->firstOrFail()->status);
        $this->assertSame(WellnessAppointment::STATUS_COMPLETED, WellnessAppointment::query()->latest('id')->firstOrFail()->status);
        $this->assertSame(TourBooking::STATUS_COMPLETED, TourBooking::query()->latest('id')->firstOrFail()->status);

        $this->assertGreaterThan(0, (int) $kitchen->metadata['paid']);
        $this->assertGreaterThan(0, (int) $counter->metadata['paid']);
        $this->assertGreaterThan(0, (int) $clinic->metadata['fee']);
        $this->assertGreaterThan(0, (int) $teahouse->metadata['deposit']);
        $this->assertGreaterThan(0, (int) $trail->metadata['paid']);
        $this->assertGreaterThan(0, (int) $class->metadata['fee']);
        $this->assertGreaterThan(0, (int) $class->metadata['progress']);

        $this->assertTrue(Product::query()->where('product_type', Product::TYPE_EBOOK)->exists());

        // Tips are cash in hand, never a wallet leg, so the ledger stays flat.
        $this->assertGreaterThan(0, (int) $floor->metadata['tip_cash']);
        $this->assertGreaterThan(0, (int) $this->citizenOf('waiter')->asset('cash_in_hand', 0));

        $this->artisan('ledger:verify')->assertExitCode(0);
    }

    public function test_trading_desk_posts_quotes_and_awards(): void
    {
        $this->seedTown();

        $this->makeTraderHouse('Thanlwin Traders');

        $desk = app(RunTradeDesk::class);

        $posted = $this->runActivity($desk, $this->citizenOf('trader'));
        $this->assertSame('post', $posted->metadata['leg']);

        $rfq = TradeRfq::query()->latest('id')->firstOrFail();
        $this->assertSame(TradeRfq::STATUS_OPEN, $rfq->status);
        $this->assertGreaterThanOrEqual(1, $rfq->invites()->count());

        $quoted = $this->runActivity($desk, $this->citizenOf('trader', 'Thanlwin Traders'));
        $this->assertSame('quote', $quoted->metadata['leg']);

        $quote = TradeQuote::query()->latest('id')->firstOrFail();
        $this->assertSame(TradeQuote::STATUS_SENT, $quote->status);
        $this->assertGreaterThan(0, (int) $quote->total_amount);

        $awarded = $this->runActivity($desk, $this->citizenOf('trader'));
        $this->assertSame('award', $awarded->metadata['leg']);

        $this->assertSame(TradeQuote::STATUS_ACCEPTED, $quote->refresh()->status);
        $this->assertSame(TradeRfq::STATUS_AWARDED, $rfq->refresh()->status);
        $this->assertTrue(TradeOrder::query()->where('quote_id', $quote->id)->exists());
    }

    public function test_a_day_in_the_town_acts_and_journals(): void
    {
        $this->seedTown();

        $this->openCampaign('school-in-a-village');

        $run = app(SimulationEngine::class)->day('MM');

        $detail = 'outcomes='.json_encode(SimAction::query()
            ->selectRaw('outcome, COUNT(*) AS c')
            ->groupBy('outcome')
            ->pluck('c', 'outcome')
            ->all())
            .' skipped_reasons='.json_encode(SimAction::query()
                ->where('outcome', SimAction::OUTCOME_SKIPPED)
                ->selectRaw('narrative, COUNT(*) AS c')
                ->groupBy('narrative')
                ->orderByDesc('c')
                ->limit(8)
                ->pluck('c', 'narrative')
                ->all());

        $this->assertGreaterThan(0, (int) $run->citizens, $detail);
        $this->assertGreaterThan(0, (int) $run->acted, $detail);
        $this->assertGreaterThan(0, SimAction::query()->where('outcome', SimAction::OUTCOME_ACTED)->count(), $detail);
        $this->assertNull($run->note, $run->note ?? '');
    }

    private function seedTown(): void
    {
        // DeliverySeeder only creates courier partners when the demo users exist,
        // which this targeted seed does not run — add one partner directly.
        $holder = User::query()->firstOrCreate(
            ['phone' => '+959100000099'],
            ['name' => 'Test Express Partner', 'password' => 'secret1234'],
        );

        $vendor = Vendor::query()->firstOrCreate(
            ['user_id' => $holder->id],
            [
                'name' => 'Test Express',
                'slug' => 'test-express',
                'phone' => '+959100000099',
                'status' => Vendor::STATUS_ACTIVE,
            ],
        );

        CourierPartner::query()->firstOrCreate(
            ['user_id' => $holder->id],
            [
                'vendor_id' => $vendor->id,
                'name' => 'Test Express',
                'tagline' => 'Test-day parcels across Yangon',
                'phone' => '+95 9 700 000 000',
                'color' => '#0d9488',
                'base_fee' => 2500,
                'per_kg' => 600,
                'per_km' => 220,
                'status' => CourierPartner::STATUS_ACTIVE,
            ],
        );

        // 66 citizens: slots 1-62 cover every worker profession (the first singer
        // lands on slot 62, after five employer slots absorbed workers 29) and
        // every business role at least once.
        app(CitizenFactory::class)->seed('MM', 66);
    }

    /**
     * A price board the growers can sell from. The full seeder also lays down
     * months of quote history, which this test does not need: two master items are
     * enough for a farmer to bring rice and a fisherman to bring catfish to town.
     */
    private function openMarketBoard(): void
    {
        $staples = MarketPriceCategory::query()->create([
            'slug' => 'staples',
            'name' => 'Rice & cooking',
            'icon' => 'bag',
            'position' => 1,
            'is_active' => true,
        ]);

        foreach ([
            ['slug' => 'paddy-rice', 'name' => 'Paddy rice', 'unit' => 'bag'],
            ['slug' => 'catfish', 'name' => 'Catfish', 'unit' => 'viss'],
        ] as $index => $goods) {
            MarketPriceItem::query()->create($goods + [
                'category_id' => $staples->id,
                'position' => $index,
                'is_active' => true,
            ]);
        }
    }

    private function openCampaign(string $slug): void
    {
        DonationCampaign::query()->create([
            'title' => Str::title(str_replace('-', ' ', $slug)),
            'slug' => $slug,
            'organization' => 'Mingalar Social Fund',
            'category' => 'relief',
            'description' => 'Rice, oil and medicine for families in the delta.',
            'goal_amount' => 5000000,
            'currency' => 'ATT',
            'is_active' => true,
        ]);
    }

    private function drive(string $activity, string $profession): ActivityOutcome
    {
        $outcome = $this->runActivity(app($activity), $this->citizenOf($profession));

        $this->assertTrue(
            $outcome->isActed(),
            '['.$activity.'] expected an acted outcome, got '.$outcome->outcome.': '
            .($outcome->narrative ?? $outcome->error ?? '(no reason)'),
        );

        return $outcome;
    }

    private function runActivity(object $activity, SimCitizen $citizen): ActivityOutcome
    {
        return DB::transaction(function () use ($activity, $citizen): ActivityOutcome {
            $outcome = $activity->perform($citizen, $this->context());

            // The engine writes the citizen back after every attempt, which is how
            // cash a waiter pockets survives the tick; a bare perform() call would
            // leave those assets in memory only.
            $citizen->save();

            return $outcome;
        });
    }

    private function context(): SimContext
    {
        $world = SimWorld::for('MM');
        $clock = Carbon::parse($world->clock_at);

        return new SimContext(
            $world,
            SimRun::begin(SimRun::MODE_TICK, $clock),
            $clock->copy()->addMinutes(5),
            app(MoneyGuard::class),
            Randomness::for(1, $clock->toDateString()),
            0,
            app(),
        );
    }

    private function citizenOf(string $profession, ?string $displayName = null): SimCitizen
    {
        $citizen = SimCitizen::query()
            ->with('user')
            ->get()
            ->first(fn (SimCitizen $candidate): bool => $candidate->personaValue('profession') === $profession
                && ($displayName === null || $candidate->user?->displayName() === $displayName));

        $this->assertNotNull($citizen, "No seeded citizen works as '{$profession}'"
            .($displayName !== null ? ' named '.$displayName : '').'.');

        return $citizen;
    }

    private function makeTraderHouse(string $name): SimCitizen
    {
        $user = User::query()->create([
            'name' => $name,
            'username' => Str::slug($name),
            'phone' => '+9597000000090',
            'password' => 'secret1234',
            'account_type' => 'business',
            'is_simulated' => true,
        ]);

        $citizen = SimCitizen::query()->create([
            'user_id' => $user->id,
            'status' => SimCitizen::STATUS_ACTIVE,
            'seed' => 9001,
            'persona' => [
                'profession' => 'trader',
                'display_name' => $name,
                'home_area' => 'Bahan',
                'salary' => 1200000,
            ],
            'needs' => ['energy' => 100, 'hunger' => 50, 'money' => 50, 'social' => 50, 'leisure' => 50],
            'routine' => ['sleep_at' => 23, 'wake_at' => 7],
            'stats' => ['created_on' => '2026-11-16'],
        ]);

        $organization = TradeOrganization::query()->create([
            'kind' => TradeOrganization::KIND_COMPANY,
            'name' => $name,
            'slug' => 'test-'.Str::slug($name),
            'legal_name' => $name.' Co., Ltd',
            'country_code' => 'MM',
            'city' => 'Yangon',
            'region' => 'Yangon',
            'verification_status' => TradeOrganization::VERIFICATION_VERIFIED,
            'verified_at' => now(),
            'tier' => TradeOrganization::TIER_VERIFIED,
            'status' => TradeOrganization::STATUS_ACTIVE,
            'created_by' => $user->id,
        ]);

        $organization->members()->create([
            'user_id' => $user->id,
            'role' => TradeOrganizationMember::ROLE_OWNER,
            'status' => TradeOrganizationMember::STATUS_ACTIVE,
            'joined_at' => now(),
        ]);

        return $citizen;
    }
}
