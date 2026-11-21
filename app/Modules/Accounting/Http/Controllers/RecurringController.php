<?php

namespace App\Modules\Accounting\Http\Controllers;

use App\Modules\Accounting\Models\Document;
use App\Modules\Accounting\Models\RecurringRule;
use App\Modules\Accounting\Services\RecurringService;
use App\Modules\Accounting\Support\BooksPayload;
use App\Modules\Suite\Support\SuiteAccess;
use App\Modules\Suite\Support\SuiteContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Recurring invoices and bills: the template, the calendar, and the run.
 *
 * `run` is what the nightly schedule calls. It is also exposed, because a
 * merchant who has just changed a rule wants to see the document it produces
 * now, not tomorrow at 00:35.
 */
class RecurringController extends AccountingController
{
    public function index(Request $request, SuiteContext $context, RecurringService $recurring): JsonResponse
    {
        $workspace = $this->authorize($context, SuiteAccess::ACTION_READ);
        $validated = $request->validate([
            'status' => ['nullable', 'string', 'in:'.implode(',', RecurringRule::STATUSES).',all'],
        ]);

        $rules = RecurringRule::query()
            ->with(['template.party', 'lastDocument'])
            ->where('workspace_id', $workspace->id)
            ->when(($validated['status'] ?? 'all') !== 'all', fn ($q) => $q->where('status', $validated['status']))
            ->orderBy('next_run_on')
            ->get();

        return response()->json([
            'data' => $rules->map(static fn (RecurringRule $rule): array => BooksPayload::recurringRule($rule) + [
                'schedule' => $rule->status === RecurringRule::STATUS_ACTIVE
                    ? $recurring->schedule($rule, 4)
                    : [],
            ])->all(),
            'meta' => [
                'total' => $rules->count(),
                'active' => $rules->filter(static fn (RecurringRule $rule): bool => $rule->status === RecurringRule::STATUS_ACTIVE)->count(),
                'due_now' => $rules->filter(static fn (RecurringRule $rule): bool => $rule->status === RecurringRule::STATUS_ACTIVE
                    && $rule->next_run_on !== null
                    && $rule->next_run_on->lte(now()))->count(),
                'frequencies' => RecurringRule::FREQUENCIES,
            ],
        ]);
    }

    public function store(Request $request, SuiteContext $context, RecurringService $recurring): JsonResponse
    {
        $workspace = $this->authorize($context);
        $validated = $request->validate($this->rules());

        return response()->json([
            'rule' => BooksPayload::recurringRule($recurring->save($workspace, $context->member(), $validated)),
        ], 201);
    }

    public function update(
        Request $request,
        SuiteContext $context,
        RecurringService $recurring,
        int $rule,
    ): JsonResponse {
        $workspace = $this->authorize($context);
        $row = $this->find($context, RecurringRule::class, $rule, 'No such recurring rule in this workspace.');
        $validated = $request->validate($this->rules(false));

        return response()->json([
            'rule' => BooksPayload::recurringRule($recurring->save($workspace, $context->member(), $validated, $row)),
        ]);
    }

    public function show(SuiteContext $context, RecurringService $recurring, int $rule): JsonResponse
    {
        $this->authorize($context, SuiteAccess::ACTION_READ);
        $row = $this->find($context, RecurringRule::class, $rule, 'No such recurring rule in this workspace.');

        return response()->json([
            'rule' => BooksPayload::recurringRule($row->load('template.party', 'lastDocument')),
            'schedule' => $recurring->schedule($row),
        ]);
    }

    public function setStatus(
        Request $request,
        SuiteContext $context,
        RecurringService $recurring,
        int $rule,
    ): JsonResponse {
        $this->authorize($context);
        $row = $this->find($context, RecurringRule::class, $rule, 'No such recurring rule in this workspace.');
        $validated = $request->validate([
            'status' => ['required', 'string', 'in:'.implode(',', RecurringRule::STATUSES)],
        ]);

        return response()->json([
            'rule' => BooksPayload::recurringRule($recurring->setStatus($row, (string) $validated['status'])),
        ]);
    }

    /**
     * Bill one rule now.
     */
    public function run(Request $request, SuiteContext $context, RecurringService $recurring, int $rule): JsonResponse
    {
        $workspace = $this->authorize($context);
        $row = $this->find($context, RecurringRule::class, $rule, 'No such recurring rule in this workspace.');
        $result = $recurring->run($workspace, $context->member(), $row, $this->day($request, 'on'));

        return response()->json([
            'rule' => BooksPayload::recurringRule($result['rule']->load('template.party', 'lastDocument')),
            'document' => $result['document'] === null ? null : BooksPayload::document($result['document']->load('items')),
            'reason' => $result['reason'],
        ], $result['document'] === null ? 422 : 201);
    }

    /**
     * Run the whole workspace's due rules, the way the schedule would.
     */
    public function runDue(Request $request, SuiteContext $context, RecurringService $recurring): JsonResponse
    {
        $workspace = $this->authorize($context);
        $validated = $request->validate([
            'dry_run' => ['nullable', 'boolean'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:2000'],
        ]);

        if ((bool) ($validated['dry_run'] ?? false)) {
            return response()->json([
                'due' => $recurring->scheduleDue(now(), (int) $workspace->id),
            ]);
        }

        return response()->json($recurring->runDue(now(), (int) $workspace->id, (int) ($validated['limit'] ?? 200)));
    }

    /**
     * The lines a template would repeat, before anybody commits to a rule.
     */
    public function previewTemplate(
        Request $request,
        SuiteContext $context,
        RecurringService $recurring,
    ): JsonResponse {
        $workspace = $this->authorize($context, SuiteAccess::ACTION_READ);
        $validated = $request->validate([
            'document_id' => ['required', 'integer'],
            'frequency' => ['nullable', 'string', 'in:'.implode(',', RecurringRule::FREQUENCIES)],
            'interval' => ['nullable', 'integer', 'min:1', 'max:60'],
            'start_on' => ['nullable', 'date'],
            'count' => ['nullable', 'integer', 'min:1', 'max:24'],
        ]);

        $template = $this->find($context, Document::class, (int) $validated['document_id'], 'No such document in this workspace.');
        $start = $this->day($request, 'start_on') ?? $template->issue_date ?? now();

        $draft = new RecurringRule([
            'frequency' => (string) ($validated['frequency'] ?? RecurringRule::FREQUENCY_MONTHLY),
            'interval' => (int) ($validated['interval'] ?? 1),
            'start_on' => $start,
            'next_run_on' => $start,
        ]);

        return response()->json([
            'template' => BooksPayload::document($template->load('items', 'party')),
            'dates' => $recurring->schedule($draft, (int) ($validated['count'] ?? 6)),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function rules(bool $create = true): array
    {
        $presence = $create ? 'required' : 'sometimes';

        return [
            'document_id' => [$presence, 'integer'],
            'name' => ['nullable', 'string', 'max:120'],
            'frequency' => ['nullable', 'string', 'in:'.implode(',', RecurringRule::FREQUENCIES)],
            'interval' => ['nullable', 'integer', 'min:1', 'max:60'],
            'start_on' => ['nullable', 'date'],
            'next_run_on' => ['nullable', 'date'],
            'end_on' => ['nullable', 'date'],
            'occurrences_limit' => ['nullable', 'integer', 'min:1', 'max:1200'],
            'auto_issue' => ['nullable', 'boolean'],
            'status' => ['nullable', 'string', 'in:'.implode(',', RecurringRule::STATUSES)],
        ];
    }
}
