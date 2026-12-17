<?php

namespace Tests\Feature;

use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SuiteBooksPriceListsTest extends TestCase
{
    use RefreshDatabase;

    public function test_customer_price_lists_prioritize_specific_lists_and_keep_quantity_tiers(): void
    {
        [, $owner] = $this->workspace('first');
        Sanctum::actingAs($owner);

        $customer = $this->customer('Golden Valley');
        $item = $this->item('Teak table', 15000);

        $default = $this->postJson($this->books('price-lists'), [
            'name' => 'Retail',
            'items' => [
                ['item_id' => $item, 'unit_amount' => 14000, 'min_quantity' => 1],
                ['item_id' => $item, 'unit_amount' => 12500, 'min_quantity' => 10],
            ],
        ])->assertCreated()->json('data.price_list');

        $specific = $this->postJson($this->books('price-lists'), [
            'name' => 'Golden Valley rates',
            'party_id' => $customer,
            'items' => [['item_id' => $item, 'unit_amount' => 12000, 'min_quantity' => 1]],
        ])->assertCreated()->json('data.price_list');

        $options = $this->getJson($this->books('price-lists/options?party_id='.$customer))
            ->assertOk()
            ->json('data');

        $this->assertSame($specific['id'], $options[0]['id']);
        $this->assertSame($default['id'], $options[1]['id']);

        $invoice = $this->postJson($this->books('documents'), [
            'kind' => 'invoice',
            'party_id' => $customer,
            'price_list_id' => $default['id'],
            'items' => [['accounting_item_id' => $item, 'quantity' => 10]],
        ])->assertCreated()->json('data.document');

        $this->assertSame($default['id'], $invoice['price_list_id']);
        $this->assertSame(12500, $invoice['items'][0]['unit_price']);
    }

    public function test_price_lists_are_archived_and_cannot_cross_workspace_boundaries(): void
    {
        [, $owner] = $this->workspace('first');
        Sanctum::actingAs($owner);

        $item = $this->item('Service hour', 5000);
        $list = $this->postJson($this->books('price-lists'), [
            'name' => 'Archived rates',
            'items' => [['item_id' => $item, 'unit_amount' => 4500]],
        ])->assertCreated()->json('data.price_list');

        $this->deleteJson($this->books('price-lists/'.$list['id']))
            ->assertOk()
            ->assertJsonPath('data.price_list.status', 'archived');
        $this->assertSame([], $this->getJson($this->books('price-lists/options'))->assertOk()->json('data'));

        [, $other] = $this->workspace('second');
        Sanctum::actingAs($other);
        $this->getJson($this->books('price-lists/'.$list['id']))->assertNotFound();
    }

    private function item(string $name, int $salesPrice): int
    {
        return (int) $this->postJson($this->books('items'), [
            'name' => $name,
            'kind' => 'sales',
            'sales_price' => $salesPrice,
        ])->assertCreated()->json('data.item.id');
    }

    private function customer(string $name): int
    {
        return (int) $this->postJson($this->books('parties'), [
            'kind' => 'customer',
            'name' => $name,
        ])->assertCreated()->json('data.party.id');
    }

    private function books(string $path = ''): string
    {
        return '/api/v1/suite/accounting'.($path === '' ? '' : '/'.$path);
    }

    /**
     * @return array{0: SuiteWorkspace, 1: User}
     */
    private function workspace(string $prefix): array
    {
        $owner = User::factory()->create([
            'phone' => '0979000'.random_int(10000, 99999),
            'username' => $prefix.'-'.uniqid(),
        ]);
        $workspace = SuiteWorkspace::query()->create([
            'name' => ucfirst($prefix).' Co',
            'slug' => $prefix.'-'.uniqid(),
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

        return [$workspace, $owner];
    }
}
