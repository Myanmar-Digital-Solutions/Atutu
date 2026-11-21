<?php

namespace Tests\Feature;

use App\Modules\Contacts\Models\Contact;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ContactSyncTest extends TestCase
{
    use RefreshDatabase;

    public function test_sync_stores_every_contact_and_matches_atutu_accounts(): void
    {
        $me = User::factory()->create(['phone' => '+959100000001']);
        $aung = User::factory()->create(['phone' => '+959111111111']);

        Sanctum::actingAs($me);

        $response = $this->postJson('/api/contacts/sync', [
            'contacts' => [
                ['name' => 'Aung', 'phones' => ['09 111 111 111', '+95 9 111 111 111']],
                ['name' => 'Su', 'phones' => ['+95 9 222 222 222', '09 333 333 333']],
                ['name' => 'Broken', 'phones' => ['not-a-number']],
            ],
        ]);

        $response->assertOk()
            ->assertJsonPath('synced', 3)
            ->assertJsonPath('matched', 1)
            ->assertJsonPath('users.0.id', $aung->id);

        $this->assertDatabaseHas('contacts', [
            'user_id' => $me->id,
            'name' => 'Aung',
            'phone' => '+959111111111',
            'matched_user_id' => $aung->id,
        ]);
        $this->assertDatabaseHas('contacts', [
            'user_id' => $me->id,
            'phone' => '+959222222222',
            'matched_user_id' => null,
        ]);
        $this->assertDatabaseHas('contacts', [
            'user_id' => $me->id,
            'phone' => '+959333333333',
        ]);

        $this->assertSame(3, Contact::query()->where('user_id', $me->id)->count());
    }

    public function test_resync_removes_contacts_that_left_the_device(): void
    {
        $me = User::factory()->create();
        Sanctum::actingAs($me);

        $this->postJson('/api/contacts/sync', [
            'contacts' => [
                ['name' => 'One', 'phones' => ['+959111111111']],
                ['name' => 'Two', 'phones' => ['+959222222222']],
            ],
        ])->assertOk()->assertJsonPath('synced', 2);

        $this->postJson('/api/contacts/sync', [
            'contacts' => [
                ['name' => 'Two', 'phones' => ['+959222222222']],
            ],
        ])->assertOk()->assertJsonPath('synced', 1);

        $this->assertDatabaseMissing('contacts', [
            'user_id' => $me->id,
            'phone' => '+959111111111',
        ]);
        $this->assertDatabaseHas('contacts', [
            'user_id' => $me->id,
            'phone' => '+959222222222',
        ]);
    }

    public function test_own_number_is_stored_but_not_matched_to_self(): void
    {
        $me = User::factory()->create(['phone' => '+959777777777']);
        Sanctum::actingAs($me);

        $this->postJson('/api/contacts/sync', [
            'contacts' => [
                ['name' => 'Me', 'phones' => ['09 777 777 777']],
            ],
        ])->assertOk()
            ->assertJsonPath('synced', 1)
            ->assertJsonPath('matched', 0)
            ->assertJsonPath('users', []);

        $this->assertDatabaseHas('contacts', [
            'user_id' => $me->id,
            'phone' => '+959777777777',
            'matched_user_id' => null,
        ]);
    }

    public function test_sync_requires_authentication(): void
    {
        $this->postJson('/api/contacts/sync', ['contacts' => []])
            ->assertUnauthorized();
    }
}
