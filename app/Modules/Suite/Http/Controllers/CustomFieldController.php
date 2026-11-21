<?php

namespace App\Modules\Suite\Http\Controllers;

use App\Modules\Suite\Models\CustomField;
use App\Modules\Suite\Services\CustomFieldService;
use App\Modules\Suite\Support\PrimitivePayload;
use App\Modules\Suite\Support\SuiteAccess;
use App\Modules\Suite\Support\SuiteContext;
use App\Modules\Suite\Support\SuiteSubjects;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The columns a shop adds to its own records.
 *
 * A field is defined against one subject in one app, and the answers are stored
 * per record. Nothing here reaches into a table the apps own: a custom field
 * never changes an invoice total, because the ledger is the ledger.
 */
class CustomFieldController extends SuitePrimitiveController
{
    public function __construct(private readonly CustomFieldService $fields) {}

    public function index(Request $request, SuiteContext $context): JsonResponse
    {
        $validated = $request->validate([
            'subject' => ['required', 'string', SuiteSubjects::rule()],
            'all' => ['nullable', 'boolean'],
        ]);

        $workspace = $this->gate($context, $validated['subject'], SuiteAccess::ACTION_READ);

        return response()->json([
            'fields' => $this->fields
                ->fields($workspace, $validated['subject'], ! (bool) ($validated['all'] ?? false))
                ->map(static fn (CustomField $row): array => PrimitivePayload::field($row))
                ->values()
                ->all(),
            'types' => CustomFieldService::types(),
        ]);
    }

    public function store(Request $request, SuiteContext $context): JsonResponse
    {
        $validated = $request->validate([
            'subject' => ['required', 'string', SuiteSubjects::rule()],
            'label' => ['required', 'string', 'min:2', 'max:120'],
            'key' => ['nullable', 'string', 'max:60'],
            'type' => ['required', 'string', 'in:'.implode(',', CustomField::TYPES)],
            'options' => ['nullable', 'array'],
            'options.*' => ['nullable', 'string', 'max:80'],
            'is_required' => ['nullable', 'boolean'],
            'position' => ['nullable', 'integer', 'min:0', 'max:255'],
        ]);

        $workspace = $this->gate($context, $validated['subject'], SuiteAccess::ACTION_MANAGE);

        $field = $this->fields->save($workspace, [
            'subject_type' => $validated['subject'],
            'label' => $validated['label'],
            'key' => $validated['key'] ?? '',
            'type' => $validated['type'],
            'options' => $validated['options'] ?? [],
            'is_required' => $validated['is_required'] ?? false,
            'position' => $validated['position'] ?? null,
        ]);

        return response()->json(['field' => PrimitivePayload::field($field)], 201);
    }

    public function update(Request $request, SuiteContext $context, int $field): JsonResponse
    {
        $row = $this->find($context, $field);
        $workspace = $this->gate($context, (string) $row->subject_type, SuiteAccess::ACTION_MANAGE);

        $validated = $request->validate([
            'label' => ['sometimes', 'string', 'min:2', 'max:120'],
            'type' => ['sometimes', 'string', 'in:'.implode(',', CustomField::TYPES)],
            'options' => ['sometimes', 'array'],
            'options.*' => ['nullable', 'string', 'max:80'],
            'is_required' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
            'position' => ['sometimes', 'integer', 'min:0', 'max:255'],
        ]);

        return response()->json([
            'field' => PrimitivePayload::field($this->fields->save($workspace, [
                'subject_type' => (string) $row->subject_type,
                // The key is the address a filter or a rule uses, so it stays
                // what it was even when the label beside it changes.
                'key' => (string) $row->key,
                'label' => $validated['label'] ?? $row->label,
                'type' => $validated['type'] ?? $row->type,
                'options' => $validated['options'] ?? $row->choices(),
                'is_required' => $validated['is_required'] ?? (bool) $row->is_required,
                'is_active' => $validated['is_active'] ?? (bool) $row->is_active,
                'position' => $validated['position'] ?? $row->position,
            ], $row)),
        ]);
    }

    public function destroy(SuiteContext $context, int $field): JsonResponse
    {
        $row = $this->find($context, $field);
        $workspace = $this->gate($context, (string) $row->subject_type, SuiteAccess::ACTION_MANAGE);

        $this->fields->remove($workspace, $row);

        return response()->json(['removed' => (int) $row->id]);
    }

    /**
     * The answers one record holds, ready to sit beside its own columns.
     */
    public function values(Request $request, SuiteContext $context): JsonResponse
    {
        $validated = $request->validate([
            'subject' => ['required', 'string', SuiteSubjects::rule()],
            'id' => ['required', 'integer', 'min:1'],
        ]);

        $workspace = $this->gate($context, $validated['subject'], SuiteAccess::ACTION_READ);

        return response()->json([
            'custom' => $this->fields->valuesFor($workspace, $validated['subject'], (int) $validated['id']),
            'fields' => $this->fields
                ->fields($workspace, $validated['subject'])
                ->map(static fn (CustomField $row): array => PrimitivePayload::field($row))
                ->values()
                ->all(),
        ]);
    }

    /**
     * Store a batch of answers.
     */
    public function putValues(Request $request, SuiteContext $context): JsonResponse
    {
        $validated = $request->validate([
            'subject' => ['required', 'string', SuiteSubjects::rule()],
            'id' => ['required', 'integer', 'min:1'],
            'custom' => ['required', 'array'],
        ]);

        $workspace = $this->gate($context, $validated['subject']);

        $written = $this->fields->putValues(
            $workspace,
            $validated['subject'],
            (int) $validated['id'],
            (array) $validated['custom'],
        );

        return response()->json([
            'custom' => $this->fields->valuesFor($workspace, $validated['subject'], (int) $validated['id']),
            'written' => array_keys($written),
        ]);
    }

    private function find(SuiteContext $context, int $id): CustomField
    {
        $row = CustomField::query()->where('workspace_id', $context->id())->whereKey($id)->first();

        abort_if($row === null, 404, 'No such field defined in this workspace.');

        return $row;
    }
}
