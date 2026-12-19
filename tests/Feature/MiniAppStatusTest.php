<?php

namespace Tests\Feature;

use App\Modules\Attendance\Models\AttendanceRecord;
use App\Modules\Calendar\Models\CalendarEvent;
use App\Modules\Calls\Models\Call;
use App\Modules\Chat\Models\Conversation;
use App\Modules\Chat\Models\Message;
use App\Modules\Contacts\Models\Contact;
use App\Modules\GuestRequests\Models\GuestRequest;
use App\Modules\Marketplace\Models\MarketplaceListing;
use App\Modules\Memberships\Models\LoyaltyAccount;
use App\Modules\MiniApps\Contracts\MiniAppModule;
use App\Modules\MiniApps\Models\Business;
use App\Modules\MiniApps\Models\MiniApp;
use App\Modules\MiniApps\Models\Promotion;
use App\Modules\MiniApps\Platform\CapabilityRegistry;
use App\Modules\MiniApps\Platform\ClassLocator;
use App\Modules\MiniApps\Services\MiniAppStatusService;
use App\Modules\MiniApps\Support\Manifest\AbstractMiniAppModule;
use App\Modules\MiniApps\Support\Manifest\ManifestRegistry;
use App\Modules\Moments\Models\Moment;
use App\Modules\Notifications\Models\UserNotification;
use App\Modules\PointBid\Models\PointBidAuction;
use App\Modules\PointBid\Models\PointBidAuctionBid;
use App\Modules\Reports\Models\Report;
use App\Modules\Savings\Models\SavingsAccount;
use App\Modules\Savings\Models\SavingsPlan;
use App\Modules\Shared\Models\Country;
use App\Modules\Shop\Models\Vendor;
use App\Modules\TripAlerts\Models\TripAlert;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\Wallet;
use Database\Seeders\MiniAppsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Tests\TestCase;

class MiniAppStatusTest extends TestCase
{
    use RefreshDatabase;

    public function test_status_requires_authentication(): void
    {
        $this->getJson('/api/v1/mini-apps/status')->assertUnauthorized();
    }

    public function test_status_returns_live_summaries_for_member_records(): void
    {
        $this->seed(MiniAppsSeeder::class);
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        Wallet::query()->create([
            'user_id' => $user->id,
            'type' => Wallet::TYPE_USER,
            'balance' => 12500,
            'currency' => 'ATT',
            'status' => Wallet::STATUS_ACTIVE,
        ]);

        LoyaltyAccount::query()->create([
            'user_id' => $user->id,
            'points_balance' => 250,
            'lifetime_points' => 250,
            'lifetime_spend' => 0,
        ]);

        Moment::query()->create([
            'user_id' => $user->id,
            'body' => 'Hello from the status test',
            'visibility' => 'public',
        ]);

        TripAlert::query()->create([
            'user_id' => $user->id,
            'transport' => TripAlert::TRANSPORT_OTHER,
            'title' => 'Home',
            'destination_label' => 'Home',
            'destination_lat' => 16.8409,
            'destination_lng' => 96.1735,
            'status' => TripAlert::STATUS_ACTIVE,
        ]);

        $business = Business::query()->create([
            'name' => 'Status Test Kitchen',
            'slug' => 'status-test-kitchen',
            'category' => Business::CATEGORY_RESTAURANT,
            'is_active' => true,
        ]);

        Promotion::query()->create([
            'business_id' => $business->id,
            'title' => 'Status Test Offer',
            'is_active' => true,
        ]);

        $response = $this->getJson('/api/v1/mini-apps/status')->assertOk();
        $data = $response->json('data');

        $this->assertSame('12,500 ATT', $data['wallet']['label']);
        $this->assertSame('positive', $data['wallet']['tone']);
        $this->assertSame('250 pts', $data['rewards']['label']);
        $this->assertSame('1 new today', $data['moments']['label']);
        $this->assertSame('1 active', $data['trip-alerts']['label']);
        $this->assertSame(1, $data['trip-alerts']['badge']);
        $this->assertSame('Not a member', $data['membership']['label']);
        $this->assertSame('1 offer', $data['promotions']['label']);
        $this->assertSame('1 place · 1 deal', $data['restaurants']['label']);
        $this->assertSame('1 place', $data['businesses']['label']);
        $this->assertNotNull($response->json('meta.generated_at'));
    }

    public function test_status_only_covers_active_registry_apps(): void
    {
        $this->seed(MiniAppsSeeder::class);
        Sanctum::actingAs(User::factory()->create());

        MiniApp::query()->where('slug', 'weather')->update(['is_active' => false]);

        $data = $this->getJson('/api/v1/mini-apps/status')->assertOk()->json('data');

        $active = MiniApp::query()->where('is_active', true)->pluck('slug')->all();

        $this->assertSame([], array_values(array_diff(array_keys($data), $active)), 'Status contains a slug outside the active registry.');
        $this->assertArrayNotHasKey('weather', $data);
    }

    public function test_status_omits_apps_without_member_signal(): void
    {
        $this->seed(MiniAppsSeeder::class);
        Sanctum::actingAs(User::factory()->create());

        $data = $this->getJson('/api/v1/mini-apps/status')->assertOk()->json('data');

        $this->assertArrayNotHasKey('nearby', $data);
        $this->assertArrayNotHasKey('taxi', $data);
        $this->assertArrayNotHasKey('delivery', $data);
    }

    public function test_status_lines_cover_the_manifests_that_previously_had_none(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $statuses = app(MiniAppStatusService::class);

        UserNotification::query()->create([
            'user_id' => $user->id,
            'type' => 'wallet.topup',
            'title' => 'Top-up received',
        ]);
        UserNotification::query()->create([
            'user_id' => $user->id,
            'type' => 'wallet.topup',
            'title' => 'Top-up received again',
        ]);
        UserNotification::query()->create([
            'user_id' => $user->id,
            'type' => 'wallet.topup',
            'title' => 'Already read',
            'read_at' => now(),
        ]);

        $this->assertSame(
            ['label' => '2 unread', 'tone' => 'active', 'badge' => 2],
            $statuses->forSlug('notifications', $user),
        );

        $conversation = Conversation::query()->create([
            'type' => 'direct',
            'direct_key' => Conversation::directKeyFor($user->id, $other->id),
            'created_by' => $user->id,
        ]);
        $conversation->participants()->attach([$user->id, $other->id]);

        $this->assertNull($statuses->forSlug('chat', $user));

        Message::query()->create([
            'conversation_id' => $conversation->id,
            'user_id' => $other->id,
            'body' => 'Are you free?',
        ]);

        $this->assertSame(
            ['label' => '1 unread', 'tone' => 'active', 'badge' => 1],
            $statuses->forSlug('chat', $user),
        );

        $this->assertNull($statuses->forSlug('calls', $user));

        Call::query()->create([
            'conversation_id' => $conversation->id,
            'type' => Call::TYPE_DIRECT,
            'caller_id' => $other->id,
            'callee_id' => $user->id,
            'status' => Call::STATUS_RINGING,
            'media' => Call::MEDIA_AUDIO,
        ]);

        $this->assertSame(
            ['label' => '1 active call', 'tone' => 'active', 'badge' => 1],
            $statuses->forSlug('calls', $user),
        );

        Report::query()->create([
            'reporter_id' => $user->id,
            'reportable_type' => User::class,
            'reportable_id' => $other->id,
            'category' => Report::CATEGORIES[0],
            'status' => Report::STATUS_OPEN,
            'description' => 'Spam',
        ]);

        $this->assertSame(
            ['label' => '1 open report', 'tone' => 'info', 'badge' => 1],
            $statuses->forSlug('reports', $user),
        );

        $listing = MarketplaceListing::query()->create([
            'user_id' => $other->id,
            'title' => 'Status auction camera',
            'slug' => 'status-auction-'.uniqid(),
            'description' => 'Fixture listing for the PointBid status line.',
            'listing_type' => MarketplaceListing::TYPE_SELL,
            'sale_mode' => MarketplaceListing::MODE_PRIVATE,
            'category' => MarketplaceListing::CATEGORY_PHONES,
            'condition' => MarketplaceListing::CONDITION_GOOD,
            'price_type' => MarketplaceListing::PRICE_NEGOTIABLE,
            'price' => 1000000,
            'currency' => 'ATT',
            'quantity' => 1,
            'location' => 'Yangon',
            'status' => MarketplaceListing::STATUS_ACTIVE,
            'expires_at' => now()->addDays(30),
        ]);
        $auction = PointBidAuction::query()->create([
            'marketplace_listing_id' => $listing->id,
            'seller_id' => $other->id,
            'status' => PointBidAuction::STATUS_OPEN,
            'currency' => 'ATT',
            'starting_bid' => 100000,
            'min_increment' => 10000,
            'ends_at' => now()->addHours(2),
            'bids_count' => 0,
            'extension_count' => 0,
        ]);

        $this->assertNull($statuses->forSlug('pointbid', $user));

        PointBidAuctionBid::query()->create([
            'pointbid_auction_id' => $auction->id,
            'user_id' => $user->id,
            'amount' => 100000,
            'kind' => PointBidAuctionBid::KIND_BID,
            'status' => PointBidAuctionBid::STATUS_ACTIVE,
            'placed_at' => now(),
        ]);

        $this->assertSame(
            ['label' => '1 active bid', 'tone' => 'active', 'badge' => 1],
            $statuses->forSlug('pointbid', $user),
        );

        $this->assertNull($statuses->forSlug('vendor', $user));

        Vendor::query()->create([
            'user_id' => $user->id,
            'name' => 'Status Shop',
            'slug' => 'status-shop-'.uniqid(),
            'status' => Vendor::STATUS_ACTIVE,
        ]);

        $this->assertSame(
            ['label' => 'Shop active', 'tone' => 'positive', 'badge' => null],
            $statuses->forSlug('vendor', $user),
        );
    }

    public function test_status_lines_cover_the_nested_member_apps(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $statuses = app(MiniAppStatusService::class);

        $this->assertNull($statuses->forSlug('calendar', $user));

        CalendarEvent::query()->create([
            'title' => 'Status checkup',
            'starts_at' => now(),
            'user_id' => $user->id,
            'status' => CalendarEvent::STATUS_PENDING,
        ]);

        $this->assertSame(
            ['label' => '1 entry today', 'tone' => 'info', 'badge' => 1],
            $statuses->forSlug('calendar', $user),
        );

        $this->assertNull($statuses->forSlug('attendance', $user));

        $record = AttendanceRecord::query()->create([
            'user_id' => $user->id,
            'work_date' => today()->toDateString(),
            'check_in_at' => now(),
        ]);

        $this->assertSame(
            ['label' => 'On the clock', 'tone' => 'positive', 'badge' => null],
            $statuses->forSlug('attendance', $user),
        );

        $record->forceFill(['check_out_at' => now()])->save();

        $this->assertSame(
            ['label' => 'Checked out today', 'tone' => 'neutral', 'badge' => null],
            $statuses->forSlug('attendance', $user),
        );

        $this->assertNull($statuses->forSlug('guest-requests', $user));

        GuestRequest::query()->create([
            'user_id' => $user->id,
            'title' => 'Towels please',
            'status' => GuestRequest::STATUS_OPEN,
        ]);
        GuestRequest::query()->create([
            'user_id' => $user->id,
            'title' => 'Already handled',
            'status' => GuestRequest::STATUS_DONE,
        ]);

        $this->assertSame(
            ['label' => '1 open request', 'tone' => 'info', 'badge' => 1],
            $statuses->forSlug('guest-requests', $user),
        );

        $this->assertNull($statuses->forSlug('contacts', $user));

        Contact::query()->create([
            'user_id' => $user->id,
            'name' => $other->name,
            'phone' => '+959200000901',
            'matched_user_id' => $other->id,
        ]);

        $this->assertSame(
            ['label' => '1 contact on Atutu', 'tone' => 'neutral', 'badge' => 1],
            $statuses->forSlug('contacts', $user),
        );

        $this->assertNull($statuses->forSlug('savings', $user));

        $plan = SavingsPlan::query()->create([
            'code' => 'STATUS-FLEX',
            'name' => 'Status Flexi Savings',
            'type' => SavingsPlan::TYPE_FLEXI,
            'term_days' => 0,
            'interest_bps' => 500,
            'interest_basis' => SavingsPlan::BASIS_ANNUAL,
            'min_amount' => 1000,
            'currency' => 'ATT',
            'allow_early_withdrawal' => true,
            'is_active' => true,
            'sort_order' => 0,
        ]);
        SavingsAccount::query()->create([
            'number' => 'SVSTATUS0001',
            'user_id' => $user->id,
            'savings_plan_id' => $plan->id,
            'name' => 'Status Saver',
            'status' => SavingsAccount::STATUS_ACTIVE,
            'principal' => 5000,
            'interest_accrued' => 0,
            'interest_paid' => 0,
            'total_deposited' => 5000,
            'interest_remainder' => 0,
            'interest_basis' => SavingsPlan::BASIS_ANNUAL,
            'interest_bps' => 500,
            'term_days' => 0,
            'currency' => 'ATT',
            'opened_at' => now(),
            'maturity_at' => null,
            'last_accrued_at' => now(),
        ]);

        $this->assertSame(
            ['label' => '1 savings account', 'tone' => 'positive', 'badge' => 1],
            $statuses->forSlug('savings', $user),
        );

        $this->assertNull($statuses->forSlug('markets', $user));

        Country::query()->create([
            'code' => 'MM',
            'name' => 'Myanmar',
            'dial_code' => '95',
            'currency_code' => 'MMK',
            'timezone' => 'Asia/Yangon',
            'default_locale' => 'my',
        ]);

        $this->assertSame(
            ['label' => '1 market', 'tone' => 'neutral', 'badge' => null],
            $statuses->forSlug('markets', $user),
        );
    }

    /**
     * A dropped line must not be the only evidence that a tile is dead. The suite runs
     * a freshly migrated schema, so a provider that breaks against the live database —
     * a migration nobody has run — is invisible here unless it leaves a trace.
     */
    public function test_a_provider_that_throws_is_dropped_with_a_trace_of_why(): void
    {
        $user = User::factory()->create();

        $registry = new class extends ManifestRegistry
        {
            public function __construct()
            {
                parent::__construct(app(ClassLocator::class), app(CapabilityRegistry::class));
            }

            public function find(string $slug): ?MiniAppModule
            {
                return $slug === 'broken' ? new class extends AbstractMiniAppModule
                {
                    public function statusFor(User $user): ?array
                    {
                        throw new \RuntimeException('Table \'atutu.music_playlists\' doesn\'t exist');
                    }
                } : null;
            }
        };

        Log::spy();

        $statuses = new MiniAppStatusService($registry);

        $this->assertNull($statuses->forSlug('broken', $user));

        // An app with no manifest is silence too, so exactly one trace may be written.
        $this->assertNull($statuses->forSlug('absent', $user));

        Log::shouldHaveReceived('warning')
            ->with(
                'Mini app status provider failed',
                Mockery::on(fn (array $context): bool => ($context['slug'] ?? null) === 'broken'
                    && str_contains((string) ($context['error'] ?? ''), 'music_playlists')),
            )
            ->once();
    }
}
