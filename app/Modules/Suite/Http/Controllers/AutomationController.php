<?php

namespace App\Modules\Suite\Http\Controllers;

use App\Modules\Crm\Models\Activity;
use App\Modules\Suite\Models\Automation;
use App\Modules\Suite\Models\AutomationRun;
use App\Modules\Suite\Services\AutomationService;
use App\Modules\Suite\Support\PrimitivePayload;
use App\Modules\Suite\Support\SuiteAccess;
use App\Modules\Suite\Support\SuiteApps;
use App\Modules\Suite\Support\SuiteContext;
use App\Modules\Suite\Support\SuiteSubjects;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Rules the workspace writes for itself: when a record changes, do this.
 *
 * Managing a rule is a manager's job, because a rule acts as its author on
 * somebody else's record — an agent may file a ticket, but only a manager may
 * decide that every ticket gets filed a certain way.
 */
class AutomationController extends SuitePrimitiveController
{
    public function __construct(private readonly AutomationService $automations) {}

    public function index(Request $request, SuiteContext $context): JsonResponse
    {
        $validated = $request->validate([
            'subject' => ['nullable', 'required_without:app', 'string', SuiteSubjects::rule()],
            'app' => ['nullable', 'required_without:subject', 'string', 'in:'.implode(',', SuiteApps::slugs())],
        ]);

        $token = $validated['subject'] ?? null;
        $workspace = $token === null
            ? $this->gateApp($context, (string) $validated['app'], SuiteAccess::ACTION_MANAGE)
            : $this->gate($context, $token, SuiteAccess::ACTION_MANAGE);

        $rules = $this->automations->catalogue($workspace, $token);

        // A rule belongs to the app that owns its subject, so an app named in
        // the request narrows the list to the subjects that answer to it.
        if ($token === null) {
            $app = (string) $validated['app'];
            $rules = $rules
                ->filter(static fn (Automation $rule): bool => SuiteSubjects::app((string) $rule->subject_type) === $app)
                ->values();
        }

        return response()->json([
            'automations' => $rules
                ->map(static fn (Automation $rule): array => PrimitivePayload::automation($rule))
                ->values()
                ->all(),
            'triggers' => Automation::TRIGGERS,
            'actions' => Automation::ACTIONS,
        ]);
    }

    public function store(Request $request, SuiteContext $context): JsonResponse
    {
        $validated = $this->validateRule($request, true);
        $workspace = $this->gate($context, $validated['subject'], SuiteAccess::ACTION_MANAGE);

        $rule = $this->automations->save($workspace, $this->attributes($validated));

        return response()->json(['automation' => PrimitivePayload::automation($rule)], 201);
    }

    public function update(Request $request, SuiteContext $context, int $automation): JsonResponse
    {
        $row = $this->find($context, $automation);
        $workspace = $this->gate($context, (string) $row->subject_type, SuiteAccess::ACTION_MANAGE);

        $validated = $this->validateRule($request, false);

        return response()->json([
            'automation' => PrimitivePayload::automation($this->automations->save($workspace, $this->attributes($validated, $row), $row)),
        ]);
    }

    public function destroy(SuiteContext $context, int $automation): JsonResponse
    {
        $row = $this->find($context, $automation);
        $workspace = $this->gate($context, (string) $row->subject_type, SuiteAccess::ACTION_MANAGE);

        $this->automations->remove($workspace, $row);

        return response()->json(['removed' => (int) $row->id]);
    }

    /**
     * What a rule has actually done, newest first.
     */
    public function runs(Request $request, SuiteContext $context, int $automation): JsonResponse
    {
        $row = $this->find($context, $automation);
        $workspace = $this->gate($context, (string) $row->subject_type, SuiteAccess::ACTION_MANAGE);

        $validated = $request->validate([
            'limit' => ['nullable', 'integer', 'between:1,200'],
        ]);

        return response()->json([
            'runs' => $this->automations
                ->history($workspace, $row, (int) ($validated['limit'] ?? 50))
                ->map(static fn (AutomationRun $run): array => PrimitivePayload::run($run))
                ->values()
                ->all(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function validateRule(Request $request, bool $create): array
    {
        $presence = $create ? 'required' : 'sometimes';

        return $request->validate([
            'subject' => [$presence, 'string', SuiteSubjects::rule()],
            'name' => [$presence, 'string', 'min:3', 'max:80'],
            'trigger' => ['nullable', 'string', 'in:'.implode(',', Automation::TRIGGERS)],
            'conditions' => ['nullable', 'array', 'max:'.Automation::MAX_CONDITIONS],
            'conditions.*.field' => ['required_with:conditions', 'string', 'max:60'],
            'conditions.*.op' => ['nullable', 'string', 'max:20'],
            'conditions.*.value' => ['nullable'],
            // A rule is rewritten whole when its actions change, but switching it
            // off or reordering it says nothing about them — so on an update the
            // list is optional and the stored one stays.
            'actions' => [$presence, 'array', 'min:1', 'max:'.Automation::MAX_ACTIONS],
            'actions.*.type' => ['required', 'string', 'in:'.implode(',', Automation::ACTIONS)],
            // What each action carries besides its type. A key with no rule of
            // its own is dropped from the validated input before the service
            // reads it, so an option that is not listed here never arrives.
            'actions.*.field' => ['nullable', 'string', 'max:60'],
            'actions.*.value' => ['nullable'],
            'actions.*.member_id' => ['nullable', 'integer', 'min:1'],
            'actions.*.assignee_member_id' => ['nullable', 'integer', 'min:1'],
            'actions.*.assigned_member_id' => ['nullable', 'integer', 'min:1'],
            'actions.*.name' => ['nullable', 'string', 'max:60'],
            'actions.*.tag' => ['nullable', 'string', 'max:60'],
            'actions.*.title' => ['nullable', 'string', 'max:160'],
            'actions.*.kind' => ['nullable', 'string', 'in:'.implode(',', Activity::KINDS)],
            'actions.*.due_in_hours' => ['nullable', 'integer', 'between:0,8760'],
            'actions.*.notes' => ['nullable', 'string', 'max:2000'],
            'actions.*.to' => ['nullable', 'string', 'in:assignee,actor,member'],
            'actions.*.body' => ['nullable', 'string', 'max:2000'],
            'once_per_record' => ['nullable', 'boolean'],
            'is_active' => ['nullable', 'boolean'],
            'position' => ['nullable', 'integer', 'min:0', 'max:255'],
        ]);
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function attributes(array $validated, ?Automation $row = null): array
    {
        $attributes = [
            'subject_type' => (string) ($validated['subject'] ?? $row?->subject_type ?? ''),
            'name' => (string) ($validated['name'] ?? $row?->name ?? ''),
        ];

        foreach (['trigger', 'conditions', 'actions', 'once_per_record', 'is_active', 'position'] as $key) {
            if (array_key_exists($key, $validated)) {
                $attributes[$key] = $validated[$key];
            }
        }

        return $attributes;
    }

    private function find(SuiteContext $context, int $id): Automation
    {
        $row = Automation::query()->where('workspace_id', $context->id())->whereKey($id)->first();

        abort_if($row === null, 404, 'No such rule in this workspace.');

        return $row;
    }
}
