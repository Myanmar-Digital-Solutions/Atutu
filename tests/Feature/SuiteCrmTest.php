<?php

namespace Tests\Feature;

use App\Modules\Accounting\Models\Document;
use App\Modules\Accounting\Models\DocumentItem;
use App\Modules\Accounting\Models\Party;
use App\Modules\Accounting\Services\ChartOfAccounts;
use App\Modules\Crm\Models\Activity;
use App\Modules\Crm\Models\Deal;
use App\Modules\Crm\Models\Lead;
use App\Modules\Crm\Models\Pipeline;
use App\Modules\Crm\Models\Stage;
use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * CRM, seen the way a sales team uses it: a stranger is captured, worked, and
 * turned into one contact and one invoice — never into two of either.
 *
 * Money in these tests is whole ATT — the fixture workspace opts into it — and always
 * lands in Books: CRM counts the odds, it does not count revenue.
 */
class SuiteCrmTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_lead_is_captured_worked_and_made_a_customer_once(): void
    {
        [$workspace, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        $lead = $this->postJson($this->crm('leads'), [
            'name' => 'Thida Aung',
            'company' => 'Bago Rice Mill',
            'email' => 'thida@bagomill.example',
            'phone' => '09 777 1234',
            'source' => 'referral',
            'value' => 400000,
        ])->assertCreated()->json('data.lead');

        $this->assertSame(Lead::STATUS_NEW, $lead['status']);
        $this->assertSame('097771234', $lead['phone']);
        $this->assertSame(400000, $lead['value']);
        $this->assertSame('ATT', $lead['currency']);
        $this->assertFalse($lead['is_converted']);

        // Where it came from is required, and an address has to read as one.
        $this->assertFieldError($this->postJson($this->crm('leads'), ['name' => 'No source at all']), 'source');
        $this->assertFieldError($this->postJson($this->crm('leads'), [
            'name' => 'Bad address',
            'source' => 'website',
            'email' => 'not an address',
        ]), 'email');

        $this->patchJson($this->crm('leads/'.$lead['id']), ['status' => Lead::STATUS_QUALIFIED])
            ->assertOk()
            ->assertJsonPath('data.lead.status', Lead::STATUS_QUALIFIED);

        // Hand-setting the status cannot fake a conversion: there is no contact behind it.
        $this->assertFieldError($this->patchJson($this->crm('leads/'.$lead['id']), [
            'status' => Lead::STATUS_CONVERTED,
        ]), 'status');

        $converted = $this->postJson($this->crm('leads/'.$lead['id'].'/convert'), [
            'city' => 'Bago',
            'terms_days' => 30,
        ])->assertOk()->json('data');

        $this->assertSame(Lead::STATUS_CONVERTED, $converted['lead']['status']);
        $this->assertNotNull($converted['lead']['converted_at']);
        $this->assertSame('customer', $converted['party']['kind']);
        $this->assertSame('Thida Aung', $converted['party']['name']);
        $this->assertNotNull($converted['deal']);
        $this->assertSame(400000, $converted['deal']['amount']);
        $this->assertSame($converted['party']['id'], $converted['deal']['party']['id']);
        $this->assertSame('Qualification', $converted['deal']['stage']['name']);
        $this->assertSame((int) $lead['id'], (int) $converted['deal']['lead']['id']);

        $this->assertDatabaseHas('accounting_parties', [
            'workspace_id' => $workspace->id,
            'name' => 'Thida Aung',
            'city' => 'Bago',
            'terms_days' => 30,
        ], 'business');
        $this->assertSame(1, Party::query()->where('workspace_id', $workspace->id)->count());

        // Pressing convert again does not make a second customer.
        $this->assertFieldError($this->postJson($this->crm('leads/'.$lead['id'].'/convert'), []), 'lead');
        $this->assertSame(1, Party::query()->where('workspace_id', $workspace->id)->count());

        // A contact already made stays a contact.
        $this->assertFieldError($this->patchJson($this->crm('leads/'.$lead['id']), [
            'status' => Lead::STATUS_NEW,
        ]), 'status');
    }

    public function test_an_unqualified_lead_is_refused_and_a_failed_conversion_leaves_no_contact(): void
    {
        [$workspace, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        $cold = $this->postJson($this->crm('leads'), [
            'name' => 'Cold walk-in',
            'source' => 'walk_in',
            'status' => Lead::STATUS_UNQUALIFIED,
        ])->assertCreated()->json('data.lead');

        $this->assertFieldError($this->postJson($this->crm('leads/'.$cold['id'].'/convert'), []), 'lead');
        $this->assertSame(0, Party::query()->where('workspace_id', $workspace->id)->count());

        $this->patchJson($this->crm('leads/'.$cold['id']), [
            'status' => Lead::STATUS_QUALIFIED,
            'value' => 20000,
        ])->assertOk();

        // A deal needs money, so the whole conversion goes back and no orphan party is left.
        $this->assertFieldError($this->postJson($this->crm('leads/'.$cold['id'].'/convert'), [
            'amount' => 0,
        ]), 'amount');
        $this->assertSame(0, Party::query()->where('workspace_id', $workspace->id)->count());
        $this->assertSame(0, Deal::query()->where('workspace_id', $workspace->id)->count());
        $this->assertNull(Lead::query()->whereKey($cold['id'])->value('party_id'));

        $quiet = $this->postJson($this->crm('leads/'.$cold['id'].'/convert'), [
            'create_deal' => false,
        ])->assertOk()->json('data');

        $this->assertNull($quiet['deal']);
        $this->assertSame(1, Party::query()->where('workspace_id', $workspace->id)->count());
    }

    public function test_a_deal_follows_the_pipeline_and_the_stage_sets_the_odds(): void
    {
        [, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        $stages = $this->getJson($this->crm('pipelines'))->assertOk()->json('data.0.stages');

        $this->assertCount(6, $stages);
        $this->assertSame('Qualification', $stages[0]['name']);
        $this->assertSame(10, $stages[0]['probability']);
        $this->assertTrue($stages[4]['is_won']);
        $this->assertTrue($stages[5]['is_lost']);

        $won = collect($stages)->firstWhere('is_won', true);
        $proposal = collect($stages)->firstWhere('name', 'Proposal');

        $deal = $this->postJson($this->crm('deals'), [
            'name' => 'Ten office chairs',
            'amount' => 25000,
            'party_id' => $this->party('Golden Valley'),
        ])->assertCreated()->json('data.deal');

        $this->assertSame(10, $deal['probability']);
        $this->assertSame('Qualification', $deal['stage']['name']);
        $this->assertSame(2500, $deal['weighted_amount']);
        $this->assertSame('open', $deal['status']);
        $this->assertSame('Golden Valley', $deal['party']['name']);

        // An exit is reached by closing, not by dragging the card.
        $this->assertFieldError($this->patchJson($this->crm('deals/'.$deal['id']), [
            'stage_id' => $won['id'],
        ]), 'stage_id');

        $moved = $this->postJson($this->crm('deals/'.$deal['id'].'/move'), [
            'stage_id' => $proposal['id'],
        ])->assertOk()->json('data.deal');

        $this->assertSame(55, $moved['probability']);
        $this->assertSame(13750, $moved['weighted_amount']);
        $this->assertSame('open', $moved['status']);

        $lost = $this->postJson($this->crm('deals/'.$deal['id'].'/lose'), [
            'reason' => 'Chose a cheaper supplier',
        ])->assertOk()->json('data.deal');

        $this->assertSame('lost', $lost['status']);
        $this->assertSame(0, $lost['probability']);
        $this->assertSame('Chose a cheaper supplier', $lost['lost_reason']);
        $this->assertNull($lost['document']);
        $this->assertNotNull($lost['closed_at']);

        // A closed deal is history: editing it would rewrite what the funnel said.
        $this->assertFieldError($this->patchJson($this->crm('deals/'.$deal['id']), ['amount' => 90000]), 'deal');

        $reopened = $this->postJson($this->crm('deals/'.$deal['id'].'/reopen'), [
            'stage_id' => $proposal['id'],
        ])->assertOk()->json('data.deal');

        $this->assertSame('open', $reopened['status']);
        $this->assertSame(55, $reopened['probability']);
        $this->assertNull($reopened['lost_reason']);
        $this->assertNull($reopened['closed_at']);

        $this->assertFieldError($this->postJson($this->crm('deals/'.$deal['id'].'/reopen'), [
            'stage_id' => $proposal['id'],
        ]), 'deal');
    }

    public function test_a_won_deal_bills_books_once_and_reopening_waits_for_the_void(): void
    {
        [$workspace, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        $pipelineId = $this->pipelineId();
        $stage = $this->stageOf($pipelineId, 'Needs analysis');

        $deal = $this->postJson($this->crm('deals'), [
            'name' => 'Forty office chairs',
            'amount' => 100000,
            'stage_id' => $stage['id'],
        ])->assertCreated()->json('data.deal');

        // Nothing can be billed to nobody.
        $this->assertFieldError($this->postJson($this->crm('deals/'.$deal['id'].'/win'), []), 'party_id');

        $partyId = $this->party('Golden Valley');

        $this->patchJson($this->crm('deals/'.$deal['id']), ['party_id' => $partyId])->assertOk();

        $won = $this->postJson($this->crm('deals/'.$deal['id'].'/win'), [
            'amount' => 120000,
        ])->assertOk()->json('data.deal');

        $this->assertSame('won', $won['status']);
        $this->assertSame(100, $won['probability']);
        $this->assertSame(120000, $won['amount']);
        $this->assertSame('Won', $won['stage']['name']);
        $this->assertNotNull($won['document']);
        $this->assertSame(Document::STATUS_ISSUED, $won['document']['status']);
        $this->assertSame(120000, $won['document']['grand_total']);
        $this->assertSame(120000, $won['document']['balance']);

        $this->assertSame(1, Document::query()->where('workspace_id', $workspace->id)->count());
        $this->assertSame('Deal '.$deal['id'], Document::query()->whereKey($won['document']['id'])->value('reference'));
        $this->assertSame(
            'Forty office chairs',
            DocumentItem::query()->where('document_id', $won['document']['id'])->value('description'),
        );

        // The revenue is Books' to count, and it is counted once.
        $profit = $this->getJson($this->books('reports/profit-and-loss'))->assertOk()->json('data');
        $this->assertSame(120000, $profit['income_total']);
        $this->assertSame(
            120000,
            collect($profit['income'])->firstWhere('code', ChartOfAccounts::REVENUE)['amount'],
        );

        $this->assertFieldError($this->postJson($this->crm('deals/'.$deal['id'].'/win'), []), 'deal');
        $this->assertFieldError($this->postJson($this->crm('deals/'.$deal['id'].'/lose'), []), 'deal');

        // The invoice happened, so un-winning has to undo it first.
        $this->assertFieldError($this->postJson($this->crm('deals/'.$deal['id'].'/reopen'), [
            'stage_id' => $stage['id'],
        ]), 'deal');

        $this->postJson($this->books('documents/'.$won['document']['id'].'/void'), [])->assertOk();

        $reopened = $this->postJson($this->crm('deals/'.$deal['id'].'/reopen'), [
            'stage_id' => $stage['id'],
        ])->assertOk()->json('data.deal');

        $this->assertSame('open', $reopened['status']);
        $this->assertSame(30, $reopened['probability']);
        $this->assertNull($reopened['document']);

        $this->assertSame(0, $this->getJson($this->books('reports/profit-and-loss'))->assertOk()->json('data.income_total'));

        // Winning it again bills a second invoice, because the first one was voided.
        $again = $this->postJson($this->crm('deals/'.$deal['id'].'/win'), [])->assertOk()->json('data.deal');

        $this->assertSame(120000, $again['amount']);
        $this->assertNotSame($won['document']['id'], $again['document']['id']);
        $this->assertSame(2, Document::query()->where('workspace_id', $workspace->id)->count());
        $this->assertSame(
            120000,
            $this->getJson($this->books('reports/profit-and-loss'))->assertOk()->json('data.income_total'),
        );
    }

    public function test_a_won_deal_can_close_without_billing_when_the_money_comes_later(): void
    {
        [$workspace, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        $deal = $this->deal('Weekly maintenance', 12000, $this->stageOf($this->pipelineId(), 'Negotiation')['id']);

        $this->patchJson($this->crm('deals/'.$deal['id']), ['party_id' => $this->party('Riverboard Hotel')])->assertOk();

        $won = $this->postJson($this->crm('deals/'.$deal['id'].'/win'), ['bill' => false])->assertOk()->json('data.deal');

        $this->assertSame('won', $won['status']);
        $this->assertNull($won['document']);
        $this->assertSame(0, Document::query()->where('workspace_id', $workspace->id)->count());

        // Nothing to void, so nothing is holding the reopen back.
        $this->postJson($this->crm('deals/'.$deal['id'].'/reopen'), [
            'stage_id' => $this->stageOf($this->pipelineId(), 'Proposal')['id'],
        ])->assertOk();

        // Proposal carries fifty-five, and reopen restores the odds of the stage it lands on.
        $this->assertSame(55, Deal::query()->whereKey($deal['id'])->value('probability'));
    }

    public function test_the_funnel_weights_what_is_open_and_counts_what_closed(): void
    {
        [, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        $pipelineId = $this->pipelineId();
        $qualification = $this->stageOf($pipelineId, 'Qualification');
        $negotiation = $this->stageOf($pipelineId, 'Negotiation');

        $first = $this->deal('Two trucks', 100000, $qualification['id']);
        $second = $this->deal('One crane', 200000, $negotiation['id']);
        $third = $this->deal('Small shelving', 50000, $qualification['id']);

        $funnel = $this->getJson($this->crm('reports/funnel'))->assertOk()->json('data.funnel');

        $this->assertSame($pipelineId, $funnel['pipeline']['id']);
        $this->assertSame('ATT', $funnel['currency']);
        $this->assertSame(3, $funnel['totals']['open_deals']);
        $this->assertSame(350000, $funnel['totals']['open_amount']);

        // Ten percent of 150000 plus eighty percent of 200000: the odds the merchant
        // wrote on the stages, not a target someone typed in.
        $this->assertSame(175000, $funnel['totals']['weighted_amount']);
        $this->assertEqualsWithDelta(0.0, $funnel['totals']['win_rate'], 0.01);

        $stages = collect($funnel['stages']);
        $this->assertSame(2, $stages->firstWhere('name', 'Qualification')['deals']);
        $this->assertSame(150000, $stages->firstWhere('name', 'Qualification')['amount']);
        $this->assertSame(15000, $stages->firstWhere('name', 'Qualification')['weighted']);
        $this->assertSame(0, $stages->firstWhere('is_won', true)['deals']);

        $this->win($second);
        $this->lose($third, 'Too small an order');

        $after = $this->getJson($this->crm('reports/funnel'))->assertOk()->json('data.funnel');

        $this->assertSame(1, $after['totals']['open_deals']);
        $this->assertSame(100000, $after['totals']['open_amount']);
        $this->assertSame(10000, $after['totals']['weighted_amount']);
        $this->assertSame(1, $after['totals']['won_deals']);
        $this->assertSame(200000, $after['totals']['won_amount']);
        $this->assertSame(1, $after['totals']['lost_deals']);
        $this->assertEqualsWithDelta(50.0, $after['totals']['win_rate'], 0.01);

        $this->assertSame(200000, collect($after['stages'])->firstWhere('is_won', true)['weighted']);

        // Money that got away is not money expected.
        $this->assertSame(0, collect($after['stages'])->firstWhere('is_lost', true)['weighted']);

        $partners = $this->postJson($this->crm('pipelines'), ['name' => 'Channel partners'])->assertCreated()->json('data.pipeline');
        $other = $this->getJson($this->crm('reports/funnel?pipeline_id='.$partners['id']))->assertOk()->json('data.funnel');

        $this->assertSame($partners['id'], $other['pipeline']['id']);
        $this->assertSame(0, $other['totals']['open_deals']);
        $this->assertEqualsWithDelta(0.0, $other['totals']['win_rate'], 0.01);
        $this->assertCount(6, $other['stages']);
        $this->assertSame($first['id'], $this->getJson($this->crm('deals/'.$first['id']))->assertOk()->json('data.deal.id'));
    }

    public function test_a_route_can_be_added_edited_and_never_left_without_an_exit(): void
    {
        [$workspace, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        $defaultId = $this->pipelineId();

        // Hand-written steps still have to be able to end, or a deal never closes.
        $second = $this->postJson($this->crm('pipelines'), [
            'name' => 'Channel partners',
            'description' => 'Resellers who bring their own customers.',
            'stages' => ['Enquiry', 'Quote'],
        ])->assertCreated()->json('data.pipeline');

        $this->assertFalse($second['is_default']);
        $this->assertSame(
            ['Enquiry', 'Quote', 'Won', 'Lost'],
            collect($second['stages'])->pluck('name')->all(),
        );
        $this->assertSame(100, collect($second['stages'])->firstWhere('is_won', true)['probability']);
        $this->assertSame(50, collect($second['stages'])->firstWhere('name', 'Quote')['probability']);

        $this->assertFieldError($this->postJson($this->crm('pipelines'), ['name' => 'Channel partners']), 'name');

        $this->patchJson($this->crm('pipelines/'.$second['id']), ['name' => 'Dealers'])
            ->assertOk()
            ->assertJsonPath('data.pipeline.name', 'Dealers');

        $added = $this->postJson($this->crm('pipelines/'.$defaultId.'/stages'), [
            'name' => 'Site visit',
            'probability' => 45,
        ])->assertCreated()->json('data.stage');

        $this->assertSame(45, $added['probability']);

        // Ahead of the exits, so a deal that walks it can still be won.
        $this->assertSame(5, $added['position']);
        $this->assertSame(
            ['Qualification', 'Needs analysis', 'Proposal', 'Negotiation', 'Site visit', 'Won', 'Lost'],
            collect($this->getJson($this->crm('pipelines/'.$defaultId))->json('data.pipeline.stages'))->pluck('name')->all(),
        );

        $this->assertFieldError($this->postJson($this->crm('pipelines/'.$defaultId.'/stages'), [
            'name' => 'Site visit',
        ]), 'name');

        $this->assertFieldError($this->postJson($this->crm('pipelines/'.$defaultId.'/stages'), [
            'name' => 'Elsewhere',
            'after_stage_id' => collect($second['stages'])->first()['id'],
        ]), 'after_stage_id');

        $won = collect($this->getJson($this->crm('pipelines/'.$defaultId))->json('data.pipeline.stages'))->firstWhere('is_won', true);

        $this->assertFieldError($this->patchJson($this->crm('stages/'.$won['id']), ['probability' => 70]), 'probability');

        $this->patchJson($this->crm('stages/'.$added['id']), ['probability' => 60])
            ->assertOk()
            ->assertJsonPath('data.stage.probability', 60);

        $deal = $this->deal('Chairs for the depot', 30000, $added['id']);

        $this->assertSame(60, $deal['probability']);
        $this->assertSame(18000, $deal['weighted_amount']);

        // Removing the step a deal stands on moves the deal; it does not delete it.
        $this->deleteJson($this->crm('stages/'.$added['id']))->assertOk();

        $this->assertSame(
            ['Qualification', 'Needs analysis', 'Proposal', 'Negotiation', 'Won', 'Lost'],
            collect($this->getJson($this->crm('pipelines/'.$defaultId))->json('data.pipeline.stages'))->pluck('name')->all(),
        );

        $moved = $this->getJson($this->crm('deals/'.$deal['id']))->assertOk()->json('data.deal');

        $this->assertSame('Negotiation', $moved['stage']['name']);
        $this->assertSame(80, $moved['probability']);
        $this->assertSame(Deal::STATUS_OPEN, Deal::query()->whereKey($deal['id'])->value('status'));

        // A route with deals on it does not go away.
        $this->assertFieldError($this->deleteJson($this->crm('pipelines/'.$defaultId)), 'pipeline');
        $this->deleteJson($this->crm('pipelines/'.$second['id']))->assertOk();
        $this->assertSame(1, Pipeline::query()->where('workspace_id', $workspace->id)->count());

        $stages = collect($this->getJson($this->crm('pipelines/'.$defaultId))->json('data.pipeline.stages'));

        $this->assertFieldError($this->postJson($this->crm('pipelines/'.$defaultId.'/reorder'), [
            'stages' => [$stages[0]['id']],
        ]), 'stages');

        // The order has to start somewhere a deal can sit, not at the end of it.
        $this->assertFieldError($this->postJson($this->crm('pipelines/'.$defaultId.'/reorder'), [
            'stages' => $stages->reverse()->pluck('id')->all(),
        ]), 'stages');

        $reordered = $this->postJson($this->crm('pipelines/'.$defaultId.'/reorder'), [
            'stages' => [
                $stages[1]['id'], $stages[0]['id'], $stages[2]['id'],
                $stages[3]['id'], $stages[4]['id'], $stages[5]['id'],
            ],
        ])->assertOk()->json('data.pipeline');

        $this->assertSame(
            ['Needs analysis', 'Qualification', 'Proposal', 'Negotiation', 'Won', 'Lost'],
            collect($reordered['stages'])->pluck('name')->all(),
        );

        // Both exits stay, because a route that cannot end cannot be worked.
        $this->assertFieldError($this->deleteJson($this->crm('stages/'.$stages[4]['id'])), 'stage');
        $this->assertFieldError($this->deleteJson($this->crm('stages/'.$stages[5]['id'])), 'stage');
    }

    public function test_a_workspace_always_keeps_one_route(): void
    {
        [, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        $this->assertFieldError($this->deleteJson($this->crm('pipelines/'.$this->pipelineId())), 'pipeline');
        $this->assertSame(1, Pipeline::query()->count());
    }

    public function test_a_follow_up_is_promised_and_being_late_is_a_number(): void
    {
        [$workspace, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        $leadId = $this->leadId();
        $deal = $this->deal('Warehouse lighting', 80000);
        $memberId = (int) SuiteMember::query()->where('workspace_id', $workspace->id)->value('id');

        // A note about nothing is not history anyone can read back.
        $this->assertFieldError($this->postJson($this->crm('activities'), [
            'kind' => 'call',
            'title' => 'Ring them back',
        ]), 'deal_id');

        $late = $this->postJson($this->crm('activities'), [
            'kind' => 'task',
            'title' => 'Send the quote',
            'lead_id' => $leadId,
            'assigned_member_id' => $memberId,
            'due_at' => now()->subDay()->toIso8601String(),
        ])->assertCreated()->json('data.activity');

        $this->assertTrue($late['is_overdue']);

        $soon = $this->postJson($this->crm('activities'), [
            'kind' => 'meeting',
            'title' => 'Site walk',
            'deal_id' => $deal['id'],
            'due_at' => now()->addDay()->toIso8601String(),
        ])->assertCreated()->json('data.activity');

        $this->assertFalse($soon['is_overdue']);

        $this->postJson($this->crm('activities'), [
            'kind' => 'note',
            'title' => 'They prefer teak',
            'deal_id' => $deal['id'],
        ])->assertCreated();

        $this->assertFieldError($this->postJson($this->crm('activities'), [
            'kind' => 'task',
            'title' => 'Borrowed seat',
            'deal_id' => $deal['id'],
            'assigned_member_id' => 999999,
        ]), 'assigned_member_id');

        $queue = $this->getJson($this->crm('activities/queue'))->assertOk();
        $rows = $queue->json('data');
        $meta = $queue->json('meta');

        $this->assertSame(2, $meta['total']);
        $this->assertSame(1, $meta['overdue']);
        $this->assertSame(1, $meta['due_within_3_days']);
        $this->assertSame($late['id'], $rows[0]['id']);

        $this->assertSame(1, $this->getJson($this->crm('activities/queue?mine=1'))->assertOk()->json('meta.total'));

        $list = $this->getJson($this->crm('activities?state=overdue'))->assertOk()->json('data');
        $this->assertCount(1, $list);
        $this->assertSame($late['id'], $list[0]['id']);
        $this->assertSame($leadId, $list[0]['lead_id']);

        $done = $this->postJson($this->crm('activities/'.$late['id'].'/complete'), [])->assertOk()->json('data.activity');

        $this->assertNotNull($done['done_at']);
        $this->assertFalse($done['is_overdue']);
        $this->assertFieldError($this->postJson($this->crm('activities/'.$late['id'].'/complete'), []), 'activity');

        $this->postJson($this->crm('activities/'.$late['id'].'/reopen'), [])->assertOk();
        $this->assertSame(1, $this->getJson($this->crm('activities/queue'))->assertOk()->json('meta.overdue'));

        $this->assertFieldError($this->patchJson($this->crm('activities/'.$soon['id']), ['kind' => 'telepathy']), 'kind');

        $this->deleteJson($this->crm('activities/'.$soon['id']))->assertOk();
        $this->assertSame(2, Activity::query()->where('workspace_id', $workspace->id)->count());
        $this->assertDatabaseHas('crm_deals', ['id' => $deal['id'], 'name' => 'Warehouse lighting'], 'business');

        // Deleting a deal takes its follow-ups with it; deleting a lead does the same.
        $this->assertSame(1, Activity::query()->where('deal_id', $deal['id'])->count());
    }

    public function test_the_dashboard_counts_what_is_in_play(): void
    {
        [$workspace, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        $lead = $this->postJson($this->crm('leads'), [
            'name' => 'Mandalay Tiles',
            'source' => 'market',
            'value' => 60000,
        ])->assertCreated()->json('data.lead');

        $this->postJson($this->crm('leads'), [
            'name' => 'Cold call',
            'source' => 'market',
        ])->assertCreated();

        $this->postJson($this->crm('leads/'.$lead['id'].'/convert'), [])->assertOk();

        $stage = $this->stageOf($this->pipelineId(), 'Proposal');
        $this->deal('Tiling the showroom', 90000, $stage['id']);

        $home = $this->getJson($this->crm())->assertOk()->json('data');

        $this->assertSame('ATT', $home['summary']['currency']);
        $this->assertSame(now()->startOfMonth()->toDateString(), $home['summary']['from']);
        $this->assertSame(2, $home['summary']['leads']['total']);
        $this->assertSame(1, $home['summary']['leads']['converted']);
        $this->assertEqualsWithDelta(50.0, $home['summary']['leads']['conversion_rate'], 0.01);
        $this->assertSame('market', $home['summary']['leads']['by_source'][0]['key']);
        $this->assertSame(2, $home['summary']['leads']['by_source'][0]['count']);
        $this->assertSame(60000, $home['summary']['leads']['by_source'][0]['amount']);
        $this->assertSame(1, $home['summary']['leads']['new']);
        $this->assertSame(2, $home['summary']['deals']['open']);
        $this->assertSame(150000, $home['summary']['deals']['open_amount']);

        // 60000 at ten percent, 90000 at fifty-five: the odds the stages carry.
        $this->assertSame(55500, $home['summary']['deals']['weighted_amount']);
        $this->assertSame(2, collect($home['summary']['deals']['by_stage'])->sum('count'));
        $this->assertSame(0, $home['summary']['deals']['won']);
        $this->assertSame(0, $home['summary']['activities']['outstanding']);
        $this->assertSame(6, $home['pipelines'][0]['stages']);
        $this->assertSame('Tiling the showroom', $home['top_deals'][0]['name']);
        $this->assertCount(1, $home['new_leads']);
        $this->assertCount(0, $home['next_activities']);

        $summary = $this->getJson($this->crm('reports/summary?from='.now()->subYear()->toDateString()))
            ->assertOk()
            ->json('data.summary');

        $this->assertSame(now()->subYear()->toDateString(), $summary['from']);
        $this->assertSame(2, $summary['leads']['in_window']);
    }

    public function test_an_agent_sells_and_only_a_manager_redraws_the_pipeline(): void
    {
        [$workspace, $owner] = $this->workspace();

        Sanctum::actingAs($this->seat($workspace, SuiteMember::ROLE_VIEWER)->user);

        $this->getJson($this->crm())->assertOk();
        $this->getJson($this->crm('leads'))->assertOk();
        $this->getJson($this->crm('reports/funnel'))->assertOk();
        $this->postJson($this->crm('leads'), ['name' => 'Anyone at all', 'source' => 'website'])->assertForbidden();

        $agent = $this->seat($workspace, SuiteMember::ROLE_AGENT);

        Sanctum::actingAs($agent->user);

        $lead = $this->postJson($this->crm('leads'), [
            'name' => 'Agent capture',
            'source' => 'walk_in',
        ])->assertCreated()->json('data.lead');

        $this->patchJson($this->crm('leads/'.$lead['id']), ['status' => 'contacted'])->assertOk();

        $this->patchJson($this->crm('leads/'.$lead['id'].'/owner'), ['owner_member_id' => $agent->id])
            ->assertOk()
            ->assertJsonPath('data.lead.owner.id', $agent->id)
            ->assertJsonPath('data.lead.owner.name', $agent->user->name);

        $this->assertFieldError($this->patchJson($this->crm('leads/'.$lead['id'].'/owner'), [
            'owner_member_id' => 999999,
        ]), 'owner_member_id');

        // A contacted lead is qualified enough to convert, and it opens no deal.
        $this->postJson($this->crm('leads/'.$lead['id'].'/convert'), ['create_deal' => false])->assertOk();

        $this->postJson($this->crm('pipelines'), ['name' => 'Agent idea'])->assertForbidden();
        $this->patchJson($this->crm('stages/'.(int) Stage::query()->value('id')), ['name' => 'Renamed by an agent'])->assertForbidden();
        $this->deleteJson($this->crm('stages/'.(int) Stage::query()->value('id')))->assertForbidden();

        Sanctum::actingAs($this->seat($workspace, SuiteMember::ROLE_MANAGER)->user);

        $this->postJson($this->crm('pipelines'), ['name' => 'Manager route'])->assertCreated();

        Sanctum::actingAs($owner);

        $this->getJson($this->crm('leads/'.$lead['id']))->assertOk();
        $this->assertSame(1, Party::query()->where('workspace_id', $workspace->id)->count());
    }

    public function test_nothing_in_crm_reads_across_into_another_business(): void
    {
        [$first, $ownerA] = $this->workspace();
        [, $ownerB] = $this->workspace();

        Sanctum::actingAs($ownerA);

        $leadId = $this->leadId();
        $deal = $this->deal('Only mine', 70000);
        $pipelineId = $this->pipelineId();
        $stage = $this->stageOf($pipelineId, 'Qualification');
        $partyId = $this->party('Golden Valley');
        $activityId = (int) $this->postJson($this->crm('activities'), [
            'kind' => 'call',
            'title' => 'Ring the buyer',
            'deal_id' => $deal['id'],
        ])->assertCreated()->json('data.activity')['id'];

        Sanctum::actingAs($ownerB);

        $this->getJson($this->crm('leads/'.$leadId))->assertNotFound();
        $this->getJson($this->crm('deals/'.$deal['id']))->assertNotFound();
        $this->getJson($this->crm('pipelines/'.$pipelineId))->assertNotFound();
        $this->getJson($this->crm('activities/'.$activityId))->assertNotFound();
        $this->patchJson($this->crm('leads/'.$leadId), ['status' => 'qualified'])->assertNotFound();
        $this->postJson($this->crm('deals/'.$deal['id'].'/win'), [])->assertNotFound();
        $this->postJson($this->crm('activities/'.$activityId.'/complete'), [])->assertNotFound();
        $this->postJson($this->crm('leads/'.$leadId.'/convert'), [])->assertNotFound();
        $this->deleteJson($this->crm('stages/'.$stage['id']))->assertNotFound();
        $this->patchJson($this->crm('pipelines/'.$pipelineId), ['name' => 'Not yours'])->assertNotFound();

        // A foreign id inside a body is refused before it can point anywhere.
        $this->assertFieldError($this->postJson($this->crm('deals'), [
            'name' => 'Borrowed contact',
            'amount' => 40000,
            'party_id' => $partyId,
        ]), 'party_id');

        $home = $this->getJson($this->crm())->assertOk()->json('data');

        $this->assertSame(0, $home['summary']['leads']['total']);
        $this->assertSame(0, $home['summary']['deals']['open']);
        $this->assertCount(1, $home['pipelines']);

        $this->assertSame(1, Lead::query()->where('workspace_id', $first->id)->count());
        $this->assertSame(0, Lead::query()->whereNotIn('workspace_id', [$first->id])->count());
    }

    public function test_a_lead_needs_a_name_and_a_deal_needs_money(): void
    {
        [, $owner] = $this->workspace();
        [, $other] = $this->workspace();

        Sanctum::actingAs($other);

        $foreignStageId = (int) Stage::query()
            ->where('pipeline_id', $this->pipelineId())
            ->where('name', 'Qualification')
            ->value('id');

        Sanctum::actingAs($owner);

        $this->assertFieldError($this->postJson($this->crm('leads'), ['name' => 'A', 'source' => 'website']), 'name');
        $this->assertFieldError($this->postJson($this->crm('leads'), [
            'name' => 'Wrong kind of source',
            'source' => 'carrier-pigeon',
        ]), 'source');
        $this->assertFieldError($this->postJson($this->crm('leads'), [
            'name' => 'Borrowed seat',
            'source' => 'website',
            'owner_member_id' => (int) SuiteMember::query()->where('user_id', $other->id)->value('id'),
        ]), 'owner_member_id');

        $this->assertFieldError($this->postJson($this->crm('deals'), ['name' => 'Free work', 'amount' => 0]), 'amount');
        $this->assertFieldError($this->postJson($this->crm('deals'), [
            'name' => 'Wrong pipeline',
            'amount' => 5000,
            'pipeline_id' => 4242,
        ]), 'pipeline_id');
        $this->assertFieldError($this->postJson($this->crm('deals'), [
            'name' => 'A stranger as a contact',
            'amount' => 5000,
            'party_id' => 4242,
        ]), 'party_id');
        $this->assertFieldError($this->postJson($this->crm('deals'), [
            'name' => 'A stranger as a lead',
            'amount' => 5000,
            'lead_id' => 4242,
        ]), 'lead_id');
        $this->assertFieldError($this->postJson($this->crm('deals'), [
            'name' => 'Not on this route',
            'amount' => 5000,
            'stage_id' => $foreignStageId,
        ]), 'stage_id');

        $this->assertDatabaseCount('crm_deals', 0, 'business');

        $deal = $this->deal('Dated deal', 5000);
        $this->assertNull($deal['expected_close_on']);

        $this->assertFieldError($this->patchJson($this->crm('deals/'.$deal['id']), [
            'expected_close_on' => 'the day after next',
        ]), 'expected_close_on');

        $this->patchJson($this->crm('deals/'.$deal['id']), ['expected_close_on' => now()->addDays(9)->toDateString()])
            ->assertOk()
            ->assertJsonPath('data.deal.expected_close_on', now()->addDays(9)->toDateString());
    }

    /**
     * @return array{0: SuiteWorkspace, 1: User}
     */
    private function workspace(): array
    {
        $owner = User::factory()->create([
            'phone' => '0978000'.random_int(10000, 99999),
            'username' => 'crm-'.uniqid(),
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

    private function crm(string $path = ''): string
    {
        return '/api/v1/suite/crm'.($path === '' ? '' : '/'.$path);
    }

    private function books(string $path = ''): string
    {
        return '/api/v1/suite/accounting'.($path === '' ? '' : '/'.$path);
    }

    private function pipelineId(): int
    {
        return (int) $this->getJson($this->crm('pipelines'))->assertOk()->json('data.0.id');
    }

    /**
     * @return array<string, mixed>
     */
    private function stageOf(int $pipelineId, string $name): array
    {
        $stage = collect($this->getJson($this->crm('pipelines/'.$pipelineId))->assertOk()->json('data.pipeline.stages'))
            ->firstWhere('name', $name);

        $this->assertIsArray($stage);

        return $stage;
    }

    private function party(string $name): int
    {
        return (int) $this->postJson($this->books('parties'), [
            'kind' => 'customer',
            'name' => $name,
        ])->assertCreated()->json('data.party.id');
    }

    private function leadId(): int
    {
        return (int) $this->postJson($this->crm('leads'), [
            'name' => 'Enquiry '.random_int(100, 999),
            'source' => 'website',
            'status' => Lead::STATUS_QUALIFIED,
        ])->assertCreated()->json('data.lead.id');
    }

    /**
     * @return array<string, mixed>
     */
    private function deal(string $name, int $amount, ?int $stageId = null): array
    {
        return $this->postJson($this->crm('deals'), array_filter([
            'name' => $name,
            'amount' => $amount,
            'stage_id' => $stageId,
        ], static fn ($value): bool => $value !== null))->assertCreated()->json('data.deal');
    }

    private function win(array $deal): void
    {
        $this->patchJson($this->crm('deals/'.$deal['id']), [
            'party_id' => $this->party('Buyer '.$deal['id']),
        ])->assertOk();

        $this->postJson($this->crm('deals/'.$deal['id'].'/win'), [])->assertOk();
    }

    private function lose(array $deal, string $reason): void
    {
        $this->postJson($this->crm('deals/'.$deal['id'].'/lose'), ['reason' => $reason])->assertOk();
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
}
