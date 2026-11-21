<?php

namespace Tests\Feature;

use App\Modules\Memberships\Models\LoyaltyAccount;
use App\Modules\MiniApps\Models\Business;
use App\Modules\MiniApps\Models\MiniApp;
use App\Modules\MiniApps\Models\Promotion;
use App\Modules\Moments\Models\Moment;
use App\Modules\TripAlerts\Models\TripAlert;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\Wallet;
use Database\Seeders\MiniAppsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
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
}
