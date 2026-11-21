<?php

namespace Tests\Feature;

use App\Modules\MarketPrices\Models\MarketPriceItem;
use App\Modules\MarketPrices\Services\RelatedContentService;
use App\Modules\Shop\Models\Product;
use App\Modules\Trade\Models\TradeOrganization;
use App\Modules\Trade\Models\TradeOrganizationMember;
use App\Modules\Trade\Models\TradeProduct;
use App\Modules\Users\Models\User;
use Database\Seeders\MarketPricesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ItemMasterLinkingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(MarketPricesSeeder::class);
    }

    public function test_admin_product_form_lists_master_items_and_links_the_product(): void
    {
        $admin = User::factory()->admin()->create();
        $banana = MarketPriceItem::query()->where('slug', 'banana')->sole();

        $this->actingAs($admin)
            ->get(route('admin.shop.products.create'))
            ->assertOk()
            ->assertSee('Master item')
            ->assertSee($banana->name);

        $this->actingAs($admin)
            ->post(route('admin.shop.products.store'), [
                'name' => 'Golden Banana Chips 200g',
                'price' => 3000,
                'item_id' => $banana->id,
                'stock_quantity' => 40,
                'is_active' => 1,
            ])
            ->assertRedirect(route('admin.shop.products.index'));

        $this->assertDatabaseHas('products', [
            'name' => 'Golden Banana Chips 200g',
            'item_id' => $banana->id,
        ]);
    }

    public function test_admin_product_rejects_an_unknown_master_item(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->post(route('admin.shop.products.store'), [
                'name' => 'Ghost Link Product',
                'price' => 1000,
                'item_id' => 99999,
            ])
            ->assertSessionHasErrors('item_id');

        $this->assertDatabaseMissing('products', ['name' => 'Ghost Link Product']);
    }

    public function test_related_content_prefers_products_linked_to_the_master_item(): void
    {
        $banana = MarketPriceItem::query()->where('slug', 'banana')->sole();

        $linked = Product::query()->create([
            'item_id' => $banana->id,
            'name' => 'Golden Star Banana Chips',
            'slug' => 'golden-star-banana-chips',
            'price' => 3000,
            'currency' => 'ATT',
            'stock_quantity' => 10,
            'is_active' => true,
        ]);

        Product::query()->create([
            'name' => 'Banana',
            'slug' => 'banana-bunch',
            'price' => 1500,
            'currency' => 'ATT',
            'stock_quantity' => 10,
            'is_active' => true,
        ]);

        $related = app(RelatedContentService::class)->forItem($banana);

        $productIds = array_column($related['products'], 'id');

        $this->assertContains($linked->id, $productIds);
        $this->assertNotContains('banana-bunch', $productIds);
    }

    public function test_trade_product_can_be_linked_to_a_master_item(): void
    {
        $seller = User::factory()->create();
        $organization = $this->organization($seller);
        $rice = MarketPriceItem::query()->where('slug', 'emata-rice')->sole();

        Sanctum::actingAs($seller);

        $response = $this->postJson("/api/v1/trade/organizations/{$organization->id}/products", [
            'title' => 'Emata rice 25kg',
            'category' => 'agriculture',
            'unit' => 'bag',
            'currency' => 'ATT',
            'item_id' => $rice->id,
            'tiers' => [
                ['min_qty' => 10, 'unit_price' => 48000],
            ],
        ]);

        $response->assertCreated()->assertJsonPath('data.item_id', $rice->id);

        $this->assertDatabaseHas('trade_products', [
            'title' => 'Emata rice 25kg',
            'item_id' => $rice->id,
        ]);
    }

    private function organization(User $owner): TradeOrganization
    {
        $organization = TradeOrganization::query()->create([
            'kind' => TradeOrganization::KIND_COMPANY,
            'name' => 'Org '.uniqid(),
            'slug' => 'org-'.uniqid(),
            'country_code' => 'MM',
            'verification_status' => TradeOrganization::VERIFICATION_VERIFIED,
            'verified_at' => now(),
            'verification_expires_at' => now()->addYear(),
            'tier' => TradeOrganization::TIER_VERIFIED,
            'status' => TradeOrganization::STATUS_ACTIVE,
            'created_by' => $owner->id,
        ]);

        $organization->members()->create([
            'user_id' => $owner->id,
            'role' => TradeOrganizationMember::ROLE_OWNER,
            'status' => TradeOrganizationMember::STATUS_ACTIVE,
            'joined_at' => now(),
        ]);

        return $organization;
    }
}
