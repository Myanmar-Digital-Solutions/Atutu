<?php

namespace App\Modules\Crm\Http\Controllers;

use App\Modules\Crm\Models\AssignmentRule;
use App\Modules\Crm\Models\Deal;
use App\Modules\Crm\Models\Lead;
use App\Modules\Crm\Services\AssignmentRuleService;
use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Support\SuiteAccess;
use App\Modules\Suite\Support\SuiteContext;
use App\Modules\Suite\Support\SuiteSubjects;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Who the next record belongs to, decided once instead of at every capture.
 *
 * A shop with four sellers and one phone line needs this: whoever picks up types
 * the lead in, and the queue should know whose name goes on it. The rule is kept
 * deliberately small — one field, one pool, one sharing method — because a rule a
 * manager cannot explain to the person it just handed work to is a rule that gets
 * switched off.
 *
 * Nothing here moves a lead a person has already named an owner for. The rule
 * speaks at capture and when the merchant presses "hand out the unowned ones",
 * and is silent everywhere else.
 */
class AssignmentRuleController extends CrmController
{
    public function __construct(private readonly AssignmentRuleService $rules) {}

    public function index(Request $request, SuiteContext $context): JsonResponse
    {
        $workspace = $this->authorize($context, SuiteAccess::ACTION_READ);
        $subject = $this->subject($request->input('subject'));

        return response()->json([
            'rules' => $this->rows($workspace, $this->rules->catalogue($workspace, $subject)),
            'seats' => $this->seats($workspace, $subject),
            'fields' => $this->fields($subject),
            'strategies' => AssignmentRule::STRATEGIES,
            'operators' => AssignmentRule::OPERATORS,
            'subject' => $subject,
            'unowned' => $this->unowned($workspace, $subject),
        ]);
    }

    public function store(Request $request, SuiteContext $context): JsonResponse
    {
        $workspace = $this->allow($context, 'leads.assign', SuiteAccess::ACTION_MANAGE);

        return response()->json(
            ['rule' => $this->present($workspace, $this->rules->save($workspace, $this->attributes($request)))],
            201,
        );
    }

    public function update(Request $request, SuiteContext $context, int $rule): JsonResponse
    {
        $workspace = $this->allow($context, 'leads.assign', SuiteAccess::ACTION_MANAGE);

        $row = $this->rules->save(
            $workspace,
            $this->attributes($request, false),
            $this->find($context, AssignmentRule::class, $rule, 'No such rule in this workspace.'),
        );

        return response()->json(['rule' => $this->present($workspace, $row)]);
    }

    public function destroy(SuiteContext $context, int $rule): JsonResponse
    {
        $this->allow($context, 'leads.assign', SuiteAccess::ACTION_MANAGE);
        $this->rules->remove($this->find($context, AssignmentRule::class, $rule, 'No such rule in this workspace.'));

        return response()->json(['removed' => $rule]);
    }

    /**
     * The order the rules are tried in, since the first that matches is the one
     * that speaks.
     */
    public function reorder(Request $request, SuiteContext $context): JsonResponse
    {
        $workspace = $this->allow($context, 'leads.assign', SuiteAccess::ACTION_MANAGE);

        $validated = $request->validate([
            'subject' => ['nullable', 'string', 'in:'.implode(',', AssignmentRule::SUBJECTS)],
            'rule_ids' => ['required', 'array', 'min:1', 'max:'.AssignmentRuleService::MAX_RULES],
            'rule_ids.*' => ['integer'],
        ]);

        $subject = (string) ($validated['subject'] ?? AssignmentRule::SUBJECT_LEAD);

        return response()->json([
            'rules' => $this->rows($workspace, $this->rules->reorder($workspace, $subject, $validated['rule_ids'])),
        ]);
    }

    /**
     * Deal out what is sitting with nobody on it.
     */
    public function balance(Request $request, SuiteContext $context): JsonResponse
    {
        $workspace = $this->allow($context, 'leads.assign');
        $subject = $this->subject($request->input('subject'));

        $done = $this->rules->balance($workspace, $subject, $context->member());

        return response()->json($done + [
            'subject' => $subject,
            'unowned' => $this->unowned($workspace, $subject),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function attributes(Request $request, bool $create = true): array
    {
        // An update says only what changes: the rest of the rule stays as it was,
        // so switching a ceiling off does not first require retyping the pool.
        $presence = $create ? 'required' : 'sometimes';

        return $request->validate([
            'subject' => ['nullable', 'string', 'in:'.implode(',', AssignmentRule::SUBJECTS)],
            'name' => [$presence, 'string', 'min:3', 'max:120'],
            'match_field' => ['nullable', 'string', 'max:40'],
            'match_operator' => ['nullable', 'string', 'in:'.implode(',', AssignmentRule::OPERATORS)],
            'match_value' => ['nullable', 'string', 'max:160'],
            'member_ids' => [$presence, 'array', 'min:1', 'max:'.AssignmentRule::MAX_POOL],
            'member_ids.*' => ['integer'],
            'strategy' => ['nullable', 'string', 'in:'.implode(',', AssignmentRule::STRATEGIES)],
            'max_open' => ['nullable', 'integer', 'between:1,5000'],
            'is_active' => ['nullable', 'boolean'],
            'position' => ['nullable', 'integer', 'min:0', 'max:999'],
        ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rows(SuiteWorkspace $workspace, iterable $rules): array
    {
        $out = [];

        foreach ($rules as $rule) {
            $out[] = $this->present($workspace, $rule);
        }

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    private function present(SuiteWorkspace $workspace, AssignmentRule $rule): array
    {
        $pool = array_map('intval', (array) $rule->member_ids);
        $seats = SuiteMember::query()
            ->with('user')
            ->where('workspace_id', $workspace->id)
            ->whereIn('id', $pool)
            ->get();

        return [
            'id' => (int) $rule->id,
            'subject' => $rule->subject,
            'name' => $rule->name,
            'match_field' => $rule->match_field,
            'match_operator' => $rule->match_operator,
            'match_value' => $rule->match_value,
            'member_ids' => $pool,
            'members' => $seats->map(static fn (SuiteMember $seat): array => [
                'id' => (int) $seat->id,
                'name' => $seat->user?->name,
                'role' => $seat->role,
                'status' => $seat->status,
            ])->values()->all(),
            'strategy' => $rule->strategy,
            'max_open' => $rule->max_open === null ? null : (int) $rule->max_open,
            'position' => (int) $rule->position,
            'is_active' => (bool) $rule->is_active,
            'assigned_count' => (int) $rule->assigned_count,
            'last_assigned_at' => $rule->last_assigned_at?->toIso8601String(),
        ];
    }

    /**
     * The people a rule may be pointed at, with what each is already holding, so
     * the pool is chosen with the load visible rather than guessed at.
     *
     * @return list<array<string, mixed>>
     */
    private function seats(SuiteWorkspace $workspace, string $subject): array
    {
        $held = $this->held($workspace, $subject);

        return SuiteMember::query()
            ->with('user')
            ->where('workspace_id', $workspace->id)
            ->where('status', SuiteMember::STATUS_ACTIVE)
            ->where('role', '!=', SuiteMember::ROLE_VIEWER)
            ->orderBy('role')
            ->orderBy('id')
            ->limit(200)
            ->get()
            ->map(static fn (SuiteMember $seat): array => [
                'id' => (int) $seat->id,
                'name' => (string) ($seat->user?->name ?? 'Seat '.$seat->id),
                'role' => (string) $seat->role,
                'holding' => (int) ($held[(int) $seat->id] ?? 0),
            ])
            ->values()
            ->all();
    }

    /**
     * How much of this kind each seat is holding right now, keyed by seat id.
     *
     * @return array<int, int>
     */
    private function held(SuiteWorkspace $workspace, string $subject): array
    {
        $rows = $subject === AssignmentRule::SUBJECT_DEAL
            ? Deal::query()
                ->where('workspace_id', $workspace->id)
                ->where('status', Deal::STATUS_OPEN)
                ->whereNotNull('owner_member_id')
                ->selectRaw('owner_member_id, count(*) as aggregate')
                ->groupBy('owner_member_id')
                ->get()
            : Lead::query()
                ->where('workspace_id', $workspace->id)
                ->whereIn('status', Lead::WORKABLE_STATUSES)
                ->whereNotNull('owner_member_id')
                ->selectRaw('owner_member_id, count(*) as aggregate')
                ->groupBy('owner_member_id')
                ->get();

        $out = [];

        foreach ($rows as $row) {
            $out[(int) $row->owner_member_id] = (int) $row->aggregate;
        }

        return $out;
    }

    /**
     * @return list<string>
     */
    private function fields(string $subject): array
    {
        $allowed = ['source', 'status', 'industry', 'country', 'state', 'city', 'rating', 'owner_member_id'];

        return array_values(array_intersect($allowed, SuiteSubjects::columns($subject)));
    }

    private function unowned(SuiteWorkspace $workspace, string $subject): int
    {
        $query = $subject === AssignmentRule::SUBJECT_DEAL
            ? Deal::query()->where('workspace_id', $workspace->id)->where('status', Deal::STATUS_OPEN)
            : Lead::query()->where('workspace_id', $workspace->id)->whereIn('status', Lead::WORKABLE_STATUSES);

        return (int) $query->whereNull('owner_member_id')->count();
    }

    private function subject(mixed $given): string
    {
        $subject = trim((string) $given);

        return in_array($subject, AssignmentRule::SUBJECTS, true)
            ? $subject
            : AssignmentRule::SUBJECT_LEAD;
    }
}
