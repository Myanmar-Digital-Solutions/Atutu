<?php

namespace App\Modules\Crm\Http\Controllers;

use App\Modules\Crm\Models\Lead;
use App\Modules\Crm\Models\LeadSource;
use App\Modules\Crm\Models\LeadStatus;
use App\Modules\Crm\Services\LeadConfigService;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Support\SuiteAccess;
use App\Modules\Suite\Support\SuiteContext;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The words this workspace sells in: its lead statuses and its sources.
 *
 * A pipeline is only useful if it says what the business actually does, so these
 * two lists are arranged by a manager rather than fixed in code. What they cannot
 * do is disappear: a value a lead still carries is switched off, not deleted,
 * because a retired status that vanishes takes the history of every lead that wore
 * it with it. `converted` is the one value that cannot be switched off at all —
 * without it a lead has no way to stop being a lead.
 */
class LeadSettingController extends CrmController
{
    public function __construct(private readonly LeadConfigService $config) {}

    public function show(SuiteContext $context): JsonResponse
    {
        $workspace = $this->allow($context, 'leads.settings.manage', SuiteAccess::ACTION_MANAGE);

        return response()->json([
            'statuses' => $this->rows($workspace, $this->config->statuses($workspace)),
            'sources' => $this->rows($workspace, $this->config->sources($workspace)),
            'defaults' => [
                'statuses' => LeadConfigService::STATUSES,
                'sources' => LeadConfigService::SOURCES,
            ],
        ]);
    }

    public function storeSetting(Request $request, SuiteContext $context, string $list): JsonResponse
    {
        return $this->storeRow($request, $context, $this->list($list));
    }

    public function updateSetting(Request $request, SuiteContext $context, string $list, int $row): JsonResponse
    {
        return $this->updateRow($request, $context, $this->list($list), $row);
    }

    public function destroySetting(SuiteContext $context, string $list, int $row): JsonResponse
    {
        return $this->retireRow($context, $this->list($list), $row);
    }

    /**
     * The order the pipeline is walked in, and the order a picklist reads in.
     */
    public function reorder(Request $request, SuiteContext $context, string $list): JsonResponse
    {
        $workspace = $this->allow($context, 'leads.settings.manage', SuiteAccess::ACTION_MANAGE);
        $list = $this->list($list);

        $validated = $request->validate([
            'keys' => ['required', 'array', 'min:1', 'max:60'],
            'keys.*' => ['string', 'max:40'],
        ]);

        $rows = $this->config->reorder($workspace, $list, array_values($validated['keys']));

        return response()->json([
            $list => $this->rows($workspace, $rows),
        ]);
    }

    private function storeRow(Request $request, SuiteContext $context, string $list): JsonResponse
    {
        $workspace = $this->allow($context, 'leads.settings.manage', SuiteAccess::ACTION_MANAGE);

        return response()->json(
            ['setting' => $this->present($workspace, $this->config->save($workspace, $list, $this->attributes($request, $list)))],
            201,
        );
    }

    private function updateRow(Request $request, SuiteContext $context, string $list, int $row): JsonResponse
    {
        $workspace = $this->allow($context, 'leads.settings.manage', SuiteAccess::ACTION_MANAGE);

        return response()->json([
            'setting' => $this->present($workspace, $this->config->save(
                $workspace,
                $list,
                $this->attributes($request, $list),
                $this->findRow($workspace, $list, $row),
            )),
        ]);
    }

    private function retireRow(SuiteContext $context, string $list, int $row): JsonResponse
    {
        $workspace = $this->allow($context, 'leads.settings.manage', SuiteAccess::ACTION_MANAGE);
        $target = $this->findRow($workspace, $list, $row);

        return response()->json(['setting' => $this->present($workspace, $this->config->retire($workspace, $target))]);
    }

    /**
     * @return array<string, mixed>
     */
    private function attributes(Request $request, string $list): array
    {
        $validated = $request->validate([
            'key' => ['nullable', 'string', 'max:40'],
            'label' => ['required', 'string', 'min:2', 'max:80'],
            'color' => ['nullable', 'string', 'max:20'],
            'is_workable' => ['nullable', 'boolean'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        if ($list === LeadConfigService::SOURCE) {
            unset($validated['is_workable']);
        }

        return $validated;
    }

    /**
     * @return array<string, mixed>
     */
    private function present(SuiteWorkspace $workspace, object $row): array
    {
        return array_merge([
            'id' => (int) $row->id,
            'key' => $row->key,
            'label' => $row->label,
            'color' => $row->color,
            'position' => (int) $row->position,
            'is_active' => (bool) $row->is_active,
            'is_system' => (bool) ($row->is_system ?? false),
            'leads' => $row instanceof LeadStatus
                ? Lead::query()->where('workspace_id', $workspace->id)->where('status', $row->key)->count()
                : Lead::query()->where('workspace_id', $workspace->id)->where('source', $row->key)->count(),
        ], $row instanceof LeadStatus ? ['is_workable' => (bool) $row->is_workable] : []);
    }

    /**
     * @param  Collection<int, object>  $rows
     * @return list<array<string, mixed>>
     */
    private function rows(SuiteWorkspace $workspace, Collection $rows): array
    {
        return $rows->map(fn (object $row): array => $this->present($workspace, $row))->values()->all();
    }

    private function findRow(SuiteWorkspace $workspace, string $list, int $id): object
    {
        $model = $list === LeadConfigService::SOURCE ? LeadSource::class : LeadStatus::class;

        /** @var object|null $row */
        $row = $model::query()->where('workspace_id', $workspace->id)->whereKey($id)->first();

        abort_if($row === null, 404, 'No such value in this workspace.');

        return $row;
    }

    private function list(string $list): string
    {
        if (! in_array($list, [LeadConfigService::STATUS, LeadConfigService::SOURCE], true)) {
            abort(422, 'Choose which list to reorder: statuses or sources.');
        }

        return $list;
    }
}
