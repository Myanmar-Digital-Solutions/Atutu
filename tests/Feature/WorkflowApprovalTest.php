<?php

namespace Tests\Feature;

use App\Modules\Crm\Models\Lead;
use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Users\Models\User;
use App\Modules\Workflow\Models\Approval;
use App\Modules\Workflow\Models\Workflow;
use App\Modules\Workflow\Models\WorkflowRun;
use App\Modules\Workflow\Services\ApprovalService;
use App\Modules\Workflow\Services\WorkflowRunner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class WorkflowApprovalTest extends TestCase
{
    use RefreshDatabase;

    private SuiteWorkspace $workspace;

    private SuiteMember $manager;

    private SuiteMember $agent;

    protected function setUp(): void
    {
        parent::setUp();

        $owner = User::factory()->create();

        $this->workspace = SuiteWorkspace::query()->create([
            'name' => 'Trader', 'slug' => 'trader', 'status' => 'active', 'owner_id' => $owner->id,
        ]);

        $this->manager = SuiteMember::query()->create([
            'workspace_id' => $this->workspace->id,
            'user_id' => User::factory()->create()->id,
            'role' => SuiteMember::ROLE_MANAGER,
            'status' => SuiteMember::STATUS_ACTIVE,
            'joined_at' => now(),
        ]);

        $this->agent = SuiteMember::query()->create([
            'workspace_id' => $this->workspace->id,
            'user_id' => User::factory()->create()->id,
            'role' => SuiteMember::ROLE_AGENT,
            'status' => SuiteMember::STATUS_ACTIVE,
            'joined_at' => now(),
        ]);
    }

    private function lead(array $attributes = []): Lead
    {
        return Lead::query()->create($attributes + [
            'workspace_id' => $this->workspace->id,
            'name' => 'U Kyaw',
            'source' => 'walk_in',
            'status' => 'new',
            'owner_member_id' => $this->agent->id,
        ]);
    }

    private function workflow(array $steps): Workflow
    {
        $workflow = Workflow::query()->create([
            'app' => 'crm',
            'subject_type' => 'lead',
            'name' => 'Qualify walk-ins',
            'status' => Workflow::STATUS_ACTIVE,
            'is_active' => true,
            'created_by_member_id' => $this->manager->id,
            'workspace_id' => $this->workspace->id,
        ]);

        foreach ($steps as $index => $step) {
            $workflow->steps()->create($step + ['position' => $index + 1]);
        }

        return $workflow;
    }

    public function test_a_matching_condition_lets_actions_run(): void
    {
        $lead = $this->lead(['status' => 'new']);

        $workflow = $this->workflow([
            ['step_type' => 'trigger', 'config' => ['on' => ['created']]],
            ['step_type' => 'condition', 'config' => ['filters' => [['field' => 'status', 'op' => 'eq', 'value' => 'new']]]],
            ['step_type' => 'action', 'config' => ['type' => 'set', 'field' => 'status', 'value' => 'contacted']],
        ]);

        $runner = app(WorkflowRunner::class);

        $result = $runner->run($this->workspace, $workflow, 'lead', $lead->id, 'created');

        $this->assertSame(WorkflowRun::STATUS_SUCCESS, $result['status']);
        $this->assertSame('contacted', $lead->fresh()->status);
    }

    public function test_a_mismatching_condition_halt_skips_actions(): void
    {
        $lead = $this->lead(['status' => 'qualified']);

        $workflow = $this->workflow([
            ['step_type' => 'trigger', 'config' => ['on' => ['created']]],
            ['step_type' => 'condition', 'config' => ['filters' => [['field' => 'status', 'op' => 'eq', 'value' => 'new']]]],
            ['step_type' => 'action', 'config' => ['type' => 'set', 'field' => 'status', 'value' => 'contacted']],
        ]);

        app(WorkflowRunner::class)->run($this->workspace, $workflow, 'lead', $lead->id, 'created');

        $this->assertSame('qualified', $lead->fresh()->status);
        $this->assertSame(WorkflowRun::STATUS_SUCCESS, WorkflowRun::query()->latest('id')->first()->status);
    }

    public function test_a_workflow_can_request_an_approval(): void
    {
        $lead = $this->lead();

        $workflow = $this->workflow([
            ['step_type' => 'trigger', 'config' => ['on' => ['created']]],
            ['step_type' => 'action', 'config' => ['type' => 'approval', 'title' => 'Discount above 10%', 'steps' => [['min_role' => 'manager']]]],
        ]);

        app(WorkflowRunner::class)->run($this->workspace, $workflow, 'lead', $lead->id, 'created');

        $this->assertDatabaseHas('approvals', [
            'workspace_id' => $this->workspace->id,
            'subject_type' => 'lead',
            'subject_id' => $lead->id,
            'status' => Approval::STATUS_PENDING,
        ], 'business');
    }

    public function test_an_approval_chain_advances_step_by_step(): void
    {
        $service = app(ApprovalService::class);
        $lead = $this->lead();

        $approval = $service->request(
            $this->workspace,
            'crm',
            'lead',
            $lead->id,
            'Discount above 10%',
            [
                ['min_role' => 'manager'],
                ['approver_member_id' => $this->manager->id],
            ],
            $this->agent,
        );

        $this->assertSame(Approval::STATUS_PENDING, $approval->status);
        $this->assertSame(2, $approval->steps()->count());

        // The requester may never approve their own request.
        try {
            $service->decide($approval, $this->agent, true);
            $this->fail('The requester approved their own request.');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }

        // A member on the first step's role floor clears it; the chain advances.
        $approval = $service->decide($approval, $this->manager, true, 'Numbers look right');

        $this->assertSame(Approval::STATUS_PENDING, $approval->status);
        $this->assertSame($approval->steps()->where('position', 2)->first()->id, $approval->current_step_id);

        $approval = $service->decide($approval, $this->manager, true);

        $this->assertSame(Approval::STATUS_APPROVED, $approval->status);
        $this->assertNotNull($approval->decided_at);
    }

    public function test_a_once_workflow_fires_a_single_time_per_record(): void
    {
        $lead = $this->lead();

        $workflow = $this->workflow([
            ['step_type' => 'trigger', 'config' => ['on' => ['created'], 'once' => true]],
            ['step_type' => 'action', 'config' => ['type' => 'set', 'field' => 'source', 'value' => 'auto_tagged']],
        ]);

        $runner = app(WorkflowRunner::class);

        $first = $runner->run($this->workspace, $workflow, 'lead', $lead->id, 'created');
        $second = $runner->run($this->workspace, $workflow, 'lead', $lead->id, 'created');

        $this->assertSame(WorkflowRun::STATUS_SUCCESS, $first['status']);
        $this->assertSame(WorkflowRun::STATUS_SKIPPED, $second['status']);
        $this->assertSame(1, WorkflowRun::query()->where('workflow_id', $workflow->id)->count());
        $this->assertSame('auto_tagged', $lead->fresh()->source);
    }
}
