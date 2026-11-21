<?php

namespace App\Modules\Crm\Services;

use App\Modules\Crm\Models\Activity;
use App\Modules\Crm\Models\Deal;
use App\Modules\Crm\Models\Lead;
use App\Modules\Crm\Models\Pipeline;
use App\Modules\Crm\Models\Stage;
use App\Modules\Suite\Models\SuiteWorkspace;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * What the sales side is worth, counted from the rows rather than typed in.
 *
 * The funnel reads the odds the merchant set on each stage, so restating a
 * probability moves the numbers without anyone restating a target. Closed money
 * is counted from the deals, but revenue is not counted here: a won deal bills
 * through Books, and only Books says whether that money was earned.
 */
class ReportsService
{
    public function __construct(private readonly PipelineService $pipelines) {}

    /**
     * The pipeline as a set of buckets: how much sits at each step, and what the
     * odds at that step make it worth.
     *
     * @return array<string, mixed>
     */
    public function funnel(SuiteWorkspace $workspace, ?Pipeline $pipeline = null): array
    {
        $pipeline ??= $this->pipelines->ensure($workspace);

        $open = Deal::query()
            ->where('workspace_id', $workspace->id)
            ->where('pipeline_id', $pipeline->id)
            ->open()
            ->groupBy('stage_id')
            ->selectRaw('stage_id, count(*) as record_count, coalesce(sum(amount), 0) as total')
            ->get()
            ->keyBy('stage_id');

        $closed = Deal::query()
            ->where('workspace_id', $workspace->id)
            ->where('pipeline_id', $pipeline->id)
            ->whereIn('status', [Deal::STATUS_WON, Deal::STATUS_LOST])
            ->groupBy('status')
            ->selectRaw('status, count(*) as record_count, coalesce(sum(amount), 0) as total')
            ->get()
            ->keyBy('status');

        $stages = $pipeline->stages()->get()->map(function (Stage $stage) use ($open, $closed): array {
            $won = $stage->isWon();
            $bucket = $stage->isExit()
                ? $closed[$won ? Deal::STATUS_WON : Deal::STATUS_LOST] ?? null
                : $open[$stage->id] ?? null;
            $amount = (int) ($bucket?->total ?? 0);

            // A won stage is worth what it closed for; a lost one is worth what
            // it did not; an open one is worth its odds, which is the whole point
            // of weighting a funnel.
            $weighted = match (true) {
                $won => $amount,
                $stage->isLost() => 0,
                default => intdiv($amount * (int) $stage->probability, 100),
            };

            return [
                'id' => (int) $stage->id,
                'name' => $stage->name,
                'position' => (int) $stage->position,
                'probability' => (int) $stage->probability,
                'is_won' => $won,
                'is_lost' => $stage->isLost(),
                'deals' => (int) ($bucket?->record_count ?? 0),
                'amount' => $amount,
                'weighted' => $weighted,
            ];
        });

        $openDeals = Deal::query()
            ->where('workspace_id', $workspace->id)
            ->where('pipeline_id', $pipeline->id)
            ->open()
            ->get();

        $wonCount = (int) ($closed[Deal::STATUS_WON]?->record_count ?? 0);
        $lostCount = (int) ($closed[Deal::STATUS_LOST]?->record_count ?? 0);
        $decided = $wonCount + $lostCount;

        return [
            'currency' => $workspace->currencyCode(),
            'pipeline' => [
                'id' => (int) $pipeline->id,
                'name' => $pipeline->name,
                'is_default' => (bool) $pipeline->is_default,
            ],
            'stages' => $stages->values()->all(),
            'totals' => [
                'open_deals' => $openDeals->count(),
                'open_amount' => (int) $openDeals->sum('amount'),
                'weighted_amount' => (int) $openDeals->sum(
                    static fn (Deal $deal): int => intdiv((int) $deal->amount * (int) $deal->probability, 100)
                ),
                'won_deals' => $wonCount,
                'won_amount' => (int) ($closed[Deal::STATUS_WON]?->total ?? 0),
                'lost_deals' => $lostCount,
                'lost_amount' => (int) ($closed[Deal::STATUS_LOST]?->total ?? 0),
                'win_rate' => $decided === 0 ? 0.0 : round($wonCount * 100 / $decided, 1),
            ],
        ];
    }

    /**
     * The opening screen: what came in, what is being worked, what is owed today.
     *
     * @return array<string, mixed>
     */
    public function summary(SuiteWorkspace $workspace, ?Carbon $from = null, ?Carbon $to = null): array
    {
        $to ??= Carbon::today()->endOfDay();
        $from ??= $to->copy()->startOfMonth()->startOfDay();

        $leads = $this->scoped(Lead::query(), $workspace);
        $deals = $this->scoped(Deal::query(), $workspace);
        $open = $deals->clone()->open()->get();

        $won = $deals->clone()
            ->where('status', Deal::STATUS_WON)
            ->whereBetween('closed_at', [$from, $to])
            ->get();

        $leadCount = $leads->clone()->count();
        $converted = $leads->clone()->where('status', Lead::STATUS_CONVERTED)->count();

        return [
            'currency' => $workspace->currencyCode(),
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'leads' => [
                'total' => $leadCount,
                'new' => $leads->clone()->where('status', Lead::STATUS_NEW)->count(),
                'qualified' => $leads->clone()->where('status', Lead::STATUS_QUALIFIED)->count(),
                'converted' => $converted,
                'in_window' => $leads->clone()->whereBetween('created_at', [$from, $to])->count(),
                'conversion_rate' => $leadCount === 0 ? 0.0 : round($converted * 100 / $leadCount, 1),
                'by_source' => $this->breakdown($leads->clone(), 'source', 'value'),
            ],
            'deals' => [
                'open' => $open->count(),
                'open_amount' => (int) $open->sum('amount'),
                'weighted_amount' => (int) $open->sum(
                    static fn (Deal $deal): int => intdiv((int) $deal->amount * (int) $deal->probability, 100)
                ),
                'won' => $won->count(),
                'won_amount' => (int) $won->sum('amount'),
                'lost' => $deals->clone()->where('status', Deal::STATUS_LOST)
                    ->whereBetween('closed_at', [$from, $to])
                    ->count(),
                'by_stage' => $this->breakdown($deals->clone()->open(), 'stage_id', 'amount'),
            ],
            'activities' => [
                'outstanding' => $this->scoped(Activity::query(), $workspace)->outstanding()->count(),
                'overdue' => $this->scoped(Activity::query(), $workspace)
                    ->outstanding()
                    ->whereNotNull('due_at')
                    ->where('due_at', '<', now())
                    ->count(),
                'done_in_window' => $this->scoped(Activity::query(), $workspace)
                    ->whereBetween('done_at', [$from, $to])
                    ->count(),
            ],
        ];
    }

    /**
     * Counts and money under one column, for the small breakdowns on a tile.
     *
     * @param  Builder<Lead>|Builder<Deal>  $query
     * @return list<array<string, mixed>>
     */
    private function breakdown(Builder $query, string $column, string $moneyColumn): array
    {
        return $query
            ->whereNotNull($column)
            ->groupBy($column)
            ->selectRaw($column.', count(*) as record_count, coalesce(sum('.$moneyColumn.'), 0) as total')
            ->orderByDesc('record_count')
            ->get()
            ->map(static fn ($row): array => [
                'key' => (string) $row->{$column},
                'count' => (int) $row->record_count,
                'amount' => (int) $row->total,
            ])
            ->values()
            ->all();
    }

    /**
     * Nothing a report reads crosses out of the workspace it was asked about.
     *
     * @template T of Model
     *
     * @param  Builder<T>  $query
     * @return Builder<T>
     */
    private function scoped(Builder $query, SuiteWorkspace $workspace): Builder
    {
        return $query->where('workspace_id', $workspace->id);
    }
}
