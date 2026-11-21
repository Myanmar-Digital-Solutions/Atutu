<?php

namespace Tests\Feature;

use App\Modules\Crm\Models\Activity;
use App\Modules\Suite\Models\Attachment;
use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Models\Tag;
use App\Modules\Suite\Models\Tagging;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The platform layer the four apps share, tested through the apps that use it.
 *
 * A file, a field, a label, a saved list, a rule and a report are each defined
 * once under Suite and reach every record through the same door: the subject
 * token and the id. So these tests never ask "does the endpoint answer" but
 * "does the thing actually change what an app does" — a view that filters a real
 * queue, a rule that hands a real ticket over, a field a real edit is gated on.
 */
class SuitePrimitivesTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_file_hangs_off_the_record_and_follows_the_seat_that_reads_it(): void
    {
        Storage::fake('local');

        [$workspace, $owner] = $this->workspace();
        Sanctum::actingAs($owner);

        $ticket = $this->ticket('Water coming through the ceiling');

        $uploaded = $this->postJson($this->suite('attachments'), [
            'subject' => 'ticket',
            'id' => $ticket['id'],
            'file' => UploadedFile::fake()->createWithContent('leak.txt', 'Water on the counter again.'),
        ])->assertCreated()->json('data.attachment');

        $this->assertSame('leak.txt', $uploaded['name']);
        $this->assertSame('document', $uploaded['kind']);
        $this->assertSame('ticket', $uploaded['subject']['type']);
        $this->assertStringNotContainsString('suite/', (string) json_encode($uploaded));

        $path = (string) Attachment::query()->findOrFail($uploaded['id'])->path;
        Storage::disk('local')->assertExists($path);

        $listed = $this->getJson($this->suite('attachments?subject=ticket&id='.$ticket['id']))
            ->assertOk()
            ->json('data');

        $this->assertCount(1, $listed['attachments']);
        $this->assertSame(20, $listed['limits']['max_per_subject']);
        $this->assertSame('leak.txt', $listed['attachments'][0]['name']);

        // The bytes come back through the endpoint that re-asks who is calling.
        $download = $this->get($this->suite('attachments/'.$uploaded['id'].'/file'))->assertOk();
        $this->assertSame('Water on the counter again.', $download->streamedContent());

        // A record that does not exist is refused before anything is written.
        $this->postJson($this->suite('attachments'), [
            'subject' => 'ticket',
            'id' => 999999,
            'file' => UploadedFile::fake()->createWithContent('ghost.txt', 'nobody'),
        ])->assertNotFound();

        $this->assertSame(1, Attachment::query()->count());

        // A viewer reads the drawer but cannot fill it.
        $viewer = $this->seat($workspace, SuiteMember::ROLE_VIEWER);
        Sanctum::actingAs($viewer->user);

        $this->getJson($this->suite('attachments?subject=ticket&id='.$ticket['id']))->assertOk();

        $this->postJson($this->suite('attachments'), [
            'subject' => 'ticket',
            'id' => $ticket['id'],
            'file' => UploadedFile::fake()->createWithContent('note.txt', 'from a viewer'),
        ])->assertForbidden();

        // Another workspace does not have this file, at any address.
        [, $stranger] = $this->workspace();
        Sanctum::actingAs($stranger);

        $this->getJson($this->suite('attachments?subject=ticket&id='.$ticket['id']))->assertNotFound();
        $this->get($this->suite('attachments/'.$uploaded['id'].'/file'))->assertNotFound();

        Sanctum::actingAs($owner);

        $this->deleteJson($this->suite('attachments/'.$uploaded['id']))->assertOk();

        Storage::disk('local')->assertMissing($path);
        $this->assertSame(0, Attachment::query()->count());
    }

    public function test_a_field_the_shop_invented_gates_the_edit_and_the_list(): void
    {
        [$workspace, $owner] = $this->workspace();
        Sanctum::actingAs($owner);

        $field = $this->postJson($this->suite('fields'), [
            'subject' => 'ticket',
            'label' => 'Damage report ref',
            'type' => 'text',
            'is_required' => true,
        ])->assertCreated()->json('data.field');

        $this->assertSame('damage_report_ref', $field['key']);
        $this->assertSame('desk', $field['app']);
        $this->assertTrue($field['is_required']);

        $ticket = $this->ticket('Shelf arrived with a cracked side');

        // Creating was allowed; changing it while the answer is missing is not.
        $this->assertFieldError($this->patchJson($this->desk('tickets/'.$ticket['id']), [
            'subject' => 'Shelf arrived with a cracked side panel',
        ]), 'custom.damage_report_ref');

        $answered = $this->putJson($this->suite('fields/values'), [
            'subject' => 'ticket',
            'id' => $ticket['id'],
            'custom' => ['damage_report_ref' => 'DMG-77'],
        ])->assertOk()->json('data');

        $this->assertSame('DMG-77', $answered['custom']['damage_report_ref']);
        $this->assertSame(['damage_report_ref'], $answered['written']);

        $this->patchJson($this->desk('tickets/'.$ticket['id']), [
            'subject' => 'Shelf arrived with a cracked side panel',
        ])->assertOk();

        // An answer for a field nobody defined is a mistake, not a new column.
        $this->assertFieldError($this->putJson($this->suite('fields/values'), [
            'subject' => 'ticket',
            'id' => $ticket['id'],
            'custom' => ['carrier' => 'Bago Freight'],
        ]), 'custom.carrier');

        $read = $this->getJson($this->suite('fields/values?subject=ticket&id='.$ticket['id']))
            ->assertOk()
            ->json('data');

        $this->assertCount(1, $read['fields']);
        $this->assertSame('DMG-77', $read['custom']['damage_report_ref']);

        // A second ticket never got the answer, which is what makes the list mean
        // something: only the one that was filled in should come back.
        $other = $this->ticket('Missing manual');

        $view = $this->postJson($this->suite('views'), [
            'subject' => 'ticket',
            'name' => 'Damage logged',
            'filters' => [['field' => 'custom.damage_report_ref', 'op' => 'eq', 'value' => 'DMG-77']],
        ])->assertCreated()->json('data.view');

        $this->assertSame('custom.damage_report_ref', $view['filters'][0]['field']);

        $numbers = collect($this->getJson($this->desk('tickets?status=all&view='.$view['id']))
            ->assertOk()
            ->json('data'))->pluck('number')->all();

        $this->assertSame([$ticket['number']], $numbers);
        $this->assertNotContains($other['number'], $numbers);

        // The filter builder is built from this, so the field has to appear here.
        $columns = $this->getJson($this->suite('views/columns?subject=ticket'))->assertOk()->json('data');

        $this->assertContains('custom.damage_report_ref', array_column($columns['custom'], 'field'));
        $this->assertContains('priority', $columns['columns']);

        // A viewer may read the definitions but not invent them.
        Sanctum::actingAs($this->seat($workspace, SuiteMember::ROLE_VIEWER)->user);

        $this->getJson($this->suite('fields?subject=ticket'))->assertOk();
        $this->postJson($this->suite('fields'), ['subject' => 'ticket', 'label' => 'Anything', 'type' => 'text'])->assertForbidden();
    }

    public function test_labels_group_the_work_and_come_back_off_it(): void
    {
        [$workspace, $owner] = $this->workspace();
        Sanctum::actingAs($owner);

        $tag = $this->postJson($this->suite('tags'), ['name' => 'Depot', 'app' => 'desk'])
            ->assertCreated()
            ->json('data.tag');

        $this->assertSame('depot', $tag['slug']);

        $first = $this->ticket('Second box left on the loading bay');
        $second = $this->ticket('Courier never scanned the parcel');
        $third = $this->ticket('Invoice query');

        $this->postJson($this->suite("tags/{$tag['id']}/attach"), ['subject' => 'ticket', 'id' => $first['id']])->assertCreated();
        $this->postJson($this->suite("tags/{$tag['id']}/attach"), ['subject' => 'ticket', 'id' => $second['id']])->assertCreated();

        // The same label twice on one record is one label.
        $again = $this->postJson($this->suite("tags/{$tag['id']}/attach"), ['subject' => 'ticket', 'id' => $first['id']])->assertCreated();

        $this->assertSame(2, $again->json('data.tag.used_on'));
        $this->assertCount(1, $this->getJson($this->suite('tags/on?subject=ticket&id='.$first['id']))->assertOk()->json('data.tags'));

        $catalogue = $this->getJson($this->suite('tags?app=desk'))->assertOk()->json('data.tags');

        $this->assertSame('Depot', $catalogue[0]['name']);
        $this->assertSame(2, $catalogue[0]['used_on']);

        $this->deleteJson($this->suite("tags/{$tag['id']}/detach"), ['subject' => 'ticket', 'id' => $first['id']])
            ->assertOk()
            ->assertJsonPath('data.removed', true);

        $this->assertCount(0, $this->getJson($this->suite('tags/on?subject=ticket&id='.$first['id']))->assertOk()->json('data.tags'));

        // Renaming is a spelling change, not a new label: the work stays marked.
        $this->patchJson($this->suite("tags/{$tag['id']}"), ['name' => 'Warehouse'])->assertOk();

        $this->assertSame([$second['id']], Tagging::query()
            ->where('tag_id', $tag['id'])
            ->pluck('subject_id')
            ->map(static fn ($id): int => (int) $id)
            ->all());

        // The one label answers both questions a workspace asks of it: which rows
        // a list shows, and whether a rule fires. A label is matched by the slug
        // it was stored under, so 'warehouse' finds the work marked 'Warehouse'.
        $marked = $this->postJson($this->suite('views'), [
            'subject' => 'ticket',
            'name' => 'Under the depot roof',
            'filters' => [['field' => 'tag', 'op' => 'eq', 'value' => 'warehouse']],
        ])->assertCreated()->json('data.view');

        $rows = $this->getJson($this->desk('tickets?status=all&view='.$marked['id']))->assertOk()->json('data');

        $this->assertSame([$second['number']], array_column($rows, 'number'));

        $this->assertContains('tag', $this->getJson($this->suite('views/columns?subject=ticket'))
            ->assertOk()
            ->json('data.reserved'));

        $watched = $this->postJson($this->suite('automations'), [
            'subject' => 'ticket',
            'name' => 'Labelled work gets a call',
            'trigger' => 'updated',
            'conditions' => [['field' => 'tag', 'op' => 'eq', 'value' => 'Warehouse']],
            'actions' => [['type' => 'log_activity', 'title' => 'Ring the depot', 'kind' => 'call']],
        ])->assertCreated()->json('data.automation');

        $this->patchJson($this->desk('tickets/'.$second['id']), ['priority' => 'high'])->assertOk();

        $this->assertSame(1, Activity::query()->where('title', 'Ring the depot')->count());

        // The detached one is not labelled, so the rule stays its hands off.
        $this->patchJson($this->desk('tickets/'.$first['id']), ['priority' => 'low'])->assertOk();

        $this->assertSame(1, Activity::query()->where('title', 'Ring the depot')->count());

        $this->assertSame(
            'applied',
            $this->getJson($this->suite("automations/{$watched['id']}/runs"))->assertOk()->json('data.runs')[0]['outcome'],
        );

        // A tag belongs to the workspace that wrote it.
        [, $stranger] = $this->workspace();
        Sanctum::actingAs($stranger);

        $this->getJson($this->suite('tags'))->assertOk()->assertJsonPath('data.tags', []);
        $this->deleteJson($this->suite("tags/{$tag['id']}"))->assertNotFound();

        Sanctum::actingAs($owner);

        $this->postJson($this->suite("tags/{$tag['id']}/attach"), ['subject' => 'ticket', 'id' => $third['id']])->assertCreated();
        $this->deleteJson($this->suite("tags/{$tag['id']}"))->assertOk();

        $this->assertSame(0, Tagging::query()->where('tag_id', $tag['id'])->count());
    }

    public function test_a_list_arranged_once_is_the_list_another_seat_opens(): void
    {
        [$workspace, $owner] = $this->workspace();
        Sanctum::actingAs($owner);

        $agent = $this->seat($workspace, SuiteMember::ROLE_AGENT);

        $hot = $this->ticket('Card machine down at the counter', 'urgent');
        $cool = $this->ticket('Ask about a second shelf', 'low');
        $warm = $this->ticket('Deliver on Sunday instead', 'high');

        $shared = $this->postJson($this->suite('views'), [
            'subject' => 'ticket',
            'name' => 'Everything but the quiet ones',
            'filters' => [['field' => 'priority', 'op' => 'in', 'value' => ['urgent', 'high']]],
            'sort_by' => 'priority',
            'sort_dir' => 'asc',
            'is_shared' => true,
        ])->assertCreated()->json('data.view');

        $mine = $this->postJson($this->suite('views'), [
            'subject' => 'ticket',
            'name' => 'My urgent watch',
            'filters' => [['field' => 'priority', 'op' => 'eq', 'value' => 'urgent']],
        ])->assertCreated()->json('data.view');

        // The queue honours the arrangement: two rows, and the sort the person set.
        $rows = $this->getJson($this->desk('tickets?status=all&view='.$shared['id']))->assertOk()->json('data');

        $this->assertSame([$warm['number'], $hot['number']], array_column($rows, 'number'));

        // An agent sees the shared list and nobody else's private one.
        Sanctum::actingAs($agent->user);

        $listed = $this->getJson($this->suite('views?subject=ticket'))->assertOk()->json('data.views');

        $this->assertSame(['Everything but the quiet ones'], array_column($listed, 'name'));
        $this->getJson($this->desk('tickets?status=all&view='.$mine['id']))->assertForbidden();

        // A list saved for a lead cannot filter tickets.
        $leadView = $this->postJson($this->suite('views'), ['subject' => 'lead', 'name' => 'Cold callers'])
            ->assertCreated()
            ->json('data.view');

        $this->getJson($this->desk('tickets?view='.$leadView['id']))->assertStatus(422);

        Sanctum::actingAs($owner);

        // A column that does not exist is refused where it is written, not at
        // the moment somebody opens the list.
        $this->postJson($this->suite('views'), [
            'subject' => 'ticket',
            'name' => 'Impossible list',
            'filters' => [['field' => 'password', 'op' => 'eq', 'value' => 'x']],
        ])->assertStatus(422);

        $this->assertSame('desc', $this->patchJson($this->suite('views/'.$shared['id']), ['sort_dir' => 'desc'])
            ->assertOk()
            ->json('data.view.sort_dir'));

        $rows = $this->getJson($this->desk('tickets?status=all&view='.$shared['id']))->assertOk()->json('data');

        $this->assertSame([$hot['number'], $warm['number']], array_column($rows, 'number'));
        $this->assertNotContains($cool['number'], array_column($rows, 'number'));

        $this->deleteJson($this->suite('views/'.$shared['id']))->assertOk();

        $this->getJson($this->desk('tickets?view='.$shared['id']))->assertNotFound();
    }

    public function test_a_rule_the_manager_wrote_hands_the_urgent_ones_over(): void
    {
        [$workspace, $owner] = $this->workspace();
        Sanctum::actingAs($owner);

        $agent = $this->seat($workspace, SuiteMember::ROLE_AGENT);

        $rule = $this->postJson($this->suite('automations'), [
            'subject' => 'ticket',
            'name' => 'Urgent goes to the floor',
            'trigger' => 'created',
            'conditions' => [['field' => 'priority', 'op' => 'eq', 'value' => 'urgent']],
            'actions' => [
                ['type' => 'set', 'field' => 'status', 'value' => 'in_progress'],
                ['type' => 'assign', 'member_id' => $agent->id],
                ['type' => 'add_tag', 'name' => 'Floor'],
                ['type' => 'log_activity', 'title' => 'Call the customer back', 'kind' => 'call', 'due_in_hours' => 4],
            ],
        ])->assertCreated()->json('data.automation');

        $this->assertSame('ticket', $rule['subject_type']);
        $this->assertSame('desk', $rule['app']);
        $this->assertStringContainsString('tag it Floor', (string) $rule['actions'][2]['reads_as']);

        $hot = $this->ticket('Fridge off overnight', 'urgent');

        $shown = $this->getJson($this->desk('tickets/'.$hot['id']))->assertOk()->json('data.ticket');

        $this->assertSame('in_progress', $shown['status']);
        $this->assertSame($agent->id, (int) $shown['assignee']['id']);
        $this->assertCount(1, $this->getJson($this->suite('tags/on?subject=ticket&id='.$hot['id']))->assertOk()->json('data.tags'));
        $this->assertCount(1, $this->getJson($this->suite('subjects/ticket/'.$hot['id'].'/trail'))->assertOk()->json('data'));

        // The quiet one is left alone, and the log says only the urgent was touched.
        $cool = $this->ticket('Ask about a second shelf', 'low');

        $this->assertNull($this->getJson($this->desk('tickets/'.$cool['id']))->assertOk()->json('data.ticket.assignee'));

        $runs = $this->getJson($this->suite("automations/{$rule['id']}/runs"))->assertOk()->json('data.runs');

        $this->assertCount(1, $runs);
        $this->assertSame('applied', $runs[0]['outcome']);
        $this->assertSame($hot['id'], $runs[0]['subject']['id']);
        $this->assertStringContainsString('assigned to seat', (string) $runs[0]['detail']);

        // Switching the rule off stops it on the next record, not the last one.
        $this->patchJson($this->suite('automations/'.$rule['id']), ['is_active' => false])->assertOk();

        $quiet = $this->ticket('Water pressure in the kitchen', 'urgent');

        $this->assertNull($this->getJson($this->desk('tickets/'.$quiet['id']))->assertOk()->json('data.ticket.assignee'));

        // A rule speaks for the workspace, so it is a manager's pen.
        Sanctum::actingAs($agent->user);

        $this->getJson($this->suite('automations?subject=ticket'))->assertForbidden();
        $this->postJson($this->suite('automations'), [
            'subject' => 'ticket',
            'name' => 'Something I made up',
            'actions' => [['type' => 'add_tag', 'name' => 'Mine']],
        ])->assertForbidden();
    }

    public function test_one_trail_carries_a_promise_whatever_app_it_belongs_to(): void
    {
        [$workspace, $owner] = $this->workspace();
        Sanctum::actingAs($owner);

        $agent = $this->seat($workspace, SuiteMember::ROLE_AGENT);
        $ticket = $this->ticket('Roof leak over the counter');
        $lead = $this->postJson($this->crm('leads'), ['name' => 'Shwe Nanda Mart', 'source' => 'walk_in'])
            ->assertCreated()
            ->json('data.lead');

        $onTicket = $this->postJson($this->suite('activities'), [
            'subject' => 'ticket',
            'id' => $ticket['id'],
            'kind' => 'task',
            'title' => 'Send the roofing man',
            'due_at' => now()->addHours(6)->toIso8601String(),
            'assigned_member_id' => $agent->id,
        ])->assertCreated()->json('data.activity');

        $this->assertSame('ticket', $onTicket['subject']['type']);
        $this->assertSame('desk', $onTicket['app']);

        $onLead = $this->postJson($this->suite('activities'), [
            'subject' => 'lead',
            'id' => $lead['id'],
            'kind' => 'call',
            'title' => 'Ask what shelving they need',
            'due_at' => now()->subDay()->toIso8601String(),
        ])->assertCreated()->json('data.activity');

        $this->assertSame('crm', $onLead['app']);

        $feed = $this->getJson($this->suite('activities?state=open&per_page=50'))->assertOk()->json('data');

        $this->assertContains($onTicket['id'], array_column($feed, 'id'));
        $this->assertContains($onLead['id'], array_column($feed, 'id'));

        // Naming an app narrows the trail to that app's records.
        $deskOnly = $this->getJson($this->suite('activities?app=desk&per_page=50'))->assertOk()->json('data');

        $this->assertSame([$onTicket['id']], array_column($deskOnly, 'id'));

        $summary = $this->getJson($this->suite('activities/summary'))->assertOk()->json('data');

        $this->assertGreaterThanOrEqual(2, $summary['total']);
        $this->assertGreaterThanOrEqual(1, $summary['overdue']);
        $this->assertSame(1, $summary['by_app']['crm'] ?? 0);

        // "Mine" is one seat's own queue: the work handed to the agent is the
        // agent's, and the promise nobody was given stays out of it.
        Sanctum::actingAs($agent->user);

        $mine = $this->getJson($this->suite('activities?mine=1'))->assertOk()->json('data');

        $this->assertSame([$onTicket['id']], array_column($mine, 'id'));

        Sanctum::actingAs($owner);

        $done = $this->postJson($this->suite('activities/'.$onTicket['id']).'/complete')->assertOk()->json('data.activity');

        $this->assertNotNull($done['done_at']);

        $this->postJson($this->suite('activities/'.$onTicket['id']).'/reopen')->assertOk()->assertJsonPath('data.activity.done_at', null);

        $this->postJson($this->suite('activities/'.$onTicket['id']).'/complete')->assertOk();
        $this->deleteJson($this->suite('activities/'.$onLead['id']))->assertOk();

        $this->assertSame(0, $this->getJson($this->suite('activities?app=crm'))->assertOk()->json('meta.total'));

        // A promise can only be kept against a record that is really here.
        $this->postJson($this->suite('activities'), [
            'subject' => 'ticket',
            'id' => 999999,
            'kind' => 'task',
            'title' => 'Nothing to do',
        ])->assertNotFound();

        Sanctum::actingAs($this->seat($workspace, SuiteMember::ROLE_VIEWER)->user);

        $this->getJson($this->suite('activities'))->assertOk();
        $this->postJson($this->suite('activities'), [
            'subject' => 'ticket',
            'id' => $ticket['id'],
            'kind' => 'note',
            'title' => 'A viewer writes',
        ])->assertForbidden();
    }

    public function test_a_report_reads_whichever_apps_it_is_pointed_at(): void
    {
        [$workspace, $owner] = $this->workspace();
        Sanctum::actingAs($owner);

        $this->ticket('Fridge off overnight', 'urgent');
        $this->ticket('Ask about a second shelf', 'low');

        $catalogue = $this->getJson($this->suite('reports'))->assertOk()->json('data.reports');
        $slugs = array_column($catalogue, 'slug');

        $this->assertContains('desk.tickets_by_status', $slugs);
        $this->assertContains('books.receivables', $slugs);
        $this->assertContains('suite.automation_runs', $slugs);

        $queue = $this->getJson($this->suite('reports/desk.tickets_by_status'))->assertOk()->json('data');

        $this->assertSame('desk.tickets_by_status', $queue['report']['slug']);
        $this->assertSame('Tickets by status', $queue['report']['title']);
        $this->assertGreaterThanOrEqual(2, $queue['totals']['tickets']);
        $this->assertContains('status', array_column($queue['report']['columns'], 'key'));

        // Books: an issued invoice that is not paid is owed, and says how late.
        $partyId = $this->party('Inn Dinn Cafe');

        $this->postJson($this->books('documents'), [
            'kind' => 'invoice',
            'party_id' => $partyId,
            'issue' => true,
            'due_date' => now()->subDays(4)->toDateString(),
            'items' => [['description' => 'Two shelves, installed', 'quantity' => 2, 'unit_price' => 45000]],
        ])->assertCreated();

        $owed = $this->getJson($this->suite('reports/books.receivables'))->assertOk()->json('data');

        $this->assertCount(1, $owed['rows']);
        $this->assertSame('Inn Dinn Cafe', $owed['rows'][0]['party']);
        $this->assertSame(90000, $owed['rows'][0]['balance']);
        $this->assertSame(4, $owed['rows'][0]['days_late']);

        $csv = $this->get($this->suite('reports/books.receivables/export'))->assertOk();

        $this->assertStringContainsString('text/csv', (string) $csv->headers->get('content-type'));
        $this->assertStringContainsString('Outstanding', $csv->getContent());
        $this->assertStringContainsString('Inn Dinn Cafe', $csv->getContent());

        $this->getJson($this->suite('reports/books.no_such_thing'))->assertNotFound();

        // A report is read with the floor of the app it comes from, so a viewer
        // may open the queue report — reading is what a shared book is for.
        Sanctum::actingAs($this->seat($workspace, SuiteMember::ROLE_VIEWER)->user);

        $this->getJson($this->suite('reports/desk.tickets_by_status'))->assertOk();

        // A report answers for the workspace the caller is sitting in: a stranger
        // gets their own empty book, never somebody else's numbers.
        [, $stranger] = $this->workspace();
        Sanctum::actingAs($stranger);

        $empty = $this->getJson($this->suite('reports/books.receivables'))->assertOk()->json('data');

        $this->assertSame([], $empty['rows']);
        $this->assertStringNotContainsString('Inn Dinn Cafe', (string) json_encode($empty));
    }

    /**
     * @return array{0: SuiteWorkspace, 1: User}
     */
    private function workspace(): array
    {
        $owner = User::factory()->create([
            'phone' => '0979000'.random_int(10000, 99999),
            'username' => 'primitives-'.uniqid(),
        ]);

        $workspace = SuiteWorkspace::query()->create([
            'name' => 'Teak Town Trading',
            'slug' => 'teak-town-'.uniqid(),
            'category' => 'retail',
            'owner_id' => $owner->id,
            'currency' => strtoupper((string) config('atutu.suite.currency', 'MMK')),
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
            'phone' => '0979'.random_int(1000000, 9999999),
            'username' => 'seat-'.uniqid(),
        ]);

        return SuiteMember::query()->create([
            'workspace_id' => $workspace->id,
            'user_id' => $user->id,
            'role' => $role,
            'status' => SuiteMember::STATUS_ACTIVE,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function ticket(string $subject, string $priority = 'medium'): array
    {
        return $this->postJson($this->desk('tickets'), [
            'subject' => $subject,
            'description' => 'Reported on the phone by the manager.',
            'priority' => $priority,
            'party_id' => $this->party('Riverboard Hotel'),
        ])->assertCreated()->json('data.ticket');
    }

    private function party(string $name): int
    {
        return (int) $this->postJson($this->books('parties'), [
            'kind' => 'customer',
            'name' => $name,
        ])->assertCreated()->json('data.party.id');
    }

    private function suite(string $path = ''): string
    {
        return '/api/v1/suite'.($path === '' ? '' : '/'.$path);
    }

    private function desk(string $path = ''): string
    {
        return '/api/v1/suite/desk'.($path === '' ? '' : '/'.$path);
    }

    private function books(string $path = ''): string
    {
        return '/api/v1/suite/accounting'.($path === '' ? '' : '/'.$path);
    }

    private function crm(string $path = ''): string
    {
        return '/api/v1/suite/crm'.($path === '' ? '' : '/'.$path);
    }

    private function assertFieldError(TestResponse $response, string $field): void
    {
        $response->assertUnprocessable();

        $details = (array) $response->json('error.details');
        $fields = isset($details['fields']) && is_array($details['fields']) ? $details['fields'] : $details;

        $this->assertArrayHasKey(
            $field,
            $fields,
            'Expected a complaint about '.$field.'; the response said '.json_encode($details),
        );
    }
}
