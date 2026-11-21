<?php

namespace Tests\Feature;

use App\Modules\BusinessAccounts\Models\BusinessAddon;
use App\Modules\BusinessAccounts\Models\BusinessPlan;
use App\Modules\BusinessAccounts\Models\BusinessSubscription;
use App\Modules\BusinessAccounts\Services\BusinessAccountService;
use App\Modules\Shop\Models\Vendor;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class BusinessAdminTest extends TestCase
{
    use RefreshDatabase;

    private function vendor(User $user, array $attributes = []): Vendor
    {
        return Vendor::query()->create(array_merge([
            'user_id' => $user->id,
            'name' => 'Golden Tea House',
            'slug' => 'golden-tea-'.uniqid(),
            'status' => Vendor::STATUS_ACTIVE,
            'commission_rate' => 10,
        ], $attributes));
    }

    private function plan(array $attributes = []): BusinessPlan
    {
        return BusinessPlan::query()->create(array_merge([
            'name' => 'Business Pro',
            'slug' => 'business-pro-'.uniqid(),
            'price' => 15000,
            'currency' => 'ATT',
            'duration_days' => 30,
            'max_products' => 250,
            'broadcast_monthly_limit' => 4,
            'verified_badge' => true,
            'analytics' => true,
            'channel_slots' => 1,
            'perks' => ['Verified badge'],
            'position' => 0,
            'is_active' => true,
        ], $attributes));
    }

    private function subscribe(User $seller, Vendor $vendor, BusinessPlan $plan): BusinessSubscription
    {
        app(WalletService::class)->credit($seller, (int) $plan->price, WalletTransaction::REASON_TOPUP);

        return app(BusinessAccountService::class)->subscribe($seller, $vendor, $plan);
    }

    public function test_business_admin_endpoints_reject_regular_users(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/admin/business/metrics')->assertForbidden();
        $this->getJson('/api/v1/admin/business/plans')->assertForbidden();
        $this->getJson('/api/v1/admin/business/subscriptions')->assertForbidden();
        $this->postJson('/api/v1/admin/business/plans', [
            'name' => 'Nope',
            'price' => 1000,
            'duration_days' => 30,
        ])->assertForbidden();
    }

    public function test_admins_manage_plans_and_addons_through_the_api(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create());

        $planId = (int) $this->postJson('/api/v1/admin/business/plans', [
            'name' => 'Growth',
            'price' => 12000,
            'currency' => 'att',
            'duration_days' => 30,
            'max_products' => 100,
            'broadcast_monthly_limit' => 4,
            'verified_badge' => true,
            'analytics' => true,
            'perks' => ['Verified badge', 'Analytics'],
        ])
            ->assertCreated()
            ->assertJsonPath('data.name', 'Growth')
            ->assertJsonPath('data.slug', 'growth')
            ->assertJsonPath('data.currency', 'ATT')
            ->assertJsonPath('data.is_active', true)
            ->json('data.id');

        $this->patchJson('/api/v1/admin/business/plans/'.$planId, [
            'name' => 'Growth Plus',
            'price' => 14000,
        ])
            ->assertOk()
            ->assertJsonPath('data.name', 'Growth Plus')
            ->assertJsonPath('data.price', 14000);

        $this->postJson('/api/v1/admin/business/plans/'.$planId.'/status', [
            'action' => 'pause',
        ])
            ->assertOk()
            ->assertJsonPath('data.is_active', false);

        $this->getJson('/api/v1/admin/business/plans?sort=price&dir=asc')
            ->assertOk()
            ->assertJsonPath('data.0.id', $planId);

        $addonId = (int) $this->postJson('/api/v1/admin/business/addons', [
            'name' => 'Broadcast pack',
            'price' => 6000,
            'duration_days' => 30,
            'effect_key' => BusinessAddon::EFFECT_BROADCAST_MONTHLY_LIMIT,
            'effect_value' => 10,
        ])
            ->assertCreated()
            ->assertJsonPath('data.effect_key', BusinessAddon::EFFECT_BROADCAST_MONTHLY_LIMIT)
            ->assertJsonPath('data.effect_value', 10)
            ->json('data.id');

        $this->patchJson('/api/v1/admin/business/addons/'.$addonId, [
            'price' => 6500,
        ])
            ->assertOk()
            ->assertJsonPath('data.price', 6500);

        $this->postJson('/api/v1/admin/business/addons/'.$addonId.'/status', [
            'action' => 'pause',
        ])
            ->assertOk()
            ->assertJsonPath('data.is_active', false);

        $this->assertDatabaseHas('business_plans', ['name' => 'Growth Plus', 'is_active' => false]);
        $this->assertDatabaseHas('business_addons', ['id' => $addonId, 'is_active' => false]);
    }

    public function test_admin_metrics_and_subscription_actions(): void
    {
        $admin = User::factory()->admin()->create();
        $seller = User::factory()->create();
        $vendor = $this->vendor($seller);
        $plan = $this->plan(['price' => 15000]);

        $subscription = $this->subscribe($seller, $vendor, $plan);

        Sanctum::actingAs($admin);

        $this->getJson('/api/v1/admin/business/metrics')
            ->assertOk()
            ->assertJsonPath('data.subscriptions.active', 1)
            ->assertJsonPath('data.subscriptions.auto_renew', 1)
            ->assertJsonPath('data.plans.total', 1)
            ->assertJsonPath('data.revenue.total', 15000)
            ->assertJsonPath('data.revenue.last_30_days', 15000)
            ->assertJsonCount(14, 'data.series')
            ->assertJsonPath('data.plan_mix.0.plan', $plan->name)
            ->assertJsonPath('data.plan_mix.0.subscribers', 1);

        $this->getJson('/api/v1/admin/business/subscriptions?status=active')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $subscription->id)
            ->assertJsonPath('data.0.business_plan_id', $plan->id);

        $originalEndsAt = $subscription->ends_at->copy();

        $this->postJson('/api/v1/admin/business/subscriptions/'.$subscription->id.'/action', [
            'action' => 'extend',
            'days' => 10,
        ])
            ->assertOk()
            ->assertJsonPath('data.auto_renew', true);

        $this->assertTrue($subscription->refresh()->ends_at->gte($originalEndsAt->addDays(9)));

        $this->postJson('/api/v1/admin/business/subscriptions/'.$subscription->id.'/action', [
            'action' => 'auto_renew_off',
        ])->assertOk()->assertJsonPath('data.auto_renew', false);

        $this->postJson('/api/v1/admin/business/subscriptions/'.$subscription->id.'/action', [
            'action' => 'cancel',
        ])->assertOk()->assertJsonPath('data.is_cancelled', true);

        $this->postJson('/api/v1/admin/business/subscriptions/'.$subscription->id.'/action', [
            'action' => 'resume',
        ])->assertOk()->assertJsonPath('data.is_cancelled', false);

        $this->postJson('/api/v1/admin/business/subscriptions/'.$subscription->id.'/action', [
            'action' => 'expire',
        ])->assertOk()->assertJsonPath('data.status', BusinessSubscription::STATUS_EXPIRED);
    }

    public function test_admin_subscription_export_streams_csv(): void
    {
        $admin = User::factory()->admin()->create();
        $seller = User::factory()->create(['name' => 'Daw Hla']);
        $vendor = $this->vendor($seller);

        $this->subscribe($seller, $vendor, $this->plan(['price' => 5000]));

        Sanctum::actingAs($admin);

        $response = $this->get('/api/v1/admin/business/export?status=active')
            ->assertOk()
            ->assertHeader('content-type', 'text/csv; charset=UTF-8');

        $this->assertStringContainsString('ID,Vendor,Owner,Plan', $response->streamedContent());
        $this->assertStringContainsString('Golden Tea House', $response->streamedContent());
    }

    public function test_business_panel_renders_and_manages_plans_addons_and_subscriptions(): void
    {
        $admin = User::factory()->admin()->create();
        $seller = User::factory()->create();
        $vendor = $this->vendor($seller);

        $this->actingAs($admin);

        $this->get(route('admin.business.index'))->assertOk();
        $this->get(route('admin.business.index', ['status' => 'expiring', 'q' => 'golden']))->assertOk();
        $this->get(route('admin.business.plans.index'))->assertOk();
        $this->get(route('admin.business.addons.index'))->assertOk();
        $this->get(route('admin.business.purchases.index'))->assertOk();
        $this->get(route('admin.business.subscribers.index', ['status' => 'expiring', 'q' => 'golden']))->assertOk();
        $this->get(route('admin.business.broadcasts.index'))->assertOk();
        $this->get(route('admin.business.export'))->assertOk();

        $this->post(route('admin.business.plans.store'), [
            'name' => 'Console Plan',
            'price' => 9000,
            'currency' => 'ATT',
            'duration_days' => 30,
            'max_products' => 60,
            'broadcast_monthly_limit' => 2,
            'analytics' => '1',
            'is_active' => '1',
        ])->assertRedirect();

        $plan = BusinessPlan::query()->where('name', 'Console Plan')->firstOrFail();

        $this->assertSame('console-plan', $plan->slug);
        $this->assertTrue($plan->analytics);
        $this->assertFalse($plan->verified_badge);

        $this->put(route('admin.business.plans.update', $plan), [
            'name' => 'Console Plan',
            'price' => 9500,
            'currency' => 'ATT',
            'duration_days' => 30,
            'is_active' => '1',
        ])->assertRedirect();

        $this->assertSame(9500, (int) $plan->refresh()->price);

        $this->post(route('admin.business.plans.toggle', $plan))->assertRedirect();
        $this->assertFalse($plan->refresh()->is_active);

        $this->post(route('admin.business.addons.store'), [
            'name' => 'Console add-on',
            'price' => 3000,
            'currency' => 'ATT',
            'duration_days' => 30,
            'effect_key' => BusinessAddon::EFFECT_VERIFIED_BADGE,
            'effect_value' => 1,
            'is_active' => '1',
        ])->assertRedirect();

        $addon = BusinessAddon::query()->where('name', 'Console add-on')->firstOrFail();

        $this->put(route('admin.business.addons.update', $addon), [
            'name' => 'Console add-on v2',
            'price' => 3500,
            'duration_days' => 30,
            'effect_key' => BusinessAddon::EFFECT_VERIFIED_BADGE,
            'effect_value' => 1,
            'is_active' => '1',
        ])->assertRedirect();

        $this->assertSame(3500, (int) $addon->refresh()->price);

        $this->post(route('admin.business.addons.toggle', $addon))->assertRedirect();
        $this->assertFalse($addon->refresh()->is_active);

        $subscription = $this->subscribe($seller, $vendor, $this->plan(['price' => 5000]));
        $originalEndsAt = $subscription->ends_at->copy();

        $this->post(route('admin.business.subscriptions.status', $subscription), [
            'action' => 'extend',
            'days' => 15,
        ])->assertRedirect();

        $this->assertTrue($subscription->refresh()->ends_at->gte($originalEndsAt->addDays(14)));
    }
}
