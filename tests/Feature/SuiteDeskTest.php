<?php

namespace Tests\Feature;

use App\Modules\Accounting\Models\Party;
use App\Modules\Desk\Models\Ticket;
use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Desk, seen the way a support team uses it: a customer reports a problem, an
 * agent owns it, and it ends in a fix the customer accepted — once.
 *
 * The clock is the urgency written on the ticket: urgent hours, low days. Being
 * late is a number the dashboard reports on, never a mood.
 */
class SuiteDeskTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_ticket_is_raised_claimed_and_resolved_once(): void
    {
        [$workspace, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        $ticket = $this->postJson($this->desk('tickets'), [
            'subject' => 'Order arrived without the shelving',
            'description' => 'Two boxes, only one on the cart.',
            'party_id' => $this->party('Riverboard Hotel'),
            'channel' => 'phone',
        ])->assertCreated()->json('data.ticket');

        $this->assertSame('TKT-0001', $ticket['number']);
        $this->assertSame(Ticket::STATUS_OPEN, $ticket['status']);
        $this->assertSame(Ticket::PRIORITY_MEDIUM, $ticket['priority']);
        $this->assertNotNull($ticket['due_at']);
        $this->assertNull($ticket['assignee']);
        $this->assertFalse($ticket['is_overdue']);

        // A ticket serves a known contact, and a claim means the seat is real.
        $this->assertFieldError($this->postJson($this->desk('tickets'), [
            'subject' => 'Ghost requester',
            'party_id' => 999999,
        ]), 'party_id');

        $this->assertFieldError($this->postJson($this->desk('tickets/'.$ticket['id'].'/assign'), [
            'assignee_member_id' => 999999,
        ]), 'assignee_member_id');

        $claimed = $this->postJson($this->desk('tickets/'.$ticket['id'].'/assign'), [
            'assignee_member_id' => $this->memberId($workspace),
        ])->assertOk()->json('data.ticket');

        $this->assertSame(Ticket::STATUS_IN_PROGRESS, $claimed['status']);
        $this->assertNotNull($claimed['assignee']);

        $this->postJson($this->desk('tickets/'.$ticket['id'].'/threads'), [
            'body' => 'Checking the depot camera footage now.',
        ])->assertCreated();

        $shown = $this->getJson($this->desk('tickets/'.$ticket['id']))->assertOk()->json('data');

        $this->assertNotNull($shown['ticket']['first_response_at']);
        $this->assertCount(1, $shown['threads']);

        // A note is what the team says to itself; the customer never sees one.
        $this->postJson($this->desk('tickets/'.$ticket['id'].'/threads'), [
            'kind' => 'note',
            'body' => 'Second box left on the loading bay, will redeliver.',
        ])->assertCreated();

        $this->assertFieldError($this->postJson($this->desk('tickets/'.$ticket['id'].'/resolve'), []), 'resolution');

        $resolved = $this->postJson($this->desk('tickets/'.$ticket['id'].'/resolve'), [
            'resolution' => 'Redelivered the shelving the same evening; customer confirmed on the phone.',
        ])->assertOk()->json('data.ticket');

        $this->assertSame(Ticket::STATUS_RESOLVED, $resolved['status']);
        $this->assertNotNull($resolved['resolved_at']);
        $this->assertStringContainsString('Redelivered', (string) $resolved['resolution']);

        // Closing is the customer accepting it, so an open ticket cannot jump there.
        $open = $this->postJson($this->desk('tickets'), [
            'subject' => 'Wrong colour delivered',
            'party_id' => $this->party('Teak House'),
        ])->assertCreated()->json('data.ticket');

        $this->assertFieldError($this->postJson($this->desk('tickets/'.$open['id'].'/close')), 'ticket');

        $closed = $this->postJson($this->desk('tickets/'.$ticket['id'].'/close'))->assertOk()->json('data.ticket');

        $this->assertSame(Ticket::STATUS_CLOSED, $closed['status']);
        $this->assertNotNull($closed['closed_at']);

        // It came back, so it is worked again and the resolution is dropped.
        $reopened = $this->postJson($this->desk('tickets/'.$ticket['id'].'/reopen'))->assertOk()->json('data.ticket');

        $this->assertSame(Ticket::STATUS_IN_PROGRESS, $reopened['status']);
        $this->assertNull($reopened['resolved_at']);
        $this->assertNull($reopened['resolution']);
    }

    public function test_urgency_sets_the_deadline_and_being_late_is_counted(): void
    {
        [$workspace, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        $urgent = $this->postJson($this->desk('tickets'), [
            'subject' => 'Card machine will not start',
            'party_id' => $this->party('Golden Valley'),
            'priority' => Ticket::PRIORITY_URGENT,
        ])->assertCreated()->json('data.ticket');

        $slow = $this->postJson($this->desk('tickets'), [
            'subject' => 'Receipt paper colours faded',
            'party_id' => $this->party('Golden Valley'),
            'priority' => Ticket::PRIORITY_LOW,
        ])->assertCreated()->json('data.ticket');

        // Urgent hours, low days: the clock is the urgency, not the queue length.
        $this->assertTrue(now()->diffInHours($urgent['due_at'], false) <= 4);
        $this->assertTrue(now()->diffInHours($slow['due_at'], false) >= 71);

        $past = $this->postJson($this->desk('tickets'), [
            'subject' => 'Menu screens stuck on yesterday',
            'party_id' => $this->party('Golden Valley'),
            'due_at' => now()->subDay()->toIso8601String(),
        ])->assertCreated()->json('data.ticket');

        $this->assertTrue($past['is_overdue']);

        $late = $this->getJson($this->desk('tickets?overdue=1'))->assertOk();
        $this->assertSame([$past['id']], collect($late->json('data'))->pluck('id')->all());

        // Restating the urgency is restating the promise: the clock restarts.
        $restated = $this->patchJson($this->desk('tickets/'.$slow['id']), [
            'priority' => Ticket::PRIORITY_URGENT,
        ])->assertOk()->json('data.ticket');

        $this->assertTrue(now()->diffInHours($restated['due_at'], false) <= 4);

        $home = $this->getJson($this->desk())->assertOk()->json('data');

        $this->assertSame(3, $home['overview']['open']);
        $this->assertSame(1, $home['overview']['overdue']);
        $this->assertSame(2, $home['overview']['by_priority']['urgent']);
        $this->assertSame(0, $home['overview']['by_priority']['low']);
        $this->assertSame(1, $home['overview']['by_priority']['medium']);
    }

    public function test_the_dashboard_counts_who_is_carrying_what(): void
    {
        [$workspace, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        $agent = $this->seat($workspace, SuiteMember::ROLE_AGENT);

        $claimed = $this->postJson($this->desk('tickets'), [
            'subject' => 'Printer prints half a receipt',
            'party_id' => $this->party('Teak House'),
            'assignee_member_id' => $agent->id,
        ])->assertCreated()->json('data.ticket');

        $this->postJson($this->desk('tickets'), [
            'subject' => 'Card reader reads nothing',
            'party_id' => $this->party('Golden Valley'),
        ])->assertCreated();

        $this->postJson($this->desk('tickets/'.$claimed['id'].'/threads'), [
            'body' => 'Cleaned the cutter, testing overnight.',
        ])->assertCreated();

        $resolved = $this->postJson($this->desk('tickets/'.$claimed['id'].'/resolve'), [
            'resolution' => 'Replaced the cutter blade.',
        ])->assertOk()->json('data.ticket');

        $this->postJson($this->desk('tickets/'.$resolved['id'].'/close'))->assertOk();

        $home = $this->getJson($this->desk())->assertOk()->json('data');

        $this->assertSame(1, $home['overview']['open']);
        $this->assertSame(1, $home['overview']['unassigned']);
        $this->assertSame(1, $home['overview']['by_status']['closed']);
        $this->assertSame(1, $home['overview']['resolved_recent']);
        $this->assertNotNull($home['overview']['avg_first_response_hours']);
        $this->assertNotNull($home['overview']['avg_resolution_hours']);

        // The agent's ticket closed, so nobody is carrying anything open.
        $this->assertSame([], $home['overview']['agent_load']);

        $queue = $this->getJson($this->desk('tickets'))->assertOk()->json('data');

        $this->assertCount(1, $queue);
        $this->assertNull($queue[0]['assignee']);
    }

    public function test_nothing_in_desk_reads_across_into_another_business(): void
    {
        [$first, $ownerA] = $this->workspace();
        [$second, $ownerB] = $this->workspace();

        Sanctum::actingAs($ownerA);

        $ticketId = (int) $this->postJson($this->desk('tickets'), [
            'subject' => 'Only my shop can see this',
            'party_id' => $this->party('Golden Valley'),
        ])->assertCreated()->json('data.ticket')['id'];

        $threadId = (int) $this->postJson($this->desk('tickets/'.$ticketId.'/threads'), [
            'body' => 'Working on it.',
        ])->assertCreated()->json('data.thread')['id'];

        Sanctum::actingAs($ownerB);

        $this->getJson($this->desk('tickets/'.$ticketId))->assertNotFound();
        $this->patchJson($this->desk('tickets/'.$ticketId), ['subject' => 'Not yours'])->assertNotFound();
        $this->getJson($this->desk('tickets/'.$ticketId.'/threads'))->assertNotFound();
        $this->postJson($this->desk('tickets/'.$ticketId.'/resolve'), ['resolution' => 'Nope'])->assertNotFound();
        $this->postJson($this->desk('tickets/'.$ticketId.'/close'))->assertNotFound();
        $this->postJson($this->desk('tickets/'.$ticketId.'/reopen'))->assertNotFound();

        // A foreign id inside a body is refused before it can point anywhere.
        $this->assertFieldError($this->postJson($this->desk('tickets'), [
            'subject' => 'Borrowed requester',
            'party_id' => Party::query()->where('workspace_id', $first->id)->value('id'),
        ]), 'party_id');

        Sanctum::actingAs($ownerA);

        $mine = $this->getJson($this->desk('tickets/'.$ticketId))->assertOk()->json('data');

        $this->assertSame($threadId, $mine['threads'][0]['id']);
        $this->assertSame(0, Ticket::query()->where('workspace_id', $second->id)->count());
    }

    public function test_a_viewer_reads_but_only_an_agent_serves(): void
    {
        [$workspace, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        $partyId = $this->party('Teak House');

        Sanctum::actingAs($this->seat($workspace, SuiteMember::ROLE_VIEWER)->user);

        $this->getJson($this->desk())->assertOk();
        $this->getJson($this->desk('tickets'))->assertOk();

        $this->postJson($this->desk('tickets'), [
            'subject' => 'Viewer raised this',
            'party_id' => $partyId,
        ])->assertForbidden();

        Sanctum::actingAs($this->seat($workspace, SuiteMember::ROLE_AGENT)->user);

        $this->postJson($this->desk('tickets'), [
            'subject' => 'An agent serves customers',
            'party_id' => $partyId,
        ])->assertCreated();
    }

    /**
     * Thrown ValidationExceptions land under error.details.<field>; a handler
     * that returns its own 422 nests them under error.details.fields.<field>.
     */
    private function assertFieldError(TestResponse $response, string $field): void
    {
        $response->assertUnprocessable();

        $details = (array) $response->json('error.details');
        $fields = isset($details['fields']) && is_array($details['fields']) ? $details['fields'] : $details;

        $this->assertArrayHasKey($field, $fields);
    }

    /**
     * @return array{0: SuiteWorkspace, 1: User}
     */
    private function workspace(): array
    {
        $owner = User::factory()->create([
            'phone' => '0978000'.random_int(10000, 99999),
            'username' => 'desk-'.uniqid(),
        ]);

        $workspace = SuiteWorkspace::query()->create([
            'name' => 'Teak Town',
            'slug' => 'teak-town-'.uniqid(),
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

    private function seat(SuiteWorkspace $workspace, string $role): SuiteMember
    {
        $user = User::factory()->create([
            'phone' => '0978'.random_int(1000000, 9999999),
            'username' => 'seat-'.uniqid(),
        ]);

        return SuiteMember::query()->create([
            'workspace_id' => $workspace->id,
            'user_id' => $user->id,
            'role' => $role,
            'status' => SuiteMember::STATUS_ACTIVE,
        ]);
    }

    private function desk(string $path = ''): string
    {
        return '/api/v1/suite/desk'.($path === '' ? '' : '/'.$path);
    }

    private function books(string $path = ''): string
    {
        return '/api/v1/suite/accounting'.($path === '' ? '' : '/'.$path);
    }

    private function party(string $name): int
    {
        return (int) $this->postJson($this->books('parties'), [
            'kind' => 'customer',
            'name' => $name,
        ])->assertCreated()->json('data.party.id');
    }

    private function memberId(SuiteWorkspace $workspace): int
    {
        return (int) SuiteMember::query()->where('workspace_id', $workspace->id)->value('id');
    }
}
