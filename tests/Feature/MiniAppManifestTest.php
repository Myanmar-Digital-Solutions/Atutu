<?php

namespace Tests\Feature;

use App\Modules\MiniApps\Contracts\MiniAppModule;
use App\Modules\MiniApps\Models\MiniApp;
use App\Modules\MiniApps\Platform\DeepLinkResolver;
use App\Modules\MiniApps\Services\MiniAppStatusService;
use App\Modules\MiniApps\Support\Manifest\ManifestRegistry;
use App\Modules\MiniApps\Support\MiniAppIconSet;
use App\Modules\MiniApps\Support\MiniAppPalette;
use App\Modules\MiniApps\Support\StatusTone;
use App\Modules\Notifications\Support\NotificationTarget;
use App\Modules\Users\Models\User;
use Database\Seeders\MiniAppsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use Tests\TestCase;

/**
 * Contract tests for the mini app manifests.
 *
 * The manifests replace three hardcoded tables (seeder, palette, notification
 * targets), so every assertion here is made against the thing being replaced.
 */
class MiniAppManifestTest extends TestCase
{
    use RefreshDatabase;

    public function test_registry_discovers_every_mini_app_without_problems(): void
    {
        $registry = app(ManifestRegistry::class);

        $this->assertSame([], $registry->problems());
        $this->assertSame([], array_keys($registry->duplicates()));
        $this->assertCount(70, $registry->all());
    }

    public function test_tiles_are_the_launcher_in_the_seeder_order(): void
    {
        $this->seed(MiniAppsSeeder::class);

        $registry = app(ManifestRegistry::class);
        $tiles = $registry->tiles();

        $this->assertSame(
            array_column($this->launcherTiles(), 'slug'),
            array_keys($tiles),
            'The manifest tiles must match the launcher exactly.',
        );

        $this->assertSame(
            array_column($this->launcherTiles(), 'slug'),
            MiniApp::query()->orderBy('position')->pluck('slug')->all(),
            'The seeded registry must be the manifest tiles, in manifest order.',
        );

        foreach ($tiles as $slug => $manifest) {
            $this->assertTrue($manifest->isLauncherTile());
            $this->assertSame(MiniAppPalette::color($slug), $manifest->color(), "Colour drifted for [{$slug}].");
            $this->assertArrayHasKey($manifest->icon(), MiniAppIconSet::all(), "Unknown icon for [{$slug}].");
        }
    }

    public function test_manifest_identity_matches_the_launcher(): void
    {
        $registry = app(ManifestRegistry::class);

        foreach ($this->launcherTiles() as $tile) {
            $manifest = $registry->find($tile['slug']);

            $this->assertNotNull($manifest, "Mini app [{$tile['slug']}] has no manifest.");
            $this->assertSame($tile['name'], $manifest->name());
            $this->assertSame($tile['description'], $manifest->description());
            $this->assertSame($tile['icon'], $manifest->icon());
            $this->assertSame($tile['position'], $manifest->position());
        }
    }

    public function test_deep_links_reproduce_the_notification_target_table(): void
    {
        $resolver = app(DeepLinkResolver::class);

        foreach ($this->notificationFixtures() as $type => $data) {
            $expected = $this->notificationTargets()[$type];

            $this->assertSame(
                $expected,
                $resolver->notificationTarget($type, $data),
                "Deep link for [{$type}] changed.",
            );
            $this->assertSame(
                $expected,
                NotificationTarget::forType($type, $data),
                "NotificationTarget::forType([{$type}]) and the resolver disagree.",
            );
        }
    }

    public function test_every_mini_app_can_render_its_status_line(): void
    {
        $user = User::factory()->create();
        $declared = 0;

        foreach (app(ManifestRegistry::class)->all() as $manifest) {
            if (! $this->declaresStatus($manifest)) {
                continue;
            }

            $declared++;

            // Called on the manifest, not through the status service, so a broken
            // reader fails here instead of being swallowed into a blank tile.
            $status = $manifest->statusFor($user);

            if ($status === null) {
                continue;
            }

            $this->assertSame(
                ['label', 'tone', 'badge'],
                array_keys($status),
                "{$manifest->slug()} must return the label/tone/badge the launcher reads.",
            );
            $this->assertIsString($status['label']);
            $this->assertTrue($status['badge'] === null || is_int($status['badge']));
            $this->assertContains($status['tone'], StatusTone::ALL, "{$manifest->slug()} reported an unknown tone.");
        }

        $this->assertGreaterThanOrEqual(36, $declared, 'Every tile that showed a status in the old launcher must read it from its own manifest.');
    }

    public function test_the_launcher_survives_a_mini_app_it_cannot_evaluate(): void
    {
        $user = User::factory()->create();

        $this->assertNull(app(MiniAppStatusService::class)->forSlug('no-such-app', $user));
    }

    public function test_every_manifest_pins_its_own_position(): void
    {
        $registry = app(ManifestRegistry::class);
        $positions = [];

        foreach ($registry->all() as $slug => $manifest) {
            $property = new ReflectionProperty($manifest, 'position');

            $this->assertSame(
                get_class($manifest),
                $property->getDeclaringClass()->getName(),
                "Mini app [{$slug}] relies on the inherited position instead of pinning its own.",
            );

            $taken = $positions[$manifest->position()] ?? null;

            $this->assertNull(
                $taken,
                "Mini apps [{$taken}] and [{$slug}] share position {$manifest->position()}.",
            );

            $positions[$manifest->position()] = $slug;
        }

        $this->assertCount(count($registry->all()), $positions);
    }

    public function test_every_manifest_names_related_apps_that_exist(): void
    {
        $registry = app(ManifestRegistry::class);

        foreach ($registry->all() as $slug => $manifest) {
            $related = $manifest->relatedApps();

            $this->assertNotEmpty($related, "Mini app [{$slug}] declares no related apps.");
            $this->assertSame(
                array_values(array_unique($related)),
                array_values($related),
                "Mini app [{$slug}] repeats a related app.",
            );

            foreach ($related as $target) {
                $this->assertIsString($target);
                $this->assertNotSame($slug, $target, "Mini app [{$slug}] lists itself as a related app.");
                $this->assertNotNull(
                    $registry->find($target),
                    "Mini app [{$slug}] lists unknown related app [{$target}].",
                );
            }
        }
    }

    public function test_member_apps_without_a_launcher_tile_document_their_nested_entry(): void
    {
        $registry = app(ManifestRegistry::class);
        $tileSlugs = array_keys($registry->tiles());
        $nested = ['calendar', 'attendance', 'guest-requests', 'contacts', 'markets', 'savings'];

        foreach ($nested as $slug) {
            $manifest = $registry->find($slug);

            $this->assertNotNull($manifest, "Member app [{$slug}] has no manifest.");
            $this->assertFalse($manifest->isLauncherTile(), "Member app [{$slug}] is nested by design and should not be a tile.");
            $this->assertNotContains($slug, $tileSlugs, "Member app [{$slug}] leaked into the launcher tiles.");
            $this->assertNotNull($manifest->link('home'), "Nested app [{$slug}] needs a home link.");
            $this->assertNotSame('', $manifest->homeLink()->screen);
            $this->assertNotSame('', trim($manifest->description()));
            $this->assertNotEmpty($manifest->relatedApps());

            $doc = (string) (new ReflectionClass($manifest))->getDocComment();
            $this->assertStringContainsString(
                'nested by design',
                strtolower($doc),
                "Nested app [{$slug}] must record its deliberate nested entry point in its manifest docs.",
            );
        }
    }

    private function declaresStatus(MiniAppModule $manifest): bool
    {
        return (new ReflectionMethod($manifest, 'statusFor'))
            ->getDeclaringClass()
            ->getName() === get_class($manifest);
    }

    /**
     * The screens the Flutter and web clients open for each notification type,
     * frozen from the table NotificationTarget used to hand-maintain. Key order in
     * params matters: it is the query string the clients build.
     *
     * @return array<string, array{screen: string, params: array<string, mixed>}>
     */
    private function notificationTargets(): array
    {
        return [
            'message' => ['screen' => 'chat', 'params' => ['conversation_id' => 5, 'message_id' => 9]],
            'call' => ['screen' => 'call', 'params' => ['call_id' => 3, 'conversation_id' => 5, 'media' => 'audio', 'call_type' => 'voice']],
            'order.digital_ready' => ['screen' => 'library', 'params' => ['order_id' => 7]],
            'payment.refunded' => ['screen' => 'wallet', 'params' => ['payment_id' => 11]],
            'vendor.sale' => ['screen' => 'vendor', 'params' => ['vendor_id' => 4, 'order_id' => 7, 'amount' => 1500]],
            'order.paid' => ['screen' => 'order', 'params' => ['order_id' => 7, 'status' => 'paid', 'vendor_id' => 4, 'carrier' => 'box', 'tracking_number' => 'T1']],
            'order.cancelled' => ['screen' => 'order', 'params' => ['order_id' => 7]],
            'wallet.topup' => ['screen' => 'wallet', 'params' => ['payment_id' => 11, 'payment_method_id' => 5, 'withdrawal_id' => 3, 'wallet_transaction_id' => 4, 'transfer_id' => 2]],
            'wallet.transfer_received' => ['screen' => 'wallet', 'params' => ['transfer_id' => 2]],
            'vendor.verified' => ['screen' => 'vendor', 'params' => ['vendor_id' => 4, 'status' => 'approved', 'order_id' => 7, 'amount' => 100]],
            'seller.application_approved' => ['screen' => 'vendor', 'params' => ['vendor_id' => 4]],
            'business.subscribed' => ['screen' => 'business', 'params' => ['vendor_id' => 4, 'business_subscription_id' => 2, 'business_addon_purchase_id' => 3]],
            'membership.renewed' => ['screen' => 'membership', 'params' => ['membership_subscription_id' => 6]],
            'mingalarpar.redeemed' => ['screen' => 'mingalarpar', 'params' => ['card_id' => 1, 'card_number' => 'MP-1', 'offer_id' => 2, 'merchant_id' => 3, 'redemption_id' => 4, 'reference' => 'REF', 'business_id' => 5]],
            'job.application_received' => ['screen' => 'job-applicants', 'params' => ['job_posting_id' => 1, 'job_application_id' => 2]],
            'job.application_withdrawn' => ['screen' => 'job-applicants', 'params' => ['job_posting_id' => 1, 'job_application_id' => 2]],
            'job.application_message' => ['screen' => 'chat', 'params' => ['conversation_id' => 9]],
            'job.status_changed' => ['screen' => 'job', 'params' => ['job_posting_id' => 1, 'job_application_id' => 2, 'job_company_id' => 3, 'job_saved_search_id' => 4, 'status' => 'shortlisted']],
            'marketplace.offer_received' => ['screen' => 'marketplace', 'params' => ['marketplace_listing_id' => 1, 'marketplace_offer_id' => 2]],
            'pointbid.auction_won' => ['screen' => 'pointbid', 'params' => ['marketplace_listing_id' => 1, 'pointbid_auction_id' => 2, 'pointbid_transaction_id' => 3, 'pointbid_private_transaction_id' => 4, 'pointbid_offer_id' => 5, 'pointbid_private_offer_id' => 6, 'pointbid_prediction_id' => 7]],
            'trade.inquiry' => ['screen' => 'trade', 'params' => ['trade_listing_id' => 1, 'trade_inquiry_id' => 2, 'status' => 'pending']],
            'moment.liked' => ['screen' => 'moment', 'params' => ['moment_id' => 1, 'comment_id' => 2]],
            'report.received' => ['screen' => 'report', 'params' => ['report_id' => 1, 'status' => 'open']],
            'course.published' => ['screen' => 'course', 'params' => ['course_id' => 1]],
            'taxi.driver_assigned' => ['screen' => 'taxi', 'params' => ['ride_id' => 1, 'ride_code' => 'R1', 'status' => 'assigned', 'driver_id' => 2]],
            'trip.approaching' => ['screen' => 'trip-alerts', 'params' => ['trip_alert_id' => 1, 'ride_id' => 2, 'transport' => 'taxi', 'destination_label' => 'Hpa-An']],
            'alert.geofence' => ['screen' => 'trip-alerts', 'params' => ['trip_alert_id' => 1, 'context' => 'taxi', 'audience' => 'passenger', 'source_type' => 'taxi_ride', 'source_id' => 2, 'counterparty_user_id' => 3, 'transport' => 'taxi', 'destination_label' => 'Hpa-An']],
            'ad.approved' => ['screen' => 'ad', 'params' => ['ad_id' => 1, 'status' => 'active', 'refunded' => false]],
            'bill.paid' => ['screen' => 'bills', 'params' => ['payment_id' => 1, 'reference' => 'B1', 'provider_slug' => 'mpt', 'category' => 'topup', 'kind' => 'airtime', 'status' => 'paid']],
            'delivery.status_changed' => ['screen' => 'delivery-detail', 'params' => ['delivery_id' => 1, 'code' => 'D1', 'status' => 'picked_up', 'driver_user_id' => 2, 'courier_partner_id' => 3]],
            'donation.received' => ['screen' => 'donation', 'params' => ['campaign_id' => 1, 'donation_id' => 2, 'plan_id' => 3, 'update_id' => 4, 'status' => 'active']],
            'lost_found.claimed' => ['screen' => 'lost-found-claim', 'params' => ['claim_id' => 1, 'post_id' => 2]],
            'lost_found.matched' => ['screen' => 'lost-found-post', 'params' => ['post_id' => 2]],
            'legal.hearing' => ['screen' => 'legal-matter', 'params' => ['matter_id' => 1]],
            'legal.closed' => ['screen' => 'legal-matter', 'params' => ['matter_id' => 1]],
            'hire.profile_approved' => ['screen' => 'hire_profile', 'params' => ['profile_id' => 1]],
            'hire.bid_received' => ['screen' => 'hire_offer', 'params' => ['offer_id' => 1, 'bid_id' => 2, 'request_id' => 3, 'service_request_id' => 4, 'conversation_id' => 5]],
            'hire.offer_accepted' => ['screen' => 'hire_offer', 'params' => ['offer_id' => 1, 'service_request_id' => 4]],
            'hire.rework_requested' => ['screen' => 'hire_session', 'params' => ['service_request_id' => 4, 'session_id' => 5]],
            'hire.work_completed' => ['screen' => 'hire_session', 'params' => ['service_request_id' => 4, 'session_id' => 9]],
            'hire.session_started' => ['screen' => 'hire_session', 'params' => ['session_id' => 9]],
            'hire.commission_collected' => ['screen' => 'hire_invoice', 'params' => ['service_request_id' => 4, 'invoice_id' => 7]],
            'hire.invoice_issued' => ['screen' => 'hire_invoice', 'params' => ['service_request_id' => 4, 'invoice_id' => 7]],
            'hire.payment_received' => ['screen' => 'hire_invoice', 'params' => ['invoice_id' => 7]],
            'hire.review_received' => ['screen' => 'hire_review', 'params' => ['service_request_id' => 4, 'invoice_id' => 7, 'review_id' => 3]],
            'hire.requested' => ['screen' => 'hire_request', 'params' => ['service_request_id' => 4, 'status' => 'open']],
            'return.requested' => ['screen' => 'order', 'params' => ['order_id' => 7, 'return_id' => 8]],
            'shop.return.approved' => ['screen' => 'order', 'params' => ['order_id' => 7, 'return_id' => 8]],
            'grabit.done' => ['screen' => 'grabit-grab', 'params' => ['grabit_id' => 3]],
            'grabit.failed' => ['screen' => 'grabit-queue', 'params' => ['grabit_id' => 3]],
            'grabit.queued' => ['screen' => 'grabit-queue', 'params' => ['grabit_id' => 3]],
            'meetup.event_created' => ['screen' => 'meetup-event', 'params' => ['event_id' => 71, 'group_id' => 41]],
            'meetup.event_updated' => ['screen' => 'meetup-event', 'params' => ['event_id' => 71, 'group_id' => 41]],
            'meetup.event_cancelled' => ['screen' => 'meetup-event', 'params' => ['event_id' => 71, 'group_id' => 41]],
            'meetup.join_decided' => ['screen' => 'meetup-group', 'params' => ['group_id' => 41]],
            'meetup.join_requested' => ['screen' => 'meetup-group', 'params' => ['group_id' => 41]],
            'meetup.invite_sent' => ['screen' => 'meetup-group', 'params' => ['group_id' => 41]],
            'meetup.post_reply' => ['screen' => 'meetup-discussion', 'params' => ['group_id' => 41, 'event_id' => 71, 'post_id' => 88]],
            'unknown.event' => ['screen' => 'notifications', 'params' => []],
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function notificationFixtures(): array
    {
        return [
            'message' => ['conversation_id' => 5, 'message_id' => 9, 'body' => 'ignored'],
            'call' => ['call_id' => 3, 'conversation_id' => 5, 'media' => 'audio', 'call_type' => 'voice'],
            'order.digital_ready' => ['order_id' => 7, 'status' => 'ready'],
            'payment.refunded' => ['payment_id' => 11, 'transfer_id' => 2],
            'vendor.sale' => ['vendor_id' => 4, 'order_id' => 7, 'amount' => 1500],
            'order.paid' => ['order_id' => 7, 'status' => 'paid', 'vendor_id' => 4, 'carrier' => 'box', 'tracking_number' => 'T1'],
            'order.cancelled' => ['order_id' => 7],
            'wallet.topup' => [
                'payment_id' => 11,
                'payment_method_id' => 5,
                'withdrawal_id' => 3,
                'wallet_transaction_id' => 4,
                'transfer_id' => 2,
            ],
            'wallet.transfer_received' => ['transfer_id' => 2],
            'vendor.verified' => ['vendor_id' => 4, 'status' => 'approved', 'order_id' => 7, 'amount' => 100],
            'seller.application_approved' => ['vendor_id' => 4],
            'business.subscribed' => ['vendor_id' => 4, 'business_subscription_id' => 2, 'business_addon_purchase_id' => 3],
            'membership.renewed' => ['membership_subscription_id' => 6],
            'mingalarpar.redeemed' => [
                'card_id' => 1,
                'card_number' => 'MP-1',
                'offer_id' => 2,
                'merchant_id' => 3,
                'redemption_id' => 4,
                'reference' => 'REF',
                'business_id' => 5,
            ],
            'job.application_received' => ['job_posting_id' => 1, 'job_application_id' => 2],
            'job.application_withdrawn' => ['job_posting_id' => 1, 'job_application_id' => 2],
            'job.application_message' => ['conversation_id' => 9, 'message_id' => 10],
            'job.status_changed' => [
                'job_posting_id' => 1,
                'job_application_id' => 2,
                'job_company_id' => 3,
                'job_saved_search_id' => 4,
                'status' => 'shortlisted',
            ],
            'marketplace.offer_received' => ['marketplace_listing_id' => 1, 'marketplace_offer_id' => 2],
            'pointbid.auction_won' => [
                'marketplace_listing_id' => 1,
                'pointbid_auction_id' => 2,
                'pointbid_transaction_id' => 3,
                'pointbid_private_transaction_id' => 4,
                'pointbid_offer_id' => 5,
                'pointbid_private_offer_id' => 6,
                'pointbid_prediction_id' => 7,
            ],
            'trade.inquiry' => ['trade_listing_id' => 1, 'trade_inquiry_id' => 2, 'status' => 'pending'],
            'moment.liked' => ['moment_id' => 1, 'comment_id' => 2],
            'report.received' => ['report_id' => 1, 'status' => 'open'],
            'course.published' => ['course_id' => 1],
            'taxi.driver_assigned' => ['ride_id' => 1, 'ride_code' => 'R1', 'status' => 'assigned', 'driver_id' => 2],
            'trip.approaching' => ['trip_alert_id' => 1, 'ride_id' => 2, 'transport' => 'taxi', 'destination_label' => 'Hpa-An'],
            'alert.geofence' => [
                'trip_alert_id' => 1,
                'context' => 'taxi',
                'audience' => 'passenger',
                'source_type' => 'taxi_ride',
                'source_id' => 2,
                'counterparty_user_id' => 3,
                'transport' => 'taxi',
                'destination_label' => 'Hpa-An',
            ],
            'ad.approved' => ['ad_id' => 1, 'status' => 'active', 'refunded' => false],
            'bill.paid' => [
                'payment_id' => 1,
                'reference' => 'B1',
                'provider_slug' => 'mpt',
                'category' => 'topup',
                'kind' => 'airtime',
                'status' => 'paid',
            ],
            'delivery.status_changed' => [
                'delivery_id' => 1,
                'code' => 'D1',
                'status' => 'picked_up',
                'driver_user_id' => 2,
                'courier_partner_id' => 3,
            ],
            'donation.received' => ['campaign_id' => 1, 'donation_id' => 2, 'plan_id' => 3, 'update_id' => 4, 'status' => 'active'],
            'lost_found.claimed' => ['claim_id' => 1, 'post_id' => 2],
            'lost_found.matched' => ['post_id' => 2],
            'legal.hearing' => ['matter_id' => 1, 'update_id' => 2],
            'legal.closed' => ['matter_id' => 1],
            'hire.profile_approved' => ['profile_id' => 1],
            'hire.bid_received' => ['offer_id' => 1, 'bid_id' => 2, 'request_id' => 3, 'service_request_id' => 4, 'conversation_id' => 5],
            'hire.offer_accepted' => ['offer_id' => 1, 'service_request_id' => 4],
            'hire.rework_requested' => ['service_request_id' => 4, 'session_id' => 5],
            'hire.work_completed' => ['service_request_id' => 4, 'session_id' => 9],
            'hire.session_started' => ['session_id' => 9],
            'hire.commission_collected' => ['service_request_id' => 4, 'invoice_id' => 7],
            'hire.invoice_issued' => ['invoice_id' => 7, 'service_request_id' => 4],
            'hire.payment_received' => ['invoice_id' => 7],
            'hire.review_received' => ['review_id' => 3, 'invoice_id' => 7, 'service_request_id' => 4],
            'hire.requested' => ['service_request_id' => 4, 'status' => 'open'],
            'return.requested' => ['order_id' => 7, 'return_id' => 8],
            'shop.return.approved' => ['order_id' => 7, 'return_id' => 8],
            'grabit.done' => ['grabit_id' => 3, 'filename' => 'ignored'],
            'grabit.failed' => ['grabit_id' => 3, 'reason' => 'ignored'],
            'grabit.queued' => ['grabit_id' => 3, 'host' => 'ignored'],
            'meetup.event_created' => ['event_id' => 71, 'group_id' => 41],
            'meetup.event_updated' => ['event_id' => 71, 'group_id' => 41, 'summary' => 'moved'],
            'meetup.event_cancelled' => ['event_id' => 71, 'group_id' => 41, 'reason' => 'ignored'],
            'meetup.join_decided' => ['group_id' => 41],
            'meetup.join_requested' => ['group_id' => 41, 'user_id' => 9],
            'meetup.invite_sent' => ['group_id' => 41, 'user_id' => 9],
            'meetup.post_reply' => ['group_id' => 41, 'event_id' => 71, 'post_id' => 88],
            'unknown.event' => ['anything' => 'at all'],
        ];
    }

    /**
     * The launcher exactly as it shipped before the manifests took over: the same
     * tiles, words, icons and order MiniAppsSeeder used to list by hand.
     *
     * @return list<array{slug: string, name: string, description: string, icon: string, position: int}>
     */
    private function launcherTiles(): array
    {
        $tiles = [
            ['wallet', 'Wallet', 'Balance, top-ups and transfers.', 'wallet'],
            ['shop', 'Shop', 'Everyday products delivered to your door.', 'storefront'],
            ['music', 'Music', 'Buy and stream Myanmar music.', 'music_note'],
            ['books', 'Books', 'Ebooks to download and read anywhere.', 'menu_book'],
            ['restaurants', 'Restaurants', 'Find great food around you.', 'restaurant'],
            ['promotions', 'Promotions', 'Deals and offers near you.', 'offer'],
            ['nearby', 'Nearby', 'Discover places close to you.', 'near_me'],
            ['businesses', 'Businesses', 'Shops and services across the city.', 'business'],
            ['locations', 'Locations', 'Browse by township and area.', 'place'],
            ['bus-guide', 'Bus Guide', 'How to ride YBS buses around Yangon.', 'bus'],
            ['coupons', 'Coupons', 'Redeem promo codes at checkout.', 'local_offer'],
            ['membership', 'Membership', 'Save more with a paid membership.', 'workspace_premium'],
            ['mingalarpar', 'Mingalarpar', 'Discount cards for dining, shopping and travel.', 'card_membership'],
            ['rewards', 'City Rewards', 'Earn points at City Mart, Ocean, City Care, Seasons and more, then spend them as cash equivalent, vouchers, City Cash or airtime.', 'stars'],
            ['red-packet', 'Red Pocket', 'Send and open lucky money with friends.', 'redeem'],
            ['donation', 'Donations', 'Support causes and communities.', 'volunteer_activism'],
            ['jobs', 'Jobs', 'Find work and hire talent nearby.', 'work'],
            ['income', 'Income', 'See everything you earn and grow every income stream.', 'trending_up'],
            ['trade', 'Trade', 'Buy and sell wholesale, retail and marketplace offers.', 'handshake'],
            ['marketplace', 'Marketplace', 'Buy and sell new or used things near you.', 'sell'],
            ['advertise', 'Advertise', 'Buy a 300x30 banner on Mini Apps.', 'campaign'],
            ['learning', 'Learning', 'Learn anything with expert-led online video courses.', 'school'],
            ['mindfulness', 'Mindfulness', 'Padee counting, guided meditation, Dhamma AI assistant, monk Q&A, books, talks and videos.', 'self_improvement'],
            ['taxi', 'Taxi', 'Book a car, bike or premium ride on demand.', 'local_taxi'],
            ['stays', 'Stays', 'Book hotels, resorts and homestays across Myanmar.', 'hotel'],
            ['events', 'Events', 'Find concerts, comedy, festivals and buy tickets.', 'ticket'],
            ['dining', 'Dining', 'Reserve tables at restaurants across Myanmar.', 'restaurant'],
            ['cinema', 'Cinema', 'Showtimes and movie tickets at cinemas near you.', 'movie'],
            ['tours', 'Tours', 'Day trips, treks and cultural tours with local guides.', 'tour'],
            ['wellness', 'Wellness', 'Book gym sessions, yoga classes, spa and massage.', 'spa'],
            ['hireme', 'HireMe!', 'Hire verified professionals on demand or find work with live bids.', 'handyman'],
            ['bills', 'Mobile & Bills', 'Top up phones, buy data packages and pay electricity or water bills.', 'receipt_long'],
            ['weather', 'Natural Disasters & Alerts', 'ငလျင်၊ ဆူနာမီ၊ မုန်တိုင်း၊ ရေကြီး၊ မြေပြစ်ကျနှင့် လေထုအရည်အသွေး သတိပေးချက်များ။', 'warning'],
            ['delivery', 'Delivery & Logistics', 'Parcel Tracking၊ Delivery Booking၊ Courier Services နှင့် Order Tracking။', 'local_shipping'],
            ['dictionary', 'Myanmar Dictionary', 'Myanmar-English Dictionary၊ Translation၊ Voice Search နှင့် Learning။', 'translate'],
            ['public-services', 'Public Services', 'Government services, required documents and office contacts.', 'account_balance'],
            ['market-prices', 'Market Prices', 'မြန်မာရွှေ၊ ထိုင်းရွှေ၊ ကမ္ဘာ့ရွှေ၊ ငွေလဲနှုန်း၊ လောင်စာဆီနှင့် နေ့စဉ်ပစ္စည်းဈေးများ — ဈေးတစ်ခုစီတွင် အတက်အကျ၊ ဈေးမှတ်တမ်းနှင့် သတိပေးချက်။', 'price_check'],
            ['moments', 'Moments', 'Share photos and updates with your friends.', 'image'],
            ['trip-alerts', 'Trip Alerts', 'Get a reminder as you approach or reach your destination by taxi, bus or any other ride.', 'notifications_active'],
            ['lost-found', 'Lost & Found', 'Report a lost item or return something you found, with a reward held until handover.', 'search'],
            ['flight-radar', 'Flight Radar', 'ပျံသန်းနေသော လေယာဉ်များ၏ တည်နေရာ၊ အမြင့်နှင့် အလျင်။', 'near_me'],
            ['suite', 'Business Suite', 'Run your business end to end: books, the counter, customers, tickets and answers.', 'workspace_premium'],
            ['awards', 'Awards', 'Vote for your favourites and follow the results live.', 'trophy'],
            ['live', 'Live', 'Watch football, boxing, UFC and MMA as they air, and follow the scores.', 'sports'],
            ['shorts', 'Shorts', 'Watch and publish vertical clips from Atutu creators.', 'shorts'],
            ['go', 'On the Go', 'Run your day of work and sales from anywhere, with every earning app in reach.', 'bolt'],
            ['resell', 'Resell', 'Share products you rate and keep a cut of every sale they bring.', 'sell'],
            ['games', 'Games', 'Play Myanmar-made browser games and keep the scores you brag about.', 'games'],
            ['legal', 'Legal', 'Run a client matter through to judgement, with the retainer held until it closes.', 'gavel'],
            ['grabit', 'GrabIT', 'Paste a link, choose a size, and keep the video or the sound on your device.', 'download'],
            ['expo', 'Trade Expo Desk', 'ကုန်စည်ပြပွဲ စီစဉ်သူနှင့် ခန်းမဝန်ထမ်းများအတွက် — လူသွားလုပ်, Booth အခြေအနေ, အသိပေးချက်နှင့် တံခါးစစ်ခြင်း။', 'handshake'],
            ['music-player', 'Music Player', 'Play the music on your phone with a five-band equalizer, and keep the playlists you build.', 'tune'],
            ['voice', 'Voice Recorder', 'Record lectures, meetings and ideas at the quality you choose, mark the moments, tag them and keep the library in sync.', 'mic'],
            ['meetup', 'Meetup', 'Join interest groups, find local and online events, and keep the conversation going.', 'users'],
            ['mate', 'Mate', 'တစ်ချက်တည်းနဲ့ သူအသစ်တွေကို တွေ့ဆုံရန် — Soul Game, Voice Game, Party Chat, Feed နှင့် Avatar။', 'heart'],
            ['cloud-storage', 'Cloud storage', 'Keep 1 GB free and buy the rest by the gigabyte, month by month.', 'cloud'],
            ['doc-scanner', 'Scanner', 'Scan, crop, sign and search paper — PDF export, passcode locks and share links.', 'scanner'],
            ['vpn', 'VPN', 'Keep your own Shadowsocks servers, tuned per server, on every device you sign in from.', 'shield'],
        ];

        return array_map(
            static fn (array $row, int $position): array => [
                'slug' => $row[0],
                'name' => $row[1],
                'description' => $row[2],
                'icon' => $row[3],
                'position' => $position,
            ],
            $tiles,
            array_keys($tiles),
        );
    }
}
