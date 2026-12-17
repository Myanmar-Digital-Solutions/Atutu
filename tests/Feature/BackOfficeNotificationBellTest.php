<?php

namespace Tests\Feature;

use App\Modules\Mingalarpar\Models\MarketMerchant;
use App\Modules\Notifications\Models\UserNotification;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Notifications\Support\BackOfficeLink;
use App\Modules\Shop\Models\Vendor;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class BackOfficeNotificationBellTest extends TestCase
{
    use RefreshDatabase;

    /**
     * The desk door answers through whichever broadcaster is active, and phpunit boots on
     * the null one: `Broadcast::auth()` is forwarded to that connection's broadcaster, and
     * the channel callbacks were registered there at boot, so the request answers 200 with
     * an empty body and proves nothing. Pointing at reverb and re-registering the callbacks
     * is what makes these assertions mean anything.
     */
    private function deskChannelAuth(User $user, string $channel): TestResponse
    {
        config([
            'broadcasting.default' => 'reverb',
            'broadcasting.connections.reverb.key' => 'test-key',
            'broadcasting.connections.reverb.secret' => 'test-secret',
            'broadcasting.connections.reverb.app_id' => '123',
        ]);

        require base_path('routes/channels.php');

        return $this->postJson('/back-office/broadcasting/auth', [
            'socket_id' => '1234.5678',
            'channel_name' => $channel,
        ]);
    }

    private function merchantAccount(User $owner): MarketMerchant
    {
        return MarketMerchant::query()->create([
            'owner_user_id' => $owner->id,
            'name' => 'Golden Spoon',
            'slug' => 'golden-spoon-'.Str::lower(Str::random(5)),
            'status' => MarketMerchant::STATUS_APPROVED,
            'verification_status' => MarketMerchant::VERIFICATION_VERIFIED,
            'approved_at' => now(),
        ]);
    }

    private function restaurantAccount(User $owner): Vendor
    {
        return Vendor::query()->create([
            'user_id' => $owner->id,
            'name' => 'Shwe Kitchen',
            'slug' => 'shwe-kitchen-'.Str::lower(Str::random(5)),
            'phone' => '09123456789',
            'address' => 'No. 12, Bogyoke Road',
            'city' => 'Yangon',
            'payout_method' => Vendor::PAYOUT_WALLET,
            'status' => Vendor::STATUS_ACTIVE,
            'vendor_type' => Vendor::TYPE_RESTAURANT,
            'accepts_orders' => true,
            'preparation_minutes' => 15,
            'min_order_amount' => 0,
            'pickup_enabled' => true,
            'delivery_enabled' => true,
            'shipping_fee' => 0,
            'commission_rate' => 10,
            'seller_policy_accepted_at' => now(),
            'application_submitted_at' => now(),
            'approved_at' => now(),
        ]);
    }

    public function test_a_desk_page_can_authorise_its_own_channel(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin, 'web');

        $this->deskChannelAuth($admin, "private-user.{$admin->id}")
            ->assertOk()
            ->assertJsonStructure(['auth']);

        $this->assertNotSame('', (string) $this->deskChannelAuth($admin, "private-user.{$admin->id}")->json('auth'));
    }

    public function test_a_desk_page_cannot_authorise_another_members_channel(): void
    {
        $admin = User::factory()->admin()->create();
        $member = User::factory()->create();
        $this->actingAs($admin, 'web');

        $this->deskChannelAuth($admin, "private-user.{$member->id}")->assertForbidden();
    }

    public function test_a_banned_admin_is_refused_the_channel_auth_the_bell_needs(): void
    {
        $banned = User::factory()->admin()->banned()->create();
        $this->actingAs($banned, 'web');

        $this->deskChannelAuth($banned, "private-user.{$banned->id}")->assertForbidden();
    }

    public function test_the_door_needs_a_signed_in_desk_session(): void
    {
        $admin = User::factory()->admin()->create();

        $this->postJson('/back-office/broadcasting/auth', [
            'socket_id' => '1234.5678',
            'channel_name' => "private-user.{$admin->id}",
        ])->assertUnauthorized();

        $this->getJson(route('admin.notifications.inbox'))->assertUnauthorized();
        $this->get(route('admin.notifications.inbox'))
            ->assertRedirect()
            ->assertRedirect(route('admin.login'));
    }

    public function test_a_member_cannot_read_the_admin_inbox(): void
    {
        $member = User::factory()->create();
        $this->actingAs($member, 'web')
            ->getJson(route('admin.notifications.inbox'))
            ->assertForbidden();
    }

    public function test_the_admin_bell_reads_its_own_inbox_and_links_to_the_review_page(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin, 'web');

        app(NotificationService::class)->notify(
            $admin,
            'report.created',
            'New abuse report',
            'Report #7 needs review.',
            ['report_id' => 7],
        );

        $inbox = $this->getJson(route('admin.notifications.inbox'))->assertOk();
        $inbox->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.type', 'report.created')
            ->assertJsonPath('data.0.title', 'New abuse report')
            ->assertJsonPath('data.0.body', 'Report #7 needs review.')
            ->assertJsonPath('data.0.is_read', false)
            ->assertJsonPath('unread_count', 1)
            ->assertJsonPath('surface', 'admin');

        $this->assertSame(route('admin.reports.show', ['report' => 7]), $inbox->json('data.0.url'));
    }

    public function test_a_notification_for_another_admin_is_not_leaked_into_this_inbox(): void
    {
        $mine = User::factory()->admin()->create();
        $theirs = User::factory()->admin()->create();

        app(NotificationService::class)->notify($theirs, 'report.created', 'Not mine', null, ['report_id' => 9]);

        $this->actingAs($mine, 'web')
            ->getJson(route('admin.notifications.inbox'))
            ->assertOk()
            ->assertJsonCount(0, 'data')
            ->assertJsonPath('unread_count', 0);
    }

    public function test_a_type_with_no_review_page_of_its_own_lands_on_the_notifications_feed(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin, 'web');

        app(NotificationService::class)->notify($admin, 'totally.unknown', 'Something happened');

        $inbox = $this->getJson(route('admin.notifications.inbox'))->assertOk();

        $this->assertSame(route('admin.notifications.feed'), $inbox->json('data.0.url'));
    }

    public function test_a_payload_missing_the_id_a_route_needs_falls_back_to_the_list_page(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin, 'web');

        // A report notification with no report_id must not produce /admin/reports/.
        app(NotificationService::class)->notify($admin, 'report.created', 'Report without a payload');

        $inbox = $this->getJson(route('admin.notifications.inbox'))->assertOk();

        $this->assertSame(route('admin.reports.index'), $inbox->json('data.0.url'));
    }

    public function test_the_deep_link_table_reaches_the_record_a_reviewer_has_to_open(): void
    {
        $cases = [
            ['ad.review_pending', ['ad_id' => 3], route('admin.ads.show', ['ad' => 3])],
            ['taxi.sos', ['ride_id' => 12], route('admin.taxi.rides.show', ['ride' => 12])],
            ['seller.application_pending', ['vendor_id' => 4], route('admin.vendors.show', ['vendor' => 4])],
            ['lost_found.dispute_opened', ['claim_id' => 6], route('admin.lost-found.claims.show', ['claim' => 6])],
            ['hire.commission_reconcile', ['invoice_id' => 8], route('admin.hireme.invoices.show', ['invoice' => 8])],
            ['trade.verification_pending', [], route('admin.trades.verifications')],
            ['trade.sanctions_screening', [], route('admin.trades.sanctions')],
            ['media.infected', [], route('admin.audit.index')],
            ['wallet.topup_pending', [], route('admin.approvals.index')],
            ['refund.requested', [], route('admin.payments.index')],
            ['system.backup_failed', [], route('admin.system.health')],
            // A prefix rule with no matching detail route still has to answer.
            ['mindfulness.contribution_pending', ['mindfulness_item_id' => 2], route('admin.mindfulness.contributions')],
        ];

        foreach ($cases as [$type, $data, $expected]) {
            $this->assertSame($expected, BackOfficeLink::resolve($type, $data, 'admin'), $type);
        }
    }

    public function test_marking_a_row_read_persists_and_clears_the_badge(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin, 'web');

        $notification = app(NotificationService::class)->notify(
            $admin,
            'ad.review_pending',
            'Ad campaign awaiting review',
            null,
            ['ad_id' => 3],
        );

        $this->postJson(route('admin.notifications.read', $notification))
            ->assertOk()
            ->assertJsonPath('unread_count', 0);

        $this->assertNotNull($notification->fresh()->read_at);

        // Reading twice is not a second notification to the other tabs.
        $this->postJson(route('admin.notifications.read', $notification))
            ->assertOk()
            ->assertJsonPath('unread_count', 0);
    }

    public function test_one_desk_cannot_mark_another_persons_row_read(): void
    {
        $mine = User::factory()->admin()->create();
        $theirs = User::factory()->admin()->create();

        $notification = app(NotificationService::class)->notify($theirs, 'report.created', 'Not mine');

        $this->actingAs($mine, 'web')
            ->postJson(route('admin.notifications.read', $notification))
            ->assertNotFound();

        $this->assertNull($notification->fresh()->read_at);
    }

    public function test_marking_everything_read_empties_the_badge_in_one_call(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin, 'web');

        $service = app(NotificationService::class);
        $service->notify($admin, 'report.created', 'One', null, ['report_id' => 1]);
        $service->notify($admin, 'trade.verification_pending', 'Two');
        $service->notify($admin, 'media.infected', 'Three');

        $this->postJson(route('admin.notifications.read_all'))
            ->assertOk()
            ->assertJsonPath('updated', 3)
            ->assertJsonPath('unread_count', 0);

        $this->assertSame(0, UserNotification::query()->whereNull('read_at')->count());
    }

    public function test_a_merchant_owner_gets_the_merchant_desk_link(): void
    {
        $seller = User::factory()->create();
        $this->merchantAccount($seller);

        app(NotificationService::class)->notify($seller, 'report.created', 'A buyer reported something');
        app(NotificationService::class)->notify($seller, 'order.paid', 'An order was paid');

        $this->actingAs($seller, 'web');

        $inbox = $this->getJson(route('merchant.notifications.inbox'))->assertOk();
        $inbox->assertJsonCount(2, 'data')->assertJsonPath('surface', 'merchant');

        $this->assertSame(route('merchant.dashboard'), $inbox->json('data.0.url'));

        $this->assertStringContainsString('/merchant/notifications/inbox', $this->get('/merchant')->getContent());
    }

    public function test_a_restaurant_partner_gets_the_partner_desk_link(): void
    {
        $cook = User::factory()->create();
        $this->restaurantAccount($cook);

        app(NotificationService::class)->notify($cook, 'order.placed', 'New order in the kitchen');

        $this->actingAs($cook, 'web');

        $inbox = $this->getJson(route('partner.notifications.inbox'))->assertOk();

        $this->assertSame('partner', $inbox->json('surface'));
        $this->assertSame(route('partner.dashboard'), $inbox->json('data.0.url'));

        $this->assertStringContainsString('/partner/notifications/inbox', $this->get('/partner')->getContent());
    }

    public function test_a_plain_member_is_turned_away_from_the_desks_they_do_not_keep(): void
    {
        $member = User::factory()->create();
        $this->actingAs($member, 'web');

        $this->getJson(route('merchant.notifications.inbox'))->assertForbidden();

        // The partner door signs the member out and points them at its own login.
        $this->getJson(route('partner.notifications.inbox'))->assertRedirect(route('partner.login'));
    }

    public function test_the_suite_bell_answers_for_a_seat_without_a_paid_licence(): void
    {
        $seat = User::factory()->create();
        app(NotificationService::class)
            ->notify($seat, 'seller.application_pending', 'Seller application', null, ['vendor_id' => 4]);

        $inbox = $this->actingAs($seat, 'web')
            ->getJson(route('suite.notifications.inbox'))
            ->assertOk()
            ->assertJsonPath('surface', 'suite');

        // The licence gates the apps, never the notices addressed to this person.
        $this->assertSame(route('suite.home'), $inbox->json('data.0.url'));
    }

    public function test_each_desk_surface_points_its_bell_at_its_own_inbox(): void
    {
        foreach (['admin', 'merchant', 'partner', 'suite'] as $surface) {
            $html = view('partials.notification-bell', ['bellSurface' => $surface])->render();

            $this->assertStringContainsString('/'.$surface.'/notifications/inbox', $html);
            $this->assertStringContainsString('back-office/broadcasting/auth', $html);
            $this->assertStringContainsString('backoffice-realtime.js', $html);
            $this->assertStringContainsString('data-bell', $html);
        }
    }

    public function test_the_admin_console_renders_the_bell_into_its_topbar(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin, 'web');

        $html = $this->get(route('admin.dashboard'))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('data-bell', $html);
        $this->assertStringContainsString('/admin/notifications/inbox', $html);
    }
}
