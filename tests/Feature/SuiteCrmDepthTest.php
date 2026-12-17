<?php

namespace Tests\Feature;

use App\Modules\Crm\Models\Activity;
use App\Modules\Crm\Models\AssignmentRule;
use App\Modules\Crm\Models\Deal;
use App\Modules\Crm\Models\ForecastTarget;
use App\Modules\Crm\Models\Lead;
use App\Modules\Crm\Models\LeadHistory;
use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Services\TagService;
use App\Modules\Suite\Support\SuiteSubjects;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The three things that make a CRM a process rather than a list: a stage that
 * says what it costs to stand on it, a queue that says who the next name belongs
 * to, and a forecast that says whether the month is going to happen.
 *
 * Plus the drawer-cleanup at the end — the copies a list grows, gathered into
 * sets and folded into the one record that stays.
 */
class SuiteCrmDepthTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_stage_refuses_a_deal_that_has_not_paid_for_it(): void
    {
        [$workspace, $owner] = $this->workspace();
        Sanctum::actingAs($owner);

        $pipeline = $this->pipelineId();
        $negotiation = $this->stageOf($pipeline, 'Negotiation');

        $this->postJson($this->crm('stage-gates'), [
            'pipeline_id' => $pipeline,
            'stage_id' => $negotiation['id'],
            'required_fields' => ['expected_close_on', 'party_id'],
            'min_amount' => 500000,
            'note' => 'No negotiation without a date, a contact and a number.',
        ])->assertCreated()->assertJsonPath('data.gate.min_amount', 500000);

        $deal = $this->postJson($this->crm('deals'), [
            'name' => 'Teak flooring, Mindon',
            'amount' => 120000,
            'stage_id' => $this->stageOf($pipeline, 'Qualification')['id'],
        ])->assertCreated()->json('data.deal');

        // Too small, no date, no contact: all three are said at once.
        $refused = $this->moveDeal((int) $deal['id'], (int) $negotiation['id'], [])->assertUnprocessable();
        $errors = $this->fields($refused);

        $this->assertArrayHasKey('expected_close_on', $errors);
        $this->assertArrayHasKey('party_id', $errors);
        $this->assertArrayHasKey('amount', $errors);

        $this->assertStringContainsString('No negotiation without a date', (string) json_encode($refused->json()));

        // The same move with the answers in it walks through, and the answers stick.
        $party = $this->party('Mindon Teak');
        $moved = $this->moveDeal((int) $deal['id'], (int) $negotiation['id'], [
            'amount' => 900000,
            'expected_close_on' => '2027-04-30',
            'party_id' => $party,
        ])->assertOk()->json('data.deal');

        $this->assertSame(900000, $moved['amount']);
        $this->assertSame('2027-04-30', $moved['expected_close_on']);
        $this->assertSame($negotiation['id'], $moved['stage']['id']);
        $this->assertSame(80, $moved['probability']);

        // A gate that asks nothing is not a gate.
        $this->assertFieldError($this->postJson($this->crm('stage-gates'), [
            'pipeline_id' => $pipeline,
            'stage_id' => $this->stageOf($pipeline, 'Proposal')['id'],
        ]), 'required_fields');

        // One gate per stage.
        $this->assertFieldError($this->postJson($this->crm('stage-gates'), [
            'pipeline_id' => $pipeline,
            'stage_id' => $negotiation['id'],
            'min_amount' => 10,
        ]), 'stage_id');
    }

    public function test_a_stage_can_be_closed_to_a_role_and_to_a_jump(): void
    {
        [$workspace, $owner] = $this->workspace();
        $agent = $this->seat($workspace, SuiteMember::ROLE_AGENT);
        $manager = $this->seat($workspace, SuiteMember::ROLE_MANAGER);

        Sanctum::actingAs($owner);

        $pipeline = $this->pipelineId();
        $proposal = $this->stageOf($pipeline, 'Proposal');
        $negotiation = $this->stageOf($pipeline, 'Negotiation');

        $this->postJson($this->crm('stage-gates'), [
            'pipeline_id' => $pipeline,
            'stage_id' => $negotiation['id'],
            'allowed_roles' => [SuiteMember::ROLE_MANAGER, SuiteMember::ROLE_OWNER],
            'allowed_from' => [$proposal['id']],
        ])->assertCreated();

        $deal = $this->postJson($this->crm('deals'), [
            'name' => 'Rivergate shutters',
            'amount' => 250000,
            'stage_id' => $this->stageOf($pipeline, 'Qualification')['id'],
        ])->assertCreated()->json('data.deal');

        // Both deals reach Proposal, which the gate admits as a way in.
        $this->moveDeal((int) $deal['id'], (int) $proposal['id'], [])->assertOk();

        // An agent may not close at Negotiation, however tidy the deal is.
        Sanctum::actingAs($agent->user);
        $byAgent = $this->moveDeal((int) $deal['id'], (int) $negotiation['id'], [])->assertUnprocessable();
        $this->assertStringContainsString(
            'Only a manager or owner may move a deal into Negotiation',
            (string) ($this->fields($byAgent)['stage_id'][0] ?? ''),
        );

        // A manager may not skip to it either: the gate only takes deals from Proposal.
        $other = $this->postJson($this->crm('deals'), [
            'name' => 'Yetarnon doors',
            'amount' => 180000,
            'stage_id' => $this->stageOf($pipeline, 'Qualification')['id'],
        ])->assertCreated()->json('data.deal');

        Sanctum::actingAs($manager->user);
        $skipped = $this->moveDeal((int) $other['id'], (int) $negotiation['id'], [])->assertUnprocessable();
        $this->assertStringContainsString(
            'cannot skip here from Qualification',
            (string) ($this->fields($skipped)['stage_id'][0] ?? ''),
        );

        $walked = $this->moveDeal((int) $other['id'], (int) $proposal['id'], [])->assertOk();
        $this->assertSame('Proposal', $walked->json('data.deal.stage.name'));

        $into = $this->moveDeal((int) $deal['id'], (int) $negotiation['id'], [])->assertOk();
        $this->assertSame('Negotiation', $into->json('data.deal.stage.name'));
    }

    public function test_letting_go_of_a_demand_is_said_rather_than_assumed(): void
    {
        [$workspace, $owner] = $this->workspace();
        Sanctum::actingAs($owner);

        $pipeline = $this->pipelineId();
        $won = $this->stageOf($pipeline, 'Won');

        $gate = $this->postJson($this->crm('stage-gates'), [
            'pipeline_id' => $pipeline,
            'stage_id' => $won['id'],
            'required_fields' => ['amount'],
            'min_amount' => 750000,
            'note' => 'A won deal under that is a favour, not a sale.',
        ])->assertCreated()->json('data.gate');

        // The screen sends the whole gate every time it is changed, so a blank
        // floor and a blank reason are a manager taking them off — not a request
        // that never mentioned them, which is what a null would otherwise read as.
        $changed = $this->patchJson($this->crm('stage-gates/'.$gate['id']), [
            'pipeline_id' => $pipeline,
            'stage_id' => $won['id'],
            'required_fields' => ['amount'],
            'min_amount' => null,
            'allowed_roles' => [],
            'allowed_from' => [],
            'note' => null,
        ])->assertOk()->json('data.gate');

        $this->assertSame(0, $changed['min_amount']);
        $this->assertNull($changed['note']);
        $this->assertSame(['amount'], $changed['required_fields']);
    }

    public function test_winning_is_refused_until_the_won_stage_is_paid_for(): void
    {
        [$workspace, $owner] = $this->workspace();
        Sanctum::actingAs($owner);

        $pipeline = $this->pipelineId();

        $this->postJson($this->crm('stage-gates'), [
            'pipeline_id' => $pipeline,
            'stage_id' => $this->stageOf($pipeline, 'Won')['id'],
            'required_fields' => ['party_id'],
        ])->assertCreated();

        $deal = $this->postJson($this->crm('deals'), [
            'name' => 'Bamboo scaffolding',
            'amount' => 300000,
            'stage_id' => $this->stageOf($pipeline, 'Proposal')['id'],
        ])->assertCreated()->json('data.deal');

        $refused = $this->postJson($this->crm('deals/'.$deal['id'].'/win'), ['bill' => false])->assertUnprocessable();
        $this->assertArrayHasKey('party_id', $this->fields($refused));

        // Nothing was closed while the gate was refusing.
        $this->assertSame(Deal::STATUS_OPEN, Deal::query()->find($deal['id'])->status);

        $won = $this->postJson($this->crm('deals/'.$deal['id'].'/win'), [
            'bill' => false,
            'party_id' => $this->party('Hpa-An Bamboo'),
        ])->assertOk()->json('data.deal');

        $this->assertSame(Deal::STATUS_WON, $won['status']);
        $this->assertNotNull($won['closed_at']);
    }

    public function test_a_new_lead_is_dealt_out_in_turn_and_a_named_owner_is_left_alone(): void
    {
        [$workspace, $owner] = $this->workspace();
        $first = $this->seat($workspace, SuiteMember::ROLE_AGENT);
        $second = $this->seat($workspace, SuiteMember::ROLE_AGENT);
        $third = $this->seat($workspace, SuiteMember::ROLE_AGENT);
        $chosen = $this->seat($workspace, SuiteMember::ROLE_MANAGER);

        Sanctum::actingAs($owner);

        $rule = $this->postJson($this->crm('assignment-rules'), [
            'name' => 'Everyone takes a turn',
            'member_ids' => [$first->id, $second->id, $third->id],
        ])->assertCreated()->json('data.rule');

        $this->assertSame(AssignmentRule::STRATEGY_ROUND_ROBIN, $rule['strategy']);
        $this->assertSame(3, count($rule['members']));

        $owners = [];

        foreach (['Thiri', 'May', 'Kyaw'] as $name) {
            $owners[] = $this->postJson($this->crm('leads'), [
                'name' => $name.' Aung',
                'source' => 'walk_in',
            ])->assertCreated()->json('data.lead.owner.id');
        }

        $this->assertSame([(int) $first->id, (int) $second->id, (int) $third->id], array_map('intval', $owners));

        // The turn is remembered, and the ledger says so.
        $again = $this->postJson($this->crm('leads'), ['name' => 'Zaw Min', 'source' => 'market'])
            ->assertCreated()->json('data.lead');
        $this->assertSame((int) $first->id, (int) $again['owner']['id']);

        $row = AssignmentRule::query()->find($rule['id']);
        $this->assertSame(4, (int) $row->assigned_count);
        $this->assertSame(4, (int) $row->cursor);

        // The history says the queue did it, not a person.
        $this->assertDatabaseHas('crm_lead_history', [
            'lead_id' => $again['id'],
            'action' => LeadHistory::ACTION_ASSIGNED,
            'field' => 'owner_member_id',
            'notes' => 'By assignment rule',
        ], 'business');

        // A lead somebody named an owner for keeps that owner.
        $named = $this->postJson($this->crm('leads'), [
            'name' => 'Nan Shwe Nong',
            'source' => 'referral',
            'owner_member_id' => $chosen->id,
        ])->assertCreated()->json('data.lead');

        $this->assertSame((int) $chosen->id, (int) $named['owner']['id']);
        $this->assertSame(4, (int) AssignmentRule::query()->find($rule['id'])->assigned_count);
    }

    public function test_the_least_loaded_seat_takes_the_next_one_and_a_ceiling_moves_on(): void
    {
        [$workspace, $owner] = $this->workspace();
        $busy = $this->seat($workspace, SuiteMember::ROLE_AGENT);
        $free = $this->seat($workspace, SuiteMember::ROLE_AGENT);

        Sanctum::actingAs($owner);

        // The busy seat is already holding two workable leads.
        foreach (['Old one', 'Old two'] as $name) {
            $this->postJson($this->crm('leads'), [
                'name' => $name,
                'source' => 'market',
                'owner_member_id' => $busy->id,
            ])->assertCreated();
        }

        $rule = $this->postJson($this->crm('assignment-rules'), [
            'name' => 'Whoever has the least',
            'member_ids' => [$busy->id, $free->id],
            'strategy' => AssignmentRule::STRATEGY_LEAST_LOADED,
        ])->assertCreated()->json('data.rule');

        $lead = $this->postJson($this->crm('leads'), ['name' => 'Fresh face', 'source' => 'website'])
            ->assertCreated()->json('data.lead');

        $this->assertSame((int) $free->id, (int) $lead['owner']['id']);

        // A ceiling is a ceiling: once the free seat is full too, the queue stays quiet.
        $this->patchJson($this->crm('assignment-rules/'.$rule['id']), ['max_open' => 1])->assertOk();

        $overflow = $this->postJson($this->crm('leads'), ['name' => 'Nobody wants me', 'source' => 'website'])
            ->assertCreated()->json('data.lead');

        $this->assertNull($overflow['owner']);
        // The ledger counts what was handed over, not what was asked: a refusal
        // at the ceiling leaves the rule's total where it was.
        $this->assertSame(1, (int) AssignmentRule::query()->find($rule['id'])->assigned_count);

        // The screen reads the load back so a pool is chosen with it visible.
        $seats = $this->getJson($this->crm('assignment-rules'))->assertOk()->json('data.seats');
        $byId = collect($seats)->keyBy('id');
        $this->assertSame(2, $byId[$busy->id]['holding']);
        $this->assertSame(1, $byId[$free->id]['holding']);
        $this->assertSame(1, $this->getJson($this->crm('assignment-rules'))->assertOk()->json('data.unowned'));
    }

    public function test_a_rule_only_speaks_for_the_leads_it_was_written_for(): void
    {
        [$workspace, $owner] = $this->workspace();
        $north = $this->seat($workspace, SuiteMember::ROLE_AGENT);
        $everyone = $this->seat($workspace, SuiteMember::ROLE_AGENT);

        Sanctum::actingAs($owner);

        $this->postJson($this->crm('assignment-rules'), [
            'name' => 'Mandalay first',
            'match_field' => 'city',
            'match_operator' => 'is',
            'match_value' => 'Mandalay',
            'member_ids' => [$north->id],
        ])->assertCreated()->assertJsonPath('data.rule.match_operator', 'is');

        $this->postJson($this->crm('assignment-rules'), [
            'name' => 'Anyone left over',
            'member_ids' => [$everyone->id],
            'position' => 1,
        ])->assertCreated();

        $city = $this->postJson($this->crm('leads'), [
            'name' => 'Myo Thein',
            'source' => 'market',
            'city' => 'Mandalay',
        ])->assertCreated()->json('data.lead');
        $this->assertSame((int) $north->id, (int) $city['owner']['id']);

        $coast = $this->postJson($this->crm('leads'), [
            'name' => 'Ye Aung',
            'source' => 'market',
            'city' => 'Sittwe',
        ])->assertCreated()->json('data.lead');
        $this->assertSame((int) $everyone->id, (int) $coast['owner']['id']);

        // A rule may not read a column a lead does not have.
        $this->assertFieldError($this->postJson($this->crm('assignment-rules'), [
            'name' => 'Impossible',
            'match_field' => 'not_a_column',
            'match_operator' => 'is',
            'match_value' => 'x',
            'member_ids' => [$north->id],
        ]), 'match_field');

        // And a rule with nobody in its pool is not a rule.
        $this->assertFieldError($this->postJson($this->crm('assignment-rules'), [
            'name' => 'Empty pool',
            'member_ids' => [],
        ]), 'member_ids');
    }

    public function test_loosening_a_rule_lets_go_of_the_value_it_was_looking_for(): void
    {
        [$workspace, $owner] = $this->workspace();
        $north = $this->seat($workspace, SuiteMember::ROLE_AGENT);
        Sanctum::actingAs($owner);

        $rule = $this->postJson($this->crm('assignment-rules'), [
            'name' => 'Mandalay first',
            'match_field' => 'city',
            'match_operator' => 'is',
            'match_value' => 'Mandalay',
            'member_ids' => [$north->id],
        ])->assertCreated()->json('data.rule');

        $this->assertSame('Mandalay', $rule['match_value']);

        // The screen resends the rule every time it is edited, so a blank value
        // next to "any" is the manager widening it to every lead — the value the
        // rule used to hunt for has to go, or it comes back the moment someone
        // narrows the rule again.
        $loosened = $this->patchJson($this->crm('assignment-rules/'.$rule['id']), [
            'name' => 'Every lead in the book',
            'subject' => AssignmentRule::SUBJECT_LEAD,
            'match_field' => null,
            'match_operator' => AssignmentRule::OPERATOR_ANY,
            'match_value' => null,
            'member_ids' => [$north->id],
            'strategy' => AssignmentRule::STRATEGY_ROUND_ROBIN,
        ])->assertOk()->json('data.rule');

        $this->assertSame('any', $loosened['match_operator']);
        $this->assertNull($loosened['match_value']);
        $this->assertNull($loosened['match_field']);

        $coast = $this->postJson($this->crm('leads'), [
            'name' => 'Ye Aung',
            'source' => 'market',
            'city' => 'Sittwe',
        ])->assertCreated()->json('data.lead');
        $this->assertSame((int) $north->id, (int) $coast['owner']['id']);
    }

    public function test_the_leads_nobody_owns_are_handed_out_in_one_go(): void
    {
        [$workspace, $owner] = $this->workspace();
        $first = $this->seat($workspace, SuiteMember::ROLE_AGENT);
        $second = $this->seat($workspace, SuiteMember::ROLE_AGENT);

        Sanctum::actingAs($owner);

        // Captured before the rule existed.
        for ($i = 1; $i <= 5; $i++) {
            $this->postJson($this->crm('leads'), ['name' => 'Backlog '.$i, 'source' => 'walk_in'])->assertCreated();
        }

        // A lost cause is not work and stays where it is.
        $cold = $this->postJson($this->crm('leads'), [
            'name' => 'Not interested',
            'source' => 'walk_in',
            'status' => Lead::STATUS_UNQUALIFIED,
        ])->assertCreated()->json('data.lead');

        // Only the work are counted as waiting: a lead somebody turned down is not
        // a name the queue should be handing out.
        $this->assertSame(5, $this->getJson($this->crm('assignment-rules'))->assertOk()->json('data.unowned'));

        $this->postJson($this->crm('assignment-rules'), [
            'name' => 'Clear the backlog',
            'member_ids' => [$first->id, $second->id],
        ])->assertCreated();

        $balanced = $this->postJson($this->crm('assignment-rules/balance'), [])->assertOk()->json('data');
        $this->assertSame(5, $balanced['assigned']);
        $this->assertSame(0, $balanced['skipped']);
        $this->assertSame(0, $balanced['unowned']);

        $this->assertNull(Lead::query()->find($cold['id'])->owner_member_id);
        $this->assertSame(3, Lead::query()->where('owner_member_id', $first->id)->count());
        $this->assertSame(2, Lead::query()->where('owner_member_id', $second->id)->count());
    }

    public function test_the_month_is_counted_where_its_deals_are_expected(): void
    {
        [$workspace, $owner] = $this->workspace();
        $agent = $this->seat($workspace, SuiteMember::ROLE_AGENT);
        Sanctum::actingAs($owner);

        $pipeline = $this->pipelineId();
        $won = $this->stageOf($pipeline, 'Won');
        $negotiation = $this->stageOf($pipeline, 'Negotiation');
        $proposal = $this->stageOf($pipeline, 'Proposal');
        $qualification = $this->stageOf($pipeline, 'Qualification');
        $period = '2027-05-15';

        // 1.00M already banked this month, 900k at 80%, 400k at 55%, 200k at 10%,
        // 700k with no date at all and 500k expected next month.
        $this->deal($workspace, 'Banked', $won, 1000000, $period, $agent, close: true);
        $this->deal($workspace, 'Nearly', $negotiation, 900000, $period, $agent);
        $this->deal($workspace, 'Hoping', $proposal, 400000, $period, $agent);
        $this->deal($workspace, 'Barely', $qualification, 200000, $period, $agent);
        $this->deal($workspace, 'Undated', $negotiation, 700000, null, $agent);
        $this->deal($workspace, 'Next month', $negotiation, 500000, '2027-06-20', $agent);

        $this->postJson($this->crm('forecast/targets'), [
            'period' => $period,
            'amount' => 2000000,
            'note' => 'The May number the owner wrote on the board.',
        ])->assertCreated()->assertJsonPath('data.target.amount', 2000000);

        $forecast = $this->getJson($this->crm('forecast?period='.$period.'&owners=1'))
            ->assertOk()
            ->json('data');

        $this->assertSame('2027-05-01', $forecast['period']);
        $this->assertSame('2027-05-31', $forecast['to']);
        $this->assertSame(1000000, $forecast['won']);
        $this->assertSame(900000, $forecast['buckets']['committed']);
        $this->assertSame(400000, $forecast['buckets']['best_case']);
        $this->assertSame(200000, $forecast['buckets']['pending']);
        $this->assertSame(700000, $forecast['buckets']['unscheduled']);
        $this->assertSame(500000, $forecast['buckets']['outside']);
        $this->assertSame(1500000, $forecast['buckets']['open_in_period']);

        // expected = banked + committed + half of best case = 1,000,000 + 900,000 + 200,000
        $this->assertSame(2100000, $forecast['expected']);
        $this->assertSame(2500000, $forecast['optimistic']);
        $this->assertSame(0, $forecast['gap']);
        $this->assertSame(105, $forecast['attainment']);
        $this->assertSame(1920000, $forecast['weighted']);
        $this->assertSame(1, $forecast['deals']['committed']);
        $this->assertSame(1, $forecast['deals']['unscheduled']);
        $this->assertSame(5, $forecast['deals']['open']);
        $this->assertSame(3, $forecast['deals']['in_period']);
        $this->assertSame('ATT', $forecast['currency']);

        // A target is upserted per seat and month, not stacked: the same month
        // written twice leaves a forecast guessing which number the shop means.
        $first_target = $this->postJson($this->crm('forecast/targets'), [
            'period' => $period,
            'amount' => 4000000,
        ])->assertOk()->json('data.target');
        $this->assertSame(4000000, $first_target['amount']);

        $this->assertSame(1, ForecastTarget::query()->count());
        $this->assertSame(1, count($this->getJson($this->crm('forecast?period='.$period))->assertOk()->json('data.targets')));

        $relaunched = $this->getJson($this->crm('forecast?period=2027-05-20'))->assertOk()->json('data');
        $this->assertSame(4000000, $relaunched['target']);
        $this->assertSame(1900000, $relaunched['gap']);
        $this->assertSame(53, $relaunched['attainment']);

        // A seat's own target sits beside its own pipeline.
        $this->postJson($this->crm('forecast/targets'), [
            'period' => $period,
            'member_id' => $agent->id,
            'amount' => 1000000,
        ])->assertCreated();
        $this->assertSame(2, ForecastTarget::query()->count());

        $seat = collect($this->getJson($this->crm('forecast?period='.$period.'&owners=1'))
            ->assertOk()->json('data.owners'))->firstWhere('member_id', $agent->id);
        $this->assertSame(1000000, $seat['target']);
        $this->assertSame(210, $seat['attainment']);

        // Seat by seat, the same month.
        $owners = collect($forecast['owners'])->firstWhere('member_id', $agent->id);
        $this->assertIsArray($owners);
        $this->assertSame(5, $owners['open_deals']);
        $this->assertSame(1000000, $owners['won']);
        $this->assertSame(900000, $owners['committed']);
        $this->assertSame(2100000, $owners['expected']);
    }

    public function test_the_copies_a_list_grew_are_gathered_and_folded_into_one(): void
    {
        /** @var TagService $tags */
        $tags = app(TagService::class);
        [$workspace, $owner] = $this->workspace();
        $agent = $this->seat($workspace, SuiteMember::ROLE_AGENT);
        Sanctum::actingAs($owner);

        // The keeper knows the name and nothing else; the copy has the phone tail,
        // the email and a city, and is the one that has been worked.
        $keeper = $this->postJson($this->crm('leads'), [
            'name' => 'Thida Aung',
            'company' => 'Bago Rice Mill',
            'source' => 'referral',
            'status' => Lead::STATUS_QUALIFIED,
        ])->assertCreated()->json('data.lead');

        // Saved with the escape hatch on: this is the second name a seller typed
        // before the duplicate check existed, which is exactly what the report is
        // for.
        $copy = $this->postJson($this->crm('leads'), [
            'name' => 'Thida Aung',
            'company' => 'Bago Rice Mill',
            'source' => 'market',
            'email' => 'Thida@BagoMill.example',
            'phone' => '09-777-1234',
            'city' => 'Bago',
            'value' => 400000,
            'rating' => 4,
            'allow_duplicate' => true,
        ])->assertCreated()->json('data.lead');

        $this->assertNotSame($keeper['id'], $copy['id']);

        // Work hangs on the copy: a call, a deal and a tag.
        $this->postJson($this->crm('activities'), [
            'kind' => 'call',
            'title' => 'Rang back',
            'lead_id' => $copy['id'],
        ])->assertCreated();

        $deal = $this->postJson($this->crm('deals'), [
            'name' => 'Mill rice, 40 bags',
            'amount' => 400000,
            'lead_id' => $copy['id'],
        ])->assertCreated()->json('data.deal');

        $tags->attach($workspace, SuiteSubjects::LEAD, (int) $copy['id'], 'Rice', $agent);

        $report = $this->getJson($this->crm('leads/duplicates'))->assertOk()->json('data');
        $this->assertSame(1, $report['sets']);
        $this->assertSame(2, count($report['groups'][0]['leads']));
        $this->assertSame((int) $keeper['id'], $report['groups'][0]['keep_id']);
        $this->assertContains('the same email address', $report['groups'][0]['matched_by']);

        $merged = $this->postJson($this->crm('leads/'.$keeper['id'].'/merge'), ['lead_ids' => [$copy['id']]])
            ->assertOk()
            ->json('data');

        $this->assertSame([(int) $copy['id']], $merged['merged']);
        $this->assertContains('email', $merged['filled']);
        $this->assertContains('phone', $merged['filled']);
        $this->assertContains('city', $merged['filled']);
        $this->assertSame(1, $merged['moved']['activities']);
        $this->assertSame(1, $merged['moved']['deals']);
        $this->assertSame(1, $merged['moved']['tags']);

        // The keeper now reads as one record should.
        $this->assertSame('thida@bagomill.example', strtolower((string) $merged['lead']['email']));
        $this->assertSame('097771234', $merged['lead']['phone']);
        $this->assertSame('Bago', $merged['lead']['city']);
        $this->assertSame(400000, $merged['lead']['value']);
        $this->assertSame(4, $merged['lead']['rating']);
        $this->assertSame(Lead::STATUS_QUALIFIED, $merged['lead']['status']);

        // The copy stops being work and says what it was a copy of.
        $filed = Lead::query()->find($copy['id']);
        $this->assertSame(Lead::STATUS_DUPLICATE, $filed->status);
        $this->assertSame((int) $keeper['id'], (int) $filed->duplicate_of_lead_id);

        // Nothing was deleted: the trail of both rows is still readable.
        $this->assertSame(1, Activity::query()->where('lead_id', $keeper['id'])->count());
        $this->assertSame($keeper['id'], Deal::query()->find($deal['id'])->lead_id);
        $this->assertDatabaseHas('crm_lead_history', [
            'lead_id' => $keeper['id'],
            'action' => LeadHistory::ACTION_MERGED,
        ], 'business');
        $this->assertDatabaseHas('crm_lead_history', [
            'lead_id' => $copy['id'],
            'action' => LeadHistory::ACTION_MARKED_DUPLICATE,
        ], 'business');

        // A folded-in lead cannot be merged again into its own keeper.
        $this->assertFieldError($this->postJson($this->crm('leads/'.$copy['id'].'/merge'), [
            'lead_ids' => [$keeper['id']],
        ]), 'lead');

        // And the report has nothing left to say about them.
        $this->assertSame(0, $this->getJson($this->crm('leads/duplicates'))->assertOk()->json('data.sets'));
    }

    /* ---------- helpers ---------- */

    private function moveDeal(int $id, int $stage, array $extra): TestResponse
    {
        return $this->postJson($this->crm('deals/'.$id.'/move'), ['stage_id' => $stage] + $extra);
    }

    private function deal(
        SuiteWorkspace $workspace,
        string $name,
        array $stage,
        int $amount,
        ?string $closesOn,
        SuiteMember $owner,
        bool $close = false,
    ): Deal {
        return Deal::query()->create([
            'workspace_id' => $workspace->id,
            'name' => $name,
            'pipeline_id' => (int) $stage['pipeline_id'],
            'stage_id' => $stage['id'],
            'owner_member_id' => $owner->id,
            'amount' => $amount,
            'currency' => $workspace->currencyCode(),
            'probability' => $close ? 100 : $stage['probability'],
            'expected_close_on' => $closesOn,
            'status' => $close ? Deal::STATUS_WON : Deal::STATUS_OPEN,
            'closed_at' => $close ? $closesOn.' 10:00:00' : null,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function stageOf(int $pipelineId, string $name): array
    {
        $stage = collect($this->getJson($this->crm('pipelines/'.$pipelineId))->assertOk()->json('data.pipeline.stages'))
            ->firstWhere('name', $name);

        $this->assertIsArray($stage);

        return $stage + ['pipeline_id' => $pipelineId];
    }

    private function pipelineId(): int
    {
        return (int) $this->getJson($this->crm('pipelines'))->assertOk()->json('data.0.id');
    }

    private function party(string $name): int
    {
        return (int) $this->postJson($this->books('parties'), [
            'kind' => 'customer',
            'name' => $name,
        ])->assertCreated()->json('data.party.id');
    }

    private function assertFieldError(TestResponse $response, string $field): void
    {
        $response->assertUnprocessable();

        $this->assertArrayHasKey($field, $this->fields($response));
    }

    /**
     * The v1 envelope carries a rejection as `error.details.fields`, which is where
     * the PWA reads the message that goes under the input.
     *
     * @return array<string, mixed>
     */
    private function fields(TestResponse $response): array
    {
        $details = (array) $response->json('error.details');

        return isset($details['fields']) && is_array($details['fields']) ? $details['fields'] : $details;
    }

    private function crm(string $path = ''): string
    {
        return '/api/v1/suite/crm'.($path === '' ? '' : '/'.$path);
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
            'phone' => '0978000'.random_int(10000, 99999),
            'username' => 'depth-'.uniqid(),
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
            'username' => 'depth-seat-'.uniqid(),
        ]);

        return SuiteMember::query()->create([
            'workspace_id' => $workspace->id,
            'user_id' => $user->id,
            'role' => $role,
            'status' => SuiteMember::STATUS_ACTIVE,
        ]);
    }
}
