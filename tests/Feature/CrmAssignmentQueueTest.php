<?php

namespace Tests\Feature;

use App\Modules\Crm\Models\AssignmentRule;
use App\Modules\Crm\Models\Lead;
use App\Modules\Crm\Services\AssignmentRuleService;
use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Users\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/**
 * The queue that decides whose lead this is, measured where it is easy to get
 * wrong: how many questions it asks before it answers, whether two captures in
 * the same second can land on one seat, and whether a batch ever overwrites an
 * owner a person already chose.
 *
 * The HTTP surface of the rules is SuiteCrmTest's business; nothing here re-tests
 * the forms.
 */
class CrmAssignmentQueueTest extends TestCase
{
    use RefreshDatabase;

    private AssignmentRuleService $queue;

    protected function setUp(): void
    {
        parent::setUp();

        $this->queue = app(AssignmentRuleService::class);
    }

    /**
     * What each seat holds is one grouped query, however many seats a rule names:
     * a pool of thirty used to ask thirty questions per record, so a batch of two
     * hundred leads went out only after six thousand had been answered.
     */
    public function test_the_load_is_read_once_whether_a_pool_names_five_seats_or_thirty(): void
    {
        [$workspace] = $this->workspace();

        $five = $this->seats($workspace, 5);
        $thirty = array_merge($five, $this->seats($workspace, 25));

        $this->lead($workspace, ['owner_member_id' => $five[0]]);
        $this->lead($workspace, ['owner_member_id' => $five[0]]);
        $this->lead($workspace, ['owner_member_id' => $five[1]]);

        $small = $this->countedReads(fn () => $this->queue->tally($workspace, AssignmentRule::SUBJECT_LEAD, $five));
        $large = $this->countedReads(fn () => $this->queue->tally($workspace, AssignmentRule::SUBJECT_LEAD, $thirty));

        $this->assertSame(1, $small, 'A pool of five should be tallied by one query.');
        $this->assertSame(1, $large, 'A pool of thirty should be tallied by the same one query.');

        $held = $this->queue->tally($workspace, AssignmentRule::SUBJECT_LEAD, $thirty);

        $this->assertSame(2, $held[$five[0]]);
        $this->assertSame(1, $held[$five[1]]);
        $this->assertArrayNotHasKey($five[2], $held, 'A seat holding nothing is simply absent from the tally.');

        // A seat outside the pool is not counted at all, so a rule cannot be
        // talked out of a person by a queue it was never meant to share with.
        $outside = $this->seats($workspace, 1)[0];
        $this->lead($workspace, ['owner_member_id' => $outside]);

        $this->assertArrayNotHasKey($outside, $this->queue->tally($workspace, AssignmentRule::SUBJECT_LEAD, $five));
        $this->assertSame(1, $this->queue->tally($workspace, AssignmentRule::SUBJECT_LEAD)[$outside]);
    }

    /**
     * The turn is taken and moved on in one statement, so the counter on the rule
     * is the number of records it actually handed out rather than the number of
     * times it read its own cursor.
     */
    public function test_each_hand_out_moves_the_turn_forward_exactly_once(): void
    {
        [$workspace] = $this->workspace();

        $seats = $this->seats($workspace, 3);
        $rule = $this->rule($workspace, $seats);

        $given = [];

        for ($i = 0; $i < 7; $i++) {
            $given[] = $this->queue->pick($workspace, AssignmentRule::SUBJECT_LEAD, ['source' => 'website'])['member_id'];
        }

        $fresh = AssignmentRule::query()->find($rule->id);

        $this->assertSame(7, (int) $fresh->assigned_count);
        $this->assertSame(7, (int) $fresh->cursor);
        $this->assertNotNull($fresh->last_assigned_at);

        // Round robin over three seats: nobody gets twice until all have had one,
        // and every seat in the pool is reached.
        $this->assertSame([$seats[0], $seats[1], $seats[2], $seats[0]], array_slice($given, 0, 4));
        $this->assertCount(3, array_unique($given));
    }

    /**
     * The pool is re-checked every time rather than trusted: a seat that was
     * suspended, demoted to viewer or never belonged here is not handed anything,
     * and the next person in line takes the turn instead.
     */
    public function test_a_seat_that_stopped_working_is_skipped_rather_than_parked_on(): void
    {
        [$workspace] = $this->workspace();

        $seats = $this->seats($workspace, 3);
        $rule = $this->rule($workspace, $seats);

        SuiteMember::query()->whereKey($seats[2])->delete();
        SuiteMember::query()->whereKey($seats[1])->update(['status' => SuiteMember::STATUS_SUSPENDED]);

        $this->assertSame($seats[0], $this->queue->pick($workspace, AssignmentRule::SUBJECT_LEAD, [])['member_id']);

        // A viewer may read the pipeline but is not somebody the queue works it.
        SuiteMember::query()->whereKey($seats[0])->update(['role' => SuiteMember::ROLE_VIEWER]);

        $this->assertNull($this->queue->pick($workspace, AssignmentRule::SUBJECT_LEAD, []));
        $this->assertSame(1, (int) AssignmentRule::query()->find($rule->id)->assigned_count, 'A refusal spends no turn.');
    }

    /**
     * The ceiling and the least-loaded pick are both read from what the seats hold
     * in the database right now, so a rule that says "one open lead each" cannot
     * hand a second one to a seat that already has it — and says nothing at all
     * rather than quietly overloading somebody.
     */
    public function test_the_busiest_seats_are_left_alone_until_they_have_room(): void
    {
        [$workspace] = $this->workspace();

        $seats = $this->seats($workspace, 3);

        $this->lead($workspace, ['owner_member_id' => $seats[0]]);
        $this->lead($workspace, ['owner_member_id' => $seats[0]]);
        $this->lead($workspace, ['owner_member_id' => $seats[1]]);
        $this->lead($workspace, ['owner_member_id' => $seats[2]]);

        $rule = $this->rule($workspace, $seats);

        $this->assertSame($seats[0], $this->queue->pick($workspace, AssignmentRule::SUBJECT_LEAD, [])['member_id']);

        // A partial update that says only "cap them at two" keeps the sharing
        // method the rule already had, and the cap is what takes the overloaded
        // seat out of the line rather than the turn skipping on its own.
        $capped = $this->queue->save($workspace, ['max_open' => 2], $rule);

        $this->assertSame(AssignmentRule::STRATEGY_ROUND_ROBIN, $capped->strategy);
        $this->assertSame($seats[2], $this->queue->pick($workspace, AssignmentRule::SUBJECT_LEAD, [])['member_id']);

        // Asking for no ceiling at all is different from not mentioning one.
        $free = $this->queue->save($workspace, ['max_open' => null], $capped);

        $this->assertNull($free->max_open);

        // Switching the sharing method to "whoever is holding the least" answers
        // from the same single grouped count: two seats tie on one lead each, and
        // the tie goes to the lower seat id, not to whoever was typed first.
        $least = $this->queue->save($workspace, ['strategy' => AssignmentRule::STRATEGY_LEAST_LOADED], $free);

        $this->assertSame($seats[1], $this->queue->pick($workspace, AssignmentRule::SUBJECT_LEAD, [])['member_id']);

        // Everyone is at one lead or more, so a ceiling of one leaves nobody free:
        // the queue says nothing rather than quietly overloading somebody.
        $this->queue->save($workspace, ['max_open' => 1], $least);

        $this->assertNull($this->queue->pick($workspace, AssignmentRule::SUBJECT_LEAD, []));
    }

    /**
     * Handing out the unowned ones is a suggestion, never a reassignment: a lead
     * somebody named an owner for is not in the batch, and a rule whose pool is
     * full reports that as skipped rather than stuffing it in anyway.
     */
    public function test_balancing_deals_only_what_nobody_owns_yet(): void
    {
        [$workspace] = $this->workspace();

        $seats = $this->seats($workspace, 2);
        $chosen = $this->seats($workspace, 1)[0];

        $this->rule($workspace, $seats, ['max_open' => 1]);

        $kept = $this->lead($workspace, ['owner_member_id' => $chosen]);
        $mine = $this->lead($workspace, ['owner_member_id' => $seats[0]]);
        $unowned = collect(range(1, 4))->map(fn () => $this->lead($workspace))->keyBy('id');

        $done = $this->queue->balance($workspace, AssignmentRule::SUBJECT_LEAD);

        $this->assertSame(1, $done['assigned'], 'Only one seat is under the ceiling, so one lead moves.');
        $this->assertSame(3, $done['skipped']);

        $this->assertSame($chosen, (int) $kept->fresh()->owner_member_id);
        $this->assertSame($seats[0], (int) $mine->fresh()->owner_member_id);

        $moved = $unowned->map(fn (Lead $lead): ?int => (int) $lead->fresh()->owner_member_id)->filter();

        $this->assertCount(1, $moved);
        $this->assertSame($seats[1], $moved->first());

        // One lead per seat is what "the least loaded" means, so a batch never
        // gives one person the whole queue.
        $held = $this->queue->tally($workspace, AssignmentRule::SUBJECT_LEAD, $seats);
        $this->assertSame([1, 1], [$held[$seats[0]], $held[$seats[1]]]);
    }

    /**
     * A closed deal is not open work and a retired status is not a live queue, so
     * neither counts against a seat or gets dealt by the batch.
     */
    public function test_finished_records_are_out_of_the_queue(): void
    {
        [$workspace] = $this->workspace();

        $seats = $this->seats($workspace, 2);
        $this->rule($workspace, $seats);

        $converted = $this->lead($workspace, ['status' => Lead::STATUS_CONVERTED, 'owner_member_id' => $seats[0]]);

        $this->assertSame([], $this->queue->tally($workspace, AssignmentRule::SUBJECT_LEAD));
        $this->assertSame(0, $this->queue->balance($workspace, AssignmentRule::SUBJECT_LEAD)['assigned']);

        $open = $this->lead($workspace);

        $this->assertSame(1, $this->queue->balance($workspace, AssignmentRule::SUBJECT_LEAD)['assigned']);
        $this->assertNotNull($open->fresh()->owner_member_id);
        $this->assertSame($seats[0], (int) $converted->fresh()->owner_member_id);
    }

    /**
     * @return array{0: SuiteWorkspace, 1: User}
     */
    private function workspace(): array
    {
        $owner = User::factory()->create([
            'phone' => '0978000'.random_int(10000, 99999),
            'username' => 'queue-'.uniqid(),
        ]);

        $workspace = SuiteWorkspace::query()->create([
            'name' => 'Queue Town',
            'slug' => 'queue-town-'.uniqid(),
            'category' => 'retail',
            'owner_id' => $owner->id,
            'currency' => 'ATT',
        ]);

        SuiteMember::query()->create([
            'workspace_id' => $workspace->id,
            'user_id' => $owner->id,
            'role' => SuiteMember::ROLE_OWNER,
            'status' => SuiteMember::STATUS_ACTIVE,
            'joined_at' => now(),
        ]);

        return [$workspace->fresh(), $owner->fresh()];
    }

    /**
     * @return list<int>
     */
    private function seats(SuiteWorkspace $workspace, int $count): array
    {
        $ids = [];

        for ($i = 0; $i < $count; $i++) {
            $ids[] = (int) SuiteMember::query()->create([
                'workspace_id' => $workspace->id,
                'user_id' => User::factory()->create([
                    'phone' => '0979'.random_int(1000000, 9999999),
                    'username' => 'holder-'.uniqid(),
                ])->id,
                'role' => SuiteMember::ROLE_AGENT,
                'status' => SuiteMember::STATUS_ACTIVE,
                'joined_at' => now(),
            ])->id;
        }

        return $ids;
    }

    /**
     * @param  list<int>  $pool
     * @param  array<string, mixed>  $attributes
     */
    private function rule(SuiteWorkspace $workspace, array $pool, array $attributes = []): AssignmentRule
    {
        return $this->queue->save($workspace, $attributes + [
            'name' => 'Everyone takes a turn-'.uniqid(),
            'subject' => AssignmentRule::SUBJECT_LEAD,
            'member_ids' => $pool,
            'strategy' => AssignmentRule::STRATEGY_ROUND_ROBIN,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function lead(SuiteWorkspace $workspace, array $attributes = []): Lead
    {
        return Lead::query()->create($attributes + [
            'workspace_id' => $workspace->id,
            'name' => 'U Queue',
            'source' => 'website',
            'status' => Lead::STATUS_NEW,
        ]);
    }

    /**
     * Run one call and report how many SELECTs it put to the database.
     */
    private function countedReads(callable $call): int
    {
        $reads = 0;
        $reading = true;

        Event::listen(QueryExecuted::class, static function (QueryExecuted $query) use (&$reads, &$reading): void {
            if ($reading && str_starts_with(ltrim($query->sql), 'select')) {
                $reads++;
            }
        });

        try {
            $call();
        } finally {
            $reading = false;
        }

        return $reads;
    }
}
