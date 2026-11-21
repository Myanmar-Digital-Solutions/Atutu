<?php

namespace Tests\Feature;

use App\Modules\Memberships\Models\LoyaltyAccount;
use App\Modules\Memberships\Models\MembershipPlan;
use App\Modules\Memberships\Models\MembershipSubscription;
use App\Modules\Shop\Models\Coupon;
use App\Modules\Shop\Models\Discount;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminCommerceTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_browse_and_manage_promotions_memberships_and_loyalty(): void
    {
        $admin = User::factory()->admin()->create(['name' => 'Admin']);
        $customer = User::factory()->create(['name' => 'Khin Mya']);

        $this->actingAs($admin);

        $this->get(route('admin.coupons.index'))
            ->assertOk()
            ->assertSee('Coupons');

        $this->get(route('admin.coupons.create'))->assertOk();

        $this->post(route('admin.coupons.store'), [
            'code' => 'save10',
            'name' => 'Save 10',
            'description' => 'Ten percent off',
            'type' => Coupon::TYPE_PERCENT,
            'value' => 10,
            'min_subtotal' => 5000,
            'per_user_limit' => 1,
            'applies_to' => Coupon::APPLIES_ALL,
            'is_active' => 1,
        ])->assertRedirect(route('admin.coupons.index'));

        $coupon = Coupon::query()->where('code', 'SAVE10')->sole();

        $this->get(route('admin.coupons.edit', $coupon))
            ->assertOk()
            ->assertSee('SAVE10');

        $this->put(route('admin.coupons.update', $coupon), [
            'code' => 'SAVE10',
            'name' => 'Save 15',
            'type' => Coupon::TYPE_PERCENT,
            'value' => 15,
            'per_user_limit' => 2,
            'applies_to' => Coupon::APPLIES_ALL,
            'is_active' => 1,
        ])->assertRedirect(route('admin.coupons.index'));

        $this->assertSame(15, $coupon->refresh()->value);

        $this->get(route('admin.discounts.index'))->assertOk()->assertSee('Discounts');
        $this->get(route('admin.discounts.create'))->assertOk();

        $this->post(route('admin.discounts.store'), [
            'name' => 'Weekend sale',
            'type' => Discount::TYPE_PERCENT,
            'value' => 5,
            'min_subtotal' => 1000,
            'applies_to' => Discount::APPLIES_ALL,
            'priority' => 10,
            'is_active' => 1,
        ])->assertRedirect(route('admin.discounts.index'));

        $this->assertDatabaseHas('discounts', ['name' => 'Weekend sale', 'value' => 5]);

        $this->get(route('admin.memberships.index'))->assertOk()->assertSee('Membership');
        $this->get(route('admin.memberships.create'))->assertOk();

        $this->post(route('admin.memberships.store'), [
            'name' => 'Atutu Pro',
            'price' => 12000,
            'currency' => 'att',
            'duration_days' => 30,
            'discount_percent' => 10,
            'free_shipping' => 1,
            'points_multiplier' => 2,
            'perks' => "10% off every order\nFree delivery",
            'position' => 1,
            'is_active' => 1,
        ])->assertRedirect(route('admin.memberships.index'));

        $plan = MembershipPlan::query()->where('slug', 'atutu-pro')->sole();

        $this->assertSame(['10% off every order', 'Free delivery'], $plan->perks);
        $this->assertTrue($plan->free_shipping);

        $subscription = MembershipSubscription::query()->create([
            'user_id' => $customer->id,
            'membership_plan_id' => $plan->id,
            'status' => MembershipSubscription::STATUS_ACTIVE,
            'price_paid' => $plan->price,
            'currency' => $plan->currency,
            'starts_at' => now(),
            'ends_at' => now()->addDays(30),
        ]);

        $this->get(route('admin.memberships.subscribers'))
            ->assertOk()
            ->assertSee('Khin Mya')
            ->assertSee('Atutu Pro');

        $this->get(route('admin.memberships.plans'))
            ->assertOk()
            ->assertSee('Atutu Pro');

        $this->get(route('admin.memberships.renewals', ['window' => '30']))
            ->assertOk()
            ->assertSee('Khin Mya')
            ->assertSee('Atutu Pro');

        $this->get(route('admin.memberships.revenue'))
            ->assertOk()
            ->assertSee('Atutu Pro');

        $this->get(route('admin.memberships.reports'))
            ->assertOk()
            ->assertSee('Atutu Pro');

        $this->post(route('admin.memberships.subscriptions.cancel', $subscription))
            ->assertRedirect();

        $this->assertNotNull($subscription->refresh()->cancelled_at);

        $this->delete(route('admin.memberships.destroy', $plan))
            ->assertRedirect()
            ->assertSessionHasErrors('plan');

        $this->assertDatabaseHas('membership_plans', ['id' => $plan->id]);

        $this->get(route('admin.loyalty.index'))->assertOk();

        $this->post(route('admin.loyalty.adjust', $customer), [
            'points' => 250,
            'note' => 'Welcome bonus',
        ])->assertRedirect();

        $this->assertSame(
            250,
            (int) LoyaltyAccount::query()->where('user_id', $customer->id)->value('points_balance'),
        );

        $this->delete(route('admin.coupons.destroy', $coupon))->assertRedirect();
        $this->assertDatabaseMissing('coupons', ['id' => $coupon->id]);
    }
}
