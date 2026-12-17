<?php

namespace Tests\Feature;

use App\Modules\Integrations\Ai\Contracts\AiClient;
use App\Modules\MarketPrices\Models\MarketPriceCategory;
use App\Modules\MarketPrices\Models\MarketPriceItem;
use App\Modules\MarketPrices\Support\ItemBarcode;
use App\Modules\Users\Models\User;
use Database\Seeders\MarketPricesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The barcode column as an admin meets it, and the scan it makes possible.
 *
 * A code is only worth having in the master if the digit string an admin types and
 * the digit string a camera reads meet on one row. These cases write through the
 * panel and then scan, so the two halves of the feature are proved together rather
 * than each against its own assumption.
 */
class AdminMarketPriceBarcodeTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(MarketPricesSeeder::class);

        $this->admin = User::factory()->admin()->create();
        $this->actingAs($this->admin, 'web');
    }

    public function test_typing_a_upc_a_stores_the_code_the_scanner_looks_for(): void
    {
        $this->post(route('admin.prices.items.store'), $this->itemFields([
            'name' => 'Toothpaste 100 g',
            'name_myanmar' => 'သွားတိုက်ဆေး ၁၀၀ ဂရမ်',
            'slug' => 'paste-a',
            'barcode' => ' 614141000012 ',
        ]))->assertRedirect();

        $this->assertSame('00614141000012', MarketPriceItem::query()->where('slug', 'paste-a')->value('barcode'));
    }

    public function test_a_code_that_is_not_a_barcode_is_refused_with_the_rule_stated(): void
    {
        $this->fromPost(['barcode' => '12345'])->assertSessionHasErrors('barcode');
        $this->fromPost(['barcode' => '614141000013'])->assertSessionHasErrors('barcode');
        $this->fromPost(['barcode' => 'atutu://pay/wallet/AB12CD'])->assertSessionHasErrors('barcode');

        $this->assertSame(0, MarketPriceItem::query()->where('slug', 'paste-a')->count(), 'a refused payload must not half-write an item');

        $this->fromPost(['barcode' => '5901234123457'])->assertSessionHasNoErrors();
        $this->assertSame('05901234123457', MarketPriceItem::query()->where('slug', 'paste-a')->value('barcode'));
    }

    public function test_two_items_cannot_share_one_code_even_printed_differently(): void
    {
        $this->fromPost(['barcode' => '0614141000012'])->assertSessionHasNoErrors();

        $response = $this->post(route('admin.prices.items.store'), $this->itemFields([
            'name' => 'Second paste',
            'slug' => 'paste-b',
            'barcode' => '614141000012',
        ]));

        $response->assertSessionHasErrors('barcode');
        $this->assertStringContainsString(
            'paste-a',
            session('errors')->getBag('default')->first('barcode'),
            'the message has to name the item in the way, or the admin cannot untangle it',
        );
        $this->assertDatabaseMissing('market_price_items', ['slug' => 'paste-b']);
    }

    public function test_editing_keeps_a_code_and_clearing_the_box_removes_it(): void
    {
        $this->fromPost(['barcode' => '5901234123457'])->assertSessionHasNoErrors();
        $item = MarketPriceItem::query()->where('slug', 'paste-a')->firstOrFail();

        $this->patch(route('admin.prices.items.update', $item), $this->itemFields([
            'name' => $item->name,
            'name_myanmar' => $item->name_myanmar,
            'unit' => $item->unit,
            'slug' => $item->slug,
        ]))->assertRedirect();

        $this->assertSame('05901234123457', $item->fresh()->barcode, 'a save that leaves the box alone must not lose the code');

        $this->patch(route('admin.prices.items.update', $item), $this->itemFields([
            'name' => $item->name,
            'name_myanmar' => $item->name_myanmar,
            'unit' => $item->unit,
            'slug' => $item->slug,
            'barcode' => '',
        ]))->assertRedirect();

        $this->assertNull($item->fresh()->barcode);
    }

    public function test_a_code_written_in_the_panel_answers_a_camera_scan(): void
    {
        $this->fakeTextOnlyAi();
        $this->fromPost(['barcode' => '0614141000012'])->assertSessionHasNoErrors();

        Sanctum::actingAs(User::factory()->create());

        // The member's camera hands over the digits as printed, with whatever
        // spacing the decoder chose; the row the admin created is what comes back.
        $response = $this->postJson('/api/prices/scan', ['barcode' => '614 1410 00012'])->assertOk();

        $response->assertJsonPath('engine', 'barcode')
            ->assertJsonPath('vision_ready', false)
            ->assertJsonPath('results.0.slug', 'paste-a')
            ->assertJsonPath('results.0.matched_by', 'barcode')
            ->assertJsonPath('reason', null);
        $this->assertSame(1.0, (float) $response->json('results.0.confidence'));
        $this->assertNull($response->json('results.0.price'), 'a brand-new catalogue row has no quotes yet, and the scan must not invent one');
        $this->assertSame(ItemBarcode::normalize('0614141000012'), $response->json('terms.0'));
    }

    /**
     * A provider that cannot read photos: a barcode answer must not depend on one.
     */
    private function fakeTextOnlyAi(): void
    {
        $this->app->bind(AiClient::class, fn () => new class implements AiClient
        {
            public function generate(string $prompt): string
            {
                return 'ok';
            }

            public function generateJson(string $prompt): array
            {
                return [];
            }

            public function driverName(): string
            {
                return 'fake-text';
            }
        });
    }

    public function test_the_item_form_asks_for_the_code_in_digits_a_human_reads(): void
    {
        $page = $this->get(route('admin.prices.items'))->assertOk();

        $page->assertSee('Barcode');
        $page->assertSee('name="barcode"', false);
        $page->assertSee('8, 12, 13 or 14 digits');
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function itemFields(array $extra = []): array
    {
        return array_merge([
            'category_id' => MarketPriceCategory::query()->where('slug', 'household')->value('id'),
            'name' => 'Paste',
            'name_myanmar' => 'သွားတိုက်ဆေး',
            'unit' => 'tube',
            'is_active' => 1,
            'position' => 0,
        ], $extra);
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function fromPost(array $extra): TestResponse
    {
        return $this->post(route('admin.prices.items.store'), array_merge(
            $this->itemFields(['slug' => 'paste-a']),
            $extra,
        ));
    }
}
