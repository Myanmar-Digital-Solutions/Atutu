<?php

namespace App\Modules\Suite\Support;

use App\Modules\Suite\Screens\BooksScreen;
use App\Modules\Suite\Screens\CrmScreen;
use App\Modules\Suite\Screens\DeskScreen;
use App\Modules\Suite\Screens\GoldPosScreen;
use App\Modules\Suite\Screens\HelpCenterScreen;
use App\Modules\Suite\Screens\PeopleScreen;
use Illuminate\Support\Str;

/**
 * The pages inside a suite app, in the order its module menu lists them.
 *
 * The rail names the app; the module menu names the work inside it. That split is
 * why this file exists separately from `SuiteApps`: the catalogue answers "what may
 * this workspace switch on", and a page answers "what does this person open the app
 * to do". The two change on different schedules — an app earns pages one slice at a
 * time — and only the catalogue carries a module, an API prefix and a role floor.
 *
 * A page is a route segment (`/suite/app/accounting/invoices`), not a permission.
 * Every page still clears the app's own read floor, and the screen behind it calls
 * the same endpoint the API does, so a page cannot show rows the API would refuse.
 *
 * `PLANNED` declares the pages an app that is not built yet is meant to hold. It is
 * shown as a promise on the app's own screen, never as a link, because a page with
 * no query behind it would open on an empty table and read as a bug.
 */
final class SuitePages
{
    /**
     * @var array<string, list<array{group: string, key: string, name: string, icon: string}>>
     */
    public const PAGES = [
        SuiteApps::BOOKS => [
            ['group' => '', 'key' => 'overview', 'name' => 'Dashboard', 'icon' => 'dashboard'],

            // Selling, in the order the work is done in: quote it, order it, invoice it,
            // credit it, repeat it, and take the money against it.
            ['group' => 'Sales', 'key' => 'estimates', 'name' => 'Estimates', 'icon' => 'file'],
            ['group' => 'Sales', 'key' => 'invoices', 'name' => 'Invoices', 'icon' => 'sell'],
            ['group' => 'Sales', 'key' => 'credit-notes', 'name' => 'Credit Notes', 'icon' => 'card'],
            ['group' => 'Sales', 'key' => 'recurring', 'name' => 'Recurring Invoices', 'icon' => 'refresh'],
            ['group' => 'Sales', 'key' => 'customers', 'name' => 'Customers', 'icon' => 'users'],
            ['group' => 'Sales', 'key' => 'payments-received', 'name' => 'Payments Received', 'icon' => 'wallet'],
            ['group' => 'Sales', 'key' => 'price-lists', 'name' => 'Price Lists', 'icon' => 'sort'],
            ['group' => 'Sales', 'key' => 'portal-links', 'name' => 'Customer Portal', 'icon' => 'globe'],

            // Buying: what the workspace owes, to whom, and what it spent outside a bill.
            ['group' => 'Purchases', 'key' => 'bills', 'name' => 'Bills', 'icon' => 'receipt'],
            ['group' => 'Purchases', 'key' => 'orders', 'name' => 'Purchase Orders', 'icon' => 'cart'],
            ['group' => 'Purchases', 'key' => 'vendors', 'name' => 'Vendors', 'icon' => 'local_shipping'],
            ['group' => 'Purchases', 'key' => 'payments-made', 'name' => 'Payments Made', 'icon' => 'card'],
            ['group' => 'Purchases', 'key' => 'expenses', 'name' => 'Expenses', 'icon' => 'download'],

            ['group' => 'Inventory', 'key' => 'items', 'name' => 'Items', 'icon' => 'bag'],
            ['group' => 'Inventory', 'key' => 'stock', 'name' => 'Stock', 'icon' => 'database'],

            // Banking before the ledger: the money arrives here, then it is explained.
            ['group' => 'Banking', 'key' => 'bank-accounts', 'name' => 'Bank Accounts', 'icon' => 'bank'],
            ['group' => 'Banking', 'key' => 'bank-transactions', 'name' => 'Bank Transactions', 'icon' => 'card'],
            ['group' => 'Banking', 'key' => 'reconciliations', 'name' => 'Reconciliations', 'icon' => 'check_circle'],

            ['group' => 'Accounting', 'key' => 'accounts', 'name' => 'Chart of Accounts', 'icon' => 'menu'],
            ['group' => 'Accounting', 'key' => 'taxes', 'name' => 'Taxes', 'icon' => 'percent'],
            ['group' => 'Accounting', 'key' => 'tax-periods', 'name' => 'Tax Periods', 'icon' => 'calendar'],
            ['group' => 'Accounting', 'key' => 'journals', 'name' => 'Manual Journals', 'icon' => 'book'],
            ['group' => 'Accounting', 'key' => 'budgets', 'name' => 'Budgets', 'icon' => 'pie-chart'],
            ['group' => 'Accounting', 'key' => 'templates', 'name' => 'Templates', 'icon' => 'writer'],
            ['group' => 'Accounting', 'key' => 'reports', 'name' => 'Financial Reports', 'icon' => 'bar-chart'],

            // The statements themselves. A person who knows which one they want lands on
            // it directly instead of walking through a catalogue first.
            ['group' => 'Reports', 'key' => 'trial-balance', 'name' => 'Trial Balance', 'icon' => 'sort'],
            ['group' => 'Reports', 'key' => 'profit-and-loss', 'name' => 'Profit & Loss', 'icon' => 'trending'],
            ['group' => 'Reports', 'key' => 'balance-sheet', 'name' => 'Balance Sheet', 'icon' => 'briefcase'],
            ['group' => 'Reports', 'key' => 'cash-flow', 'name' => 'Cash Flow', 'icon' => 'wallet'],
            ['group' => 'Reports', 'key' => 'general-ledger', 'name' => 'General Ledger', 'icon' => 'book'],
            ['group' => 'Reports', 'key' => 'tax-summary', 'name' => 'Tax Summary', 'icon' => 'percent'],
            ['group' => 'Reports', 'key' => 'ar-aging', 'name' => 'AR Aging', 'icon' => 'clock'],
            ['group' => 'Reports', 'key' => 'ap-aging', 'name' => 'AP Aging', 'icon' => 'clock'],
            ['group' => 'Reports', 'key' => 'bank-reconciliation', 'name' => 'Bank Reconciliation', 'icon' => 'check_circle'],
            ['group' => 'Reports', 'key' => 'budget-variance', 'name' => 'Budget Variance', 'icon' => 'pie-chart'],
        ],
        SuiteApps::CRM => [
            ['group' => '', 'key' => 'overview', 'name' => 'Dashboard', 'icon' => 'dashboard'],
            ['group' => 'Selling', 'key' => 'leads', 'name' => 'Leads', 'icon' => 'handshake'],
            ['group' => 'Selling', 'key' => 'deals', 'name' => 'Deals', 'icon' => 'sell'],
            ['group' => 'Selling', 'key' => 'pipeline', 'name' => 'Pipeline', 'icon' => 'route'],
            ['group' => 'Following up', 'key' => 'activities', 'name' => 'Activities', 'icon' => 'check_circle'],
            ['group' => 'Following up', 'key' => 'duplicates', 'name' => 'Possible duplicates', 'icon' => 'filter'],
            ['group' => 'Planning', 'key' => 'forecast', 'name' => 'Forecast', 'icon' => 'trending'],
            ['group' => 'Reports', 'key' => 'funnel', 'name' => 'Funnel', 'icon' => 'sort'],
            ['group' => 'Reports', 'key' => 'summary', 'name' => 'Summary', 'icon' => 'campaign'],
        ],
        SuiteApps::GOLD_POS => [
            ['group' => '', 'key' => 'overview', 'name' => 'Counter', 'icon' => 'dashboard'],
            ['group' => 'At the bench', 'key' => 'tickets', 'name' => 'Tickets', 'icon' => 'sell'],
            ['group' => 'At the bench', 'key' => 'pawns', 'name' => 'Pawn book', 'icon' => 'crown'],
            ['group' => 'Held', 'key' => 'stock', 'name' => 'Stock', 'icon' => 'bag'],
            ['group' => 'Held', 'key' => 'lots', 'name' => 'Lots', 'icon' => 'database'],
            ['group' => 'Held', 'key' => 'movements', 'name' => 'Movements', 'icon' => 'refresh'],
            ['group' => 'Today', 'key' => 'rates', 'name' => 'Rates', 'icon' => 'trending'],
            ['group' => 'Today', 'key' => 'branches', 'name' => 'Branches', 'icon' => 'building'],
            ['group' => 'Reports', 'key' => 'snapshot', 'name' => 'Snapshot', 'icon' => 'campaign'],
            ['group' => 'Reports', 'key' => 'turnover', 'name' => 'Turnover', 'icon' => 'sort'],
        ],
        SuiteApps::PEOPLE => [
            ['group' => '', 'key' => 'overview', 'name' => 'Dashboard', 'icon' => 'dashboard'],
            ['group' => 'The roster', 'key' => 'employees', 'name' => 'Employees', 'icon' => 'users'],
            ['group' => 'The roster', 'key' => 'organization', 'name' => 'Departments & branches', 'icon' => 'building'],
            ['group' => 'Time', 'key' => 'attendance', 'name' => 'Attendance', 'icon' => 'clock'],
            ['group' => 'Time away', 'key' => 'leave', 'name' => 'Leave requests', 'icon' => 'checklist'],
            ['group' => 'Time away', 'key' => 'balances', 'name' => 'Leave balances', 'icon' => 'cap'],
        ],
        SuiteApps::DESK => [
            ['group' => '', 'key' => 'overview', 'name' => 'Dashboard', 'icon' => 'dashboard'],
            ['group' => 'The queue', 'key' => 'tickets', 'name' => 'Tickets', 'icon' => 'headphones'],
            ['group' => 'The queue', 'key' => 'mine', 'name' => 'Assigned to me', 'icon' => 'pin'],
            ['group' => 'Promises', 'key' => 'sla', 'name' => 'Service promises', 'icon' => 'warning'],
            ['group' => 'Promises', 'key' => 'canned', 'name' => 'Canned answers', 'icon' => 'book'],
            ['group' => 'Reports', 'key' => 'reports', 'name' => 'Desk report', 'icon' => 'campaign'],
        ],
        SuiteApps::HELP_CENTER => [
            ['group' => '', 'key' => 'overview', 'name' => 'Dashboard', 'icon' => 'dashboard'],
            ['group' => 'The library', 'key' => 'articles', 'name' => 'Articles', 'icon' => 'file'],
            ['group' => 'The library', 'key' => 'categories', 'name' => 'Categories', 'icon' => 'folder'],
            ['group' => 'Reports', 'key' => 'reports', 'name' => 'What people read', 'icon' => 'campaign'],
        ],
    ];

    /**
     * The pages an unbuilt app is meant to hold, shown on its own screen as what it
     * will be used for. Names only on purpose: a page key here would look clickable.
     *
     * @var array<string, list<string>>
     */
    public const PLANNED = [
        'campaigns' => ['Overview', 'Journeys', 'Templates', 'Audiences', 'Reports'],
        'social' => ['Inbox', 'Scheduler', 'Channels', 'Reports'],
        'surveys' => ['Overview', 'Questions', 'Responses', 'Reports'],
        'forms' => ['Overview', 'Fields', 'Responses'],
        'landing' => ['Overview', 'Blocks', 'Visitors'],
        'visitor' => ['Live view', 'Transcripts', 'Operators'],
        'loyalty' => ['Overview', 'Members', 'Tiers', 'Rewards', 'Points ledger'],
        'commerce' => ['Storefront', 'Products', 'Orders', 'Vouchers'],
        'inventory' => ['Stock', 'Adjustments', 'Warehouses', 'Transfers', 'Cycle counts'],
        'shipping' => ['Shipments', 'Carriers', 'Rates', 'Tracking'],
        'expense' => ['Claims', 'Receipts', 'Policies', 'Reimbursements'],
        'subscriptions' => ['Plans', 'Subscribers', 'Invoices', 'Dunning'],
        'tax' => ['Overview', 'Returns', 'Rates', 'Filings'],
        'procurement' => ['Requisitions', 'Purchase orders', 'Suppliers', 'Goods received'],
        'budgets' => ['Budgets', 'Variance', 'Forecast'],
        'payments' => ['Terminals', 'Transactions', 'Settlements', 'Refunds'],
        'wallet' => ['Balance', 'Top-ups', 'Transfers', 'Statement'],
        'recruit' => ['Vacancies', 'Applicants', 'Interviews', 'Offers'],
        'onboarding' => ['Checklists', 'Documents', 'Equipment'],
        'shifts' => ['Roster', 'Clock-ins', 'Swaps', 'Overtime'],
        'payroll' => ['Runs', 'Payslips', 'Deductions', 'Filings'],
        'performance' => ['Cycles', 'Goals', 'Reviews', 'Ratings'],
        'training' => ['Courses', 'Enrolments', 'Certificates'],
        'kudos' => ['Feed', 'Badges', 'Nominations', 'Awards'],
        'assets' => ['Devices', 'Assignments', 'Warranties', 'Depreciation'],
        'access' => ['People', 'Roles', 'Sessions', 'Policies'],
        'monitor' => ['Services', 'Incidents', 'Checks', 'Alerts'],
        'vault' => ['Secrets', 'Folders', 'Access log', 'Rotation'],
        'writer' => ['Documents', 'Templates', 'Versions'],
        'sheets' => ['Workbooks', 'Templates', 'Pivots'],
        'slides' => ['Decks', 'Themes', 'Shared links'],
        'notes' => ['Notebooks', 'Tags', 'Shared'],
        'calendar' => ['Month', 'Agenda', 'Rooms', 'Invites'],
        'tasks' => ['My tasks', 'Boards', 'Labels', 'Milestones'],
        'projects' => ['Projects', 'Roadmap', 'Issues', 'Time'],
        'sign' => ['Agreements', 'Templates', 'Signers', 'Audit trail'],
        'mail' => ['Inbox', 'Drafts', 'Folders', 'Signatures'],
        'chat' => ['Rooms', 'Direct messages', 'Files', 'Search'],
        'meet' => ['Meetings', 'Recordings', 'Devices'],
        'webinar' => ['Events', 'Registrants', 'Broadcast', 'Questions'],
        'drive' => ['My files', 'Shared with me', 'Trash', 'Links'],
        'intranet' => ['Feed', 'Announcements', 'Directory', 'Polls'],
        'creator' => ['Apps', 'Tables', 'Forms', 'Rules'],
        'canvas' => ['Pages', 'Blocks', 'Themes'],
        'flow' => ['Workflows', 'Runs', 'Failures'],
        'query' => ['Queries', 'Datasets', 'Schedules'],
        'dashboards' => ['Dashboards', 'Widgets', 'Alerts'],
        'integrations' => ['Connections', 'Webhooks', 'Outbox', 'Delivery log'],
        'assistant' => ['Conversations', 'Prompts', 'Sources', 'Usage'],
    ];

    /**
     * The browser screens for one app, or null while the app is still a promise.
     *
     * @return class-string<SuiteScreen>|null
     */
    public static function screen(string $app): ?string
    {
        $screen = self::SCREENS[$app] ?? null;

        // A screen listed before its class lands is a page still being written, not
        // a broken app: the shelf keeps its honest promise page rather than 500s.
        return $screen !== null && class_exists($screen) ? $screen : null;
    }

    /**
     * @var array<string, class-string<SuiteScreen>>
     */
    public const SCREENS = [
        SuiteApps::BOOKS => BooksScreen::class,
        SuiteApps::CRM => CrmScreen::class,
        SuiteApps::GOLD_POS => GoldPosScreen::class,
        SuiteApps::PEOPLE => PeopleScreen::class,
        SuiteApps::DESK => DeskScreen::class,
        SuiteApps::HELP_CENTER => HelpCenterScreen::class,
    ];

    /**
     * Keys a page used to answer under, so an address that is already in someone's
     * bookmarks, in a guide card or in a sent link still opens. An alias is a door,
     * not a second room: it resolves to the page below it and never appears in a menu.
     *
     * @var array<string, array<string, string>>
     */
    public const ALIASES = [
        SuiteApps::BOOKS => [
            'parties' => 'customers',
            'payments' => 'payments-received',
            'bank' => 'bank-accounts',
            'tax' => 'taxes',
            'aged' => 'ar-aging',
        ],
    ];

    /**
     * The page a request segment actually means, after any alias is followed.
     */
    public static function resolve(string $app, ?string $page): string
    {
        $page = (string) ($page ?? '');

        if ($page === '') {
            return self::default($app);
        }

        return self::ALIASES[$app][$page] ?? $page;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function forApp(string $app): array
    {
        return self::PAGES[$app] ?? [];
    }

    /**
     * The menu, gathered into the groups it is read in.
     *
     * @return list<array{name: string, pages: list<array<string, mixed>>}>
     */
    public static function grouped(string $app): array
    {
        $groups = [];

        foreach (self::forApp($app) as $page) {
            $label = $page['group'];
            $index = array_search($label, array_column($groups, 'name'), true);

            if ($index === false) {
                $groups[] = ['name' => $label, 'pages' => []];
                $index = count($groups) - 1;
            }

            $groups[$index]['pages'][] = $page;
        }

        return array_values($groups);
    }

    /**
     * The apps a person can actually work in on this page, in catalogue order.
     *
     * @return list<string>
     */
    public static function ready(): array
    {
        return array_values(array_filter(
            array_keys(self::SCREENS),
            fn (string $app): bool => self::screen($app) !== null,
        ));
    }

    public static function has(string $app, ?string $page): bool
    {
        if ($page === null || $page === '') {
            return self::forApp($app) !== [];
        }

        $page = self::resolve($app, $page);

        foreach (self::forApp($app) as $row) {
            if ($row['key'] === $page) {
                return true;
            }
        }

        return false;
    }

    public static function default(string $app): string
    {
        return self::forApp($app)[0]['key'] ?? 'overview';
    }

    public static function name(string $app, string $page): string
    {
        foreach (self::forApp($app) as $row) {
            if ($row['key'] === $page) {
                return $row['name'];
            }
        }

        return Str::headline($page);
    }

    public static function icon(string $app, string $page): string
    {
        foreach (self::forApp($app) as $row) {
            if ($row['key'] === $page) {
                return $row['icon'];
            }
        }

        return 'file';
    }

    /**
     * @return list<string>
     */
    public static function planned(string $app): array
    {
        return self::PLANNED[$app] ?? [];
    }
}
