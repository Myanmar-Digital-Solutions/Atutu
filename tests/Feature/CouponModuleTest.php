<?php

namespace Tests\Feature;

use App\Modules\Shop\Models\Coupon;
use App\Modules\Shop\Models\Product;
use App\Modules\Shop\Models\Vendor;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CouponModuleTest extends TestCase
{
    use RefreshDatabase;

    private function product(array $attributes = []): Product
    {
        return Product::query()->create(array_merge([
            'name' => 'Classic Tote',
            'slug' => 'classic-tote-'.uniqid(),
            'sku' => 'SKU-'.uniqid(),
            'price' => 2000,
            'currency' => 'ATT',
            'stock_quantity' => 20,
            'is_active' => true,
        ], $attributes));
    }

    private function coupon(array $attributes = []): Coupon
    {
        return Coupon::query()->create(array_merge([
            'code' => 'SAVE20',
            'name' => 'Save 20%',
            'type' => Coupon::TYPE_PERCENT,
            'value' => 20,
            'min_subtotal' => 3000,
            'max_discount' => 1000,
            'per_user_limit' => 1,
            'applies_to' => Coupon::APPLIES_ALL,
            'issuer' => Coupon::ISSUER_PLATFORM,
            'is_active' => true,
        ], $attributes));
    }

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

    /**
     * @param  array<int, array<string, mixed>>  $data
     * @return array<string, mixed>|null
     */
    private function find(array $data, string $code): ?array
    {
        foreach ($data as $row) {
            if (($row['code'] ?? null) === $code) {
                return $row;
            }
        }

        return null;
    }

    public function test_coupon_wallet_groups_lifecycle_and_cart_eligibility(): void
    {
        $user = User::factory()->create();
        $product = $this->product();
        $other = $this->product(['name' => 'Leather Belt']);

        $this->coupon();
        $this->coupon([
            'code' => 'BELT10',
            'applies_to' => Coupon::APPLIES_PRODUCT,
            'product_id' => $other->id,
            'min_subtotal' => 0,
        ]);
        $this->coupon(['code' => 'MEMBER10', 'members_only' => true, 'min_subtotal' => 0]);
        $this->coupon(['code' => 'OLD10', 'ends_at' => now()->subDay()]);
        $this->coupon(['code' => 'SOON10', 'starts_at' => now()->addDay()]);
        $this->coupon(['code' => 'OFF10', 'is_active' => false]);

        Sanctum::actingAs($user);

        $this->postJson('/api/shop/cart', ['product_id' => $product->id, 'quantity' => 2])->assertOk();

        $response = $this->getJson('/api/shop/coupons?status=all&with_cart=1')
            ->assertOk()
            ->assertJsonPath('meta.cart_checked', true)
            ->json();

        $save = $this->find($response['data'], 'SAVE20');
        $this->assertTrue($save['can_redeem']);
        $this->assertSame('available', $save['user_status']);
        $this->assertTrue($save['cart_eligible']);

        $belt = $this->find($response['data'], 'BELT10');
        $this->assertTrue($belt['can_redeem']);
        $this->assertFalse($belt['cart_eligible']);
        $this->assertSame('not_applicable', $belt['cart_reason']);

        $members = $this->find($response['data'], 'MEMBER10');
        $this->assertFalse($members['can_redeem']);
        $this->assertSame('members_only', $members['unavailable_reason']);

        $expired = $this->find($response['data'], 'OLD10');
        $this->assertSame('expired', $expired['user_status']);
        $this->assertSame('expired', $expired['unavailable_reason']);

        $upcoming = $this->find($response['data'], 'SOON10');
        $this->assertSame('upcoming', $upcoming['user_status']);
        $this->assertSame('not_started', $upcoming['unavailable_reason']);

        $paused = $this->find($response['data'], 'OFF10');
        $this->assertSame('paused', $paused['user_status']);
        $this->assertSame('inactive', $paused['unavailable_reason']);

        $onlyAvailable = $this->getJson('/api/shop/coupons')->assertOk()->json('data');
        $this->assertCount(2, $onlyAvailable);
        $this->assertSame(['BELT10', 'SAVE20'], collect($onlyAvailable)->pluck('code')->sort()->values()->all());
    }

    public function test_validate_endpoint_returns_reason_codes_and_cart_discount(): void
    {
        $user = User::factory()->create();
        $product = $this->product();

        $this->coupon();
        $this->coupon(['code' => 'MEMBER10', 'members_only' => true, 'min_subtotal' => 0]);
        $this->coupon(['code' => 'GONE10', 'usage_limit' => 1, 'used_count' => 1, 'min_subtotal' => 0]);

        Sanctum::actingAs($user);

        $this->postJson('/api/shop/coupons/validate', ['coupon_code' => 'NOPE'])
            ->assertOk()
            ->assertJsonPath('data.valid', false)
            ->assertJsonPath('data.reason', 'invalid_code');

        $this->postJson('/api/shop/coupons/validate', ['coupon_code' => 'MEMBER10'])
            ->assertOk()
            ->assertJsonPath('data.valid', false)
            ->assertJsonPath('data.reason', 'members_only');

        $this->postJson('/api/shop/coupons/validate', ['coupon_code' => 'GONE10'])
            ->assertOk()
            ->assertJsonPath('data.valid', false)
            ->assertJsonPath('data.reason', 'usage_limit');

        $this->postJson('/api/shop/cart', ['product_id' => $product->id, 'quantity' => 1])->assertOk();

        $this->postJson('/api/shop/coupons/validate', ['coupon_code' => 'SAVE20'])
            ->assertOk()
            ->assertJsonPath('data.valid', false)
            ->assertJsonPath('data.reason', 'min_spend');

        $this->postJson('/api/shop/cart', ['product_id' => $product->id, 'quantity' => 1])->assertOk();

        $this->postJson('/api/shop/coupons/validate', ['coupon_code' => 'SAVE20'])
            ->assertOk()
            ->assertJsonPath('data.valid', true)
            ->assertJsonPath('data.cart_checked', true)
            ->assertJsonPath('data.discount', 800)
            ->assertJsonPath('data.coupon.code', 'SAVE20');
    }

    public function test_best_coupon_endpoint_picks_the_largest_discount(): void
    {
        $user = User::factory()->create();
        $product = $this->product();

        $this->coupon(['code' => 'SAVE10', 'value' => 10, 'max_discount' => 500, 'min_subtotal' => 0]);
        $this->coupon(['code' => 'SAVE20', 'value' => 20, 'max_discount' => 900, 'min_subtotal' => 0]);

        Sanctum::actingAs($user);
        $this->postJson('/api/shop/cart', ['product_id' => $product->id, 'quantity' => 3])->assertOk();

        $this->getJson('/api/shop/coupons/best')
            ->assertOk()
            ->assertJsonPath('data.coupon.code', 'SAVE20')
            ->assertJsonPath('data.discount', 900);
    }

    public function test_vendor_coupons_are_scoped_to_the_owner(): void
    {
        $owner = User::factory()->create();
        $stranger = User::factory()->create();
        $this->vendor($owner);
        $other = $this->vendor($stranger);

        Sanctum::actingAs($owner);

        $id = $this->postJson('/api/vendor/coupons', [
            'code' => 'tea15',
            'name' => 'Tea time 15%',
            'type' => Coupon::TYPE_PERCENT,
            'value' => 15,
            'per_user_limit' => 2,
            'min_subtotal' => 5000,
        ])->assertCreated()
            ->assertJsonPath('data.issuer', Coupon::ISSUER_VENDOR)
            ->assertJsonPath('data.applies_to', Coupon::APPLIES_VENDOR)
            ->assertJsonPath('data.code', 'TEA15')
            ->json('data.id');

        $coupon = Coupon::query()->findOrFail($id);
        $this->assertSame($owner->vendor->id, $coupon->vendor_id);
        $this->assertSame($owner->id, $coupon->created_by);

        $this->getJson('/api/vendor/coupons')->assertOk()->assertJsonPath('data.0.code', 'TEA15');

        Sanctum::actingAs($stranger);
        $this->putJson('/api/vendor/coupons/'.$id, [
            'code' => 'TEA15',
            'name' => 'Hijacked',
            'type' => Coupon::TYPE_PERCENT,
            'value' => 50,
            'per_user_limit' => 1,
        ])->assertNotFound();

        $coupon->forceFill(['used_count' => 5])->save();

        Sanctum::actingAs($owner);
        $this->putJson('/api/vendor/coupons/'.$id, [
            'code' => 'TEA15',
            'name' => 'Tea time 15%',
            'type' => Coupon::TYPE_PERCENT,
            'value' => 15,
            'per_user_limit' => 2,
            'usage_limit' => 2,
        ])->assertUnprocessable()->assertJsonValidationErrors('usage_limit');

        $this->deleteJson('/api/vendor/coupons/'.$id)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('coupon');

        $this->assertDatabaseHas('coupons', ['id' => $id]);

        $this->assertSame($other->id, $stranger->vendor->id);
    }

    public function test_admin_can_duplicate_and_bulk_toggle_coupons(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        $source = $this->coupon();
        $second = $this->coupon(['code' => 'SAVE30', 'value' => 30]);

        $this->get(route('admin.coupons.index'))
            ->assertOk()
            ->assertSee('All issuers')
            ->assertSee('With selected');

        $this->get(route('admin.coupons.show', $source))
            ->assertOk()
            ->assertSee('Platform issued');

        $this->get(route('admin.coupons.edit', $source))
            ->assertOk()
            ->assertSee('name="issuer"', false);

        $this->post(route('admin.coupons.duplicate', $source))
            ->assertRedirect();

        $copy = Coupon::query()->where('code', 'SAVE20-COPY')->sole();
        $this->assertFalse($copy->is_active);
        $this->assertSame(0, $copy->used_count);
        $this->assertSame($admin->id, $copy->created_by);
        $this->assertSame($source->value, $copy->value);

        $this->post(route('admin.coupons.bulk'), [
            'ids' => [$source->id, $second->id],
            'action' => 'pause',
        ])->assertRedirect();

        $this->assertFalse($source->refresh()->is_active);
        $this->assertFalse($second->refresh()->is_active);

        $this->post(route('admin.coupons.bulk'), [
            'ids' => [$source->id],
            'action' => 'activate',
        ])->assertRedirect();

        $this->assertTrue($source->refresh()->is_active);
    }

    public function test_admin_pauses_a_used_coupon_instead_of_deleting_it(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        $coupon = $this->coupon(['used_count' => 3, 'usage_limit' => 10]);

        $this->delete(route('admin.coupons.destroy', $coupon))
            ->assertRedirect()
            ->assertSessionHas('status');

        $this->assertDatabaseHas('coupons', [
            'id' => $coupon->id,
            'is_active' => false,
        ]);
    }
}
