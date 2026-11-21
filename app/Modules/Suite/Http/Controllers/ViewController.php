<?php

namespace App\Modules\Suite\Http\Controllers;

use App\Modules\Suite\Models\CustomField;
use App\Modules\Suite\Models\SavedView;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Services\SavedViewService;
use App\Modules\Suite\Support\FilterGrammar;
use App\Modules\Suite\Support\PrimitivePayload;
use App\Modules\Suite\Support\SuiteAccess;
use App\Modules\Suite\Support\SuiteContext;
use App\Modules\Suite\Support\SuiteSubjects;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The lists a person arranged once and keeps.
 */
class ViewController extends SuitePrimitiveController
{
    public function __construct(private readonly SavedViewService $views) {}

    public function index(Request $request, SuiteContext $context): JsonResponse
    {
        $validated = $request->validate([
            'subject' => ['required', 'string', SuiteSubjects::rule()],
        ]);

        $workspace = $this->gate($context, $validated['subject'], SuiteAccess::ACTION_READ);

        return response()->json([
            'views' => $this->views
                ->forMember($workspace, $validated['subject'], $context->member())
                ->map(static fn (SavedView $row): array => PrimitivePayload::view($row))
                ->values()
                ->all(),
            'limits' => ['per_subject' => SavedViewService::MAX_PER_SUBJECT],
        ]);
    }

    public function store(Request $request, SuiteContext $context): JsonResponse
    {
        $validated = $request->validate([
            'subject' => ['required', 'string', SuiteSubjects::rule()],
            'name' => ['required', 'string', 'min:2', 'max:80'],
            'filters' => ['nullable', 'array'],
            'sort_by' => ['nullable', 'string', 'max:40'],
            'sort_dir' => ['nullable', 'string', 'in:'.implode(',', SavedViewService::SORTABLE_DIRECTIONS)],
            'is_shared' => ['nullable', 'boolean'],
        ]);

        $workspace = $this->gate($context, $validated['subject']);

        $view = $this->views->save(
            $workspace,
            $context->member(),
            $this->attributes($validated),
        );

        return response()->json(['view' => PrimitivePayload::view($view)], 201);
    }

    public function update(Request $request, SuiteContext $context, int $view): JsonResponse
    {
        $row = $this->find($context, $view);

        // Reshaping your own list needs only write on the app; reshaping one
        // other people read is a manager's call.
        $isMine = (int) $row->owner_member_id === (int) $context->member()->id;
        $workspace = $this->gate(
            $context,
            (string) $row->subject_type,
            $isMine ? SuiteAccess::ACTION_WRITE : SuiteAccess::ACTION_MANAGE,
        );

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'min:2', 'max:80'],
            'filters' => ['sometimes', 'array'],
            'sort_by' => ['nullable', 'sometimes', 'string', 'max:40'],
            'sort_dir' => ['sometimes', 'string', 'in:'.implode(',', SavedViewService::SORTABLE_DIRECTIONS)],
            'is_shared' => ['sometimes', 'boolean'],
        ]);

        return response()->json([
            'view' => PrimitivePayload::view($this->views->save($workspace, $context->member(), $this->attributes($validated, $row), $row)),
        ]);
    }

    public function destroy(SuiteContext $context, int $view): JsonResponse
    {
        $row = $this->find($context, $view);

        // A shared view shapes what other people see, so only its owner or a
        // manager of the app it lists may take it away.
        $isMine = (int) $row->owner_member_id === (int) $context->member()->id;
        $workspace = $this->gate(
            $context,
            (string) $row->subject_type,
            $isMine ? SuiteAccess::ACTION_WRITE : SuiteAccess::ACTION_MANAGE,
        );

        $this->views->remove($workspace, $row);

        return response()->json(['removed' => (int) $row->id]);
    }

    /**
     * What a list of this subject can be filtered or sorted by.
     *
     * Clients build the filter builder from this rather than from a hard-coded
     * form, which is why adding a custom field makes it appear in the builder
     * with no front-end change.
     */
    public function columns(Request $request, SuiteContext $context): JsonResponse
    {
        $validated = $request->validate([
            'subject' => ['required', 'string', SuiteSubjects::rule()],
        ]);

        $workspace = $this->gate($context, $validated['subject'], SuiteAccess::ACTION_READ);
        $token = $validated['subject'];

        return response()->json([
            'subject' => $token,
            'subject_label' => SuiteSubjects::label($token),
            'columns' => SuiteSubjects::columns($token),
            'writable' => SuiteSubjects::writable($token),
            // Which column holds the person a record is with, or null when the
            // kind is not held by anybody — the builder only offers "hand it to
            // somebody" where the server would accept it.
            'owner' => SuiteSubjects::ownerColumn($token),
            'custom' => $this->customColumns($workspace, $token),
            // The question a filter may ask that is not a column of this table:
            // the labels a record wears.
            'reserved' => [FilterGrammar::TAG_FIELD],
            'operators' => FilterGrammar::OPS,
        ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function customColumns(SuiteWorkspace $workspace, string $token): array
    {
        return CustomField::query()
            ->where('workspace_id', $workspace->id)
            ->where('subject_type', $token)
            ->where('is_active', true)
            ->orderBy('position')
            ->get()
            ->map(static fn (CustomField $field): array => [
                'field' => 'custom.'.$field->key,
                'label' => $field->label,
                'type' => $field->type,
                'options' => $field->choices(),
            ])
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function attributes(array $validated, ?SavedView $row = null): array
    {
        $attributes = ['subject_type' => (string) ($validated['subject'] ?? $row?->subject_type ?? '')];

        foreach (['name', 'filters', 'sort_by', 'sort_dir', 'is_shared'] as $key) {
            if (array_key_exists($key, $validated)) {
                $attributes[$key] = $validated[$key];
            }
        }

        return $attributes;
    }

    private function find(SuiteContext $context, int $id): SavedView
    {
        $row = SavedView::query()->where('workspace_id', $context->id())->whereKey($id)->first();

        abort_if($row === null, 404, 'No such saved view in this workspace.');

        $member = $context->member();

        abort_unless($row->visibleTo($member), 403, 'That list belongs to somebody else.');

        return $row;
    }
}
