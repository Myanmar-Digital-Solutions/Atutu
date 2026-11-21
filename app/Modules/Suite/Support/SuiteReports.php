<?php

namespace App\Modules\Suite\Support;

/**
 * The reports a workspace can pull, wherever its records live.
 *
 * A report is metadata plus a query, and the metadata is what makes the surface
 * one thing instead of four: every entry declares the columns it hands back and
 * how each column should be read, so a table, a CSV and a chart are all rendered
 * from the same answer.
 *
 * Amounts are the whole minor units the ledger stores them in — the app that
 * shows them formats them, this layer only says they are money.
 */
final class SuiteReports
{
    public const GROUP_SELLING = 'selling';

    public const GROUP_SERVICING = 'servicing';

    public const GROUP_CONTENT = 'content';

    public const GROUP_RUNNING = 'running';

    /**
     * A report that belongs to no single app reads the workspace itself.
     */
    public const PLATFORM = 'suite';

    /**
     * @var array<string, array<string, mixed>>
     */
    public const CATALOGUE = [
        'books.receivables' => [
            'title' => 'Money still owed to you',
            'app' => SuiteApps::BOOKS,
            'group' => self::GROUP_RUNNING,
            'description' => 'Every issued invoice not yet paid, oldest due date first.',
            'period' => false,
            'columns' => [
                ['key' => 'number', 'label' => 'Invoice', 'type' => 'text'],
                ['key' => 'party', 'label' => 'Customer', 'type' => 'text'],
                ['key' => 'issue_date', 'label' => 'Issued', 'type' => 'date'],
                ['key' => 'due_date', 'label' => 'Due', 'type' => 'date'],
                ['key' => 'grand_total', 'label' => 'Total', 'type' => 'money'],
                ['key' => 'amount_paid', 'label' => 'Paid', 'type' => 'money'],
                ['key' => 'balance', 'label' => 'Outstanding', 'type' => 'money'],
                ['key' => 'days_late', 'label' => 'Days late', 'type' => 'int'],
            ],
            'totals' => ['grand_total', 'amount_paid', 'balance'],
        ],
        'books.payables' => [
            'title' => 'Money you owe',
            'app' => SuiteApps::BOOKS,
            'group' => self::GROUP_RUNNING,
            'description' => 'Every bill entered that is still unpaid, oldest due date first.',
            'period' => false,
            'columns' => [
                ['key' => 'number', 'label' => 'Bill', 'type' => 'text'],
                ['key' => 'party', 'label' => 'Supplier', 'type' => 'text'],
                ['key' => 'issue_date', 'label' => 'Billed on', 'type' => 'date'],
                ['key' => 'due_date', 'label' => 'Due', 'type' => 'date'],
                ['key' => 'grand_total', 'label' => 'Total', 'type' => 'money'],
                ['key' => 'amount_paid', 'label' => 'Paid', 'type' => 'money'],
                ['key' => 'balance', 'label' => 'Outstanding', 'type' => 'money'],
                ['key' => 'days_late', 'label' => 'Days late', 'type' => 'int'],
            ],
            'totals' => ['grand_total', 'amount_paid', 'balance'],
        ],
        'books.revenue_by_month' => [
            'title' => 'Invoiced income by month',
            'app' => SuiteApps::BOOKS,
            'group' => self::GROUP_RUNNING,
            'description' => 'What was billed and what actually arrived, month by month.',
            'period' => true,
            'columns' => [
                ['key' => 'month', 'label' => 'Month', 'type' => 'text'],
                ['key' => 'invoices', 'label' => 'Invoices', 'type' => 'int'],
                ['key' => 'subtotal', 'label' => 'Subtotal', 'type' => 'money'],
                ['key' => 'discount', 'label' => 'Discount', 'type' => 'money'],
                ['key' => 'tax_total', 'label' => 'Tax', 'type' => 'money'],
                ['key' => 'grand_total', 'label' => 'Invoiced', 'type' => 'money'],
                ['key' => 'amount_paid', 'label' => 'Collected', 'type' => 'money'],
            ],
            'totals' => ['invoices', 'subtotal', 'discount', 'tax_total', 'grand_total', 'amount_paid'],
        ],
        'books.profit_and_loss' => [
            'title' => 'Profit and loss',
            'app' => SuiteApps::BOOKS,
            'group' => self::GROUP_RUNNING,
            'description' => 'Posted income against posted expense, by account.',
            'period' => true,
            'columns' => [
                ['key' => 'code', 'label' => 'Account', 'type' => 'text'],
                ['key' => 'name', 'label' => 'Name', 'type' => 'text'],
                ['key' => 'type', 'label' => 'Kind', 'type' => 'text'],
                ['key' => 'amount', 'label' => 'Amount', 'type' => 'money'],
            ],
            'totals' => ['income', 'expense', 'net'],
        ],
        'books.expenses_by_account' => [
            'title' => 'Spending by expense account',
            'app' => SuiteApps::BOOKS,
            'group' => self::GROUP_RUNNING,
            'description' => 'Which lines the bills actually charged.',
            'period' => true,
            'columns' => [
                ['key' => 'code', 'label' => 'Account', 'type' => 'text'],
                ['key' => 'name', 'label' => 'Name', 'type' => 'text'],
                ['key' => 'lines', 'label' => 'Lines', 'type' => 'int'],
                ['key' => 'amount', 'label' => 'Amount', 'type' => 'money'],
            ],
            'totals' => ['lines', 'amount'],
        ],
        'books.tax_collected' => [
            'title' => 'Tax by rate',
            'app' => SuiteApps::BOOKS,
            'group' => self::GROUP_RUNNING,
            'description' => 'What each rate charged over the period. A sum, not a filing.',
            'period' => true,
            'columns' => [
                ['key' => 'name', 'label' => 'Rate', 'type' => 'text'],
                ['key' => 'lines', 'label' => 'Lines', 'type' => 'int'],
                ['key' => 'base', 'label' => 'Net taxed', 'type' => 'money'],
                ['key' => 'tax_amount', 'label' => 'Tax', 'type' => 'money'],
            ],
            'totals' => ['lines', 'base', 'tax_amount'],
        ],
        'crm.pipeline_by_stage' => [
            'title' => 'Pipeline by stage',
            'app' => SuiteApps::CRM,
            'group' => self::GROUP_SELLING,
            'description' => 'Open deals, their value and the odds-weighted value beside it.',
            'period' => false,
            'columns' => [
                ['key' => 'pipeline', 'label' => 'Pipeline', 'type' => 'text'],
                ['key' => 'stage', 'label' => 'Stage', 'type' => 'text'],
                ['key' => 'deals', 'label' => 'Deals', 'type' => 'int'],
                ['key' => 'amount', 'label' => 'Value', 'type' => 'money'],
                ['key' => 'weighted', 'label' => 'Weighted', 'type' => 'money'],
            ],
            'totals' => ['deals', 'amount', 'weighted'],
        ],
        'crm.sales_by_owner' => [
            'title' => 'Who closed what',
            'app' => SuiteApps::CRM,
            'group' => self::GROUP_SELLING,
            'description' => 'Deals won, lost and still open for each seller over the period.',
            'period' => true,
            'columns' => [
                ['key' => 'owner', 'label' => 'Owner', 'type' => 'text'],
                ['key' => 'won', 'label' => 'Won', 'type' => 'int'],
                ['key' => 'won_amount', 'label' => 'Won value', 'type' => 'money'],
                ['key' => 'lost', 'label' => 'Lost', 'type' => 'int'],
                ['key' => 'open', 'label' => 'Still open', 'type' => 'int'],
                ['key' => 'open_amount', 'label' => 'Open value', 'type' => 'money'],
            ],
            'totals' => ['won', 'won_amount', 'lost', 'open', 'open_amount'],
        ],
        'crm.leads_by_source' => [
            'title' => 'Where leads come from',
            'app' => SuiteApps::CRM,
            'group' => self::GROUP_SELLING,
            'description' => 'Leads by the channel that brought them, and how many converted.',
            'period' => true,
            'columns' => [
                ['key' => 'source', 'label' => 'Source', 'type' => 'text'],
                ['key' => 'leads', 'label' => 'Leads', 'type' => 'int'],
                ['key' => 'converted', 'label' => 'Converted', 'type' => 'int'],
                ['key' => 'open', 'label' => 'Still working', 'type' => 'int'],
                ['key' => 'value', 'label' => 'Worth', 'type' => 'money'],
            ],
            'totals' => ['leads', 'converted', 'open', 'value'],
        ],
        'crm.activities_outstanding' => [
            'title' => 'Promises still owed',
            'app' => SuiteApps::CRM,
            'group' => self::GROUP_SELLING,
            'description' => 'Open activities per person, split into what is late and what is next.',
            'period' => false,
            'columns' => [
                ['key' => 'assignee', 'label' => 'Assigned to', 'type' => 'text'],
                ['key' => 'open', 'label' => 'Open', 'type' => 'int'],
                ['key' => 'overdue', 'label' => 'Overdue', 'type' => 'int'],
                ['key' => 'due_soon', 'label' => 'Due within 3 days', 'type' => 'int'],
                ['key' => 'no_due_date', 'label' => 'No date set', 'type' => 'int'],
            ],
            'totals' => ['open', 'overdue', 'due_soon', 'no_due_date'],
        ],
        'desk.tickets_by_status' => [
            'title' => 'Tickets by status',
            'app' => SuiteApps::DESK,
            'group' => self::GROUP_SERVICING,
            'description' => 'The queue as it stands, including what is already past its due time.',
            'period' => false,
            'columns' => [
                ['key' => 'status', 'label' => 'Status', 'type' => 'text'],
                ['key' => 'tickets', 'label' => 'Tickets', 'type' => 'int'],
                ['key' => 'unassigned', 'label' => 'Nobody on it', 'type' => 'int'],
                ['key' => 'urgent', 'label' => 'Urgent', 'type' => 'int'],
                ['key' => 'late', 'label' => 'Past due', 'type' => 'int'],
            ],
            'totals' => ['tickets', 'unassigned', 'urgent', 'late'],
        ],
        'desk.workload_by_agent' => [
            'title' => 'Workload by agent',
            'app' => SuiteApps::DESK,
            'group' => self::GROUP_SERVICING,
            'description' => 'What each agent is holding now and how old the oldest ticket is.',
            'period' => false,
            'columns' => [
                ['key' => 'agent', 'label' => 'Agent', 'type' => 'text'],
                ['key' => 'open', 'label' => 'Open', 'type' => 'int'],
                ['key' => 'waiting', 'label' => 'Waiting on customer', 'type' => 'int'],
                ['key' => 'late', 'label' => 'Past due', 'type' => 'int'],
                ['key' => 'oldest_days', 'label' => 'Oldest (days)', 'type' => 'int'],
                ['key' => 'resolved', 'label' => 'Resolved', 'type' => 'int'],
            ],
            'totals' => ['open', 'waiting', 'late', 'resolved'],
        ],
        'desk.response_times' => [
            'title' => 'How fast the desk answers',
            'app' => SuiteApps::DESK,
            'group' => self::GROUP_SERVICING,
            'description' => 'Time to the first reply and to the fix, for tickets opened in the period.',
            'period' => true,
            'columns' => [
                ['key' => 'channel', 'label' => 'Channel', 'type' => 'text'],
                ['key' => 'tickets', 'label' => 'Tickets', 'type' => 'int'],
                ['key' => 'first_reply_hours', 'label' => 'Avg first reply (hours)', 'type' => 'hours'],
                ['key' => 'resolution_hours', 'label' => 'Avg resolution (hours)', 'type' => 'hours'],
                ['key' => 'unanswered', 'label' => 'Never answered', 'type' => 'int'],
            ],
            'totals' => ['tickets', 'unanswered'],
        ],
        'help.content_by_category' => [
            'title' => 'Content by category',
            'app' => SuiteApps::HELP_CENTER,
            'group' => self::GROUP_CONTENT,
            'description' => 'What is published, what is still a draft, and what people read.',
            'period' => false,
            'columns' => [
                ['key' => 'category', 'label' => 'Category', 'type' => 'text'],
                ['key' => 'published', 'label' => 'Published', 'type' => 'int'],
                ['key' => 'drafts', 'label' => 'Drafts', 'type' => 'int'],
                ['key' => 'views', 'label' => 'Views', 'type' => 'int'],
                ['key' => 'helpful_percent', 'label' => 'Found helpful (%)', 'type' => 'percent'],
            ],
            'totals' => ['published', 'drafts', 'views'],
        ],
        'help.most_read' => [
            'title' => 'Most read articles',
            'app' => SuiteApps::HELP_CENTER,
            'group' => self::GROUP_CONTENT,
            'description' => 'The help that actually gets used, and whether people found it helpful.',
            'period' => false,
            'limit' => true,
            'columns' => [
                ['key' => 'title', 'label' => 'Article', 'type' => 'text'],
                ['key' => 'category', 'label' => 'Category', 'type' => 'text'],
                ['key' => 'views', 'label' => 'Views', 'type' => 'int'],
                ['key' => 'helpful', 'label' => 'Helpful', 'type' => 'int'],
                ['key' => 'not_helpful', 'label' => 'Not helpful', 'type' => 'int'],
                ['key' => 'helpful_percent', 'label' => 'Found helpful (%)', 'type' => 'percent'],
            ],
            'totals' => ['views', 'helpful', 'not_helpful'],
        ],
        'suite.automation_runs' => [
            'title' => 'What the rules did',
            'app' => self::PLATFORM,
            'group' => self::GROUP_RUNNING,
            'description' => 'Every automation in the workspace, with what it applied, skipped and failed.',
            'period' => true,
            'columns' => [
                ['key' => 'rule', 'label' => 'Rule', 'type' => 'text'],
                ['key' => 'subject', 'label' => 'Watches', 'type' => 'text'],
                ['key' => 'applied', 'label' => 'Applied', 'type' => 'int'],
                ['key' => 'skipped', 'label' => 'Skipped', 'type' => 'int'],
                ['key' => 'failed', 'label' => 'Failed', 'type' => 'int'],
                ['key' => 'last_run_at', 'label' => 'Last run', 'type' => 'datetime'],
            ],
            'totals' => ['applied', 'skipped', 'failed'],
        ],
    ];

    public static function has(string $slug): bool
    {
        return isset(self::CATALOGUE[$slug]);
    }

    /**
     * @return array<string, mixed>
     */
    public static function report(string $slug): array
    {
        return self::CATALOGUE[$slug] ?? throw new \InvalidArgumentException("Unknown suite report [{$slug}].");
    }

    public static function title(string $slug): string
    {
        return (string) (self::CATALOGUE[$slug]['title'] ?? $slug);
    }

    public static function app(string $slug): string
    {
        return (string) (self::CATALOGUE[$slug]['app'] ?? self::PLATFORM);
    }

    /**
     * The app a report is shown under. A platform report is shown under the
     * workspace, which is what it actually reads.
     */
    public static function appLabel(string $slug): string
    {
        $app = self::app($slug);

        return $app === self::PLATFORM ? 'Workspace' : SuiteApps::name($app);
    }

    /**
     * Whether a report is one the workspace itself owns rather than an app.
     */
    public static function isPlatform(string $slug): bool
    {
        return self::app($slug) === self::PLATFORM;
    }

    /**
     * @return list<string>
     */
    public static function slugs(?string $app = null): array
    {
        if ($app === null) {
            return array_keys(self::CATALOGUE);
        }

        return array_values(array_keys(array_filter(
            self::CATALOGUE,
            static fn (array $report): bool => $report['app'] === $app,
        )));
    }

    /**
     * Whether a report reads the period the caller passed.
     */
    public static function takesPeriod(string $slug): bool
    {
        return (bool) (self::CATALOGUE[$slug]['period'] ?? false);
    }

    /**
     * @return list<string>
     */
    public static function totalKeys(string $slug): array
    {
        return array_values(array_map(static fn ($key): string => (string) $key, (array) (self::CATALOGUE[$slug]['totals'] ?? [])));
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function columns(string $slug): array
    {
        return array_values((array) (self::CATALOGUE[$slug]['columns'] ?? []));
    }
}
