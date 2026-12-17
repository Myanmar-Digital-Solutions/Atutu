<?php

namespace Tests\Feature;

use App\Modules\Accounting\Models\Party;
use App\Modules\Authorization\Services\PermissionService;
use App\Modules\Crm\Models\Lead;
use App\Modules\Crm\Models\LeadHistory;
use App\Modules\Crm\Models\LeadSource;
use App\Modules\Crm\Models\LeadStatus;
use App\Modules\Crm\Services\LeadConfigService;
use App\Modules\Integrations\Models\ImportJob;
use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The leads half of CRM at the depth a sales team actually works at: a list that
 * filters, sorts and moves in bulk, a vocabulary each business sets for itself, a
 * number on every row, a trail behind every change, a duplicate that is refused
 * rather than guessed at, one conversion per lead — into a contact that may
 * already exist — and the whole thing arriving and leaving as a spreadsheet.
 *
 * The pipeline, the deal and the invoice a deal becomes are SuiteCrmTest's
 * business; nothing here re-tests them.
 */
class SuiteCrmLeadsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // A resolved permission is cached; a test that grants one must not be read
        // through the previous test's answer.
        Cache::flush();
    }

    public function test_a_lead_is_numbered_scored_and_leaves_a_trail(): void
    {
        [, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        $lead = $this->postJson($this->crm('leads'), [
            'first_name' => 'Thida',
            'last_name' => 'Aung',
            'company' => 'Golden Hill Jewellery',
            'email' => 'Thida@GoldenHill.Example',
            'phone' => '09-777-1234',
            'mobile' => '09 888 5678',
            'website' => 'https://goldenhill.example',
            'source' => 'exhibition',
            'industry' => 'Jewellery',
            'country' => 'Myanmar',
            'state' => 'Yangon',
            'city' => 'Hlaing',
            'address' => 'No. 12, Bogyoke Road',
            'rating' => 4,
            'employees' => 40,
            'annual_revenue' => 40000000,
            'value' => 1500000,
            'notes' => 'Wants a quote for silver bangles.',
        ])->assertCreated()->json('data.lead');

        $this->assertSame('LD-0001', $lead['number']);
        $this->assertSame('Thida Aung', $lead['name']);
        $this->assertSame('Thida', $lead['first_name']);
        $this->assertSame('thida@goldenhill.example', $lead['email']);
        $this->assertSame('097771234', $lead['phone']);
        $this->assertSame('098885678', $lead['mobile']);
        $this->assertSame('https://goldenhill.example', $lead['website']);
        $this->assertSame(4, $lead['rating']);
        $this->assertSame(1500000, $lead['value']);
        $this->assertSame(40000000, $lead['annual_revenue']);
        $this->assertSame(40, $lead['employees']);
        $this->assertSame('Hlaing', $lead['city']);
        $this->assertSame('ATT', $lead['currency']);
        $this->assertNull($lead['qualified_at']);
        $this->assertNull($lead['duplicate_of']);
        $this->assertNull($lead['owner']);
        $this->assertFalse($lead['is_converted']);

        // A contact, a company, a rating and a budget: the warmth has reasons.
        $this->assertGreaterThan(60, $lead['score']);

        $second = $this->postJson($this->crm('leads'), [
            'name' => 'U Myint',
            'source' => 'walk_in',
            'value' => 40000,
        ])->assertCreated()->json('data.lead');

        $this->assertSame('LD-0002', $second['number']);
        $this->assertLessThan($lead['score'], $second['score']);

        $this->patchJson($this->crm('leads/'.$lead['id']), ['status' => Lead::STATUS_QUALIFIED])
            ->assertOk()
            ->assertJsonPath('data.lead.status', Lead::STATUS_QUALIFIED);

        $detail = $this->getJson($this->crm('leads/'.$lead['id']))->assertOk()->json('data');
        $history = collect($detail['history']);

        $this->assertNotNull($detail['lead']['qualified_at']);
        $this->assertNull($detail['conversion']);
        $this->assertSame([], $detail['deals']);
        $this->assertSame((int) $lead['id'], $detail['trail']['id']);
        $this->assertNotEmpty($history->where('action', 'created')->all());

        $moved = $history->firstWhere('field', 'status');

        $this->assertNotNull($moved);
        $this->assertSame('New', $moved['from']);
        $this->assertSame('Qualified', $moved['to']);
        $this->assertSame('Status', $moved['field_label']);
        $this->assertSame($owner->name, $moved['actor']['name']);
        $this->assertNotNull($moved['at']);

        // Notes are prose a seller edits; diffing them writes a trail nobody reads.
        $this->assertNotContains('notes', $history->pluck('field')->filter()->values()->all());
    }

    public function test_the_vocabulary_belongs_to_the_workspace(): void
    {
        [$workspace, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        $options = $this->getJson($this->crm('leads/options'))->assertOk()->json('data');

        $this->assertSame('New', collect($options['statuses'])->firstWhere('key', 'new')['label']);
        $this->assertContains('converted', array_column($options['statuses'], 'key'));
        $this->assertContains('exhibition', array_column($options['sources'], 'key'));
        $this->assertContains('Trade show', array_column($options['sources'], 'label'));
        $this->assertContains('score', $options['sortable']);
        $this->assertSame('ATT', $options['currency']);
        $this->assertContains('owner', $options['import_columns']);
        $this->assertNotEmpty($options['owners']);

        // The rows appear the first time a workspace reads them, rather than in a
        // migration that fans defaults out over every business on the platform.
        $this->assertSame(
            count(LeadConfigService::STATUSES),
            LeadStatus::query()->where('workspace_id', $workspace->id)->count(),
        );

        $status = $this->postJson($this->crm('leads/settings/status'), [
            'key' => 'negotiating',
            'label' => 'Negotiating prices',
            'color' => 'amber',
            'is_workable' => true,
        ])->assertCreated()->json('data.setting');

        $this->assertTrue($status['is_workable']);
        $this->assertSame(7, $status['position']);
        $this->assertSame(0, $status['leads']);
        $this->assertFalse($status['is_system']);
        $this->assertTrue($status['is_active']);

        // Two spellings of one meaning is how a funnel starts double-counting.
        $this->assertFieldError($this->postJson($this->crm('leads/settings/status'), [
            'key' => 'negotiating_again',
            'label' => 'Negotiating Prices',
        ]), 'label');

        // A source is a name and a colour: the key is read off the words, and the
        // workable flag belongs to statuses only.
        $source = $this->postJson($this->crm('leads/settings/source'), [
            'label' => 'Carrier pigeon',
            'is_workable' => true,
        ])->assertCreated()->json('data.setting');

        $this->assertSame('carrier_pigeon', $source['key']);
        $this->assertArrayNotHasKey('is_workable', $source);

        $pda = $this->postJson($this->crm('leads/settings/source'), [
            'key' => 'PDA capture',
            'label' => 'Handheld capture',
        ])->assertCreated()->json('data.setting');

        $this->assertSame('pda_capture', $pda['key']);

        // The words on a value belong to this workspace; the key it is filed under
        // belongs to every lead already carrying it. So a rename moves the label,
        // and a renamed key is refused rather than quietly dropping those leads out
        // of every filter and report that reads the old one.
        $renamed = $this->patchJson($this->crm('leads/settings/source/'.$pda['id']), [
            'label' => 'Counter capture',
        ])->assertOk()->json('data.setting');

        $this->assertSame('Counter capture', $renamed['label']);
        $this->assertSame('pda_capture', $renamed['key']);

        $this->assertFieldError($this->patchJson($this->crm('leads/settings/source/'.$pda['id']), [
            'label' => 'Counter capture',
            'key' => 'counter_capture',
        ]), 'key');

        $this->assertFieldError($this->postJson($this->crm('leads/settings/source'), [
            'label' => 'x',
        ]), 'label');

        $this->assertFieldError($this->postJson($this->crm('leads/settings/source'), [
            'label' => 'Handheld captures',
            'key' => 'website',
        ]), 'key');

        $lead = $this->postJson($this->crm('leads'), [
            'name' => 'Nay Mo',
            'source' => 'referral',
            'status' => 'negotiating',
        ])->assertCreated()->json('data.lead');

        $this->assertSame('negotiating', $lead['status']);
        $this->assertSame('Negotiating prices', collect(
            $this->getJson($this->crm('leads/settings'))->assertOk()->json('data.statuses'),
        )->firstWhere('key', 'negotiating')['label']);

        // A value a lead still wears is switched off, never deleted: the list it
        // came from has to keep reading correctly on the records that used it.
        $retired = $this->deleteJson($this->crm('leads/settings/status/'.$status['id']))->assertOk()->json('data.setting');

        $this->assertFalse($retired['is_active']);
        $this->assertSame(1, $retired['leads']);
        $this->assertDatabaseHas('crm_lead_statuses', ['id' => $status['id']], 'business');

        $this->assertFieldError($this->postJson($this->crm('leads'), [
            'name' => 'Too late for that',
            'source' => 'referral',
            'status' => 'negotiating',
        ]), 'status');

        // Converted is how a lead stops being a lead; it cannot be switched off.
        $this->assertFieldError(
            $this->deleteJson($this->crm('leads/settings/status/'.$this->statusId($workspace, 'converted'))),
            'status',
        );

        // The order a picklist reads in is the order the work is walked in, and a
        // request naming two values moves those two rather than restarting the list.
        $reordered = $this->postJson($this->crm('leads/settings/source/reorder'), [
            'keys' => ['walk_in', 'referral'],
        ])->assertOk()->json('data.source');

        $this->assertSame(
            ['walk_in', 'referral', 'website', 'google'],
            array_slice(array_column($reordered, 'key'), 0, 4),
        );
        $this->assertCount(count(LeadConfigService::SOURCES) + 2, $reordered);
        $this->assertSame(range(1, count($reordered)), array_column($reordered, 'position'));

        $this->assertFieldError($this->postJson($this->crm('leads/settings/status/reorder'), [
            'keys' => ['no_such_status'],
        ]), 'keys');
    }

    public function test_a_second_copy_of_a_name_is_refused_or_parked(): void
    {
        [, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        $first = $this->postJson($this->crm('leads'), [
            'name' => 'Thida Aung',
            'company' => 'Golden Hill Jewellery',
            'email' => 'thida@goldenhill.example',
            'phone' => '097771234',
            'source' => 'website',
        ])->assertCreated()->json('data.lead');

        // The same number, written the way a phone writes it, is the same lead.
        $clash = $this->postJson($this->crm('leads'), [
            'name' => 'Thida Aung',
            'company' => 'Golden Hill Jewellery',
            'phone' => '+95 9 777 1234',
            'source' => 'referral',
        ])->assertStatus(422);

        $this->assertStringContainsString($first['number'], $clash->json('error.details.email.0'));
        $this->assertStringContainsString('allow_duplicate', $clash->json('error.details.email.0'));
        $this->assertSame(1, Lead::query()->count());

        // Editing an unrelated field of the original never trips the check.
        $this->patchJson($this->crm('leads/'.$first['id']), ['notes' => 'Called back on Tuesday.'])
            ->assertOk()
            ->assertJsonPath('data.lead.notes', 'Called back on Tuesday.');

        // Two Thida Aungs in Yangon is not a coincidence, so the seller may say so.
        $other = $this->postJson($this->crm('leads'), [
            'name' => 'Thida Aung',
            'company' => 'Golden Hill Jewellery',
            'email' => 'thida.aung@other.example',
            'phone' => '+95 9 777 1234',
            'source' => 'referral',
            'allow_duplicate' => true,
        ])->assertCreated()->json('data.lead');

        $this->assertNotSame($first['id'], $other['id']);

        // A saved pair keeps saying so, so the screen can warn before a save.
        $this->assertSame(
            [$first['id']],
            array_column($this->getJson($this->crm('leads/'.$other['id']))->assertOk()->json('data.possible_duplicates'), 'id'),
        );

        $parked = $this->postJson($this->crm('leads/'.$other['id'].'/duplicate'), [
            'duplicate_of_lead_id' => $first['id'],
        ])->assertOk()->json('data.lead');

        $this->assertSame(Lead::STATUS_DUPLICATE, $parked['status']);
        $this->assertSame($first['id'], $parked['duplicate_of']);
        $this->assertTrue(LeadHistory::query()
            ->where('lead_id', $other['id'])
            ->where('action', 'marked_duplicate')
            ->exists());

        // A parked lead is no longer work, so it leaves the queue.
        $this->assertNotContains(
            $parked['id'],
            array_column($this->getJson($this->crm('leads'))->assertOk()->json('data'), 'id'),
        );

        // A lead that is already a contact is not a copy of anything.
        $this->postJson($this->crm('leads/'.$first['id'].'/convert'), ['create_deal' => false])->assertOk();

        $this->assertFieldError($this->postJson($this->crm('leads/'.$first['id'].'/duplicate'), [
            'duplicate_of_lead_id' => $other['id'],
        ]), 'lead');

        $this->assertFieldError($this->postJson($this->crm('leads/'.$other['id'].'/duplicate'), [
            'duplicate_of_lead_id' => $other['id'],
        ]), 'duplicate_of_lead_id');
    }

    public function test_conversion_joins_the_contact_that_already_exists(): void
    {
        [$workspace, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        $partyId = (int) $this->postJson('/api/v1/suite/accounting/parties', [
            'kind' => 'customer',
            'name' => 'Bago Rice Mill',
        ])->assertCreated()->json('data.party.id');

        $leadId = (int) $this->postJson($this->crm('leads'), [
            'name' => 'Sayar U Myo',
            'company' => 'Bago Rice Mill',
            'source' => 'referral',
            'status' => Lead::STATUS_QUALIFIED,
            'value' => 90000,
        ])->assertCreated()->json('data.lead.id');

        $converted = $this->postJson($this->crm('leads/'.$leadId.'/convert'), [
            'party_id' => $partyId,
            'deal_name' => 'Basmati order',
        ])->assertOk()->json('data');

        $this->assertSame(Lead::STATUS_CONVERTED, $converted['lead']['status']);
        $this->assertTrue($converted['lead']['is_converted']);
        $this->assertSame($partyId, $converted['lead']['party_id']);
        $this->assertSame($partyId, $converted['party']['id']);
        $this->assertSame('Bago Rice Mill', $converted['party']['name']);
        $this->assertSame($partyId, $converted['deal']['party']['id']);
        $this->assertSame('Basmati order', $converted['deal']['name']);
        $this->assertSame(90000, $converted['deal']['amount']);
        $this->assertSame($leadId, $converted['deal']['lead']['id']);
        $this->assertSame($partyId, $converted['conversion']['party_id']);
        $this->assertNotNull($converted['conversion']['deal_id']);
        $this->assertSame($owner->name, $converted['conversion']['by']['name']);

        // One contact, however many names the shop captured on the way.
        $this->assertSame(1, Party::query()->where('workspace_id', $workspace->id)->count());

        $detail = $this->getJson($this->crm('leads/'.$leadId))->assertOk()->json('data');

        $this->assertSame('Joined to existing contact', collect($detail['history'])
            ->firstWhere('action', 'converted')['notes']);
        $this->assertSame([], $detail['possible_duplicates']);
        $this->assertCount(1, $detail['deals']);

        // A second conversion is refused rather than repeated, and adds no contact.
        $this->assertFieldError($this->postJson($this->crm('leads/'.$leadId.'/convert'), []), 'lead');
        $this->assertSame(1, Party::query()->where('workspace_id', $workspace->id)->count());
        $this->assertFieldError($this->patchJson($this->crm('leads/'.$leadId), ['status' => 'new']), 'status');

        // A contact in another business is not a contact at all.
        $foreign = $this->postJson($this->crm('leads'), [
            'name' => 'Another enquiry',
            'source' => 'website',
            'status' => Lead::STATUS_QUALIFIED,
        ])->assertCreated()->json('data.lead');

        $this->assertFieldError($this->postJson($this->crm('leads/'.$foreign['id'].'/convert'), [
            'party_id' => 4242,
        ]), 'party_id');

        $this->assertSame(Lead::STATUS_QUALIFIED, Lead::query()->find($foreign['id'])->status);
    }

    public function test_a_list_filters_sorts_pages_and_moves_in_bulk(): void
    {
        [$workspace, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        $agent = $this->seat($workspace, 'agent');

        $warm = $this->postJson($this->crm('leads'), [
            'name' => 'Warm caller',
            'company' => 'Teak Town Timber',
            'email' => 'warm@timber.example',
            'phone' => '09 555 1000',
            'source' => 'phone',
            'status' => Lead::STATUS_QUALIFIED,
            'value' => 500000,
            'rating' => 5,
            'country' => 'Myanmar',
        ])->assertCreated()->json('data.lead');

        $cold = $this->postJson($this->crm('leads'), [
            'name' => 'Cold walk-in',
            'source' => 'walk_in',
            'status' => Lead::STATUS_UNQUALIFIED,
            'country' => 'Thailand',
        ])->assertCreated()->json('data.lead');

        // A lost cause and a name worth calling are not the same queue.
        $listed = $this->getJson($this->crm('leads'))->assertOk();
        $ids = static fn (TestResponse $response): array => array_column($response->json('data'), 'id');

        $this->assertSame([$warm['id']], $ids($listed));
        $this->assertSame('workable', $listed->json('meta.status'));
        $this->assertSame(1, $listed->json('meta.total'));
        $this->assertSame(1, $listed->json('meta.counts.qualified'));
        $this->assertSame(1, $listed->json('meta.counts.unqualified'));
        $this->assertSame(0, $listed->json('meta.counts.trashed'));
        $this->assertContains(Lead::STATUS_QUALIFIED, $listed->json('meta.workable'));
        $this->assertNotContains(Lead::STATUS_DUPLICATE, $listed->json('meta.workable'));

        $this->assertSame([$cold['id'], $warm['id']], $ids($this->getJson($this->crm('leads?status=all'))));
        $this->assertSame([$cold['id']], $ids($this->getJson($this->crm('leads?status=unqualified'))));
        $this->assertSame([$warm['id']], $ids($this->getJson($this->crm('leads?q=timber'))));
        $this->assertSame([$cold['id']], $ids($this->getJson($this->crm('leads?status=all&q=LD-0002'))));
        $this->assertSame([$warm['id']], $ids($this->getJson($this->crm('leads?min_score=40&country=Myanmar'))));
        $this->assertSame([$warm['id']], $ids($this->getJson($this->crm('leads?source=phone&min_rating=4'))));
        $this->assertSame([$cold['id']], $ids($this->getJson($this->crm('leads?status=all&source=walk_in'))));
        $this->assertSame(
            [$cold['id'], $warm['id']],
            $ids($this->getJson($this->crm('leads?status=all&created_from='.now()->toDateString()))),
        );
        $this->assertSame([], $ids($this->getJson($this->crm('leads?status=all&created_from='.now()->addWeek()->toDateString()))));
        $this->assertSame(
            [$cold['id'], $warm['id']],
            $ids($this->getJson($this->crm('leads?status=all&sort=name&direction=asc'))),
        );
        $this->assertSame([$warm['id'], $cold['id']], $ids($this->getJson($this->crm('leads?status=all&sort=value'))));
        $this->assertCount(2, $ids($this->getJson($this->crm('leads?status=all&owner=none'))));
        $this->assertCount(1, $ids($this->getJson($this->crm('leads?status=all&per_page=1'))));
        $this->assertTrue($this->getJson($this->crm('leads?status=all&per_page=1'))->json('meta.has_more'));

        // A `%` typed into a search box is a character, not a wildcard.
        $this->assertSame([], $ids($this->getJson($this->crm('leads?q='.urlencode('%Ti%')))));

        $this->assertFieldError($this->getJson($this->crm('leads?status=nonsense')), 'status');
        $this->assertFieldError($this->getJson($this->crm('leads?sort=notes')), 'sort');
        $this->assertFieldError($this->getJson($this->crm('leads?min_score=400')), 'min_score');

        $bulk = $this->postJson($this->crm('leads/bulk/update'), [
            'ids' => [$warm['id'], $cold['id'], 99999],
            'owner_member_id' => $agent->id,
            'source' => 'referral',
        ])->assertOk()->json('data');

        // An id that is not this workspace's is reported, not quietly skipped.
        $this->assertSame(2, $bulk['updated']);
        $this->assertSame([99999], array_column($bulk['failed'], 'id'));
        $this->assertStringContainsString('99999', (string) json_encode($bulk['failed']));

        $assigned = $this->getJson($this->crm('leads?status=all&owner_member_id='.$agent->id))->assertOk()->json('data');

        $this->assertCount(2, $assigned);
        $this->assertSame([$agent->id, $agent->id], array_map(static fn (array $lead): int => $lead['owner']['id'], $assigned));
        $this->assertSame([], $ids($this->getJson($this->crm('leads?status=all&owner=none'))));

        $this->patchJson($this->crm('leads/'.$warm['id']).'/owner', [
            'owner_member_id' => $this->memberId($workspace, $owner),
        ])->assertOk()->assertJsonPath('data.lead.owner.name', $owner->name);

        $this->assertSame([$warm['id']], $ids($this->getJson($this->crm('leads?owner=me'))));
        $this->assertNotNull(Lead::query()->find($warm['id'])->history()->where('action', 'assigned')->first());

        // A bulk move re-files leads; it does not re-price or re-name them.
        $this->assertFieldError($this->postJson($this->crm('leads/bulk/update'), [
            'ids' => [$warm['id']],
            'notes' => 'Not a bulk field',
        ]), 'attributes');

        $deleted = $this->postJson($this->crm('leads/bulk/delete'), ['ids' => [$cold['id']]])->assertOk()->json('data');

        $this->assertSame(1, $deleted['deleted']);
        $this->assertSame([$cold['id']], $ids($this->getJson($this->crm('leads?status=trashed'))));
        $this->assertNotContains($cold['id'], $ids($this->getJson($this->crm('leads?status=all'))));
        $this->assertSame(1, $this->getJson($this->crm('leads'))->assertOk()->json('meta.counts.trashed'));

        $this->postJson($this->crm('leads/'.$cold['id'].'/restore'), [])->assertOk();

        $this->assertContains($cold['id'], $ids($this->getJson($this->crm('leads?status=all'))));
        $this->assertSame(0, $this->getJson($this->crm('leads'))->assertOk()->json('meta.counts.trashed'));

        $this->assertFieldError($this->postJson($this->crm('leads/bulk/delete'), ['ids' => []]), 'ids');

        // Deleting one lead is its own call, and the trail survives it.
        $this->deleteJson($this->crm('leads/'.$cold['id']))->assertOk();

        $this->assertSame(
            'Cold walk-in',
            LeadHistory::query()->where('lead_id', $cold['id'])->where('action', 'deleted')->value('notes'),
        );
        $this->assertNotEmpty(LeadHistory::query()->where('lead_id', $cold['id'])->pluck('action')->all());
    }

    public function test_the_score_can_be_run_over_the_whole_list_again(): void
    {
        [, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        $live = $this->postJson($this->crm('leads'), [
            'name' => 'Warm again',
            'source' => 'phone',
        ])->assertCreated()->json('data.lead');

        $gone = $this->postJson($this->crm('leads'), [
            'name' => 'Already a customer',
            'source' => 'website',
            'status' => Lead::STATUS_QUALIFIED,
        ])->assertCreated()->json('data.lead');

        $this->postJson($this->crm('leads/'.$gone['id']).'/convert', ['create_deal' => false])->assertOk();

        // Both rows are pushed to a nonsense score, so the run has something to fix
        // and the converted one shows whether it was left alone.
        Lead::query()->whereIn('id', [$live['id'], $gone['id']])->update(['score' => 1]);

        $rescored = $this->postJson($this->crm('leads/rescore'), [])->assertOk()->json('data');

        $this->assertSame(1, $rescored['rescored']);
        $this->assertGreaterThan(1, (int) Lead::query()->find($live['id'])->score);
        $this->assertSame(1, (int) Lead::query()->find($gone['id'])->score);
    }

    public function test_leads_arrive_and_leave_as_a_spreadsheet(): void
    {
        Storage::fake('local');

        [$workspace, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        $agent = $this->seat($workspace, 'agent');

        $template = $this->get($this->crm('leads/import/template'))->assertOk()->getContent();

        $this->assertStringStartsWith('name,first_name,last_name,company', $template);
        $this->assertCount(2, $this->lines($template));
        $this->assertStringContainsString('Trade show', $template);
        $this->assertStringContainsString('Thida Aung', $template);

        $sheet = implode("\n", [
            'Name,Company,Email,Phone,Source,Status,Value,Owner,Website,Notes',
            'Daw Khin,Teak House,daw.khin@teak.example,09 300 1111,Trade show,Qualified,"1,200,000",'.$agent->user->name.',https://teak.example,Met at the fair',
            'U Ba,Gold Leaf,u.ba@gold.example,09 300 2222,Website,New,50000,,',
            ',No name at all,whoever@example.com,09 300 3333,Website,New,10,,',
            'Missing Channel,Skip,missing@channel.example,09 300 4444,Carrier pigeon,New,10,,',
            'Daw Khin,Teak House,daw.khin@teak.example,09 300 1111,Referral,New,10,,',
        ])."\n";

        $result = $this->postJson($this->crm('leads/import'), [
            'file' => UploadedFile::fake()->createWithContent('trade-show.csv', $sheet),
        ])->assertCreated()->json('data');

        $this->assertSame(5, $result['total_rows']);
        $this->assertSame(2, $result['created']);
        $this->assertSame(0, $result['updated']);
        $this->assertSame(3, $result['failed']);
        $this->assertSame([4, 5, 6], array_column($result['errors'], 'row'));
        $this->assertFalse($result['truncated']);
        $this->assertStringContainsString('name', $result['errors'][0]['reason']);
        $this->assertStringContainsString('source', $result['errors'][1]['reason']);
        $this->assertStringContainsString('LD-0001', $result['errors'][2]['reason']);

        $imported = collect($this->getJson($this->crm('leads?status=all'))->assertOk()->json('data'))->keyBy('name');

        $this->assertSame('exhibition', $imported['Daw Khin']['source']);
        $this->assertSame(Lead::STATUS_QUALIFIED, $imported['Daw Khin']['status']);
        $this->assertSame(1200000, $imported['Daw Khin']['value']);
        $this->assertSame($agent->id, $imported['Daw Khin']['owner']['id']);
        $this->assertSame('https://teak.example', $imported['Daw Khin']['website']);
        $this->assertSame('LD-0001', $imported['Daw Khin']['number']);
        $this->assertGreaterThan($imported['U Ba']['score'], $imported['Daw Khin']['score']);

        $job = ImportJob::query()->where('workspace_id', $workspace->id)->latest('id')->first();

        $this->assertNotNull($job);
        $this->assertSame('completed', $job->status);
        $this->assertSame('lead', $job->subject_type);
        $this->assertSame(5, (int) $job->total_rows);
        $this->assertSame(2, (int) $job->processed_rows);
        $this->assertSame(3, (int) $job->failed_rows);
        $this->assertCount(3, $job->error_report);
        Storage::disk('local')->assertExists((string) $job->file_path);

        // The same sheet again, this time saying the names are the same people.
        $again = $this->postJson($this->crm('leads/import'), [
            'file' => UploadedFile::fake()->createWithContent(
                'trade-show-2.csv',
                implode("\n", [
                    'Name,Company,Email,Phone,Source,Status,Value,Notes',
                    'Daw Khin,Teak House,daw.khin@teak.example,09 300 1111,Referral,Qualified,2000000,Followed up after the fair.',
                ])."\n",
            ),
            'update_existing' => true,
        ])->assertCreated()->json('data');

        $this->assertSame(1, $again['total_rows']);
        $this->assertSame(0, $again['created']);
        $this->assertSame(1, $again['updated']);
        $this->assertSame(0, $again['failed']);

        $refreshed = collect($this->getJson($this->crm('leads?status=all'))->assertOk()->json('data'))
            ->firstWhere('name', 'Daw Khin');

        $this->assertSame(2000000, $refreshed['value']);
        $this->assertSame('referral', $refreshed['source']);
        $this->assertSame('LD-0001', $refreshed['number']);
        $this->assertSame(2, Lead::query()->where('workspace_id', $workspace->id)->count());

        // Without that instruction, a duplicate row is reported and left alone: an
        // import must not move a lead somebody else is working.
        $without = $this->postJson($this->crm('leads/import'), [
            'file' => UploadedFile::fake()->createWithContent(
                'trade-show-3.csv',
                implode("\n", [
                    'Name,Company,Email,Phone,Source',
                    'Daw Khin,Teak House,daw.khin@teak.example,09 300 1111,Referral',
                ])."\n",
            ),
        ])->assertCreated()->json('data');

        $this->assertSame(0, $without['created']);
        $this->assertSame(1, $without['failed']);
        $this->assertSame(1, ImportJob::query()->where('workspace_id', $workspace->id)->where('status', 'failed')->count());

        // The file says exactly what the screen showed.
        $lines = $this->lines($this->get($this->crm('leads/export?status=all'))->assertOk()->getContent());

        $this->assertSame(
            'number,name,first_name,last_name,company,email,phone,mobile,website,source,status,industry,country,'
            .'state,city,address,rating,score,employees,annual_revenue,value,currency,notes,owner,created_at',
            $lines[0],
        );
        $this->assertCount(3, $lines);
        $this->assertStringContainsString('U Ba', $lines[1]);
        $this->assertStringContainsString('Gold Leaf', $lines[1]);
        $this->assertStringContainsString('LD-0001', $lines[2]);
        $this->assertStringContainsString($agent->user->name, $lines[2]);
        $this->assertStringContainsString('Followed up after the fair.', $lines[2]);

        // An export honours the filters it was handed, including the search.
        $this->assertCount(3, $this->lines($this->get($this->crm('leads/export'))->assertOk()->getContent()));
        $this->assertCount(2, $this->lines($this->get($this->crm('leads/export?status=all&q='.urlencode('U Ba')))->assertOk()->getContent()));
        $this->assertCount(2, $this->lines($this->get($this->crm('leads/export?status=all&source=website'))->assertOk()->getContent()));

        // A threshold above the ceiling the score can hold is refused, not
        // silently read as "everything"; a real one cuts the file down to size.
        $this->getJson($this->crm('leads/export?min_score=1000'))->assertStatus(422);

        $scores = collect($this->getJson($this->crm('leads?status=all'))->assertOk()->json('data'))
            ->pluck('score')->sort()->values();

        $this->assertCount(2, $this->lines($this->get($this->crm('leads/export?status=all&min_score='.$scores[1]))->assertOk()->getContent()));

        $this->assertDatabaseHas('export_jobs', [
            'workspace_id' => $workspace->id,
            'subject_type' => 'lead',
            'format' => 'csv',
            'row_count' => 2,
        ], 'business');

        // A sheet with no rows in it is refused before a job is written, so nothing
        // is left sitting in 'processing' with no run ever coming for it.
        $this->assertFieldError($this->postJson($this->crm('leads/import'), [
            'file' => UploadedFile::fake()->createWithContent('empty.csv', "Name,Company\n"),
        ]), 'file');

        $this->assertSame(3, ImportJob::query()->where('workspace_id', $workspace->id)->count());
        $this->assertSame(0, ImportJob::query()->where('status', 'processing')->count());
    }

    public function test_a_workspace_can_narrow_who_does_what(): void
    {
        [$workspace, $owner] = $this->workspace();
        $agent = $this->seat($workspace, 'agent');
        $manager = $this->seat($workspace, 'manager');
        $permissions = app(PermissionService::class);

        // The keys a workspace narrows on have to exist before they can be granted:
        // this is what the catalogue seeder does on a live install.
        $permissions->syncCatalogue();

        Sanctum::actingAs($agent->user);

        $lead = $this->postJson($this->crm('leads'), [
            'name' => 'Anything at all',
            'source' => 'website',
            'status' => Lead::STATUS_QUALIFIED,
        ])->assertCreated()->json('data.lead');

        // Nothing configured yet: the seat floors the app already declares hold, so
        // an agent keeps doing exactly what they did before these keys existed.
        $this->patchJson($this->crm('leads/'.$lead['id']), ['notes' => 'called back'])->assertOk();
        $this->postJson($this->crm('leads/'.$lead['id'].'/convert'), ['create_deal' => false])->assertOk();

        Sanctum::actingAs($manager->user);

        $permissions->grant($workspace, 'crm', 'manager', 'leads.edit');

        // Once a workspace grants a key to one role, the roles without one lose it.
        Sanctum::actingAs($agent->user);

        $this->patchJson($this->crm('leads/'.$lead['id']), ['notes' => 'still mine?'])->assertForbidden()
            ->assertJsonPath('error.message', 'Your workspace does not allow you to edit a lead.');

        // Reading and handing over are untouched by a grant on editing.
        $this->getJson($this->crm('leads/'.$lead['id']))->assertOk();
        $this->patchJson($this->crm('leads/'.$lead['id']).'/owner', ['owner_member_id' => $agent->id])->assertOk();

        // ...until the seat is individually lifted, which beats the matrix.
        Sanctum::actingAs($manager->user);
        $permissions->override($workspace, $agent, 'crm', 'leads.edit', 'allow');

        Sanctum::actingAs($agent->user);

        $this->patchJson($this->crm('leads/'.$lead['id']), ['notes' => 'lifted for this seat'])->assertOk();

        // A denial on one seat beats that seat's role grant.
        Sanctum::actingAs($manager->user);
        $permissions->override($workspace, $manager, 'crm', 'leads.export', 'deny');

        $this->get($this->crm('leads/export'))->assertForbidden();

        Sanctum::actingAs($owner);

        // The owner is never locked out of their own business, and the keys that
        // were never configured still fall back to the seat floors.
        $this->get($this->crm('leads/export'))->assertOk();
        $this->deleteJson($this->crm('leads/'.$lead['id']))->assertOk();
        $this->postJson($this->crm('leads/'.$lead['id'].'/restore'), [])->assertOk();

        // A viewer reads but never writes, configured or not.
        $viewer = $this->seat($workspace, 'viewer');

        Sanctum::actingAs($viewer->user);

        $this->getJson($this->crm('leads'))->assertOk();
        $this->getJson($this->crm('leads/options'))->assertOk();
        $this->postJson($this->crm('leads'), ['name' => 'Nope', 'source' => 'website'])->assertForbidden();
        $this->getJson($this->crm('leads/settings'))->assertForbidden();
        $this->postJson($this->crm('leads/settings/status'), ['label' => 'Anything'])->assertForbidden();
        $this->postJson($this->crm('leads/rescore'), [])->assertForbidden();
        $this->postJson($this->crm('leads/bulk/delete'), ['ids' => [$lead['id']]])->assertForbidden();
    }

    public function test_none_of_the_new_lead_doorways_read_into_another_business(): void
    {
        [$workspace, $owner] = $this->workspace();
        [$other, $otherOwner] = $this->workspace();

        Sanctum::actingAs($owner);

        $leadId = (int) $this->postJson($this->crm('leads'), [
            'name' => 'Mine only',
            'company' => 'Only Here',
            'email' => 'mine@only.example',
            'phone' => '09 444 5555',
            'source' => 'website',
        ])->assertCreated()->json('data.lead.id');

        Sanctum::actingAs($otherOwner);

        $this->getJson($this->crm('leads/'.$leadId))->assertNotFound();
        $this->patchJson($this->crm('leads/'.$leadId), ['rating' => 3])->assertNotFound();
        $this->deleteJson($this->crm('leads/'.$leadId))->assertNotFound();
        $this->postJson($this->crm('leads/'.$leadId.'/restore'), [])->assertNotFound();
        $this->postJson($this->crm('leads/'.$leadId.'/convert'), [])->assertNotFound();
        $this->postJson($this->crm('leads/'.$leadId.'/duplicate'), ['duplicate_of_lead_id' => 1])->assertNotFound();
        $this->patchJson($this->crm('leads/'.$leadId).'/owner', ['owner_member_id' => 1])->assertNotFound();

        $own = $this->postJson($this->crm('leads'), [
            'name' => 'Mine only',
            'company' => 'Only Here',
            'email' => 'mine@only.example',
            'phone' => '09 444 5555',
            'source' => 'website',
        ])->assertCreated()->json('data.lead');

        // The identical details are not the same lead, and the numbering starts
        // again here: a duplicate check belongs to one business, never the platform.
        $this->assertSame('LD-0001', $own['number']);
        $this->assertSame([], $this->getJson($this->crm('leads/'.$own['id']))->assertOk()->json('data.possible_duplicates'));

        $bulk = $this->postJson($this->crm('leads/bulk/update'), [
            'ids' => [$leadId, $own['id']],
            'rating' => 4,
        ])->assertOk()->json('data');

        $this->assertSame(1, $bulk['updated']);
        $this->assertSame([$leadId], array_column($bulk['failed'], 'id'));
        $this->assertSame(0, $this->postJson($this->crm('leads/bulk/delete'), ['ids' => [$leadId]])
            ->assertOk()
            ->json('data.deleted'));

        // Each business gets its own vocabulary rows, and one workspace's settings
        // call cannot reorder another's pipeline.
        $this->assertSame(count(LeadConfigService::SOURCES), LeadSource::query()->where('workspace_id', $other->id)->count());
        $this->assertSame(count(LeadConfigService::STATUSES), LeadStatus::query()->where('workspace_id', $workspace->id)->count());
        $this->assertSame([], array_values(array_intersect(
            LeadStatus::query()->where('workspace_id', $workspace->id)->pluck('id')->all(),
            LeadStatus::query()->where('workspace_id', $other->id)->pluck('id')->all(),
        )));

        $reordered = $this->postJson($this->crm('leads/settings/status/reorder'), [
            'keys' => ['new'],
        ])->assertOk()->json('data.status');

        $this->assertSame('new', $reordered[0]['key']);
        $this->assertCount(count(LeadConfigService::STATUSES), $reordered);

        // A lead cannot be parked against another business's lead.
        $this->postJson($this->crm('leads/'.$own['id'].'/duplicate'), [
            'duplicate_of_lead_id' => $leadId,
        ])->assertNotFound();

        $this->assertSame(
            0,
            Lead::query()->where('workspace_id', $other->id)->where('status', Lead::STATUS_DUPLICATE)->count(),
        );

        Sanctum::actingAs($owner);

        // Untouched on the other side of the wall.
        $this->assertSame(0, $this->getJson($this->crm('leads/'.$leadId))->assertOk()->json('data.lead.rating'));
        $this->assertDatabaseHas('crm_leads', ['id' => $leadId, 'deleted_at' => null], 'business');
    }

    /**
     * @return array{0: SuiteWorkspace, 1: User}
     */
    private function workspace(): array
    {
        $owner = User::factory()->create([
            'phone' => '0978000'.random_int(10000, 99999),
            'username' => 'leads-'.uniqid(),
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

        return [$workspace->fresh(), $owner->fresh()];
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
        ])->load('user');
    }

    private function memberId(SuiteWorkspace $workspace, User $user): int
    {
        return (int) SuiteMember::query()->where('workspace_id', $workspace->id)->where('user_id', $user->id)->value('id');
    }

    private function statusId(SuiteWorkspace $workspace, string $key): int
    {
        return (int) LeadStatus::query()->where('workspace_id', $workspace->id)->where('key', $key)->value('id');
    }

    private function crm(string $path = ''): string
    {
        return '/api/v1/suite/crm'.($path === '' ? '' : '/'.$path);
    }

    /**
     * @return list<string>
     */
    private function lines(string $csv): array
    {
        return array_values(array_filter(explode("\n", trim($csv)), static fn (string $line): bool => $line !== ''));
    }

    /**
     * Thrown ValidationExceptions land under error.details.<field>; a handler that
     * returns its own 422 nests them under error.details.fields.<field>.
     */
    private function assertFieldError(TestResponse $response, string $field): void
    {
        $response->assertUnprocessable();

        $details = (array) $response->json('error.details');
        $fields = isset($details['fields']) && is_array($details['fields']) ? $details['fields'] : $details;

        $this->assertArrayHasKey($field, $fields);
    }
}
