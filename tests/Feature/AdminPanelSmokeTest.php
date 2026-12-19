<?php

namespace Tests\Feature;

use App\Modules\Ads\Models\AdCampaign;
use App\Modules\Bookings\Models\BookingEvent;
use App\Modules\Bookings\Models\BookingProperty;
use App\Modules\Bookings\Models\BookingStay;
use App\Modules\Bookings\Models\BookingTicket;
use App\Modules\Bookings\Models\BookingTicketOrder;
use App\Modules\BusinessAccounts\Models\BusinessPlan;
use App\Modules\Calls\Models\Call;
use App\Modules\Chat\Models\Conversation;
use App\Modules\Delivery\Models\CourierPartner;
use App\Modules\Delivery\Models\Delivery;
use App\Modules\Devices\Models\Device;
use App\Modules\Devices\Models\DeviceLocation;
use App\Modules\Donations\Models\Donation;
use App\Modules\Donations\Models\DonationCampaign;
use App\Modules\Economy\Models\IncomeProfile;
use App\Modules\Jobs\Models\JobApplication;
use App\Modules\Jobs\Models\JobPosting;
use App\Modules\Jobs\Models\JobTeam;
use App\Modules\Jobs\Models\JobTeamMember;
use App\Modules\Memberships\Models\LoyaltyAccount;
use App\Modules\Memberships\Models\LoyaltyTransaction;
use App\Modules\Reports\Models\Report;
use App\Modules\Savings\Models\SavingsAccount;
use App\Modules\Savings\Models\SavingsPlan;
use App\Modules\Shop\Models\Vendor;
use App\Modules\Trade\Models\TradeInquiry;
use App\Modules\Trade\Models\TradeListing;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminPanelSmokeTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_admin_page_renders_with_filter_variants(): void
    {
        $admin = User::factory()->admin()->create();
        $now = now();

        $job = JobPosting::query()->create([
            'title' => 'Smoke Test Engineer',
            'slug' => 'smoke-test-engineer',
            'company' => 'Atutu',
            'category' => JobPosting::CATEGORY_TECHNOLOGY,
            'employment_type' => JobPosting::TYPE_FULL_TIME,
            'is_active' => true,
        ]);

        JobApplication::query()->create([
            'job_posting_id' => $job->id,
            'user_id' => User::factory()->create()->id,
            'status' => JobApplication::STATUS_SUBMITTED,
        ]);

        $crewOwner = User::factory()->create();
        $crew = JobTeam::query()->create([
            'owner_id' => $crewOwner->id,
            'name' => 'Smoke Test Crew',
            'profession' => 'electrician',
            'headline' => 'Wiring and repairs',
            'city' => 'Yangon',
            'currency' => 'ATT',
            'visibility' => JobTeam::VISIBILITY_PUBLIC,
            'is_active' => true,
        ]);

        JobTeamMember::query()->create([
            'team_id' => $crew->id,
            'user_id' => $crewOwner->id,
            'role' => JobTeam::ROLE_OWNER,
            'payout_bps' => 0,
            'is_public' => true,
            'status' => JobTeam::STATUS_ACTIVE,
            'joined_at' => $now,
        ]);

        $incomeProfile = IncomeProfile::query()->create([
            'user_id' => $crewOwner->id,
            'headline' => 'Smoke test earner',
            'categories' => ['work', 'crew'],
            'is_public' => true,
            'show_amounts' => true,
            'monthly_goal' => 500000,
            'currency' => 'ATT',
        ]);

        $trade = TradeListing::query()->create([
            'user_id' => User::factory()->create()->id,
            'title' => 'Smoke Test Cotton',
            'slug' => 'smoke-test-cotton',
            'trade_type' => TradeListing::TYPE_B2B,
            'intent' => TradeListing::INTENT_OFFER,
            'category' => TradeListing::CATEGORY_AGRICULTURE,
            'quantity' => 500,
            'unit' => 'bag',
            'price' => 25000,
            'currency' => 'ATT',
            'location' => 'Mandalay',
            'status' => TradeListing::STATUS_ACTIVE,
        ]);

        TradeInquiry::query()->create([
            'trade_listing_id' => $trade->id,
            'user_id' => User::factory()->create()->id,
            'message' => 'Smoke inquiry for cotton.',
            'quantity' => 100,
            'offered_price' => 23000,
            'status' => TradeInquiry::STATUS_PENDING,
        ]);

        $campaign = AdCampaign::query()->create([
            'user_id' => User::factory()->create(['name' => 'Smoke Advertiser'])->id,
            'headline' => 'Smoke Test Banner',
            'link_url' => 'https://example.com/smoke',
            'budget' => 5000,
            'cpm' => 5000,
            'starts_at' => $now,
            'ends_at' => $now->copy()->addWeek(),
        ]);

        $pendingCampaign = AdCampaign::query()->create([
            'user_id' => User::factory()->create(['name' => 'Pending Advertiser'])->id,
            'headline' => 'Pending Smoke Banner',
            'link_url' => 'https://example.com/pending',
            'budget' => 5000,
            'cpm' => 5000,
            'status' => AdCampaign::STATUS_PENDING,
            'starts_at' => $now,
            'ends_at' => $now->copy()->addWeek(),
        ]);

        $device = Device::query()->create([
            'user_id' => User::factory()->create()->id,
            'install_id' => 'smoke-install-12345',
            'platform' => 'android',
            'device_name' => 'Smoke Device',
            'uninstall_secret' => 'smoke-secret',
            'first_seen_at' => $now,
            'last_seen_at' => $now,
        ]);

        $donationCampaign = DonationCampaign::query()->create([
            'title' => 'Smoke Donation Campaign',
            'slug' => 'smoke-donation-campaign',
            'organization' => 'Atutu Foundation',
            'category' => DonationCampaign::CATEGORY_EDUCATION,
            'goal_amount' => 10000,
            'currency' => 'ATT',
            'is_active' => true,
        ]);

        Donation::query()->create([
            'donation_campaign_id' => $donationCampaign->id,
            'user_id' => User::factory()->create(['name' => 'Smoke Donor'])->id,
            'amount' => 1200,
            'currency' => 'ATT',
            'status' => Donation::STATUS_COMPLETED,
            'anonymous' => false,
        ]);

        DeviceLocation::query()->create([
            'device_id' => $device->id,
            'user_id' => $device->user_id,
            'screen' => 'nearby',
            'latitude' => 16.8409,
            'longitude' => 96.1735,
            'accuracy' => 15.0,
            'ip_address' => '127.0.0.1',
            'captured_at' => $now,
            'created_at' => $now,
        ]);

        $smokeCaller = User::factory()->create(['name' => 'Smoke Caller']);
        $smokeCallee = User::factory()->create(['name' => 'Smoke Callee']);

        $directChat = Conversation::query()->create([
            'type' => 'direct',
            'direct_key' => Conversation::directKeyFor($smokeCaller->id, $smokeCallee->id),
            'created_by' => $smokeCaller->id,
        ]);
        $directChat->participants()->attach([$smokeCaller->id, $smokeCallee->id]);

        Call::query()->create([
            'conversation_id' => $directChat->id,
            'type' => Call::TYPE_DIRECT,
            'caller_id' => $smokeCaller->id,
            'callee_id' => $smokeCallee->id,
            'status' => Call::STATUS_ENDED,
            'media' => Call::MEDIA_VIDEO,
            'ended_reason' => 'completed',
            'answered_at' => $now->copy()->subMinutes(6),
            'ended_at' => $now,
        ]);

        // A group call row has no callee at all, and the roster is what says who was there.
        $groupChat = Conversation::query()->create([
            'type' => 'group',
            'title' => 'Smoke Group Chat',
            'created_by' => $smokeCaller->id,
        ]);
        $groupChat->participants()->attach([$smokeCaller->id, $smokeCallee->id]);

        $groupCall = Call::query()->create([
            'conversation_id' => $groupChat->id,
            'type' => Call::TYPE_GROUP,
            'caller_id' => $smokeCaller->id,
            'callee_id' => null,
            'status' => Call::STATUS_ENDED,
            'media' => Call::MEDIA_AUDIO,
            'ended_reason' => 'completed',
            'answered_at' => $now->copy()->subMinutes(3),
            'ended_at' => $now,
        ]);
        $groupCall->participants()->attach([
            $smokeCaller->id => ['status' => Call::PARTICIPANT_JOINED, 'joined_at' => $now->copy()->subMinutes(3)],
            $smokeCallee->id => ['status' => Call::PARTICIPANT_JOINED, 'joined_at' => $now->copy()->subMinutes(3)],
        ]);

        $courierOwner = User::factory()->create(['name' => 'Smoke Courier Owner']);
        $courierVendor = Vendor::query()->create([
            'user_id' => $courierOwner->id,
            'name' => 'Smoke Courier Co',
            'slug' => 'smoke-courier-'.uniqid(),
            'status' => Vendor::STATUS_ACTIVE,
        ]);
        $courierPartner = CourierPartner::query()->create([
            'user_id' => $courierOwner->id,
            'vendor_id' => $courierVendor->id,
            'name' => 'Smoke Courier Co',
            'phone' => '+959100000099',
            'status' => CourierPartner::STATUS_ACTIVE,
        ]);
        $delivery = Delivery::query()->create([
            'user_id' => User::factory()->create(['name' => 'Smoke Shipper'])->id,
            'courier_partner_id' => $courierPartner->id,
            'code' => 'ATD-SMOKE01',
            'courier' => $courierPartner->displayKey(),
            'courier_name' => $courierPartner->name,
            'service' => 'standard',
            'service_label' => 'Standard',
            'status' => Delivery::STATUS_DELIVERED,
            'pickup_name' => 'Smoke Shipper',
            'pickup_phone' => '+959100000098',
            'pickup_address' => 'Sule, Yangon',
            'dropoff_name' => 'Smoke Recipient',
            'dropoff_phone' => '+959100000097',
            'dropoff_address' => 'Inya Road, Yangon',
            'parcel_type' => 'parcel',
            'size' => 'small',
            'weight_kg' => 1.5,
            'declared_value' => 0,
            'distance_km' => 8.0,
            'fee' => 6500,
            'currency' => 'ATT',
            'payment_method' => 'cash',
            'driver_name' => 'Smoke Driver',
            'driver_phone' => '+959100000096',
            'recipient_name' => 'Smoke Recipient',
            'estimated_delivery_at' => $now->copy()->addHours(4),
            'delivered_at' => $now,
            'rating' => 5,
            'rated_at' => $now,
        ]);
        $delivery->events()->create([
            'status' => Delivery::STATUS_DELIVERED,
            'label' => 'Delivered',
            'note' => 'Handed to Smoke Recipient.',
            'occurred_at' => $now,
        ]);

        $businessPlan = BusinessPlan::query()->create([
            'name' => 'Smoke Business Plan',
            'slug' => 'smoke-business-plan',
            'price' => 15000,
            'currency' => 'ATT',
            'duration_days' => 30,
            'max_products' => 50,
            'broadcast_monthly_limit' => 2,
            'position' => 0,
            'is_active' => true,
        ]);

        $savingsPlan = SavingsPlan::query()->create([
            'code' => 'SMOKE-FLEX',
            'name' => 'Smoke Flexi Savings',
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

        $lockedPlan = SavingsPlan::query()->create([
            'code' => 'SMOKE-LOCK',
            'name' => 'Smoke Locked Savings',
            'type' => SavingsPlan::TYPE_LOCK,
            'term_days' => 30,
            'interest_bps' => 1200,
            'interest_basis' => SavingsPlan::BASIS_TERM,
            'min_amount' => 1000,
            'currency' => 'ATT',
            'allow_early_withdrawal' => false,
            'is_active' => true,
            'sort_order' => 1,
        ]);

        $savingsUser = User::factory()->create(['name' => 'Smoke Saver']);

        $savingsAccount = SavingsAccount::query()->create([
            'number' => 'SVSMOKE0001',
            'user_id' => $savingsUser->id,
            'savings_plan_id' => $savingsPlan->id,
            'name' => 'Smoke Flexi Account',
            'status' => SavingsAccount::STATUS_ACTIVE,
            'principal' => 5000,
            'interest_accrued' => 50,
            'interest_paid' => 0,
            'total_deposited' => 5000,
            'interest_remainder' => 0,
            'interest_basis' => SavingsPlan::BASIS_ANNUAL,
            'interest_bps' => 500,
            'term_days' => 0,
            'currency' => 'ATT',
            'opened_at' => $now,
            'maturity_at' => null,
            'last_accrued_at' => $now,
        ]);

        $savingsAccount->transactions()->create([
            'user_id' => $savingsUser->id,
            'type' => 'deposit',
            'amount' => 5000,
            'balance_after' => 5000,
            'description' => 'Opening deposit',
        ]);

        $loyaltyUser = User::factory()->create(['name' => 'Smoke Loyalty Member']);
        LoyaltyAccount::query()->create([
            'user_id' => $loyaltyUser->id,
            'points_balance' => 3,
            'lifetime_points' => 5,
            'lifetime_spend' => 5000,
        ]);
        LoyaltyTransaction::query()->create([
            'user_id' => $loyaltyUser->id,
            'points' => 5,
            'spend_amount' => 5000,
            'reason' => LoyaltyTransaction::REASON_EARNED,
            'source' => LoyaltyTransaction::SOURCE_ORDER,
            'source_id' => 1,
            'note' => 'Smoke order points',
            'balance_after' => 5,
            'created_at' => $now,
        ]);
        LoyaltyTransaction::query()->create([
            'user_id' => $loyaltyUser->id,
            'points' => -2,
            'reason' => LoyaltyTransaction::REASON_REDEEMED,
            'note' => 'Smoke redemption',
            'balance_after' => 3,
            'created_at' => $now,
        ]);

        $reportedUser = User::factory()->create(['name' => 'Smoke Reported Member']);
        $report = Report::query()->create([
            'reporter_id' => User::factory()->create(['name' => 'Smoke Reporter'])->id,
            'reportable_type' => User::class,
            'reportable_id' => $reportedUser->id,
            'category' => 'spam',
            'description' => 'Smoke report for the moderation queue.',
            'status' => Report::STATUS_OPEN,
        ]);

        SavingsAccount::query()->create([
            'number' => 'SVSMOKE0002',
            'user_id' => $savingsUser->id,
            'savings_plan_id' => $lockedPlan->id,
            'name' => 'Smoke Locked Account',
            'status' => SavingsAccount::STATUS_ACTIVE,
            'principal' => 10000,
            'interest_accrued' => 0,
            'interest_paid' => 0,
            'total_deposited' => 10000,
            'interest_remainder' => 0,
            'interest_basis' => SavingsPlan::BASIS_TERM,
            'interest_bps' => 1200,
            'term_days' => 30,
            'currency' => 'ATT',
            'opened_at' => $now,
            'maturity_at' => $now->copy()->addDays(20),
            'last_accrued_at' => $now,
        ]);

        $bookingProperty = BookingProperty::query()->create([
            'slug' => 'smoke-test-hotel',
            'name' => 'Smoke Test Hotel',
            'type' => BookingProperty::TYPE_HOTEL,
            'address' => '1 Smoke Street',
            'city' => 'Yangon',
            'status' => BookingProperty::STATUS_PUBLISHED,
            'cancellation_policy' => BookingProperty::POLICY_FLEXIBLE,
            'currency' => 'ATT',
            'min_price' => 50000,
            'published_at' => $now,
        ]);

        $bookingRoomType = $bookingProperty->roomTypes()->create([
            'name' => 'Smoke Test Room',
            'max_guests' => 2,
            'beds' => 1,
            'base_price' => 50000,
            'total_units' => 2,
            'is_active' => true,
        ]);

        $bookingStay = BookingStay::query()->create([
            'reference' => 'STY-SMOKE-1',
            'user_id' => User::factory()->create(['name' => 'Smoke Test Guest'])->id,
            'booking_property_id' => $bookingProperty->id,
            'booking_room_type_id' => $bookingRoomType->id,
            'status' => BookingStay::STATUS_CONFIRMED,
            'payment_status' => BookingStay::PAYMENT_PAID,
            'check_in' => $now->copy()->addDays(10)->toDateString(),
            'check_out' => $now->copy()->addDays(12)->toDateString(),
            'nights' => 2,
            'rooms' => 1,
            'guests' => 1,
            'guest_name' => 'Smoke Test Guest',
            'nightly_rate' => 50000,
            'subtotal' => 100000,
            'taxes' => 0,
            'service_fee' => 0,
            'total' => 100000,
            'currency' => 'ATT',
            'cancellation_policy' => BookingProperty::POLICY_FLEXIBLE,
        ]);

        $bookingEvent = BookingEvent::query()->create([
            'slug' => 'smoke-test-event',
            'title' => 'Smoke Test Event',
            'category' => BookingEvent::CATEGORY_MUSIC,
            'venue_name' => 'Smoke Test Arena',
            'city' => 'Yangon',
            'timezone' => 'Asia/Yangon',
            'starts_at' => $now->copy()->addDays(12),
            'ends_at' => $now->copy()->addDays(12)->addHours(3),
            'organizer_name' => 'Smoke Test Events',
            'status' => BookingEvent::STATUS_PUBLISHED,
            'currency' => 'ATT',
        ]);

        $bookingTicketType = $bookingEvent->ticketTypes()->create([
            'name' => 'Smoke Test Ticket',
            'price' => 50000,
            'quantity_total' => 10,
            'quantity_sold' => 1,
            'min_per_order' => 1,
            'max_per_order' => 10,
            'is_active' => true,
        ]);

        $bookingOrder = BookingTicketOrder::query()->create([
            'reference' => 'TIX-SMOKE-1',
            'user_id' => $bookingStay->user_id,
            'booking_event_id' => $bookingEvent->id,
            'status' => BookingTicketOrder::STATUS_PAID,
            'payment_status' => BookingTicketOrder::PAYMENT_PAID,
            'subtotal' => 50000,
            'service_fee' => 0,
            'total' => 50000,
            'currency' => 'ATT',
        ]);

        $bookingOrder->tickets()->create([
            'booking_ticket_type_id' => $bookingTicketType->id,
            'booking_event_id' => $bookingEvent->id,
            'user_id' => $bookingStay->user_id,
            'code' => 'TKSMOKETEST00000001',
            'attendee_name' => 'Smoke Test Guest',
            'status' => BookingTicket::STATUS_VALID,
            'issued_at' => $now,
        ]);

        $pages = [
            'admin.dashboard' => [],
            'admin.analytics.index' => [],
            'admin.devices.index' => [[], ['from' => $now->copy()->subDays(7)->toDateString(), 'to' => $now->toDateString()]],
            'admin.devices.installs' => [[], ['q' => 'x', 'platform' => 'android', 'sort' => 'events', 'from' => $now->copy()->subDays(7)->toDateString(), 'to' => $now->toDateString()]],
            'admin.devices.claimed' => [[], ['q' => 'smoke']],
            'admin.devices.anonymous' => [[], ['q' => 'smoke']],
            'admin.devices.active' => [[], ['platform' => 'android']],
            'admin.devices.uninstalled' => [[]],
            'admin.devices.events' => [[], ['q' => 'x', 'from' => $now->copy()->subDays(7)->toDateString(), 'to' => $now->toDateString()]],
            'admin.locations.index' => [[], ['from' => $now->copy()->subDays(7)->toDateString(), 'to' => $now->toDateString()]],
            'admin.locations.map' => [[], ['screen' => 'nearby']],
            'admin.locations.history' => [[], ['q' => 'smoke', 'screen' => 'nearby', 'from' => $now->copy()->subDays(7)->toDateString(), 'to' => $now->toDateString()]],
            'admin.locations.screens' => [[], ['from' => $now->copy()->subDays(7)->toDateString(), 'to' => $now->toDateString()]],
            'admin.locations.devices' => [[], ['q' => 'smoke', 'from' => $now->copy()->subDays(7)->toDateString(), 'to' => $now->toDateString()]],
            'admin.locations.reports' => [[], ['from' => $now->copy()->subDays(7)->toDateString(), 'to' => $now->toDateString()]],
            'admin.users.index' => [[], ['q' => 'x', 'state' => 'banned', 'sort' => 'oldest', 'from' => $now->copy()->subDays(7)->toDateString()]],
            'admin.users.overview' => [[], ['from' => $now->copy()->subDays(7)->toDateString(), 'to' => $now->toDateString()]],
            'admin.users.admins' => [[], ['q' => 'smoke', 'sort' => 'oldest']],
            'admin.users.verified' => [[]],
            'admin.users.banned' => [[]],
            'admin.users.deactivated' => [[]],
            'admin.conversations.index' => [[], ['q' => 'x', 'type' => 'group', 'sort' => 'oldest', 'from' => $now->copy()->subDays(7)->toDateString()]],
            'admin.calls.index' => [[]],
            'admin.calls.live' => [[]],
            'admin.calls.history' => [[], ['q' => 'x', 'status' => 'ended', 'sort' => 'oldest', 'from' => $now->copy()->subDays(7)->toDateString()]],
            'admin.calls.missed' => [[], ['q' => 'x', 'from' => $now->copy()->subDays(7)->toDateString()]],
            'admin.calls.video' => [[]],
            'admin.calls.group' => [[]],
            'admin.calls.reports' => [[], ['from' => $now->copy()->subDays(7)->toDateString(), 'to' => $now->toDateString()]],
            'admin.otps.index' => [[], ['q' => 'x', 'state' => 'consumed', 'min_attempts' => 3, 'sort' => 'attempts', 'from' => $now->copy()->subDays(7)->toDateString()]],
            'admin.otps.codes' => [[], ['q' => 'x', 'state' => 'consumed', 'min_attempts' => 3, 'sort' => 'attempts', 'from' => $now->copy()->subDays(7)->toDateString()]],
            'admin.otps.active' => [[], ['q' => 'x', 'min_attempts' => 1, 'sort' => 'oldest']],
            'admin.otps.consumed' => [[], ['q' => 'x', 'sort' => 'attempts']],
            'admin.otps.expired' => [[]],
            'admin.otps.attempts' => [[], ['q' => 'x', 'state' => 'expired', 'sort' => 'attempts']],
            'admin.otps.phones' => [[], ['q' => 'x', 'from' => $now->copy()->subDays(7)->toDateString(), 'to' => $now->toDateString()]],
            'admin.otps.reports' => [[], ['from' => $now->copy()->subDays(7)->toDateString(), 'to' => $now->toDateString()]],
            'admin.payments.index' => [[], ['q' => 'x', 'state' => 'paid', 'sort' => 'oldest', 'from' => $now->copy()->subDays(7)->toDateString()]],
            'admin.payments.transactions' => [[], ['q' => 'x', 'status' => 'succeeded', 'gateway' => 'mock', 'sort' => 'oldest', 'from' => $now->copy()->subDays(7)->toDateString(), 'to' => $now->toDateString()]],
            'admin.payments.refunds' => [[], ['q' => 'x', 'gateway' => 'mock', 'from' => $now->copy()->subDays(7)->toDateString(), 'to' => $now->toDateString()]],
            'admin.payments.topups' => [[], ['q' => 'x']],
            'admin.payments.methods.index' => [[], ['q' => 'x', 'status' => 'pending_review', 'type' => 'bank']],
            'admin.payments.gateways' => [[], ['from' => $now->copy()->subDays(7)->toDateString(), 'to' => $now->toDateString()]],
            'admin.payments.reports' => [[], ['from' => $now->copy()->subDays(7)->toDateString(), 'to' => $now->toDateString()]],
            'admin.ads.index' => [[], ['q' => 'x', 'state' => 'cancelled', 'slot' => 'mini_apps', 'sort' => 'spend', 'from' => $now->copy()->subDays(7)->toDateString(), 'to' => $now->toDateString()], ['state' => 'pending'], ['state' => 'paused'], ['state' => 'rejected'], ['state' => 'completed']],
            'admin.ads.campaigns' => [[], ['q' => 'x', 'state' => 'cancelled', 'slot' => 'mini_apps', 'sort' => 'spend', 'from' => $now->copy()->subDays(7)->toDateString(), 'to' => $now->toDateString()]],
            'admin.ads.pending' => [[], ['q' => 'smoke']],
            'admin.ads.advertisers' => [[], ['q' => 'smoke', 'sort' => 'campaigns']],
            'admin.ads.placements' => [[]],
            'admin.ads.viewers' => [[], ['q' => 'smoke', 'clicked' => 'no']],
            'admin.ads.reports' => [[], ['from' => $now->copy()->subDays(7)->toDateString(), 'to' => $now->toDateString()]],
            'admin.ads.show' => [[$campaign->id], [$campaign->id, 'q' => 'smoke'], [$pendingCampaign->id]],
            'admin.approvals.index' => [[], ['tab' => 'methods'], ['tab' => 'withdrawals'], ['tab' => 'topups', 'q' => 'x']],
            'admin.shop.index' => [[]],
            'admin.shop.products.index' => [[], ['q' => 'x', 'state' => 'active', 'sort' => 'oldest', 'from' => $now->copy()->subDays(7)->toDateString()]],
            'admin.shop.music.index' => [[], ['q' => 'x', 'type' => 'music', 'sort' => 'oldest']],
            'admin.shop.ebooks.index' => [[], ['q' => 'x', 'type' => 'ebook', 'sort' => 'oldest']],
            'admin.jobs.index' => [[], ['q' => 'x', 'state' => 'open', 'category' => 'technology', 'type' => 'full_time', 'sort' => 'oldest', 'from' => $now->copy()->subDays(7)->toDateString()]],
            'admin.jobs.teams.index' => [[], ['q' => 'smoke', 'profession' => 'electrician', 'city' => 'yangon', 'state' => 'verified', 'sort' => 'earnings', 'from' => $now->copy()->subDays(7)->toDateString(), 'to' => $now->toDateString()]],
            'admin.jobs.teams.show' => [[$crew->id], [$crew->id, 'engagement_status' => 'completed']],
            'admin.economy.index' => [[], ['q' => 'smoke', 'state' => 'public', 'amounts' => 'shown', 'goal' => 'set', 'sort' => 'updated', 'period' => '12m']],
            'admin.economy.profiles.show' => [[$incomeProfile->id]],
            'admin.jobs.applications.index' => [[], ['q' => 'smoke', 'status' => JobApplication::STATUS_SUBMITTED, 'job' => $job->id, 'from' => $now->copy()->subDays(7)->toDateString()]],
            'admin.jobs.show' => [[$job->id], [$job->id, 'status' => JobApplication::STATUS_SUBMITTED]],
            'admin.jobs.edit' => [[$job->id]],
            'admin.trades.index' => [[], ['q' => 'x', 'state' => 'paused', 'type' => 'b2b', 'intent' => 'offer', 'category' => 'agriculture', 'sort' => 'oldest', 'from' => $now->copy()->subDays(7)->toDateString(), 'to' => $now->toDateString()]],
            'admin.trades.show' => [[$trade->id]],
            'admin.trades.inquiries' => [[], ['q' => 'smoke', 'status' => TradeInquiry::STATUS_PENDING, 'from' => $now->copy()->subDays(7)->toDateString(), 'to' => $now->toDateString()]],
            'admin.trades.sellers' => [[], ['q' => 'smoke']],
            'admin.trades.reports' => [[], ['from' => $now->copy()->subDays(7)->toDateString(), 'to' => $now->toDateString()]],
            'admin.lost-found.index' => [[], ['q' => 'smoke', 'status' => 'open', 'type' => 'lost', 'claim_status' => 'pending']],
            'admin.trades.escrow' => [[], ['status' => 'released', 'q' => 'smoke']],
            'admin.trades.disputes' => [[], ['status' => 'all', 'q' => 'smoke']],
            'admin.vendors.index' => [[], ['q' => 'x', 'state' => 'suspended', 'sort' => 'oldest', 'from' => $now->copy()->subDays(7)->toDateString()]],
            'admin.delivery.couriers.index' => [[], ['q' => 'x', 'status' => 'pending', 'sort' => 'name', 'from' => $now->copy()->subDays(7)->toDateString()]],
            'admin.delivery.index' => [[], ['q' => 'x', 'status' => 'delivered', 'courier' => $courierPartner->id, 'sort' => 'fee', 'from' => $now->copy()->subDays(7)->toDateString(), 'to' => $now->toDateString()]],
            'admin.delivery.show' => [[$delivery->id]],
            'admin.bills.index' => [[]],
            'admin.bills.providers' => [[], ['q' => 'x', 'category' => 'electricity', 'state' => 'hidden', 'sort' => 'name']],
            'admin.bills.payments' => [[], ['q' => 'x', 'status' => 'paid', 'from' => $now->copy()->subDays(7)->toDateString(), 'to' => $now->toDateString()]],
            'admin.weather.index' => [[]],
            'admin.dictionary.index' => [[]],
            'admin.dictionary.entries' => [[], ['q' => 'smoke', 'category' => 'everyday', 'featured' => 'featured', 'sort' => 'word']],
            'admin.dictionary.favorites' => [[]],
            'admin.prices.index' => [[]],
            'admin.prices.items' => [[], ['q' => 'smoke', 'category' => 'fruits', 'state' => 'active', 'featured' => 'featured', 'sort' => 'name']],
            'admin.prices.quotes' => [[], ['status' => 'pending', 'source' => 'user', 'region' => 'yangon', 'q' => 'smoke', 'from' => $now->copy()->subDays(7)->toDateString(), 'to' => $now->toDateString()]],
            'admin.prices.alerts' => [[], ['q' => 'smoke', 'region' => 'yangon']],
            'admin.shop.orders.index' => [[], ['q' => 'x', 'status' => 'paid', 'sort' => 'oldest', 'from' => $now->copy()->subDays(7)->toDateString()]],
            'admin.coupons.index' => [[], ['q' => 'x', 'state' => 'expired', 'sort' => 'oldest', 'from' => $now->copy()->subDays(7)->toDateString()]],
            'admin.discounts.index' => [[], ['q' => 'x', 'state' => 'expired', 'sort' => 'oldest', 'from' => $now->copy()->subDays(7)->toDateString()]],
            'admin.memberships.index' => [[], ['q' => 'x', 'state' => 'inactive', 'sort' => 'oldest']],
            'admin.memberships.plans' => [[], ['q' => 'x', 'status' => 'paused', 'sort' => 'oldest']],
            'admin.memberships.subscribers' => [[], ['q' => 'x', 'state' => 'active', 'sort' => 'oldest', 'from' => $now->copy()->subDays(7)->toDateString()]],
            'admin.memberships.renewals' => [[], ['window' => '7', 'plan' => 1], ['window' => '60']],
            'admin.memberships.revenue' => [[]],
            'admin.memberships.reports' => [[], ['from' => $now->copy()->subDays(7)->toDateString(), 'to' => $now->toDateString()]],
            'admin.business.index' => [[], ['q' => 'x', 'status' => 'expiring'], ['status' => 'active'], ['status' => 'expired'], ['edit_plan' => $businessPlan->id]],
            'admin.business.plans.index' => [[], ['edit_plan' => $businessPlan->id]],
            'admin.business.addons.index' => [[]],
            'admin.business.purchases.index' => [[], ['q' => 'smoke', 'status' => 'active']],
            'admin.business.subscribers.index' => [[], ['q' => 'x', 'status' => 'expiring'], ['status' => 'active'], ['status' => 'expired']],
            'admin.business.broadcasts.index' => [[], ['q' => 'smoke', 'status' => 'sent']],
            'admin.loyalty.index' => [[]],
            'admin.loyalty.accounts' => [[], ['q' => 'x', 'sort' => 'spend', 'min_balance' => 5]],
            'admin.loyalty.transactions' => [[], ['q' => 'x', 'reason' => 'earned', 'source' => 'order', 'sort' => 'oldest', 'from' => $now->copy()->subDays(7)->toDateString(), 'to' => $now->toDateString()]],
            'admin.loyalty.redemptions' => [[], ['q' => 'x', 'from' => $now->copy()->subDays(7)->toDateString(), 'to' => $now->toDateString()]],
            'admin.loyalty.show' => [[$loyaltyUser->id], [$loyaltyUser->id, 'reason' => 'redeemed', 'q' => 'Smoke']],
            'admin.loyalty.tiers' => [[]],
            'admin.loyalty.reports' => [[], ['from' => $now->copy()->subDays(7)->toDateString(), 'to' => $now->toDateString()]],
            'admin.loyalty.settings' => [[]],
            'admin.mingalarpar.index' => [[], ['from' => $now->copy()->subDays(7)->toDateString(), 'to' => $now->toDateString()]],
            'admin.mingalarpar.cards' => [[], ['q' => 'smoke', 'status' => 'active', 'sort' => 'expires']],
            'admin.mingalarpar.merchants' => [[], ['q' => 'smoke', 'status' => 'pending', 'sort' => 'name']],
            'admin.mingalarpar.offers' => [[], ['q' => 'smoke', 'status' => 'pending', 'category' => 1, 'sort' => 'redemptions']],
            'admin.mingalarpar.redemptions' => [[], ['q' => 'smoke', 'status' => 'completed', 'sort' => 'savings', 'from' => $now->copy()->subDays(7)->toDateString(), 'to' => $now->toDateString()]],
            'admin.donations.index' => [[], ['q' => 'x', 'state' => 'paused', 'sort' => 'raised']],
            'admin.donations.show' => [[$donationCampaign->id], [$donationCampaign->id, 'q' => 'x', 'status' => 'completed']],
            'admin.stays.index' => [[]],
            'admin.stays.properties.index' => [[], ['q' => 'smoke', 'state' => BookingProperty::STATUS_PUBLISHED, 'sort' => 'rating']],
            'admin.stays.properties.show' => [[$bookingProperty->id]],
            'admin.stays.room-types.inventory' => [[$bookingRoomType->id]],
            'admin.stays.bookings.index' => [[], ['q' => 'smoke', 'status' => BookingStay::STATUS_CONFIRMED, 'sort' => 'check_in']],
            'admin.stays.bookings.show' => [[$bookingStay->id]],
            'admin.events.index' => [[], ['q' => 'smoke', 'state' => BookingEvent::STATUS_PUBLISHED, 'sort' => 'soonest']],
            'admin.events.show' => [[$bookingEvent->id]],
            'admin.events.orders.index' => [[], ['q' => 'smoke', 'status' => BookingTicketOrder::STATUS_PAID, 'sort' => 'total']],
            'admin.events.orders.show' => [[$bookingOrder->id]],
            'admin.dining.index' => [[]],
            'admin.cinema.index' => [[]],
            'admin.cinema.venues' => [[], ['page' => 2]],
            'admin.cinema.movies' => [[], ['page' => 2]],
            'admin.cinema.showtimes' => [[], ['venue_id' => 1], ['movie_id' => 1], ['showtime_status' => 'cancelled'], ['venue_id' => 1, 'movie_id' => 1, 'showtime_status' => 'scheduled', 'orders_page' => 2]],
            'admin.cinema.sales' => [[], ['orders_page' => 2]],
            'admin.cinema.tickets' => [[], ['tickets_page' => 2], ['waitlist_page' => 2]],
            'admin.tours.index' => [[]],
            'admin.wellness.index' => [[]],
            'admin.moments.index' => [[], ['from' => $now->copy()->subDays(7)->toDateString(), 'to' => $now->toDateString()]],
            'admin.moments.posts' => [[], ['q' => 'x', 'state' => 'hidden', 'sort' => 'oldest', 'from' => $now->copy()->subDays(7)->toDateString()]],
            'admin.moments.comments' => [[], ['q' => 'smoke', 'state' => 'deleted', 'sort' => 'oldest', 'from' => $now->copy()->subDays(7)->toDateString()]],
            'admin.moments.reactions' => [[], ['q' => 'smoke', 'type' => 'like', 'from' => $now->copy()->subDays(7)->toDateString()]],
            'admin.moments.media' => [[], ['q' => 'smoke', 'type' => 'image']],
            'admin.moments.audience' => [[], ['q' => 'smoke', 'visibility' => 'partial']],
            'admin.moments.reports' => [[], ['q' => 'smoke', 'status' => 'resolved', 'category' => 'spam', 'from' => $now->copy()->subDays(7)->toDateString()]],
            'admin.moments.settings' => [[]],
            'admin.wallets.index' => [[], ['q' => 'x', 'sort' => 'oldest', 'from' => $now->copy()->subDays(7)->toDateString()]],
            'admin.notifications.index' => [[], ['q' => 'x', 'state' => 'sent', 'sort' => 'oldest', 'from' => $now->copy()->subDays(7)->toDateString()]],
            'admin.reports.index' => [[], ['q' => 'x', 'status' => 'all', 'category' => 'spam', 'sort' => 'oldest', 'from' => $now->copy()->subDays(7)->toDateString()]],
            'admin.reports.show' => [[$report->id]],
            'admin.savings.index' => [[]],
            'admin.savings.plans.index' => [[]],
            'admin.savings.accounts.index' => [[], ['q' => 'smoke', 'status' => 'active', 'plan' => $savingsPlan->id]],
            'admin.savings.accounts.show' => [[$savingsAccount->id]],
            'admin.savings.transactions.index' => [[], ['q' => 'smoke', 'type' => 'deposit', 'from' => $now->copy()->subDays(7)->toDateString(), 'to' => $now->toDateString()]],
            'admin.savings.maturities' => [[], ['window' => '7', 'status' => 'active'], ['window' => 'all']],
            'admin.savings.interest' => [[]],
            'admin.savings.reports' => [[], ['from' => $now->copy()->subDays(7)->toDateString(), 'to' => $now->toDateString()]],
            'admin.taxi.index' => [[], ['q' => 'x', 'status' => 'pending']],
            'admin.taxi.drivers.index' => [[], ['q' => 'x', 'status' => 'pending']],
            'admin.taxi.riders.index' => [[], ['q' => 'x']],
            'admin.taxi.live' => [[]],
            'admin.taxi.invoices.index' => [[], ['q' => 'x', 'from' => $now->copy()->subDays(7)->toDateString()]],
            'admin.taxi.reports' => [[], ['from' => $now->copy()->subDays(7)->toDateString(), 'to' => $now->toDateString()]],
            'admin.taxi.vehicle-types' => [[]],
            'admin.taxi.fixed-routes' => [[], ['q' => 'airport', 'state' => 'active']],
            'admin.taxi.pricing-rules' => [[]],
            'admin.taxi.fare-calculator' => [[]],
            'admin.hireme.index' => [[], ['q' => 'x', 'status' => 'pending']],
            'admin.hireme.requests.index' => [[], ['q' => 'x', 'status' => 'open', 'payment' => 'unpaid']],
            'admin.settings.index' => [],
            'admin.audit.index' => [[], ['tab' => 'admin'], ['tab' => 'access'], ['tab' => 'exports']],
            'admin.webhooks.index' => [],
            'admin.webhooks.deliveries' => [[], ['q' => 'x', 'status' => 'failed', 'event' => 'message.created']],
            'admin.webhooks.failed' => [[]],
            'admin.webhooks.endpoints' => [[]],
            'admin.webhooks.events' => [[]],
            'admin.ads.settings' => [[]],
            'admin.approvals.settings' => [[]],
            'admin.audit.settings' => [[]],
            'admin.reports.settings' => [[]],
            'admin.savings.settings' => [[]],
            'admin.otps.settings' => [[]],
            'admin.users.settings' => [[]],
            'admin.business.settings' => [[]],
            'admin.calls.settings' => [[]],
            'admin.conversations.settings' => [[]],
            'admin.devices.settings' => [[]],
            'admin.donations.settings' => [[]],
            'admin.hireme.settings' => [[]],
            'admin.learning.settings' => [[]],
            'admin.locations.settings' => [[]],
            'admin.marketplace.settings' => [[]],
            'admin.market-prices.settings' => [[]],
            'admin.memberships.settings' => [[]],
            'admin.miniapps.settings' => [[]],
            'admin.notifications.settings' => [[]],
            'admin.payments.settings' => [[]],
            'admin.shop.settings' => [[]],
            'admin.taxi.settings' => [[]],
            'admin.trades.settings' => [[]],
            'admin.wallets.settings' => [[]],
            'admin.webhooks.settings' => [[]],
            'admin.weather.settings' => [[]],
        ];

        $this->actingAs($admin);

        foreach ($pages as $name => $variants) {
            foreach ((array) $variants as $query) {
                $response = $this->get(route($name, $query));
                $this->assertSame(200, $response->status(), $name.' failed with '.json_encode($query));
            }
        }
    }

    public function test_every_admin_export_streams(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        $exports = [
            'admin.devices.export',
            'admin.locations.export',
            'admin.users.export.csv',
            'admin.conversations.export',
            'admin.calls.export',
            'admin.otps.export',
            'admin.payments.export',
            'admin.ads.export',
            'admin.shop.products.export',
            'admin.jobs.export',
            'admin.jobs.teams.export',
            'admin.economy.export',
            'admin.economy.earnings.export',
            'admin.jobs.applications.export',
            'admin.trades.export',
            'admin.vendors.export',
            'admin.delivery.couriers.export',
            'admin.delivery.export',
            'admin.shop.orders.export',
            'admin.coupons.export',
            'admin.discounts.export',
            'admin.memberships.export',
            'admin.memberships.subscribers.export',
            'admin.memberships.renewals.export',
            'admin.memberships.revenue.export',
            'admin.memberships.reports.export',
            'admin.business.export',
            'admin.loyalty.export',
            'admin.loyalty.transactions.export',
            'admin.loyalty.redemptions.export',
            'admin.loyalty.reports.export',
            'admin.donations.export',
            'admin.donations.campaigns.export',
            'admin.moments.export',
            'admin.wallets.export',
            'admin.notifications.export',
            'admin.reports.export',
            'admin.savings.accounts.export',
            'admin.savings.transactions.export',
            'admin.taxi.rides.export',
            'admin.miniapps.businesses.export',
            'admin.webhooks.deliveries.export',
            'admin.bills.payments.export',
            'admin.dictionary.entries.export',
            'admin.prices.items.export',
            'admin.prices.quotes.export',
        ];

        foreach ($exports as $name) {
            $response = $this->get(route($name));
            $this->assertSame(200, $response->getStatusCode(), $name.' returned '.$response->getStatusCode());
        }
    }

    public function test_every_admin_bulk_endpoint_accepts_requests(): void
    {
        $admin = User::factory()->admin()->create();
        $target = User::factory()->create();
        $job = JobPosting::query()->create([
            'title' => 'Smoke Bulk Job',
            'slug' => 'smoke-bulk-job',
            'company' => 'Atutu',
            'category' => JobPosting::CATEGORY_TECHNOLOGY,
            'employment_type' => JobPosting::TYPE_FULL_TIME,
            'is_active' => true,
        ]);
        $this->actingAs($admin);

        $bulks = [
            'admin.users.bulk' => ['verify', $target->id],
            'admin.shop.products.bulk' => ['activate', $target->id],
            'admin.vendors.bulk' => ['verify', Vendor::query()->create([
                'user_id' => $target->id,
                'name' => 'Smoke Shop',
                'slug' => 'smoke-shop',
                'status' => 'active',
            ])->id],
            'admin.jobs.bulk' => ['close', $job->id],
            'admin.moments.bulk' => ['remove', $target->id],
            'admin.notifications.bulk' => ['read', $target->id],
            'admin.reports.bulk' => ['reviewing', $target->id],
        ];

        foreach ($bulks as $name => [$action, $id]) {
            $response = $this->post(route($name), [
                'action' => $action,
                'ids' => [$id],
            ]);
            $this->assertContains($response->getStatusCode(), [302, 200], $name.' returned '.$response->getStatusCode());
            $this->assertEmpty(session('errors'), $name.' failed validation');
        }
    }
}
