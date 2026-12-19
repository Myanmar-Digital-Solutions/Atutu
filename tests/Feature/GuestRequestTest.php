<?php

namespace Tests\Feature;

use App\Modules\GuestRequests\Models\GuestRequest;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class GuestRequestTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_guest_can_raise_a_request_and_see_it_in_their_list(): void
    {
        $guest = User::factory()->create();
        Sanctum::actingAs($guest);

        $created = $this->postJson('/api/guest-requests', [
            'title' => 'Extra towel set',
            'details' => 'Room 204, two baths',
            'category' => 'housekeeping',
        ])
            ->assertCreated()
            ->assertJsonPath('request.status', GuestRequest::STATUS_OPEN)
            ->assertJsonPath('request.category', 'housekeeping')
            ->json('request');

        $this->assertDatabaseHas('guest_requests', [
            'id' => $created['id'],
            'user_id' => $guest->id,
        ]);

        $this->getJson('/api/guest-requests')
            ->assertOk()
            ->assertJsonCount(1, 'requests')
            ->assertJsonPath('requests.0.title', 'Extra towel set');

        $this->getJson('/api/guest-requests?status=done')
            ->assertOk()
            ->assertJsonCount(0, 'requests');
    }

    public function test_the_board_is_for_staff_accounts_only(): void
    {
        $guest = User::factory()->create();
        Sanctum::actingAs($guest);
        $this->postJson('/api/guest-requests', ['title' => 'Wake-up call'])->assertCreated();

        $this->getJson('/api/guest-requests/board')->assertStatus(403);

        Sanctum::actingAs(User::factory()->admin()->create());
        $this->getJson('/api/guest-requests/board')
            ->assertOk()
            ->assertJsonCount(1, 'requests')
            ->assertJsonPath('requests.0.requester.id', $guest->id);
    }

    public function test_a_guest_may_only_cancel_their_own_request(): void
    {
        $guest = User::factory()->create();
        $other = User::factory()->create();
        Sanctum::actingAs($guest);
        $id = $this->postJson('/api/guest-requests', ['title' => 'Laundry pickup'])
            ->assertCreated()
            ->json('request.id');

        Sanctum::actingAs($other);
        $this->patchJson("/api/guest-requests/{$id}", ['status' => GuestRequest::STATUS_CANCELLED])
            ->assertStatus(403);

        Sanctum::actingAs($guest);
        $this->patchJson("/api/guest-requests/{$id}", ['status' => GuestRequest::STATUS_DONE])
            ->assertStatus(403);

        $this->patchJson("/api/guest-requests/{$id}", ['status' => GuestRequest::STATUS_CANCELLED])
            ->assertOk()
            ->assertJsonPath('request.status', GuestRequest::STATUS_CANCELLED)
            ->assertJsonPath('request.handled_at', fn ($value) => $value !== null);
    }

    public function test_staff_can_progress_assign_and_close_a_request(): void
    {
        $guest = User::factory()->create();
        Sanctum::actingAs($guest);
        $id = $this->postJson('/api/guest-requests', ['title' => 'Taxi at six'])
            ->assertCreated()
            ->json('request.id');

        $staff = User::factory()->admin()->create();
        Sanctum::actingAs($staff);

        $this->patchJson("/api/guest-requests/{$id}", [
            'status' => GuestRequest::STATUS_IN_PROGRESS,
            'assigned_to' => $staff->id,
        ])
            ->assertOk()
            ->assertJsonPath('request.status', GuestRequest::STATUS_IN_PROGRESS)
            ->assertJsonPath('request.assigned_to', $staff->id);

        $this->patchJson("/api/guest-requests/{$id}", ['status' => GuestRequest::STATUS_DONE])
            ->assertOk()
            ->assertJsonPath('request.handled_at', fn ($value) => $value !== null);

        $this->getJson('/api/guest-requests/board?status=done')
            ->assertOk()
            ->assertJsonPath('requests.0.assignee.id', $staff->id);
    }

    public function test_request_input_and_board_filters_are_validated(): void
    {
        $guest = User::factory()->create();
        $staff = User::factory()->admin()->create();
        Sanctum::actingAs($guest);

        $this->postJson('/api/guest-requests', [])->assertStatus(422);
        $this->postJson('/api/guest-requests', ['title' => str_repeat('a', 121)])->assertStatus(422);

        $first = $this->postJson('/api/guest-requests', [
            'title' => 'Late breakfast',
            'category' => 'dining',
        ])->assertCreated()->json('request.id');

        $second = $this->postJson('/api/guest-requests', [
            'title' => 'Airport car',
            'category' => 'transport',
        ])->assertCreated()->json('request.id');

        $this->getJson('/api/guest-requests?status=bogus')->assertStatus(422);
        $this->getJson('/api/guest-requests/board')->assertStatus(403);

        Sanctum::actingAs($staff);
        $this->patchJson("/api/guest-requests/{$first}", [
            'status' => 'bogus',
        ])->assertStatus(422);
        $this->patchJson("/api/guest-requests/{$first}", [
            'assigned_to' => 999999,
        ])->assertStatus(422);

        $this->patchJson("/api/guest-requests/{$first}", [
            'status' => GuestRequest::STATUS_IN_PROGRESS,
            'assigned_to' => $staff->id,
        ])->assertOk();

        $this->getJson('/api/guest-requests/board?category=transport')
            ->assertOk()
            ->assertJsonCount(1, 'requests')
            ->assertJsonPath('requests.0.id', $second);

        $this->getJson('/api/guest-requests/board?status=in_progress&limit=1')
            ->assertOk()
            ->assertJsonCount(1, 'requests')
            ->assertJsonPath('requests.0.id', $first)
            ->assertJsonPath('requests.0.assignee.id', $staff->id);

        $this->patchJson("/api/guest-requests/{$first}", ['assigned_to' => null])
            ->assertOk()
            ->assertJsonPath('request.assigned_to', null);
    }

    public function test_a_guest_cannot_reassign_their_own_request_or_forge_another_status(): void
    {
        $guest = User::factory()->create();
        Sanctum::actingAs($guest);

        $id = $this->postJson('/api/guest-requests', ['title' => 'Extra keys'])
            ->assertCreated()
            ->json('request.id');

        $this->patchJson("/api/guest-requests/{$id}", [
            'status' => GuestRequest::STATUS_CANCELLED,
            'assigned_to' => $guest->id,
        ])->assertStatus(403);

        $this->patchJson("/api/guest-requests/{$id}", [
            'status' => GuestRequest::STATUS_IN_PROGRESS,
        ])->assertStatus(403);

        $this->getJson('/api/guest-requests?status=open')
            ->assertOk()
            ->assertJsonCount(1, 'requests')
            ->assertJsonPath('requests.0.status', GuestRequest::STATUS_OPEN);
    }
}
