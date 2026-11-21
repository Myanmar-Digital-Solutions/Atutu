<?php

namespace App\Modules\Crm\Http\Controllers;

use App\Modules\Crm\Models\Lead;
use App\Modules\Crm\Services\LeadConfigService;
use App\Modules\Crm\Services\LeadDuplicateService;
use App\Modules\Crm\Services\LeadHistoryService;
use App\Modules\Crm\Services\LeadImportExportService;
use App\Modules\Crm\Services\LeadService;
use App\Modules\Crm\Support\CrmPayload;
use App\Modules\Crm\Support\LeadFilter;
use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Services\SavedViewService;
use App\Modules\Suite\Support\SuiteAccess;
use App\Modules\Suite\Support\SuiteContext;
use App\Modules\Suite\Support\SuiteSubjects;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The list of people who might buy, and the moment one of them becomes a customer.
 *
 * Everything a lead can be asked to do is here — captured, worked, handed over,
 * found again as a second copy of somebody else, imported by the thousand,
 * exported for a meeting, converted once and never twice. The rules themselves
 * are not: they live in LeadService and its collaborators, so the queue screen and
 * a spreadsheet arriving at midnight are held to the same standard.
 */
class LeadController extends CrmController
{
    public function __construct(private readonly LeadConfigService $config) {}

    public function index(
        Request $request,
        SuiteContext $context,
        SavedViewService $views,
        LeadService $leads,
    ): JsonResponse {
        $workspace = $this->allow($context, 'leads.view', SuiteAccess::ACTION_READ);
        $validated = $this->filters($request, $workspace);

        $filters = $this->selection($validated, $context);
        $view = $views->requested($workspace, $context->member(), SuiteSubjects::LEAD, $validated['view'] ?? null);

        // The view narrows first and its sort leads, so a list a colleague arranged
        // reads the way they left it; the request's own ordering comes after.
        $query = $views->sort(
            $views->filter(LeadFilter::scope(Lead::query(), $workspace, $filters, $this->config), $view),
            $view,
        );

        $rows = LeadFilter::order($query, $filters)->paginate($this->perPage($request));

        return response()->json($this->page(
            $rows,
            static fn (Lead $lead): array => CrmPayload::lead($lead),
            [
                'status' => $filters['status'],
                'counts' => $this->counts($workspace),
                'workable' => $this->config->workable($workspace),
            ],
        ));
    }

    /**
     * The vocabulary a lead screen is built from: the picklists this workspace
     * chose, who may hold a seat, and what the list can be sorted or searched by.
     */
    public function options(Request $request, SuiteContext $context): JsonResponse
    {
        $workspace = $this->allow($context, 'leads.view', SuiteAccess::ACTION_READ);

        $statuses = $this->config->statuses($workspace);
        $sources = $this->config->sources($workspace);

        return response()->json([
            'statuses' => $statuses->map(static fn ($row): array => [
                'key' => $row->key,
                'label' => $row->label,
                'color' => $row->color,
                'is_workable' => (bool) $row->is_workable,
                'is_active' => (bool) $row->is_active,
                'position' => (int) $row->position,
            ])->values()->all(),
            'sources' => $sources->map(static fn ($row): array => [
                'key' => $row->key,
                'label' => $row->label,
                'color' => $row->color,
                'is_active' => (bool) $row->is_active,
                'position' => (int) $row->position,
            ])->values()->all(),
            'owners' => SuiteMember::query()
                ->with('user')
                ->where('workspace_id', $workspace->id)
                ->where('status', SuiteMember::STATUS_ACTIVE)
                ->orderBy('id')
                ->get()
                ->map(static fn (SuiteMember $member): array => [
                    'id' => (int) $member->id,
                    'name' => $member->user?->name,
                    'role' => $member->role,
                    'job_title' => $member->job_title,
                ])
                ->values()
                ->all(),
            'sortable' => LeadFilter::SORTABLE,
            'import_columns' => LeadImportExportService::COLUMNS,
            'export_columns' => LeadImportExportService::EXPORT_COLUMNS,
            'max_rating' => Lead::MAX_RATING,
            'currency' => $workspace->currencyCode(),
        ]);
    }

    public function show(
        SuiteContext $context,
        LeadHistoryService $history,
        LeadDuplicateService $duplicates,
        int $lead,
    ): JsonResponse {
        $workspace = $this->allow($context, 'leads.view', SuiteAccess::ACTION_READ);
        $row = $this->find($context, Lead::class, $lead, 'No such lead in this workspace.');

        return response()->json([
            'lead' => CrmPayload::lead($row->load('owner.user', 'party', 'conversion.actor.user', 'duplicateOf')),
            'conversion' => CrmPayload::conversion($row->conversion),
            'deals' => $row->deals()
                ->with('stage', 'party', 'pipeline', 'document', 'lead')
                ->get()
                ->map(static fn ($deal): array => CrmPayload::deal($deal))
                ->values()
                ->all(),
            'history' => $history->for($workspace, $row)->map(static fn ($row): array => CrmPayload::history($row))->values()->all(),
            'possible_duplicates' => $row->isConverted()
                ? []
                : $duplicates->describe($duplicates->candidates($workspace, $row->only([
                    'name', 'company', 'email', 'phone', 'mobile',
                ]), (int) $row->id)),
            'trail' => ['subject' => SuiteSubjects::LEAD, 'id' => (int) $row->id],
        ]);
    }

    public function store(
        Request $request,
        SuiteContext $context,
        LeadService $leads,
    ): JsonResponse {
        $workspace = $this->allow($context, 'leads.create');
        $fields = $this->fields($request, $workspace, true);
        // The seller has seen the warning and says these are two people: the flag
        // is what lets the save through, so it has to reach the service.
        $lead = $leads->save($workspace, $fields, null, $context->member(), $fields['allow_duplicate']);

        return response()->json(['lead' => CrmPayload::lead($lead->load('owner.user', 'party'))], 201);
    }

    public function update(
        Request $request,
        SuiteContext $context,
        LeadService $leads,
        int $lead,
    ): JsonResponse {
        $workspace = $this->allow($context, 'leads.edit');
        $row = $this->find($context, Lead::class, $lead, 'No such lead in this workspace.');
        $fields = $this->fields($request, $workspace, false);
        $updated = $leads->save($workspace, $fields, $row, $context->member(), $fields['allow_duplicate']);

        return response()->json(['lead' => CrmPayload::lead($updated->load('owner.user', 'party', 'duplicateOf'))]);
    }

    /**
     * Make the contact in Books, and the deal that came with the enquiry.
     */
    public function convert(
        Request $request,
        SuiteContext $context,
        LeadService $leads,
        int $lead,
    ): JsonResponse {
        $workspace = $this->allow($context, 'leads.convert');
        $row = $this->find($context, Lead::class, $lead, 'No such lead in this workspace.');

        $validated = $request->validate([
            'name' => ['nullable', 'string', 'min:2', 'max:160'],
            'company' => ['nullable', 'string', 'max:160'],
            'email' => ['nullable', 'email', 'max:160'],
            'phone' => ['nullable', 'string', 'max:40'],
            'address' => ['nullable', 'string', 'max:300'],
            'city' => ['nullable', 'string', 'max:80'],
            'terms_days' => ['nullable', 'integer', 'between:0,365'],
            'party_id' => ['nullable', 'integer'],
            'create_deal' => ['nullable', 'boolean'],
            'deal_name' => ['nullable', 'string', 'min:2', 'max:160'],
            'amount' => ['nullable', 'integer', 'between:1,1000000000000'],
        ]);

        $result = $leads->convert($workspace, $row, $context->member(), $validated);

        return response()->json([
            'lead' => CrmPayload::lead($result['lead']),
            'party' => [
                'id' => (int) $result['party']->id,
                'kind' => $result['party']->kind,
                'name' => $result['party']->name,
            ],
            'deal' => $result['deal'] === null ? null : CrmPayload::deal($result['deal']),
            'conversion' => CrmPayload::conversion($result['conversion']),
        ]);
    }

    public function assign(
        Request $request,
        SuiteContext $context,
        LeadService $leads,
        int $lead,
    ): JsonResponse {
        $workspace = $this->allow($context, 'leads.assign');
        $row = $this->find($context, Lead::class, $lead, 'No such lead in this workspace.');

        $validated = $request->validate(['owner_member_id' => ['nullable', 'integer']]);

        return response()->json([
            'lead' => CrmPayload::lead(
                $leads->assign($workspace, $row, $validated['owner_member_id'] ?? null, $context->member())->load('owner.user'),
            ),
        ]);
    }

    /**
     * Say this lead is a second copy of one already on the list.
     */
    public function markDuplicate(
        Request $request,
        SuiteContext $context,
        LeadDuplicateService $duplicates,
        int $lead,
    ): JsonResponse {
        $workspace = $this->allow($context, 'leads.duplicates');
        $row = $this->find($context, Lead::class, $lead, 'No such lead in this workspace.');

        $validated = $request->validate(['duplicate_of_lead_id' => ['required', 'integer']]);

        $original = $this->find($context, Lead::class, (int) $validated['duplicate_of_lead_id'], 'No such lead to copy.');

        return response()->json([
            'lead' => CrmPayload::lead($duplicates->mark($workspace, $row, $original, $context->member())->load('owner.user', 'duplicateOf')),
        ]);
    }

    /**
     * The report a manager works from: names on the list that look like the same
     * person, gathered into sets rather than left as twenty separate warnings.
     */
    public function duplicates(
        Request $request,
        SuiteContext $context,
        LeadDuplicateService $duplicates,
    ): JsonResponse {
        $workspace = $this->allow($context, 'leads.duplicates');

        $validated = $request->validate(['limit' => ['nullable', 'integer', 'between:1,100']]);

        $groups = $duplicates->groups($workspace, (int) ($validated['limit'] ?? 25));

        return response()->json([
            'groups' => $groups,
            'sets' => count($groups),
            'leads' => array_sum(array_map(static fn (array $group): int => count($group['leads']) - 1, $groups)),
        ]);
    }

    /**
     * Fold copies into the lead that stays. The work hanging on each copy — its
     * calls, its tags, its answers — comes across with it, and nothing is deleted.
     */
    public function merge(
        Request $request,
        SuiteContext $context,
        LeadDuplicateService $duplicates,
        int $lead,
    ): JsonResponse {
        $workspace = $this->allow($context, 'leads.duplicates');
        $row = $this->find($context, Lead::class, $lead, 'No such lead in this workspace.');

        $validated = $request->validate([
            'lead_ids' => ['required', 'array', 'min:1', 'max:'.LeadDuplicateService::MAX_MERGE],
            'lead_ids.*' => ['integer'],
        ]);

        $done = $duplicates->merge($workspace, $row, $validated['lead_ids'], $context->member());

        return response()->json([
            'lead' => CrmPayload::lead($done['lead']->load('owner.user', 'duplicateOf')),
            'merged' => $done['merged'],
            'filled' => $done['filled'],
            'moved' => $done['moved'],
        ]);
    }

    /**
     * Take a lead off the list, history and all.
     */
    public function destroy(SuiteContext $context, LeadService $leads, int $lead): JsonResponse
    {
        $workspace = $this->allow($context, 'leads.delete');
        $row = $this->find($context, Lead::class, $lead, 'No such lead in this workspace.');

        return response()->json(['lead' => CrmPayload::lead($leads->remove($workspace, $row, $context->member()))]);
    }

    public function restore(SuiteContext $context, LeadService $leads, int $lead): JsonResponse
    {
        $workspace = $this->allow($context, 'leads.delete');

        /** @var Lead|null $row */
        $row = Lead::query()->withTrashed()->where('workspace_id', $workspace->id)->whereKey($lead)->first();

        abort_if($row === null, 404, 'No such lead in this workspace.');

        return response()->json(['lead' => CrmPayload::lead($leads->restore($workspace, $row, $context->member()))]);
    }

    /**
     * Re-file or throw away a stack of leads in one go.
     */
    public function bulkUpdate(Request $request, SuiteContext $context, LeadService $leads): JsonResponse
    {
        $workspace = $this->allow($context, 'leads.edit');

        $validated = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:200'],
            'ids.*' => ['integer'],
            'status' => ['nullable', 'string', 'max:40'],
            'source' => ['nullable', 'string', 'max:40'],
            'owner_member_id' => ['nullable', 'integer'],
            'rating' => ['nullable', 'integer', 'between:0,'.Lead::MAX_RATING],
            'industry' => ['nullable', 'string', 'max:80'],
            'country' => ['nullable', 'string', 'max:80'],
            'state' => ['nullable', 'string', 'max:80'],
            'city' => ['nullable', 'string', 'max:80'],
        ]);

        $ids = array_values(array_filter(array_map('intval', $validated['ids'])));
        $attributes = array_intersect_key($validated, array_flip(LeadService::BULK_FIELDS));

        return response()->json($leads->bulkUpdate($workspace, $ids, $attributes, $context->member()));
    }

    public function bulkDelete(Request $request, SuiteContext $context, LeadService $leads): JsonResponse
    {
        $workspace = $this->allow($context, 'leads.delete');

        $validated = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:200'],
            'ids.*' => ['integer'],
        ]);

        return response()->json($leads->bulkDelete(
            $workspace,
            array_values(array_filter(array_map('intval', $validated['ids']))),
            $context->member(),
        ));
    }

    /**
     * Run the score rule over the whole list again.
     */
    public function rescore(SuiteContext $context, LeadService $leads): JsonResponse
    {
        $workspace = $this->allow($context, 'leads.scoring');

        return response()->json(['rescored' => $leads->rescore($workspace, null, $context->member())]);
    }

    /**
     * The list as a file, filtered exactly as the screen filters it.
     */
    public function export(
        Request $request,
        SuiteContext $context,
        LeadImportExportService $io,
    ): Response {
        $workspace = $this->allow($context, 'leads.export', SuiteAccess::ACTION_READ);
        $filters = $this->selection($this->filters($request, $workspace), $context);
        $result = $io->export($workspace, $filters, $context->member());

        return $this->csv($result['csv'], 'leads-'.now()->format('Ymd-His').'.csv');
    }

    /**
     * A sheet of names in, one row at a time, with the refusals listed.
     */
    public function import(
        Request $request,
        SuiteContext $context,
        LeadImportExportService $io,
    ): JsonResponse {
        $workspace = $this->allow($context, 'leads.import');

        $validated = $request->validate([
            'file' => ['required', 'file', 'max:'.LeadImportExportService::MAX_KB],
            'update_existing' => ['nullable', 'boolean'],
        ]);

        $result = $io->import(
            $workspace,
            $request->file('file'),
            $context->member(),
            (bool) ($validated['update_existing'] ?? false),
        );

        return response()->json([
            'created' => $result['created'],
            'updated' => $result['updated'],
            'failed' => $result['failed'],
            'total_rows' => (int) $result['job']->total_rows,
            'errors' => array_slice($result['errors'], 0, LeadImportExportService::MAX_ERROR_ROWS),
            'truncated' => count($result['errors']) > LeadImportExportService::MAX_ERROR_ROWS,
        ], 201);
    }

    /**
     * The header row and one example, so a sheet is typed to a shape that reads.
     */
    public function template(SuiteContext $context, LeadImportExportService $io): Response
    {
        $workspace = $this->allow($context, 'leads.import', SuiteAccess::ACTION_READ);

        return $this->csv($io->template($workspace), 'leads-import-template.csv');
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function selection(array $validated, SuiteContext $context): array
    {
        $owner = $validated['owner'] ?? null;

        if ($owner === 'me') {
            $validated['owner_member_id'] = $context->member()->id;
        } elseif ($owner === 'none') {
            $validated['unassigned'] = true;
        }

        unset($validated['owner']);

        if (($validated['status'] ?? null) === null || $validated['status'] === 'open') {
            // "open" is the name the first CRM screens used for "still worth working".
            $validated['status'] = 'workable';
        }

        return $validated;
    }

    /**
     * @return array<string, mixed>
     */
    private function filters(Request $request, SuiteWorkspace $workspace): array
    {
        return $request->validate([
            'status' => ['nullable', 'string', 'in:workable,all,trashed,'.implode(',', $this->config->keys($workspace, LeadConfigService::STATUS, false))],
            'source' => ['nullable', 'string', 'in:all,'.implode(',', $this->config->keys($workspace, LeadConfigService::SOURCE, false))],
            'owner' => ['nullable', 'string', 'in:me,none'],
            'owner_member_id' => ['nullable', 'integer'],
            'industry' => ['nullable', 'string', 'max:80'],
            'country' => ['nullable', 'string', 'max:80'],
            'min_score' => ['nullable', 'integer', 'between:0,100'],
            'min_rating' => ['nullable', 'integer', 'between:0,'.Lead::MAX_RATING],
            'created_from' => ['nullable', 'date'],
            'created_to' => ['nullable', 'date'],
            'q' => ['nullable', 'string', 'max:80'],
            'sort' => ['nullable', 'string', 'in:'.implode(',', LeadFilter::SORTABLE)],
            'direction' => ['nullable', 'string', 'in:asc,desc'],
            'view' => ['nullable', 'integer'],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function fields(Request $request, SuiteWorkspace $workspace, bool $create): array
    {
        $presence = $create ? 'required' : 'sometimes';

        $validated = $request->validate([
            // A form collects a first and a last name; `name` is what every list,
            // filter and payload reads. Either half is enough to build it, so a
            // name is only required when the form carried neither.
            'name' => [$create ? 'required_without_all:first_name,last_name' : 'sometimes', 'string', 'min:2', 'max:160'],
            'first_name' => ['nullable', 'string', 'max:80'],
            'last_name' => ['nullable', 'string', 'max:80'],
            'company' => ['nullable', 'string', 'max:160'],
            'email' => ['nullable', 'email', 'max:160'],
            'phone' => ['nullable', 'string', 'max:40'],
            'mobile' => ['nullable', 'string', 'max:40'],
            'website' => ['nullable', 'string', 'max:160'],
            'source' => [$presence, 'string', 'in:'.implode(',', $this->config->keys($workspace, LeadConfigService::SOURCE))],
            'status' => ['nullable', 'string', 'in:'.implode(',', $this->config->keys($workspace, LeadConfigService::STATUS))],
            'industry' => ['nullable', 'string', 'max:80'],
            'country' => ['nullable', 'string', 'max:80'],
            'state' => ['nullable', 'string', 'max:80'],
            'city' => ['nullable', 'string', 'max:80'],
            'address' => ['nullable', 'string', 'max:300'],
            'rating' => ['nullable', 'integer', 'between:0,'.Lead::MAX_RATING],
            'employees' => ['nullable', 'integer', 'between:0,10000000'],
            'annual_revenue' => ['nullable', 'integer', 'between:0,1000000000000'],
            'value' => ['nullable', 'integer', 'between:0,1000000000000'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'owner_member_id' => ['nullable', 'integer'],
            'allow_duplicate' => ['nullable', 'boolean'],
        ]);

        $validated['allow_duplicate'] = $request->boolean('allow_duplicate');

        return $validated;
    }

    /**
     * How many leads sit in each status, so a list shows what it left out.
     *
     * @return array<string, int>
     */
    private function counts(SuiteWorkspace $workspace): array
    {
        $counts = Lead::query()
            ->where('workspace_id', $workspace->id)
            ->selectRaw('status, count(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status')
            ->map(static fn ($count): int => (int) $count)
            ->all();

        // Deleted leads sit outside every tab but the bin, so they are counted
        // once, on their own, rather than inflating the status they were in.
        $counts['trashed'] = Lead::query()->onlyTrashed()->where('workspace_id', $workspace->id)->count();

        return $counts;
    }

    private function csv(string $body, string $name): Response
    {
        return response($body, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$name.'"',
        ]);
    }
}
