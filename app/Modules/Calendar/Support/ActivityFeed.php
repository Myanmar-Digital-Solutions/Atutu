<?php

namespace App\Modules\Calendar\Support;

use App\Modules\Suite\Support\SuiteApps;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Everything on the platform that has a date on it, gathered into one list.
 *
 * A calendar that only shows what somebody typed into a calendar is a notebook. The
 * useful answer to "what am I doing this week" is the delivery that should arrive, the
 * interview that was booked, the invoice that falls due, the ticket whose SLA is running
 * out, the listing that expires — and every one of those already has a row in the vertical
 * that owns it. So this reads those rows where they live instead of copying them here, and
 * points each item back at its own record.
 *
 * The list of sources is declarative on purpose. Each entry names the table and the column
 * that was checked against the live schema of both databases, and a source that cannot be
 * read — a schema that has not been migrated yet, a column a future rename removed —
 * contributes nothing and is reported in `skipped` rather than taking the whole calendar
 * down with it. That is the same rule `CrossAppSearchService` keeps: one vertical's trouble
 * must not blank out the platform's answer.
 *
 * Rows are read on the connection their vertical uses. The suite apps (CRM, desk, books,
 * HR) live on the tenant schema and are only asked when a workspace is in scope; the
 * marketplace apps live on the platform schema and are asked for the signed-in user.
 */
final class ActivityFeed
{
    /**
     * Where a dated thing lives, and what to call it.
     *
     * `scope` is `user` for a platform row that names its person, `workspace` for a tenant
     * row, and `either` for a row that has both. `open` lists the statuses that mean the
     * thing is still ahead of you rather than already finished. `suite_app` names the app
     * whose read floor the seat must clear before its rows are folded in at all.
     */
    private const SOURCES = [
        [
            'app' => 'delivery', 'table' => 'deliveries', 'connection' => 'platform',
            'date' => 'estimated_delivery_at', 'scope' => 'user', 'owner' => 'user_id',
            'title' => ['notes'], 'label' => ['my' => 'ပစ္စည်းပို့မည့်အချိန်', 'en' => 'Delivery expected'],
            'kind' => 'errand', 'status' => 'status', 'open' => ['pending', 'accepted', 'picked_up', 'in_transit', 'arrived', 'delayed'],
            'link' => '/delivery/{id}',
        ],
        [
            'app' => 'shop', 'table' => 'orders', 'connection' => 'platform',
            'date' => 'scheduled_for', 'scope' => 'user', 'owner' => 'user_id',
            'title' => ['note'], 'label' => ['my' => 'မှာယူထားမှု', 'en' => 'Order'],
            'kind' => 'task', 'status' => 'status', 'open' => ['pending', 'confirmed', 'processing', 'shipped'],
            'link' => '/shop/orders/{id}',
        ],
        [
            'app' => 'hireme', 'table' => 'hire_service_requests', 'connection' => 'platform',
            'date' => 'scheduled_at', 'scope' => 'user', 'owner' => 'customer_id', 'also' => 'professional_id',
            'title' => ['title'], 'label' => ['my' => 'ငှားရမ်းထားသည့်အလုပ်', 'en' => 'Hired job scheduled'],
            'kind' => 'shift', 'status' => 'status', 'open' => ['open', 'bidding', 'accepted', 'in_progress'],
            'link' => '/hireme/requests/{id}',
        ],
        [
            'app' => 'jobs', 'table' => 'job_applications', 'connection' => 'platform',
            'date' => 'interview_at', 'scope' => 'user', 'owner' => 'user_id',
            'title' => ['interview_notes'], 'label' => ['my' => 'မေးမြန်းမှု', 'en' => 'Interview'],
            'kind' => 'meeting', 'status' => 'status', 'open' => ['applied', 'shortlisted', 'interview'],
            'link' => '/jobs/applications/{id}',
        ],
        [
            'app' => 'taxi', 'table' => 'taxi_rides', 'connection' => 'platform',
            'date' => 'scheduled_at', 'scope' => 'user', 'owner' => 'rider_id', 'also' => 'driver_id',
            'title' => ['notes'], 'label' => ['my' => 'ယာဉ်မှာထားသည်', 'en' => 'Scheduled ride'],
            'kind' => 'errand', 'status' => 'status', 'open' => ['searching', 'assigned', 'arrived', 'started'],
            'link' => '/taxi/rides/{id}',
        ],
        [
            'app' => 'marketplace', 'table' => 'marketplace_listings', 'connection' => 'platform',
            'date' => 'expires_at', 'scope' => 'user', 'owner' => 'user_id',
            'title' => ['title'], 'label' => ['my' => 'ကြော်ငြာပြီးမြောက်', 'en' => 'Listing expires'],
            'kind' => 'milestone', 'status' => 'status', 'open' => ['active', 'pending'],
            'link' => '/marketplace/listings/{id}',
        ],
        [
            'app' => 'savings', 'table' => 'savings_accounts', 'connection' => 'platform',
            'date' => 'maturity_at', 'scope' => 'user', 'owner' => 'user_id',
            'title' => ['name'], 'label' => ['my' => 'ငွေစုသက်တမ်း', 'en' => 'Savings matures'],
            'kind' => 'milestone', 'status' => 'status', 'open' => ['active'],
            'link' => '/savings/accounts/{id}',
        ],
        [
            'app' => 'events', 'table' => 'booking_events', 'connection' => 'platform',
            'date' => 'starts_at', 'end' => 'ends_at', 'scope' => 'user', 'owner' => 'organizer_user_id',
            'title' => ['title'], 'label' => ['my' => 'ပွဲတော်/အခမ်းအနား', 'en' => 'Event'],
            'kind' => 'milestone', 'status' => 'status', 'open' => ['draft', 'published', 'open', 'live'],
            'link' => '/events/{id}',
        ],
        [
            'app' => 'crm', 'table' => 'crm_activities', 'connection' => 'business',
            'suite_app' => SuiteApps::CRM,
            'date' => 'due_at', 'scope' => 'workspace', 'owner' => 'assigned_member_id', 'owner_kind' => 'member',
            'title' => ['title'], 'label' => ['my' => 'CRM လုပ်ရန်', 'en' => 'CRM activity'],
            'kind' => 'task', 'status' => 'done_at', 'open' => [],
            'link' => '/suite/crm/activities/{id}',
        ],
        [
            'app' => 'desk', 'table' => 'desk_tickets', 'connection' => 'business',
            'suite_app' => SuiteApps::DESK,
            'date' => 'due_at', 'scope' => 'workspace', 'owner' => 'assignee_member_id', 'owner_kind' => 'member',
            'title' => ['subject'], 'label' => ['my' => 'တောင်းဆိုချက်', 'en' => 'Ticket due'],
            'kind' => 'task', 'status' => 'status', 'priority' => 'priority', 'open' => ['new', 'open', 'pending', 'in_progress'],
            'link' => '/suite/desk/tickets/{id}',
        ],
        [
            'app' => 'invoices', 'table' => 'accounting_documents', 'connection' => 'business',
            'suite_app' => SuiteApps::BOOKS,
            'date' => 'due_date', 'scope' => 'workspace', 'all_day' => true,
            'title' => ['notes'], 'label' => ['my' => 'ငွေတောင်းခံလွှာ သက်တမ်း', 'en' => 'Document falls due'],
            'kind' => 'milestone', 'status' => 'status', 'open' => ['draft', 'issued', 'sent', 'partially_paid', 'overdue'],
            'link' => '/suite/books/documents/{id}',
        ],
        [
            'app' => 'invoices', 'table' => 'accounting_recurring_rules', 'connection' => 'business',
            'suite_app' => SuiteApps::BOOKS,
            'date' => 'next_run_on', 'scope' => 'workspace', 'all_day' => true,
            'title' => ['name'], 'label' => ['my' => 'ထပ်ခါထပ်ခါထုတ်မည့်စာရွက်', 'en' => 'Recurring document'],
            'kind' => 'milestone', 'status' => 'status', 'open' => ['active'],
            'link' => '/suite/books/recurring/{id}',
        ],
        [
            'app' => 'people', 'table' => 'hr_leave_requests', 'connection' => 'business',
            'suite_app' => SuiteApps::PEOPLE,
            'date' => 'from_date', 'end' => 'to_date', 'scope' => 'workspace', 'all_day' => true,
            'title' => [], 'label' => ['my' => 'ခွင့်တောင်းထားသည်', 'en' => 'Leave request'],
            'kind' => 'shift', 'status' => 'status', 'open' => ['pending', 'approved'],
            'link' => '/suite/people/leave/{id}',
        ],
        [
            'app' => 'workflow', 'table' => 'approvals', 'connection' => 'business',
            'date' => 'requested_at', 'scope' => 'workspace',
            'title' => ['title'], 'label' => ['my' => 'ခွင့်ပြုချက်စောင့်နေသည်', 'en' => 'Awaiting approval'],
            'kind' => 'task', 'status' => 'status', 'open' => ['pending', 'in_progress'],
            'link' => '/suite/workflow/approvals/{id}',
        ],
        [
            'app' => 'notices', 'table' => 'announcements', 'connection' => 'business',
            'date' => 'expires_at', 'scope' => 'workspace',
            'title' => ['title'], 'label' => ['my' => 'ကြေညာချက်ပြီးမြောက်', 'en' => 'Announcement ends'],
            'kind' => 'milestone', 'status' => 'status', 'open' => ['published', 'scheduled'],
            'link' => '/suite/notices/{id}',
        ],
        [
            'app' => 'automation', 'table' => 'scheduled_tasks', 'connection' => 'business',
            'date' => 'next_run_at', 'scope' => 'workspace',
            'title' => ['name'], 'label' => ['my' => 'အလိုအလျောက်လုပ်ငန်း', 'en' => 'Scheduled task'],
            'kind' => 'milestone', 'status' => 'status', 'open' => ['active', 'paused'],
            'link' => '/suite/automation/tasks/{id}',
        ],
    ];

    /** @var list<string> */
    private array $skipped = [];

    /**
     * Dated rows across the platform between two moments, oldest first.
     *
     * The viewer arrives as one array because three of its parts decide different things:
     * the account owns the platform rows, the seat owns the tenant rows, and the apps that
     * seat may read decide which tenant rows are asked for at all.
     *
     * @param  array{user_id: ?int, workspace_id: ?int, member_id: ?string, suite_apps?: list<string>}  $viewer
     * @return array{items: list<array<string, mixed>>, skipped: list<string>}
     */
    public function between(
        string $from,
        string $to,
        array $viewer,
        int $limitPerSource = 60,
    ): array {
        $this->skipped = [];
        $items = [];

        foreach (self::SOURCES as $source) {
            if (! $this->readable($source, $viewer)) {
                continue;
            }

            $rows = $this->rows(
                $source,
                $from,
                $to,
                $viewer['user_id'] ?? null,
                $viewer['workspace_id'] ?? null,
                $viewer['member_id'] ?? null,
                $limitPerSource,
            );

            foreach ($rows as $row) {
                $items[] = $this->item($source, $row);
            }
        }

        usort($items, fn (array $a, array $b): int => strcmp($a['moment'], $b['moment']));

        return ['items' => $items, 'skipped' => $this->skipped];
    }

    /**
     * A suite row is only asked for when this seat clears its app's read floor. The calendar
     * folds a workspace's whole dated world onto one grid, and a seat that cannot open CRM
     * must not read a CRM activity's note because it happens to fall on a Tuesday.
     *
     * @param  array<string, mixed>  $source
     * @param  array<string, mixed>  $viewer
     */
    private function readable(array $source, array $viewer): bool
    {
        $app = $source['suite_app'] ?? null;

        return $app === null || in_array($app, $viewer['suite_apps'] ?? [], true);
    }

    /**
     * Every app this viewer can be shown a chip for. A platform app is always offered — its
     * rows follow the account — while a workspace app is offered only to a seat that holds
     * it: gated ones to a seat clearing their read floor, the ungated ones to any seat at
     * all. A filter row that offers a chip whose items the caller can never see is a row
     * built from a list, not from data.
     *
     * @param  array{user_id: ?int, workspace_id: ?int, member_id: ?string, suite_apps?: list<string>}|null  $viewer
     */
    public static function apps(?array $viewer = null): array
    {
        $gated = $viewer['suite_apps'] ?? [];
        $seated = $viewer !== null && $viewer['workspace_id'] !== null;
        $apps = [];

        foreach (self::SOURCES as $source) {
            $gate = $source['suite_app'] ?? null;

            if ($gate !== null) {
                if (! $seated || ! in_array($gate, $gated, true)) {
                    continue;
                }
            } elseif (($source['scope'] ?? 'user') === 'workspace' && ! $seated) {
                continue;
            }

            $apps[$source['app']] = $source['label'];
        }

        return $apps;
    }

    /**
     * @param  array<string, mixed>  $source
     * @return list<object>
     */
    private function rows(
        array $source,
        string $from,
        string $to,
        ?int $userId,
        ?int $workspaceId,
        ?string $memberId,
        int $limit,
    ): array {
        if ($source['connection'] === 'business' && $workspaceId === null) {
            // No seat, no tenant schema to ask. This is a skip, not a failure.
            return [];
        }

        try {
            $query = DB::connection($this->connection($source['connection']))
                ->table($source['table'])
                ->whereBetween($source['date'], $this->bounds($source, $from, $to))
                ->orderBy($source['date'])
                ->limit($limit);

            if (($source['scope'] ?? 'user') === 'workspace') {
                $query->where('workspace_id', $workspaceId);
            } elseif ($userId !== null) {
                $this->ownerClause($query, $source, $userId, $memberId);
            } else {
                return [];
            }

            return $query->get()->all();
        } catch (\Throwable $e) {
            $this->skipped[] = $source['app'].':'.$source['table'].' — '.$e->getMessage();

            return [];
        }
    }

    /**
     * A date-only column compares as midnight, so a window's last day would drop the rows
     * on it. Widen those bounds to whole days.
     *
     * @return array{0: string, 1: string}
     */
    private function bounds(array $source, string $from, string $to): array
    {
        return empty($source['all_day'])
            ? [$from, $to]
            : [substr($from, 0, 10), substr($to, 0, 10)];
    }

    /**
     * @param  Builder  $query
     * @param  array<string, mixed>  $source
     */
    private function ownerClause(Builder $query, array $source, int $userId, ?string $memberId): void
    {
        $column = $source['owner'] ?? null;

        if ($column === null) {
            return;
        }

        // A member-scoped row keys on the seat, not the account, so a workspace member sees
        // the tasks assigned to their seat rather than to whoever logged in.
        $value = ($source['owner_kind'] ?? 'user') === 'member' ? $memberId : $userId;

        if ($value === null) {
            return;
        }

        $query->where(function (Builder $inner) use ($column, $value, $source): void {
            $inner->where($column, $value);

            if (isset($source['also'])) {
                $inner->orWhere($source['also'], $value);
            }
        });
    }

    private function connection(string $kind): string
    {
        return $kind === 'business' ? 'business' : DB::getDefaultConnection();
    }

    /**
     * @param  array<string, mixed>  $source
     * @return array<string, mixed>
     */
    private function item(array $source, object $row): array
    {
        $row = (array) $row;
        $moment = (string) $row[$source['date']];
        $title = $this->title($source, $row);

        return [
            'key' => $source['app'].':'.$source['table'].':'.$row['id'],
            'date' => str_contains($moment, 'T')
                ? \Illuminate\Support\Carbon::parse($moment)->format('Y-m-d')
                : substr($moment, 0, 10),
            'moment' => strlen($moment) === 10 ? $moment.'T00:00:00' : str_replace(' ', 'T', $moment),
            'title' => $title,
            'label' => $source['label'],
            'app' => $source['app'],
            'kind' => $source['kind'],
            'status' => isset($source['status']) ? ($row[$source['status']] ?? null) : null,
            'priority' => isset($source['priority']) ? (int) ($row[$source['priority']] ?? 0) : 0,
            'all_day' => ! empty($source['all_day']),
            'ends_at' => isset($source['end'], $row[$source['end']])
                ? str_replace(' ', 'T', (string) $row[$source['end']])
                : null,
            'link' => str_replace('{id}', (string) $row['id'], $source['link']),
            'source' => 'activity',
            'source_type' => $source['table'],
            'source_id' => (int) $row['id'],
        ];
    }

    /**
     * @param  array<string, mixed>  $source
     */
    private function title(array $source, array $row): string
    {
        foreach ($source['title'] as $column) {
            if (! empty($row[$column])) {
                return \Illuminate\Support\Str::limit(trim((string) $row[$column]), 90);
            }
        }

        // With nothing written on the row, the label and the number are the honest name.
        return $source['label']['en'].' #'.$row['id'];
    }
}
