<?php

namespace App\Modules\Crm\Http\Controllers;

use App\Modules\Crm\Models\Activity;
use App\Modules\Crm\Models\Deal;
use App\Modules\Crm\Models\Lead;
use App\Modules\Crm\Services\ActivityService;
use App\Modules\Crm\Services\PipelineService;
use App\Modules\Crm\Services\ReportsService;
use App\Modules\Crm\Support\CrmPayload;
use App\Modules\Suite\Support\SuiteAccess;
use App\Modules\Suite\Support\SuiteContext;
use Illuminate\Http\JsonResponse;

/**
 * The opening screen of CRM: the numbers, and the two lists that need acting on.
 */
class CrmDashboardController extends CrmController
{
    public function show(SuiteContext $context, ReportsService $reports, PipelineService $pipelines, ActivityService $activities): JsonResponse
    {
        $workspace = $this->authorize($context, SuiteAccess::ACTION_READ);

        $openDeals = Deal::query()
            ->with('stage', 'party')
            ->where('workspace_id', $workspace->id)
            ->open()
            ->orderByDesc('amount')
            ->limit(5)
            ->get();

        $newLeads = Lead::query()
            ->where('workspace_id', $workspace->id)
            ->workable()
            ->latest('id')
            ->limit(5)
            ->get();

        $queue = $activities->queue($workspace, null, 5);

        return response()->json([
            'summary' => $reports->summary($workspace),
            'pipelines' => $pipelines->all($workspace)
                ->map(static fn ($pipeline): array => [
                    'id' => (int) $pipeline->id,
                    'name' => $pipeline->name,
                    'is_default' => (bool) $pipeline->is_default,
                    'stages' => $pipeline->stages->count(),
                ])
                ->values()
                ->all(),
            'top_deals' => $openDeals
                ->map(static fn (Deal $deal): array => CrmPayload::deal($deal))
                ->values()
                ->all(),
            'new_leads' => $newLeads
                ->map(static fn (Lead $lead): array => [
                    'id' => (int) $lead->id,
                    'name' => $lead->name,
                    'company' => $lead->company,
                    'source' => $lead->source,
                    'status' => $lead->status,
                    'value' => (int) $lead->value,
                ])
                ->values()
                ->all(),
            'next_activities' => $queue['rows']
                ->map(static fn (Activity $activity): array => CrmPayload::activity($activity))
                ->values()
                ->all(),
            'activity_counts' => [
                'scheduled' => $queue['total'],
                'overdue' => $queue['overdue'],
                'due_within_3_days' => $queue['soon'],
            ],
        ]);
    }
}
