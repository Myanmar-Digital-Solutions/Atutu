<?php

namespace Tests\Feature;

use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The shelf beside the books.
 *
 * The API promises one thing about a quantity: it is never typed as a current
 * number. It is the sum of the movements a document caused, plus the one
 * correction a merchant makes after standing in front of the stock — which is
 * why every read here is checked against the papers that wrote it, and why the
 * ledger is checked unchanged beside them.
 */
class SuiteBooksStockTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_item_begins_its_stock_life_where_the_merchant_counted_it(): void
    {
        [, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        $item = $this->item([
            'name' => 'Teak dining table',
            'kind' => 'both',
            'unit' => 'piece',
            'sales_price' => 15000,
            'purchase_price' => 9000,
            'track_stock' => true,
            'reorder_point' => 10,
            'opening_quantity' => 40,
        ]);

        $shelf = $this->getJson($this->books('stock'))->assertOk()->json('data');

        // A shelf row is the catalogue entry read beside the count, so the desk
        // can name, price and open the item without asking the catalogue again.
        $this->assertSame($item, $shelf[0]['id']);
        $this->assertSame('Teak dining table', $shelf[0]['name']);
        $this->assertSame(9000, $shelf[0]['purchase_price']);
        $this->assertSame(40.0, (float) $shelf[0]['quantity_on_hand']);
        $this->assertSame(10.0, (float) $shelf[0]['reorder_point']);
        $this->assertSame('ok', $shelf[0]['stock_state']);

        // Opening stock is the first movement, not a field someone can overwrite.
        $moves = $this->getJson($this->books("items/{$item}/stock-moves"))->assertOk()->json('data');

        $this->assertCount(1, $moves);
        $this->assertSame('opening', $moves[0]['source']);
        $this->assertSame('Opening stock', $moves[0]['source_label']);
        $this->assertSame('in', $moves[0]['direction']);
        $this->assertSame(40.0, (float) $this->getJson($this->books("items/{$item}"))->assertOk()->json('data.item.quantity_on_hand'));
    }

    public function test_a_sale_takes_the_goods_off_and_the_reorder_line_says_so(): void
    {
        [, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        $item = $this->item([
            'name' => 'Teak dining table',
            'kind' => 'sales',
            'unit' => 'piece',
            'sales_price' => 15000,
            'purchase_price' => 900,
            'track_stock' => true,
            'reorder_point' => 10,
            'opening_quantity' => 40,
        ]);

        $this->postJson($this->books('documents'), [
            'kind' => 'invoice',
            'party_id' => $this->customer('Golden Valley'),
            'items' => [['accounting_item_id' => $item, 'quantity' => 35]],
            'issue' => true,
        ])->assertCreated();

        // Five of a thing whose shelf signal is ten is a shop that has to buy again.
        $shelf = $this->getJson($this->books('stock'))->assertOk()->json('data.0');

        $this->assertSame(5.0, (float) $shelf['quantity_on_hand']);
        $this->assertSame('low', $shelf['stock_state']);
        $this->assertSame(4500, $shelf['stock_value']);

        // The same figure, filtered — and the totals speak for what is shown.
        $this->assertSame([$item], collect($this->getJson($this->books('stock?state=low'))->assertOk()->json('data'))
            ->pluck('id')->all());

        $listed = $this->getJson($this->books('stock'))->assertOk();

        $this->assertSame(4500, $listed->json('meta.totals.stock_value'));
        $this->assertSame(1, $listed->json('meta.totals.low_stock'));

        // A service has no quantity on hand, so it is never on a shelf — and no
        // read invents a figure for it.
        $shoot = $this->item(['name' => 'Wedding shoot', 'kind' => 'sales', 'sales_price' => 150000]);

        $this->assertSame(1, $this->getJson($this->books('stock'))->assertOk()->json('meta.totals.tracked_items'));
        $this->assertSame(1, $this->getJson($this->books('items?stock=tracked'))->assertOk()->json('meta.total'));
        $this->assertNull($this->getJson($this->books("items/{$shoot}"))->assertOk()->json('data.item.quantity_on_hand'));
    }

    public function test_goods_that_arrive_against_a_purchase_order_land_on_the_shelf(): void
    {
        [, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        $item = $this->item([
            'name' => 'Teak plank',
            'kind' => 'both',
            'unit' => 'piece',
            'sales_price' => 4000,
            'purchase_price' => 2000,
            'track_stock' => true,
            'reorder_point' => 4,
        ]);

        $order = $this->postJson($this->books('orders'), [
            'party_id' => $this->vendor('Bagan Timber'),
            'items' => [['accounting_item_id' => $item, 'quantity' => 5]],
        ])->assertCreated()->json('data.order');

        $this->postJson($this->books('orders/'.$order['id'].'/place'))->assertOk();
        $this->postJson($this->books('orders/'.$order['id'].'/receive'), [
            'lines' => [['line_id' => $order['items'][0]['id'], 'quantity' => 3]],
        ])->assertOk();

        // The delivery is the stock event: three planks are on the shelf whether
        // or not the vendor has billed for them yet.
        $shelf = $this->getJson($this->books('stock'))->assertOk()->json('data.0');

        $this->assertSame(3.0, (float) $shelf['quantity_on_hand']);
        $this->assertSame('low', $shelf['stock_state']);

        $moved = $this->getJson($this->books("items/{$item}/stock-moves"))->assertOk()->json('data.0');

        $this->assertSame('receipt', $moved['source']);
        $this->assertSame(3.0, (float) $moved['quantity']);
        $this->assertStringContainsString($order['number'], (string) $moved['reason']);

        // The bill for the same goods is paperwork, not a second delivery.
        $this->postJson($this->books('orders/'.$order['id'].'/bill'), [])->assertCreated();

        $this->assertSame(3.0, (float) $this->getJson($this->books('stock'))->assertOk()->json('data.0.quantity_on_hand'));
    }

    public function test_a_voided_invoice_answers_itself_with_the_opposite_movement(): void
    {
        [, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        $item = $this->item([
            'name' => 'Rattan chair',
            'kind' => 'sales',
            'unit' => 'piece',
            'sales_price' => 2500,
            'purchase_price' => 1200,
            'track_stock' => true,
            'opening_quantity' => 30,
        ]);

        $invoice = $this->postJson($this->books('documents'), [
            'kind' => 'invoice',
            'party_id' => $this->customer('Golden Valley'),
            'items' => [['accounting_item_id' => $item, 'quantity' => 12]],
            'issue' => true,
        ])->assertCreated()->json('data.document');

        $this->postJson($this->books("documents/{$invoice['id']}/void"))->assertOk();

        // Nothing is deleted: the shelf is back where it was because the rows
        // beside it now cancel out, and the newest row names the paper it undoes.
        $read = $this->getJson($this->books("items/{$item}/stock-moves"))->assertOk();
        $moves = $read->json('data');

        $this->assertCount(3, $moves);
        $this->assertSame('sale', $moves[0]['source']);
        $this->assertSame(12.0, (float) $moves[0]['quantity']);
        $this->assertSame('in', $moves[0]['direction']);
        $this->assertStringContainsString('Voided', (string) $moves[0]['reason']);
        $this->assertSame($invoice['number'], $moves[0]['document_number']);
        $this->assertSame(30.0, (float) $read->json('meta.quantity_on_hand'));
        $this->assertTrue($this->getJson($this->books('reports/trial-balance'))->assertOk()->json('data.balanced'));
    }

    public function test_a_counted_correction_has_to_say_what_it_found(): void
    {
        [, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        $tracked = $this->item([
            'name' => 'Storage box',
            'kind' => 'both',
            'unit' => 'piece',
            'purchase_price' => 900,
            'track_stock' => true,
            'opening_quantity' => 25,
        ]);
        $loose = $this->item(['name' => 'Consulting hour', 'kind' => 'sales', 'sales_price' => 40000]);

        $this->assertFieldError($this->postJson($this->books("items/{$tracked}/stock-adjustment"), [
            'quantity' => -2,
        ]), 'reason');
        $this->assertFieldError($this->postJson($this->books("items/{$tracked}/stock-adjustment"), [
            'reason' => 'Two boxes were crushed',
        ]), 'quantity');

        // Turning a shelf count on an untracked line would invent a quantity no
        // document can account for, so it is refused rather than dropped.
        $this->assertFieldError($this->postJson($this->books("items/{$loose}/stock-adjustment"), [
            'quantity' => -2,
            'reason' => 'Nothing to count here',
        ]), 'item');

        $moved = $this->postJson($this->books("items/{$tracked}/stock-adjustment"), [
            'quantity' => -2,
            'reason' => 'Two boxes were crushed in the yard',
            'on' => now()->subDay()->toDateString(),
        ])->assertCreated()->json('data');

        $this->assertSame('adjust', $moved['move']['source']);
        $this->assertSame(-2.0, (float) $moved['move']['quantity']);
        $this->assertSame('out', $moved['move']['direction']);
        $this->assertSame(now()->subDay()->toDateString(), $moved['move']['on']);
        $this->assertSame(23.0, (float) $moved['quantity_on_hand']);

        // Counted yesterday, so it sits behind today's opening row rather than
        // jumping to the top of the story.
        $moves = $this->getJson($this->books("items/{$tracked}/stock-moves"))->assertOk()->json('data');

        $this->assertSame('opening', $moves[0]['source']);
        $this->assertSame(-2.0, (float) collect($moves)->firstWhere('source', 'adjust')['quantity']);
    }

    public function test_the_shelf_is_worth_reading_but_never_posts_a_journal(): void
    {
        [, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        $item = $this->item([
            'name' => 'Teak dining table',
            'kind' => 'both',
            'unit' => 'piece',
            'sales_price' => 15000,
            'purchase_price' => 9000,
            'track_stock' => true,
            'opening_quantity' => 40,
        ]);

        $this->postJson($this->books('documents'), [
            'kind' => 'invoice',
            'party_id' => $this->customer('Golden Valley'),
            'items' => [['accounting_item_id' => $item, 'quantity' => 2]],
            'issue' => true,
        ])->assertCreated();

        $this->postJson($this->books("items/{$item}/stock-adjustment"), [
            'quantity' => 6,
            'reason' => 'Six found behind the shelf',
        ])->assertCreated();

        $this->assertSame(44.0, (float) $this->getJson($this->books('stock'))->assertOk()->json('data.0.quantity_on_hand'));

        // A shelf is quantities: the money the accounts already recorded is the
        // only money there is, so nothing here can unbalance the books.
        $this->assertTrue($this->getJson($this->books('reports/trial-balance'))->assertOk()->json('data.balanced'));
    }

    public function test_another_workspaces_shelf_cannot_be_read_or_counted_from_here(): void
    {
        [, $owner] = $this->workspace();
        [, $other] = $this->workspace();

        Sanctum::actingAs($other);

        $theirs = $this->item([
            'name' => 'Their teak plank',
            'kind' => 'both',
            'track_stock' => true,
            'opening_quantity' => 5,
        ]);

        $this->assertNotNull($this->getJson($this->books("items/{$theirs}/stock-moves"))->assertOk()->json('data'));

        Sanctum::actingAs($owner);

        // Not theirs to see, and not theirs to count: the answer is that there is
        // no such item here at all.
        $this->getJson($this->books("items/{$theirs}/stock-moves"))->assertNotFound();
        $this->getJson($this->books('stock'))->assertOk()->assertJsonCount(0, 'data');

        $this->postJson($this->books("items/{$theirs}/stock-adjustment"), [
            'quantity' => 4,
            'reason' => 'A count taken in the wrong shop',
        ])->assertNotFound();
    }

    /**
     * The shelf half of the slice, checked as wiring rather than as pixels: the
     * part the desk offers has to be a part the desk builds, the screen a count
     * opens has to be a screen something constructs, and every address the shelf
     * calls has to be one the api answers. A table that renders nothing is the
     * failure no passing server test would catch.
     */
    public function test_the_desk_offers_the_shelf_and_it_reaches_the_api(): void
    {
        $client = (string) file_get_contents(public_path('web/app.js'));

        preg_match('/const MINI_SKELETON_VIEWS = new Set\(\[(.*?)\]\);/s', $client, $skeletons);
        $this->assertNotEmpty($skeletons[1] ?? '', 'The shell no longer keeps the views that load with a skeleton.');

        preg_match_all("/case '(suite-[a-z-]+)':/", $client, $built);
        preg_match_all("/name: '(suite-[a-z-]+)'/", $client, $offered);

        foreach (array_unique($offered[1]) as $name) {
            $this->assertContains($name, $built[1], "The desk opens {$name}, but nothing builds it.");
        }

        $this->assertMatchesRegularExpression("/'suite-stock-adjust'/", $skeletons[1], 'Counting the shelf loads with no skeleton.');

        $answering = collect(Route::getRoutes()->getRoutes())
            ->flatMap(static function ($route): array {
                $uri = ltrim($route->uri(), '/');

                return collect($route->methods())
                    ->reject(static fn (string $method): bool => $method === 'HEAD')
                    ->map(static fn (string $method): string => "{$method} {$uri}")
                    ->all();
            })
            ->all();

        foreach ([
            'GET api/v1/suite/accounting/stock',
            'GET api/v1/suite/accounting/items/{item}/stock-moves',
            'POST api/v1/suite/accounting/items/{item}/stock-adjustment',
        ] as $endpoint) {
            $this->assertContains($endpoint, $answering, "The desk calls {$endpoint}, but the api does not answer it.");
        }

        // Said in the desk's own words, so a renamed part or path is caught here
        // rather than as an empty table in front of someone.
        foreach ([
            "value: 'stock', label: 'Stock', icon: 'inventory'",
            "{ part: 'stock', label: 'Stock on Hand' }",
            "if (st.tab === 'stock') return loadStock();",
            '/suite/accounting/stock',
            "'Count the shelf'",
            "'suite-stock-adjust'",
            'if (item.track_stock) {',
            "/suite/accounting/items/\${itemId}/stock-adjustment`, { method: 'POST', body }",
        ] as $needle) {
            $this->assertStringContainsString($needle, $client, "The Books desk no longer contains: {$needle}");
        }
    }

    private function item(array $attributes): int
    {
        return (int) $this->postJson($this->books('items'), $attributes)
            ->assertCreated()
            ->json('data.item.id');
    }

    private function customer(string $name): int
    {
        return (int) $this->postJson($this->books('parties'), [
            'kind' => 'customer',
            'name' => $name,
        ])->assertCreated()->json('data.party.id');
    }

    private function vendor(string $name): int
    {
        return (int) $this->postJson($this->books('parties'), [
            'kind' => 'vendor',
            'name' => $name,
        ])->assertCreated()->json('data.party.id');
    }

    private function assertFieldError(TestResponse $response, string $field): void
    {
        $response->assertUnprocessable();

        $details = (array) $response->json('error.details');
        $fields = isset($details['fields']) && is_array($details['fields']) ? $details['fields'] : $details;

        $this->assertArrayHasKey($field, $fields);
    }

    private function books(string $path = ''): string
    {
        return '/api/v1/suite/accounting'.($path === '' ? '' : '/'.$path);
    }

    /**
     * @return array{0: SuiteWorkspace, 1: User}
     */
    private function workspace(): array
    {
        $owner = User::factory()->create([
            'phone' => '0979000'.random_int(10000, 99999),
            'username' => 'stock-'.uniqid(),
        ]);

        $workspace = SuiteWorkspace::query()->create([
            'name' => 'First Co',
            'slug' => 'first-co-'.uniqid(),
            'category' => 'retail',
            'owner_id' => $owner->id,
            'currency' => 'ATT',
        ]);

        SuiteMember::query()->create([
            'workspace_id' => $workspace->id,
            'user_id' => $owner->id,
            'role' => SuiteMember::ROLE_OWNER,
            'status' => SuiteMember::STATUS_ACTIVE,
        ]);

        return [$workspace->fresh(), $owner];
    }
}
