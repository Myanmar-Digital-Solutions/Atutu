<?php

namespace App\Modules\Suite\Services;

use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\Document;
use App\Modules\Crm\Models\Activity;
use App\Modules\Crm\Models\Deal;
use App\Modules\Crm\Models\Lead;
use App\Modules\Desk\Models\Ticket;
use App\Modules\HelpCenter\Models\Article;
use App\Modules\Suite\Models\Automation;
use App\Modules\Suite\Models\AutomationRun;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Support\SuiteReports;
use App\Modules\Suite\Support\SuiteSubjects;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * One reporting surface for the whole workspace.
 *
 * Each report reads the tables its app owns and nothing else, so a report never
 * becomes a second copy of the truth: it is a question asked of the ledger, the
 * pipeline or the queue at the moment it is opened.
 *
 * The grouping is done in PHP on a bounded row set rather than in SQL. That
 * keeps the same report correct on MySQL and on SQLite, and the ceiling that
 * bounds it is the same one that keeps a report from turning into an export of
 * the whole tenant.
 */
class ReportService
{
    public const DEFAULT_WINDOW_DAYS = 90;

    public const MAX_WINDOW_DAYS = 1095;

    /**
     * @param  array<string, mixed>  $params
     * @return array{report: array<string, mixed>, rows: list<array<string, mixed>>, totals: array<string, int|float>}
     */
    public function run(SuiteWorkspace $workspace, string $slug, array $params = []): array
    {
        if (! SuiteReports::has($slug)) {
            throw ValidationException::withMessages([
                'report' => ['There is no report by that name in this workspace.'],
            ]);
        }

        [$from, $to] = $this->window($params);
        $limit = $this->ceiling($params);

        $rows = $this->rows($workspace, $slug, $from, $to, $limit);
        $totals = $this->totals(SuiteReports::totalKeys($slug), $rows);

        return [
            'report' => [
                'slug' => $slug,
                'title' => SuiteReports::title($slug),
                'app' => SuiteReports::app($slug),
                'app_label' => SuiteReports::appLabel($slug),
                'description' => (string) (SuiteReports::report($slug)['description'] ?? ''),
                'columns' => SuiteReports::columns($slug),
                'period' => ['from' => $from, 'to' => $to],
                'generated_at' => now()->toIso8601String(),
                'currency' => $workspace->currencyCode(),
            ],
            'rows' => $rows,
            'totals' => $totals,
        ];
    }

    /**
     * The same answer as a file a bookkeeper can hand to somebody.
     */
    public function csv(SuiteWorkspace $workspace, string $slug, array $params = []): string
    {
        $report = $this->run($workspace, $slug, $params);
        $columns = $report['report']['columns'];

        $handle = fopen('php://temp', 'r+');

        fputcsv($handle, array_map(static fn (array $column): string => (string) $column['label'], $columns));

        foreach ($report['rows'] as $row) {
            fputcsv($handle, array_map(
                static fn (array $column): string => (string) ($row[$column['key']] ?? ''),
                $columns,
            ));
        }

        $totals = $report['totals'];

        if ($totals !== []) {
            $labels = [];

            foreach ($columns as $column) {
                $labels[] = $totals[$column['key']] ?? null;
            }

            $first = array_key_first($columns);
            $labels[$first] ??= 'Total';
            fputcsv($handle, array_map(static fn ($value): string => (string) ($value ?? ''), $labels));
        }

        rewind($handle);
        $csv = (string) stream_get_contents($handle);
        fclose($handle);

        return $csv;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rows(SuiteWorkspace $workspace, string $slug, string $from, string $to, int $limit): array
    {
        return match ($slug) {
            'books.receivables' => $this->outstanding($workspace, Document::RECEIVABLE_KINDS, 'customer', $limit),
            'books.payables' => $this->outstanding($workspace, Document::PAYABLE_KINDS, 'supplier', $limit),
            'books.revenue_by_month' => $this->revenueByMonth($workspace, $from, $to, $limit),
            'books.profit_and_loss' => $this->profitAndLoss($workspace, $from, $to, $limit),
            'books.expenses_by_account' => $this->expensesByAccount($workspace, $from, $to, $limit),
            'books.tax_collected' => $this->taxByRate($workspace, $from, $to, $limit),
            'crm.pipeline_by_stage' => $this->pipelineByStage($workspace, $limit),
            'crm.sales_by_owner' => $this->salesByOwner($workspace, $from, $to, $limit),
            'crm.leads_by_source' => $this->leadsBySource($workspace, $from, $to, $limit),
            'crm.activities_outstanding' => $this->activitiesOutstanding($workspace, $limit),
            'desk.tickets_by_status' => $this->ticketsByStatus($workspace, $limit),
            'desk.workload_by_agent' => $this->workloadByAgent($workspace, $limit),
            'desk.response_times' => $this->responseTimes($workspace, $from, $to, $limit),
            'help.content_by_category' => $this->contentByCategory($workspace, $limit),
            'help.most_read' => $this->mostRead($workspace, $limit),
            'suite.automation_runs' => $this->automationRuns($workspace, $from, $to, $limit),
            default => [],
        };
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function outstanding(SuiteWorkspace $workspace, array $kinds, string $who, int $limit): array
    {
        $open = [
            Document::STATUS_ISSUED,
            Document::STATUS_SENT,
            Document::STATUS_PARTIAL,
            Document::STATUS_OVERDUE,
        ];

        $rows = DB::connection('business')->table('accounting_documents as d')
            ->leftJoin('accounting_parties as p', 'p.id', '=', 'd.party_id')
            ->where('d.workspace_id', $workspace->id)
            ->whereIn('d.kind', $kinds)
            ->whereIn('d.status', $open)
            ->where('d.balance', '>', 0)
            ->orderByRaw('d.due_date is null, d.due_date asc, d.id asc')
            ->limit($limit)
            ->get([
                'd.number', 'p.name as party_name', 'd.issue_date', 'd.due_date',
                'd.grand_total', 'd.amount_paid', 'd.balance',
            ])
            ->map(function (object $row) use ($who): array {
                $due = $row->due_date === null ? null : Carbon::parse((string) $row->due_date)->startOfDay();

                return [
                    'number' => (string) $row->number,
                    'party' => (string) ($row->party_name ?? 'A '.$who.' with no record'),
                    'issue_date' => (string) $row->issue_date,
                    'due_date' => $due?->toDateString(),
                    'grand_total' => (int) $row->grand_total,
                    'amount_paid' => (int) $row->amount_paid,
                    'balance' => (int) $row->balance,
                    'days_late' => $due === null || $due->greaterThanOrEqualTo(now()->startOfDay())
                        ? 0
                        : (int) $due->diffInDays(now()->startOfDay()),
                ];
            })
            ->values()
            ->all();

        return $rows;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function revenueByMonth(SuiteWorkspace $workspace, string $from, string $to, int $limit): array
    {
        $rows = DB::connection('business')->table('accounting_documents')
            ->where('workspace_id', $workspace->id)
            ->where('kind', Document::KIND_INVOICE)
            ->whereNotIn('status', [Document::STATUS_DRAFT, Document::STATUS_VOID])
            ->whereBetween('issue_date', [$from, $to])
            ->limit($limit)
            ->get(['issue_date', 'subtotal', 'discount', 'tax_total', 'grand_total', 'amount_paid']);

        $months = [];

        foreach ($rows as $row) {
            $month = substr((string) $row->issue_date, 0, 7);
            $bucket = $months[$month] ??= [
                'month' => $month,
                'invoices' => 0,
                'subtotal' => 0,
                'discount' => 0,
                'tax_total' => 0,
                'grand_total' => 0,
                'amount_paid' => 0,
            ];

            $bucket['invoices']++;
            $bucket['subtotal'] += (int) $row->subtotal;
            $bucket['discount'] += (int) $row->discount;
            $bucket['tax_total'] += (int) $row->tax_total;
            $bucket['grand_total'] += (int) $row->grand_total;
            $bucket['amount_paid'] += (int) $row->amount_paid;

            $months[$month] = $bucket;
        }

        ksort($months);

        return array_values($months);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function profitAndLoss(SuiteWorkspace $workspace, string $from, string $to, int $limit): array
    {
        $rows = DB::connection('business')->table('accounting_journal_lines as line')
            ->join('accounting_journals as j', 'j.id', '=', 'line.journal_id')
            ->join('accounting_accounts as a', 'a.id', '=', 'line.account_id')
            ->where('j.workspace_id', $workspace->id)
            ->where('a.workspace_id', $workspace->id)
            ->where('j.status', 'posted')
            ->whereIn('a.type', [Account::TYPE_INCOME, Account::TYPE_EXPENSE])
            ->whereBetween('j.posted_on', [$from, $to])
            ->groupBy('a.id', 'a.code', 'a.name', 'a.type')
            ->limit($limit)
            ->get([
                'a.code', 'a.name', 'a.type',
                DB::raw('sum(line.debit) as debit_total'),
                DB::raw('sum(line.credit) as credit_total'),
            ]);

        return $rows
            ->map(static fn (object $row): array => [
                'code' => (string) $row->code,
                'name' => (string) $row->name,
                'type' => (string) $row->type,
                'amount' => (int) $row->type === Account::TYPE_INCOME
                    ? (int) $row->credit_total - (int) $row->debit_total
                    : (int) $row->debit_total - (int) $row->credit_total,
            ])
            ->sortBy([['type', 'asc'], ['name', 'asc']])
            ->values()
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function expensesByAccount(SuiteWorkspace $workspace, string $from, string $to, int $limit): array
    {
        $rows = DB::connection('business')->table('accounting_document_items as item')
            ->join('accounting_documents as d', 'd.id', '=', 'item.document_id')
            ->join('accounting_accounts as a', 'a.id', '=', 'item.expense_account_id')
            ->where('d.workspace_id', $workspace->id)
            ->whereIn('d.kind', [Document::KIND_BILL, Document::KIND_EXPENSE])
            ->whereNotIn('d.status', [Document::STATUS_DRAFT, Document::STATUS_VOID])
            ->whereBetween('d.issue_date', [$from, $to])
            ->groupBy('a.id', 'a.code', 'a.name')
            ->limit($limit)
            ->get(['a.code', 'a.name', DB::raw('count(item.id) as lines'), DB::raw('sum(item.line_total) as amount')]);

        return $rows
            ->map(static fn (object $row): array => [
                'code' => (string) $row->code,
                'name' => (string) $row->name,
                'lines' => (int) $row->lines,
                'amount' => (int) $row->amount,
            ])
            ->sortByDesc('amount')
            ->values()
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function taxByRate(SuiteWorkspace $workspace, string $from, string $to, int $limit): array
    {
        $rows = DB::connection('business')->table('accounting_document_items as item')
            ->join('accounting_documents as d', 'd.id', '=', 'item.document_id')
            ->join('accounting_tax_rates as t', 't.id', '=', 'item.tax_rate_id')
            ->where('d.workspace_id', $workspace->id)
            ->where('t.workspace_id', $workspace->id)
            ->whereNotNull('item.tax_rate_id')
            ->whereNotIn('d.status', [Document::STATUS_DRAFT, Document::STATUS_VOID])
            ->whereBetween('d.issue_date', [$from, $to])
            ->groupBy('t.id', 't.name')
            ->limit($limit)
            ->get([
                't.name',
                DB::raw('count(item.id) as lines'),
                DB::raw('sum(item.line_total) as base'),
                DB::raw('sum(item.tax_amount) as tax_amount'),
            ]);

        return $rows
            ->map(static fn (object $row): array => [
                'name' => (string) $row->name,
                'lines' => (int) $row->lines,
                'base' => (int) $row->base,
                'tax_amount' => (int) $row->tax_amount,
            ])
            ->sortByDesc('tax_amount')
            ->values()
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function pipelineByStage(SuiteWorkspace $workspace, int $limit): array
    {
        $rows = DB::connection('business')->table('crm_deals as deal')
            ->join('crm_stages as stage', 'stage.id', '=', 'deal.stage_id')
            ->join('crm_pipelines as pipe', 'pipe.id', '=', 'deal.pipeline_id')
            ->where('deal.workspace_id', $workspace->id)
            ->where('deal.status', Deal::STATUS_OPEN)
            ->groupBy('pipe.id', 'pipe.name', 'stage.id', 'stage.name', 'stage.position')
            ->orderBy('pipe.id')
            ->orderBy('stage.position')
            ->limit($limit)
            ->get([
                'pipe.name as pipeline', 'stage.name as stage',
                DB::raw('count(deal.id) as deals'),
                DB::raw('sum(deal.amount) as amount'),
                DB::raw('sum(deal.amount * deal.probability / 100) as weighted'),
            ]);

        return $rows
            ->map(static fn (object $row): array => [
                'pipeline' => (string) $row->pipeline,
                'stage' => (string) $row->stage,
                'deals' => (int) $row->deals,
                'amount' => (int) $row->amount,
                'weighted' => (int) round((float) $row->weighted),
            ])
            ->values()
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function salesByOwner(SuiteWorkspace $workspace, string $from, string $to, int $limit): array
    {
        $deals = DB::connection('business')->table('crm_deals as deal')
            ->leftJoin('suite_members as m', 'm.id', '=', 'deal.owner_member_id')
            ->leftJoin('users as u', 'u.id', '=', 'm.user_id')
            ->where('deal.workspace_id', $workspace->id)
            ->where(function ($query) use ($from, $to): void {
                $query->where('deal.status', Deal::STATUS_OPEN)
                    ->orWhere(function ($closed) use ($from, $to): void {
                        $closed->whereBetween('deal.closed_at', [$from.' 00:00:00', $to.' 23:59:59']);
                    });
            })
            ->limit($limit)
            ->get(['deal.status', 'deal.amount', 'u.name as owner']);

        $byOwner = [];

        foreach ($deals as $deal) {
            $owner = (string) ($deal->owner ?? 'Unassigned');
            $bucket = $byOwner[$owner] ??= [
                'owner' => $owner,
                'won' => 0,
                'won_amount' => 0,
                'lost' => 0,
                'open' => 0,
                'open_amount' => 0,
            ];

            match ((string) $deal->status) {
                Deal::STATUS_WON => $bucket['won']++,
                Deal::STATUS_LOST => $bucket['lost']++,
                default => $bucket['open']++,
            };

            if ($deal->status === Deal::STATUS_WON) {
                $bucket['won_amount'] += (int) $deal->amount;
            } elseif ($deal->status === Deal::STATUS_OPEN) {
                $bucket['open_amount'] += (int) $deal->amount;
            }

            $byOwner[$owner] = $bucket;
        }

        usort($byOwner, static fn (array $a, array $b): int => $b['won_amount'] <=> $a['won_amount']);

        return $byOwner;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function leadsBySource(SuiteWorkspace $workspace, string $from, string $to, int $limit): array
    {
        $leads = DB::connection('business')->table('crm_leads')
            ->where('workspace_id', $workspace->id)
            ->whereBetween('created_at', [$from.' 00:00:00', $to.' 23:59:59'])
            ->limit($limit)
            ->get(['source', 'status', 'value']);

        $bySource = [];

        foreach ($leads as $lead) {
            $source = (string) ($lead->source ?: 'other');
            $bucket = $bySource[$source] ??= ['source' => $source, 'leads' => 0, 'converted' => 0, 'open' => 0, 'value' => 0];

            $bucket['leads']++;
            $bucket['value'] += (int) $lead->value;

            if ($lead->status === Lead::STATUS_CONVERTED) {
                $bucket['converted']++;
            } elseif (! in_array($lead->status, [Lead::STATUS_UNQUALIFIED, Lead::STATUS_DUPLICATE], true)) {
                $bucket['open']++;
            }

            $bySource[$source] = $bucket;
        }

        usort($bySource, static fn (array $a, array $b): int => $b['leads'] <=> $a['leads']);

        return $bySource;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function activitiesOutstanding(SuiteWorkspace $workspace, int $limit): array
    {
        $rows = Activity::query()
            ->outstanding()
            ->where('workspace_id', $workspace->id)
            ->with('assignee.user')
            ->limit($limit)
            ->get(['id', 'assigned_member_id', 'due_at']);

        $byAssignee = [];

        foreach ($rows as $row) {
            $name = (string) ($row->assignee?->user?->name ?? 'Unassigned');
            $bucket = $byAssignee[$name] ??= [
                'assignee' => $name,
                'open' => 0,
                'overdue' => 0,
                'due_soon' => 0,
                'no_due_date' => 0,
            ];

            $bucket['open']++;

            if ($row->due_at === null) {
                $bucket['no_due_date']++;
            } elseif ($row->due_at->isPast()) {
                $bucket['overdue']++;
            } elseif ($row->due_at->lte(now()->addDays(3))) {
                $bucket['due_soon']++;
            }

            $byAssignee[$name] = $bucket;
        }

        $list = array_values($byAssignee);
        usort($list, static fn (array $a, array $b): int => [$b['overdue'], $b['open']] <=> [$a['overdue'], $a['open']]);

        return $list;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function ticketsByStatus(SuiteWorkspace $workspace, int $limit): array
    {
        $tickets = DB::connection('business')->table('desk_tickets')
            ->where('workspace_id', $workspace->id)
            ->limit($limit)
            ->get(['status', 'assignee_member_id', 'priority', 'due_at', 'resolved_at', 'closed_at']);

        $byStatus = [];

        foreach ($tickets as $ticket) {
            $status = (string) $ticket->status;
            $bucket = $byStatus[$status] ??= ['status' => $status, 'tickets' => 0, 'unassigned' => 0, 'urgent' => 0, 'late' => 0];

            $bucket['tickets']++;

            if ($ticket->assignee_member_id === null) {
                $bucket['unassigned']++;
            }

            if (in_array($ticket->priority, [Ticket::PRIORITY_URGENT, Ticket::PRIORITY_HIGH], true)) {
                $bucket['urgent']++;
            }

            if ($ticket->due_at !== null && $ticket->resolved_at === null && $ticket->closed_at === null
                && (string) $ticket->due_at < now()->toDateTimeString()) {
                $bucket['late']++;
            }

            $byStatus[$status] = $bucket;
        }

        $list = array_values($byStatus);
        usort($list, static fn (array $a, array $b): int => $b['tickets'] <=> $a['tickets']);

        return $list;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function workloadByAgent(SuiteWorkspace $workspace, int $limit): array
    {
        $rows = Ticket::query()
            ->with('assignee.user')
            ->where('workspace_id', $workspace->id)
            ->limit($limit)
            ->get(['id', 'status', 'assignee_member_id', 'due_at', 'created_at']);

        $open = [Ticket::STATUS_OPEN, Ticket::STATUS_IN_PROGRESS, Ticket::STATUS_ESCALATED];
        $done = [Ticket::STATUS_RESOLVED, Ticket::STATUS_CLOSED];

        $byAgent = [];

        foreach ($rows as $row) {
            $name = (string) ($row->assignee?->user?->name ?? 'Unassigned');
            $bucket = $byAgent[$name] ??= [
                'agent' => $name,
                'open' => 0,
                'waiting' => 0,
                'late' => 0,
                'oldest_days' => 0,
                'resolved' => 0,
            ];

            if (in_array($row->status, $done, true)) {
                $bucket['resolved']++;
            } else {
                if (in_array($row->status, $open, true)) {
                    $bucket['open']++;

                    if ($row->due_at !== null && $row->due_at->isPast()) {
                        $bucket['late']++;
                    }

                    $age = (int) $row->created_at->diffInDays(now());
                    $bucket['oldest_days'] = max($bucket['oldest_days'], $age);
                } else {
                    $bucket['waiting']++;
                }
            }

            $byAgent[$name] = $bucket;
        }

        $list = array_values($byAgent);
        usort($list, static fn (array $a, array $b): int => [$b['open'], $b['late']] <=> [$a['open'], $a['late']]);

        return $list;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function responseTimes(SuiteWorkspace $workspace, string $from, string $to, int $limit): array
    {
        $rows = Ticket::query()
            ->where('workspace_id', $workspace->id)
            ->whereBetween('created_at', [$from.' 00:00:00', $to.' 23:59:59'])
            ->limit($limit)
            ->get(['id', 'channel', 'first_response_at', 'resolved_at', 'closed_at', 'created_at']);

        $byChannel = [];

        foreach ($rows as $row) {
            $channel = (string) $row->channel;
            $bucket = $byChannel[$channel] ??= [
                'channel' => $channel,
                'tickets' => 0,
                'first_reply_hours' => 0.0,
                'resolution_hours' => 0.0,
                'unanswered' => 0,
                'reply_count' => 0,
                'resolve_count' => 0,
            ];

            $bucket['tickets']++;

            if ($row->first_response_at === null) {
                $bucket['unanswered']++;
            } else {
                $bucket['first_reply_hours'] += $row->created_at->diffInMinutes($row->first_response_at) / 60;
                $bucket['reply_count']++;
            }

            $settled = $row->resolved_at ?? $row->closed_at;

            if ($settled !== null) {
                $bucket['resolution_hours'] += $row->created_at->diffInMinutes($settled) / 60;
                $bucket['resolve_count']++;
            }

            $byChannel[$channel] = $bucket;
        }

        return array_values(array_map(static fn (array $bucket): array => [
            'channel' => $bucket['channel'],
            'tickets' => $bucket['tickets'],
            'first_reply_hours' => $bucket['reply_count'] > 0 ? round($bucket['first_reply_hours'] / $bucket['reply_count'], 1) : 0,
            'resolution_hours' => $bucket['resolve_count'] > 0 ? round($bucket['resolution_hours'] / $bucket['resolve_count'], 1) : 0,
            'unanswered' => $bucket['unanswered'],
        ], $byChannel));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function contentByCategory(SuiteWorkspace $workspace, int $limit): array
    {
        $published = Article::STATUS_PUBLISHED;
        $draft = Article::STATUS_DRAFT;

        $rows = DB::connection('business')->table('help_articles as a')
            ->join('help_categories as c', 'c.id', '=', 'a.category_id')
            ->where('a.workspace_id', $workspace->id)
            ->where('c.workspace_id', $workspace->id)
            ->groupBy('c.id', 'c.name')
            ->limit($limit)
            ->get([
                'c.name as category',
                DB::raw("sum(case when a.status = '{$published}' then 1 else 0 end) as published"),
                DB::raw("sum(case when a.status = '{$draft}' then 1 else 0 end) as drafts"),
                DB::raw('sum(a.views) as views'),
                DB::raw('sum(a.helpful_count) as helpful'),
                DB::raw('sum(a.not_helpful_count) as not_helpful'),
            ]);

        return $rows
            ->map(static function (object $row): array {
                $votes = (int) $row->helpful + (int) $row->not_helpful;

                return [
                    'category' => (string) $row->category,
                    'published' => (int) $row->published,
                    'drafts' => (int) $row->drafts,
                    'views' => (int) $row->views,
                    'helpful_percent' => $votes > 0 ? round((int) $row->helpful * 100 / $votes, 1) : 0,
                ];
            })
            ->sortByDesc('published')
            ->values()
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function mostRead(SuiteWorkspace $workspace, int $limit): array
    {
        $rows = Article::query()
            ->with('category')
            ->where('workspace_id', $workspace->id)
            ->where('status', Article::STATUS_PUBLISHED)
            ->orderByDesc('views')
            ->limit(max(1, min($limit, 100)))
            ->get();

        return $rows
            ->map(static function (Article $article): array {
                $votes = (int) $article->helpful_count + (int) $article->not_helpful_count;

                return [
                    'title' => (string) $article->title,
                    'category' => (string) ($article->category?->name ?? 'Uncategorised'),
                    'views' => (int) $article->views,
                    'helpful' => (int) $article->helpful_count,
                    'not_helpful' => (int) $article->not_helpful_count,
                    'helpful_percent' => $votes > 0 ? round((int) $article->helpful_count * 100 / $votes, 1) : 0,
                ];
            })
            ->values()
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function automationRuns(SuiteWorkspace $workspace, string $from, string $to, int $limit): array
    {
        $rules = Automation::query()
            ->where('workspace_id', $workspace->id)
            ->orderBy('subject_type')
            ->orderBy('id')
            ->limit($limit)
            ->get(['id', 'name', 'subject_type']);

        $runs = AutomationRun::query()
            ->where('workspace_id', $workspace->id)
            ->whereBetween('created_at', [$from.' 00:00:00', $to.' 23:59:59'])
            ->limit($limit)
            ->get(['automation_id', 'outcome', 'created_at']);

        $byRule = [];

        foreach ($runs as $run) {
            $bucket = $byRule[(int) $run->automation_id] ??= ['applied' => 0, 'partial' => 0, 'skipped' => 0, 'failed' => 0, 'last_run_at' => null];
            $outcome = (string) $run->outcome;

            if (array_key_exists($outcome, $bucket)) {
                $bucket[$outcome]++;
            }

            if ($run->created_at !== null && ($bucket['last_run_at'] === null || $run->created_at->greaterThan($bucket['last_run_at']))) {
                $bucket['last_run_at'] = $run->created_at;
            }
        }

        return $rules
            ->map(static fn (Automation $rule) => [
                'rule' => (string) $rule->name,
                'subject' => SuiteSubjects::label((string) $rule->subject_type),
                'applied' => $byRule[(int) $rule->id]['applied'] ?? 0,
                'skipped' => $byRule[(int) $rule->id]['skipped'] ?? 0,
                'failed' => $byRule[(int) $rule->id]['failed'] ?? ($byRule[(int) $rule->id]['partial'] ?? 0),
                'last_run_at' => isset($byRule[(int) $rule->id]['last_run_at'])
                    ? $byRule[(int) $rule->id]['last_run_at']?->toIso8601String()
                    : null,
            ])
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array{0: string, 1: string}
     */
    private function window(array $params): array
    {
        $to = $this->day($params['to'] ?? null) ?? now()->toDateString();
        $from = $this->day($params['from'] ?? null) ?? Carbon::parse($to)->subDays(self::DEFAULT_WINDOW_DAYS - 1)->toDateString();

        if ($from > $to) {
            throw ValidationException::withMessages(['from' => ['A report period starts before it ends.']]);
        }

        if (Carbon::parse($from)->diffInDays(Carbon::parse($to)) > self::MAX_WINDOW_DAYS) {
            throw ValidationException::withMessages(['to' => ['Ask for at most three years at a time.']]);
        }

        return [$from, $to];
    }

    private function day(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            return Carbon::parse((string) $value)->toDateString();
        } catch (\Throwable) {
            throw ValidationException::withMessages(['date' => ['That is not a date.']]);
        }
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function ceiling(array $params): int
    {
        $ceiling = max(100, (int) config('atutu.suite.reports.rows_ceiling', 5000));

        return min($ceiling, max(1, (int) ($params['limit'] ?? $ceiling)));
    }

    /**
     * @param  list<string>  $keys
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, int|float>
     */
    private function totals(array $keys, array $rows): array
    {
        $totals = [];

        foreach ($keys as $key) {
            $sum = 0;

            foreach ($rows as $row) {
                $value = $row[$key] ?? null;

                if (is_numeric($value)) {
                    $sum += $value + 0;
                }
            }

            $totals[$key] = $sum;
        }

        // Profit and loss totals are the difference between two groups of rows,
        // not a column, so they are read off the rows themselves.
        if (isset($totals['net'])) {
            $income = 0;
            $expense = 0;

            foreach ($rows as $row) {
                if (($row['type'] ?? null) === Account::TYPE_INCOME) {
                    $income += (int) ($row['amount'] ?? 0);
                } elseif (($row['type'] ?? null) === Account::TYPE_EXPENSE) {
                    $expense += (int) ($row['amount'] ?? 0);
                }
            }

            $totals['income'] = $income;
            $totals['expense'] = $expense;
            $totals['net'] = $income - $expense;
        }

        return $totals;
    }
}
