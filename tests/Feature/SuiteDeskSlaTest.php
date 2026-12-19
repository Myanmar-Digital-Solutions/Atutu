<?php

namespace Tests\Feature;

use App\Modules\Desk\Models\SlaPolicy;
use App\Modules\Desk\Models\Ticket;
use App\Modules\Notifications\Models\UserNotification;
use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The promises a support desk writes for itself, and what happens when one breaks.
 *
 * A policy is measured in the workspace's own hours: a desk open nine to five does
 * not owe an answer at two in the morning, and a ticket set aside for the customer
 * hands the waiting hours back when it comes off the shelf. What the desk cannot
 * do is move a deadline by restating an urgency, or erase a breach by editing the
 * rule that caught it — so those are the things this file checks first.
 */
class SuiteDeskSlaTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_policy_promise_replaces_the_hours_the_urgency_was_worth(): void
    {
        [$workspace, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        // Nothing is written yet, so the urgency stands on its own.
        $unmeasured = $this->postJson($this->desk('tickets'), [
            'subject' => 'Loyalty points missing from the app',
            'party_id' => $this->party('Teak House'),
            'priority' => Ticket::PRIORITY_LOW,
        ])->assertCreated()->json('data.ticket');

        $this->assertNull($unmeasured['sla']['policy']);
        $this->assertSame('none', $unmeasured['sla']['clock']);
        $this->assertNull($unmeasured['sla']['first_response_due_at']);
        $this->assertSame(72, $this->hoursFromNow($unmeasured['due_at']));

        $policy = $this->policy([
            'name' => 'Anything at all, answered in half an hour',
            'first_response_mins' => 30,
            'resolution_mins' => 240,
        ])->json('data.policy');

        $this->assertSame(10, $policy['position']);
        $this->assertSame([], $policy['priorities']);
        $this->assertFalse($policy['business_hours']);

        $urgent = $this->postJson($this->desk('tickets'), [
            'subject' => 'Card machine will not start',
            'party_id' => $this->party('Golden Valley'),
            'priority' => Ticket::PRIORITY_URGENT,
        ])->assertCreated()->json('data.ticket');

        $this->assertSame($policy['name'], $urgent['sla']['policy']['name']);
        $this->assertSame(30, $this->minutesFromNow($urgent['sla']['first_response_due_at']));
        $this->assertSame('running', $urgent['sla']['clock']);

        // The headline deadline the queue sorts by is the promise the policy
        // measured, not the four hours an urgent ticket was worth on its own.
        $this->assertSame($this->instant($urgent['sla']['resolution_due_at']), $this->instant($urgent['due_at']));

        // A ticket already on the shelf is re-promised by the rule written now.
        $restamped = $this->getJson($this->desk('tickets/'.$unmeasured['id']))->assertOk()->json('data.ticket');

        $this->assertSame($policy['name'], $restamped['sla']['policy']['name']);
        $this->assertSame($this->instant($restamped['sla']['resolution_due_at']), $this->instant($restamped['due_at']));

        // Restating the urgency is not a way to buy time: the promise was anchored
        // the hour the customer wrote, and there it stays.
        $before = $this->instant($restamped['sla']['first_response_due_at']);

        $raised = $this->patchJson($this->desk('tickets/'.$unmeasured['id']), [
            'priority' => Ticket::PRIORITY_URGENT,
        ])->assertOk()->json('data.ticket');

        $this->assertSame($before, $this->instant($raised['sla']['first_response_due_at']));

        $home = $this->getJson($this->desk())->assertOk()->json('data.overview.sla');

        $this->assertSame(1, $home['policies']);
        $this->assertSame(2, $home['measured']);
        $this->assertSame(0, $home['breached']);
        $this->assertNull($home['compliance']);
    }

    public function test_business_hours_count_only_the_hours_the_desk_is_open(): void
    {
        [$workspace, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        $monday = Carbon::now($workspace->timezone)->next('monday')->setTime(9, 30);

        $this->travelTo($monday);

        $this->policy([
            'name' => 'Office hours',
            'first_response_mins' => 60,
            'resolution_mins' => 480,
            'work_week' => [1, 2, 3, 4, 5],
            'work_start' => '09:00',
            'work_end' => '17:00',
        ])->assertCreated();

        $ticket = $this->postJson($this->desk('tickets'), [
            'subject' => 'Weighing scale reads half a kyat out',
            'party_id' => $this->party('Jetty Grocery'),
        ])->assertCreated()->json('data.ticket');

        // Half an hour of asking, inside the hour the desk is open.
        $this->assertSame(
            $this->instant($monday->copy()->addHour()),
            $this->instant($ticket['sla']['first_response_due_at']),
        );

        // Eight working hours run out of Monday and over into Tuesday morning,
        // because the night belongs to nobody's clock.
        $this->assertSame(
            $this->instant($monday->copy()->addDay()->setTime(9, 30)),
            $this->instant($ticket['sla']['resolution_due_at']),
        );

        $this->assertFalse($this->getJson($this->desk('tickets/'.$ticket['id']))
            ->assertOk()
            ->json('data.ticket.is_overdue'));

        // Asked after closing on a weekend, the promise starts when the desk opens.
        $saturday = Carbon::now($workspace->timezone)->next('saturday')->setTime(10, 0);

        $this->travelTo($saturday);

        $weekend = $this->postJson($this->desk('tickets'), [
            'subject' => 'Cold room tripped the breaker overnight',
            'party_id' => $this->party('Jetty Grocery'),
        ])->assertCreated()->json('data.ticket');

        $this->assertSame(
            $this->instant($saturday->copy()->addDays(2)->setTime(10, 0)),
            $this->instant($weekend['sla']['first_response_due_at']),
        );
    }

    public function test_waiting_on_the_customer_gives_the_hours_back(): void
    {
        [$workspace, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        $this->policy([
            'name' => 'Same day',
            'first_response_mins' => 60,
            'resolution_mins' => 240,
        ])->assertCreated();

        $ticket = $this->postJson($this->desk('tickets'), [
            'subject' => 'Invoice shows the wrong branch',
            'party_id' => $this->party('Teak House'),
        ])->assertCreated()->json('data.ticket');

        $held = $this->postJson($this->desk('tickets/'.$ticket['id'].'/status'), [
            'status' => Ticket::STATUS_ON_HOLD,
        ])->assertOk()->json('data.ticket');

        $this->assertSame(Ticket::STATUS_ON_HOLD, $held['status']);
        $this->assertSame('paused', $held['sla']['clock']);

        $paused = $this->instant($held['sla']['first_response_due_at']);

        $this->travelTo(now()->addHours(3));

        $taken = $this->postJson($this->desk('tickets/'.$ticket['id'].'/status'), [
            'status' => Ticket::STATUS_IN_PROGRESS,
        ])->assertOk()->json('data.ticket');

        // The three hours the customer took are not the team's to lose.
        $this->assertSame(3 * 60 * 60, $this->instant($taken['sla']['first_response_due_at']) - $paused);
        $this->assertSame('running', $taken['sla']['clock']);

        // Resolving and closing have their own doors, and finishing is not a shelf.
        $this->assertFieldError($this->postJson($this->desk('tickets/'.$ticket['id'].'/status'), [
            'status' => Ticket::STATUS_CLOSED,
        ]), 'status');
    }

    public function test_a_broken_promise_is_recorded_and_handed_over(): void
    {
        [$workspace, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        $lead = $this->seat($workspace, SuiteMember::ROLE_MANAGER);

        $policy = $this->policy([
            'name' => 'Slow queries, answered in half an hour',
            'priorities' => [Ticket::PRIORITY_LOW],
            'first_response_mins' => 30,
            'resolution_mins' => 120,
            'escalate_priority' => Ticket::PRIORITY_URGENT,
            'escalate_to_member_id' => $lead->id,
        ])->assertCreated()->json('data.policy');

        $this->assertSame($lead->user->name, $policy['escalate_to']['name']);

        // A different urgency is not this policy's business.
        $other = $this->postJson($this->desk('tickets'), [
            'subject' => 'Card machine will not start',
            'party_id' => $this->party('Golden Valley'),
            'priority' => Ticket::PRIORITY_HIGH,
        ])->assertCreated()->json('data.ticket');

        $ticket = $this->postJson($this->desk('tickets'), [
            'subject' => 'Catalogue photo will not upload',
            'party_id' => $this->party('Teak House'),
            'priority' => Ticket::PRIORITY_LOW,
        ])->assertCreated()->json('data.ticket');

        $this->travelTo(now()->addHours(2));

        $this->postJson($this->desk('sla/sweep'))
            ->assertOk()
            ->assertJsonPath('data.sla.checked', 1)
            ->assertJsonPath('data.sla.breached', 1);

        $after = $this->getJson($this->desk('tickets/'.$ticket['id']))->assertOk()->json('data.ticket');

        $this->assertTrue($after['sla']['is_breached']);
        $this->assertNotNull($after['sla']['first_response_breached_at']);
        $this->assertNotNull($after['sla']['resolution_breached_at']);
        $this->assertSame(Ticket::STATUS_ESCALATED, $after['status']);
        $this->assertSame(Ticket::PRIORITY_URGENT, $after['priority']);
        $this->assertSame($lead->id, $after['assignee']['id']);

        // The person named on the rule is told, once: a second pass has nothing new
        // to find, because a breach already written is not written again.
        $this->assertSame(1, UserNotification::query()
            ->where('user_id', $lead->user_id)
            ->where('type', 'suite.sla')
            ->count());

        $this->postJson($this->desk('sla/sweep'))->assertOk()->assertJsonPath('data.sla.breached', 0);

        $this->assertSame(1, UserNotification::query()
            ->where('user_id', $lead->user_id)
            ->where('type', 'suite.sla')
            ->count());

        $this->assertSame(
            [$ticket['id']],
            collect($this->getJson($this->desk('tickets?breached=1'))->assertOk()->json('data'))->pluck('id')->all(),
        );

        $untouched = $this->getJson($this->desk('tickets/'.$other['id']))->assertOk()->json('data.ticket');

        $this->assertNull($untouched['sla']['policy']);
        $this->assertFalse($untouched['sla']['is_breached']);

        $home = $this->getJson($this->desk())->assertOk()->json('data.overview.sla');

        $this->assertSame(1, $home['breached']);
        $this->assertSame(1, $home['breached_open']);

        // The scheduled pass says the same thing as the button.
        $this->artisan('desk:sla-sweep', ['--workspace' => $workspace->id])
            ->expectsOutputToContain('promises found broken')
            ->assertSuccessful();
    }

    public function test_a_breach_a_customer_forgave_is_still_a_breach(): void
    {
        [$workspace, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        $this->policy([
            'name' => 'Answer the same hour',
            'first_response_mins' => 30,
        ])->assertCreated();

        $ticket = $this->postJson($this->desk('tickets'), [
            'subject' => 'Delivery arrived crushed',
            'party_id' => $this->party('Teak House'),
        ])->assertCreated()->json('data.ticket');

        $this->travelTo(now()->addHours(2));

        // Answered late: the reply exists, so the clock stops where the answer landed
        // rather than where somebody noticed it.
        $settled = $this->postJson($this->desk('tickets/'.$ticket['id'].'/threads'), [
            'body' => 'Sorry — the box was repacked and is on the van again.',
        ])->assertCreated()->json('data.thread');

        $this->travelTo(now()->addMinutes(10));

        // Nobody is looking at the ticket, so the scheduled pass is what notices.
        $this->postJson($this->desk('sla/sweep'))->assertOk()->assertJsonPath('data.sla.breached', 1);

        $late = $this->getJson($this->desk('tickets/'.$ticket['id']))->assertOk()->json('data.ticket');

        $this->assertSame($settled['created_at'], $late['first_response_at']);
        $this->assertSame(
            $this->instant($late['first_response_at']),
            $this->instant($late['sla']['first_response_breached_at']),
        );
        $this->assertSame('running', $late['sla']['clock']);

        $resolved = $this->postJson($this->desk('tickets/'.$ticket['id'].'/resolve'), [
            'resolution' => 'Repacked and redelivered the same afternoon.',
        ])->assertOk()->json('data.ticket');

        $this->assertSame('settled', $resolved['sla']['clock']);
        $this->assertTrue($resolved['sla']['is_breached']);

        $home = $this->getJson($this->desk())->assertOk()->json('data.overview.sla');

        $this->assertSame(0, $home['breached_open']);
        $this->assertSame(1, $home['breached']);
        $this->assertSame(0.0, (float) $home['compliance']);

        // Editing the rule afterwards cannot rewrite what was owed then.
        $this->patchJson($this->desk('sla-policies/'.$resolved['sla']['policy']['id']), [
            'first_response_mins' => 600,
        ])->assertOk();

        $kept = $this->getJson($this->desk('tickets/'.$ticket['id']))->assertOk()->json('data.ticket');

        $this->assertNotNull($kept['sla']['first_response_breached_at']);
        $this->assertSame(1, $this->getJson($this->desk('tickets?status=all&breached=1'))->assertOk()->json('meta.total'));
    }

    public function test_a_promise_is_written_by_those_who_run_the_desk(): void
    {
        [$workspace, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        $this->policy(['name' => 'Office hours', 'first_response_mins' => 45])
            ->assertCreated()
            ->assertJsonPath('data.policy.business_hours', false);

        // Reading what the shop promised is every seat's business.
        Sanctum::actingAs($this->seat($workspace, SuiteMember::ROLE_AGENT)->user);

        $index = $this->getJson($this->desk('sla-policies'))->assertOk()->json('data');

        $this->assertCount(1, $index['policies']);
        $this->assertSame($workspace->timezone, $index['timezone']);
        $this->assertSame(0, $index['breached']);

        $this->postJson($this->desk('sla-policies'), ['name' => 'An agent moved the deadline'])
            ->assertForbidden();

        $this->postJson($this->desk('sla/sweep'))->assertForbidden();

        Sanctum::actingAs($owner);

        // The answer to "what would we owe this ticket" arrives before a customer
        // has to exist to ask it.
        $preview = $this->getJson($this->desk('sla-policies/preview?priority=urgent'))->assertOk()->json('data');

        $this->assertSame('Office hours', $preview['policy']['name']);
        $this->assertSame(45, $this->minutesFromNow($preview['would_promise']['first_response_due_at']));
        $this->assertNull($preview['would_promise']['resolution_due_at']);
        $this->assertNull($preview['fallback']);

        $this->patchJson($this->desk('sla-policies/'.$preview['policy']['id']), [
            'status' => SlaPolicy::STATUS_PAUSED,
        ])->assertOk()->assertJsonPath('data.policy.status', 'paused');

        $idle = $this->getJson($this->desk('sla-policies/preview'))->assertOk()->json('data');

        $this->assertNull($idle['policy']);
        $this->assertSame(24, $this->hoursFromNow($idle['fallback']['first_response_due_at']));
    }

    public function test_a_promise_cannot_be_written_half(): void
    {
        [$workspace, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        // A calendar is one decision: days, an opening hour and a closing hour.
        $this->assertFieldError($this->postJson($this->desk('sla-policies'), [
            'name' => 'Weekdays only',
            'first_response_mins' => 60,
            'work_week' => [1, 2, 3, 4, 5],
            'work_start' => '09:00',
        ]), 'work_week');

        $this->assertFieldError($this->postJson($this->desk('sla-policies'), [
            'name' => 'Closes before it opens',
            'first_response_mins' => 60,
            'work_week' => [1, 2, 3, 4, 5],
            'work_start' => '18:00',
            'work_end' => '09:00',
        ]), 'work_end');

        // A day outside the week is refused by the form, which files the answer
        // under the element that failed rather than under the list.
        $this->assertFieldError($this->postJson($this->desk('sla-policies'), [
            'name' => 'Sundays are not a working day here',
            'first_response_mins' => 60,
            'work_week' => [1, 8],
            'work_start' => '09:00',
            'work_end' => '17:00',
        ]), 'work_week.1');

        // A policy that promises nothing measures nothing.
        $this->assertFieldError($this->postJson($this->desk('sla-policies'), [
            'name' => 'Vague',
        ]), 'first_response_mins');

        $this->assertFieldError($this->postJson($this->desk('sla-policies'), [
            'name' => 'Reply after the fix',
            'first_response_mins' => 600,
            'resolution_mins' => 300,
        ]), 'first_response_mins');

        $this->assertFieldError($this->postJson($this->desk('sla-policies'), [
            'name' => 'An urgency that does not exist',
            'first_response_mins' => 60,
            'priorities' => ['urgent', 'whenever'],
        ]), 'priorities.1');

        $this->assertFieldError($this->postJson($this->desk('sla-policies'), [
            'name' => 'Escalating a resolved ticket',
            'first_response_mins' => 60,
            'pause_statuses' => [Ticket::STATUS_RESOLVED],
        ]), 'pause_statuses.0');

        // Escalating to the urgency the ticket already carries is not a move.
        $this->assertFieldError($this->postJson($this->desk('sla-policies'), [
            'name' => 'Nowhere higher to go',
            'priorities' => [Ticket::PRIORITY_URGENT],
            'first_response_mins' => 60,
            'escalate_priority' => Ticket::PRIORITY_URGENT,
        ]), 'escalate_priority');

        $this->assertFieldError($this->postJson($this->desk('sla-policies'), [
            'name' => 'Handed to a stranger',
            'first_response_mins' => 60,
            'escalate_to_member_id' => 999999,
        ]), 'escalate_to_member_id');
    }

    public function test_nothing_in_a_policy_reads_across_into_another_business(): void
    {
        [$first, $ownerA] = $this->workspace();
        [$second, $ownerB] = $this->workspace();

        Sanctum::actingAs($ownerA);

        $policyId = (int) $this->policy(['name' => 'My desk only', 'first_response_mins' => 60])
            ->assertCreated()
            ->json('data.policy.id');

        $mine = $this->postJson($this->desk('tickets'), [
            'subject' => 'Only my shop measures this',
            'party_id' => $this->party('Teak House'),
        ])->assertCreated()->json('data.ticket');

        Sanctum::actingAs($ownerB);

        $theirs = $this->postJson($this->desk('tickets'), [
            'subject' => 'A neighbour is not measured by my rule',
            'party_id' => $this->party('Riverboard Hotel'),
        ])->assertCreated()->json('data.ticket');

        $this->assertSame([], $this->getJson($this->desk('sla-policies'))->assertOk()->json('data.policies'));
        $this->assertNull($theirs['sla']['policy']);
        $this->assertSame(24, $this->hoursFromNow($theirs['due_at']));

        $this->patchJson($this->desk('sla-policies/'.$policyId), ['name' => 'Not yours'])->assertNotFound();
        $this->deleteJson($this->desk('sla-policies/'.$policyId))->assertNotFound();
        $this->patchJson($this->desk('tickets/'.$mine['id']), ['priority' => 'low'])->assertNotFound();

        Sanctum::actingAs($ownerA);

        // Retiring a rule leaves the promises it stamped standing: a deadline that
        // was owed is not unowed by deleting the paper it was written on.
        $this->deleteJson($this->desk('sla-policies/'.$policyId))
            ->assertOk()
            ->assertJsonPath('data.removed', true);

        $after = $this->getJson($this->desk('tickets/'.$mine['id']))->assertOk()->json('data.ticket');

        $this->assertNull($after['sla']['policy']);
        $this->assertNotNull($after['sla']['first_response_due_at']);
        $this->assertSame('none', $after['sla']['clock']);
        $this->assertSame(0, $this->getJson($this->desk('sla-policies'))->assertOk()->json('data.measured'));
    }

    /**
     * Thrown ValidationExceptions land under error.details.<field>; a handler
     * that returns its own 422 nests them under error.details.fields.<field>.
     * A rule about one element of a list is filed under that element's index.
     */
    private function assertFieldError(TestResponse $response, string $field): void
    {
        $response->assertUnprocessable();

        $details = (array) $response->json('error.details');
        $fields = isset($details['fields']) && is_array($details['fields']) ? $details['fields'] : $details;

        $this->assertArrayHasKey($field, $fields, (string) $response->getContent());
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function policy(array $attributes): TestResponse
    {
        return $this->postJson($this->desk('sla-policies'), $attributes);
    }

    /**
     * @return array{0: SuiteWorkspace, 1: User}
     */
    private function workspace(): array
    {
        $owner = User::factory()->create([
            'phone' => '0978000'.random_int(10000, 99999),
            'username' => 'sla-'.uniqid(),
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
            'name' => 'Seat '.random_int(1000, 9999),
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

    /**
     * A deadline is compared as an instant, never as a spelling: a Carbon cast to
     * a string loses the timezone it was written in.
     */
    private function instant(Carbon|string|null $value): ?int
    {
        if ($value === null) {
            return null;
        }

        return ($value instanceof Carbon ? $value : Carbon::parse($value))->getTimestamp();
    }

    // Rounded, not truncated: the deadline is stored to the second, so measuring
    // it a moment later reads one second short and would floor to the unit below.
    private function minutesFromNow(?string $value): int
    {
        return (int) round(((int) $this->instant($value) - now()->getTimestamp()) / 60);
    }

    private function hoursFromNow(?string $value): int
    {
        return (int) round(((int) $this->instant($value) - now()->getTimestamp()) / 3600);
    }
}
