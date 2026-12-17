<?php

namespace App\Modules\Suite\Support;

use Illuminate\Support\Str;

/**
 * The suite applications a workspace can switch on, and the facts every layer of
 * the platform needs about them: the module that owns them, the API prefix, the
 * tile colour and the role a person must hold to act in them.
 *
 * Roles are a floor, not a ceiling — see SuiteAccess for how a member clears one.
 */
final class SuiteApps
{
    public const BOOKS = 'accounting';

    public const GOLD_POS = 'gold-pos';

    public const CRM = 'crm';

    public const PEOPLE = 'people';

    public const DESK = 'desk';

    public const HELP_CENTER = 'help-center';

    /**
     * @var array<string, array{name: string, module: string, prefix: string, color: string, write: string, manage: string}>
     */
    public const APPS = [
        self::BOOKS => [
            'name' => 'Books',
            'module' => 'Accounting',
            'prefix' => 'suite/accounting',
            'color' => '#0369A1',
            'write' => 'agent',
            'manage' => 'manager',
        ],
        self::GOLD_POS => [
            'name' => 'Gold POS',
            'module' => 'GoldPos',
            'prefix' => 'suite/gold-pos',
            'color' => '#B45309',
            'write' => 'agent',
            'manage' => 'manager',
        ],
        self::PEOPLE => [
            'name' => 'People',
            'module' => 'People',
            'prefix' => 'suite/people',
            'color' => '#0F766E',
            'write' => 'manager',
            'manage' => 'manager',
        ],
        self::CRM => [
            'name' => 'CRM',
            'module' => 'Crm',
            'prefix' => 'suite/crm',
            'color' => '#BE123C',
            'write' => 'agent',
            'manage' => 'manager',
        ],
        self::DESK => [
            'name' => 'Desk',
            'module' => 'Desk',
            'prefix' => 'suite/desk',
            'color' => '#5B21B6',
            'write' => 'agent',
            'manage' => 'manager',
        ],
        self::HELP_CENTER => [
            'name' => 'Support',
            'module' => 'HelpCenter',
            'prefix' => 'suite/help-center',
            'color' => '#065F46',
            'write' => 'manager',
            'manage' => 'manager',
        ],
    ];

    /**
     * The seven shelves the launcher sorts its apps onto.
     *
     * A category is presentation, not permission: nothing in the platform decides
     * access from it, and a planned app belongs to exactly one of them. The order
     * here is the order the honeycomb is read in — money and selling first, the
     * workshop of custom apps last.
     *
     * @var array<string, array{name: string, color: string, icon: string, position: int}>
     */
    public const CATEGORIES = [
        'sales-marketing' => ['name' => 'Sales & Marketing', 'color' => '#16A34A', 'icon' => 'trending_up', 'position' => 10],
        'finance' => ['name' => 'Finance', 'color' => '#DC2626', 'icon' => 'bank', 'position' => 20],
        'hr' => ['name' => 'Human Resources', 'color' => '#E11D48', 'icon' => 'users', 'position' => 30],
        'it-helpdesk' => ['name' => 'IT & Help Desk', 'color' => '#2563EB', 'icon' => 'headphones', 'position' => 40],
        'office' => ['name' => 'Office Suite', 'color' => '#0284C7', 'icon' => 'file', 'position' => 50],
        'email-collab' => ['name' => 'Email & Collaboration', 'color' => '#CA8A04', 'icon' => 'envelope', 'position' => 60],
        'custom' => ['name' => 'Custom Solutions', 'color' => '#C026D3', 'icon' => 'apps', 'position' => 70],
    ];

    /**
     * Every application the suite promises, built or not, in the order it is drawn.
     *
     * `APPS` above stays the only authority for what actually runs — a module, an
     * API prefix and a role floor. An entry here without a matching `APPS` key is a
     * tile the launcher shows so a workspace can see what is coming; it has no
     * routes, and no validation rule anywhere accepts its slug.
     *
     * A built app never repeats its name: it is read from `APPS`, so the two lists
     * cannot drift apart. `module` names the Atutu module a planned app is meant to
     * be built on, which is what the "not open yet" screen tells the merchant.
     *
     * @var array<string, array{name?: string, category: string, icon: string, blurb: string, module?: string}>
     */
    public const CATALOG = [
        // Selling: the pipeline, the counter, and everything that feeds both.
        self::CRM => ['category' => 'sales-marketing', 'icon' => 'handshake', 'blurb' => 'Leads, deals and the pipeline between them'],
        self::GOLD_POS => ['category' => 'sales-marketing', 'icon' => 'sell', 'blurb' => 'The counter: karat, weight and what is held against it'],
        'campaigns' => ['name' => 'Campaigns', 'category' => 'sales-marketing', 'icon' => 'send', 'blurb' => 'One message to a list you chose, with the opens counted back', 'module' => 'Ads'],
        'social' => ['name' => 'Social', 'category' => 'sales-marketing', 'icon' => 'share', 'blurb' => 'Post to every channel once, read the replies in one queue'],
        'surveys' => ['name' => 'Surveys', 'category' => 'sales-marketing', 'icon' => 'quiz', 'blurb' => 'Ask the question, watch the answers come in'],
        'forms' => ['name' => 'Forms', 'category' => 'sales-marketing', 'icon' => 'checklist', 'blurb' => 'A web form that drops the lead straight into CRM', 'module' => 'Crm'],
        'landing' => ['name' => 'Landing Pages', 'category' => 'sales-marketing', 'icon' => 'newspaper', 'blurb' => 'A page for one offer, and the count of who filled it'],
        'visitor' => ['name' => 'Visitor Chat', 'category' => 'sales-marketing', 'icon' => 'near', 'blurb' => 'Who is looking at the shop now, and a box to answer them', 'module' => 'Chat'],
        'loyalty' => ['name' => 'Loyalty', 'category' => 'sales-marketing', 'icon' => 'crown', 'blurb' => 'Points, tiers and the reason a buyer comes back', 'module' => 'Rewards'],
        'commerce' => ['name' => 'Commerce', 'category' => 'sales-marketing', 'icon' => 'storefront', 'blurb' => 'The shopfront, the basket and the order it becomes', 'module' => 'Shop'],
        'inventory' => ['name' => 'Inventory', 'category' => 'sales-marketing', 'icon' => 'bag', 'blurb' => 'Stock, lots and the shelf each piece sits on', 'module' => 'Marketplace'],
        'shipping' => ['name' => 'Shipping', 'category' => 'sales-marketing', 'icon' => 'local_shipping', 'blurb' => 'Pick it, hand it over, and say when it arrived', 'module' => 'Delivery'],

        // Money: the ledger first, then everything that moves around it.
        self::BOOKS => ['category' => 'finance', 'icon' => 'bank', 'blurb' => 'The ledger, invoices and who owes what'],
        'expense' => ['name' => 'Expense', 'category' => 'finance', 'icon' => 'receipt', 'blurb' => 'A receipt photographed, a claim approved, money back in the pocket', 'module' => 'Bills'],
        'subscriptions' => ['name' => 'Subscriptions', 'category' => 'finance', 'icon' => 'refresh', 'blurb' => 'Recurring plans, the renewal and the dunning when a card fails', 'module' => 'Subscriptions'],
        'tax' => ['name' => 'Tax & Filings', 'category' => 'finance', 'icon' => 'account_balance', 'blurb' => 'What this shop owes the state, and the papers behind it'],
        'procurement' => ['name' => 'Procurement', 'category' => 'finance', 'icon' => 'cart', 'blurb' => 'A purchase order, what arrived against it, and who signed'],
        'budgets' => ['name' => 'Budgets', 'category' => 'finance', 'icon' => 'trending_up', 'blurb' => 'What a period was meant to cost, against what it did'],
        'payments' => ['name' => 'Payments', 'category' => 'finance', 'icon' => 'qr', 'blurb' => 'Counter QR, gateway and bank in one list of money in', 'module' => 'Payments'],
        'wallet' => ['name' => 'Wallet', 'category' => 'finance', 'icon' => 'wallet', 'blurb' => 'The Atutu balance the business runs on', 'module' => 'Wallet'],

        // People: the roster, the day, and the growth of both.
        self::PEOPLE => ['category' => 'hr', 'icon' => 'users', 'blurb' => 'Employee records, attendance and leave'],
        'recruit' => ['name' => 'Recruit', 'category' => 'hr', 'icon' => 'work', 'blurb' => 'A vacancy, the applicants against it, the offer at the end', 'module' => 'Jobs'],
        'onboarding' => ['name' => 'Onboarding', 'category' => 'hr', 'icon' => 'pin', 'blurb' => 'The first-week list: accounts, kit, and who they report to'],
        'shifts' => ['name' => 'Shifts', 'category' => 'hr', 'icon' => 'clock', 'blurb' => 'The roster, who clocked in, and what the gap cost'],
        'payroll' => ['name' => 'Payroll', 'category' => 'hr', 'icon' => 'card', 'blurb' => 'Salary, deductions and the payslip on the pay cycle'],
        'performance' => ['name' => 'Performance', 'category' => 'hr', 'icon' => 'star', 'blurb' => 'A review cycle, the goals set in it, the rating at the close'],
        'training' => ['name' => 'Training', 'category' => 'hr', 'icon' => 'menu_book', 'blurb' => 'A course, who took it, and when it needs doing again', 'module' => 'Learning'],
        'kudos' => ['name' => 'Kudos', 'category' => 'hr', 'icon' => 'trophy', 'blurb' => 'Recognition a teammate can give, and the award that follows', 'module' => 'Awards'],

        // Support: the promise made to a customer and the machinery that keeps it.
        self::DESK => ['category' => 'it-helpdesk', 'icon' => 'headphones', 'blurb' => 'Customer promises, who owns them, what is late'],
        self::HELP_CENTER => ['category' => 'it-helpdesk', 'icon' => 'school', 'blurb' => 'The answers written down once'],
        'assets' => ['name' => 'IT Assets', 'category' => 'it-helpdesk', 'icon' => 'handyman', 'blurb' => 'Every laptop, phone and van, who holds it and when it came back', 'module' => 'Devices'],
        'access' => ['name' => 'Access', 'category' => 'it-helpdesk', 'icon' => 'lock', 'blurb' => 'Who may sign in, from where, and with a second factor or without', 'module' => 'Security'],
        'monitor' => ['name' => 'Uptime', 'category' => 'it-helpdesk', 'icon' => 'warning', 'blurb' => 'Is it up? The check that runs and the alert when it stops'],
        'vault' => ['name' => 'Vault', 'category' => 'it-helpdesk', 'icon' => 'shield', 'blurb' => 'Shared logins a team may use without anyone reading the secret'],

        // Documents and the work that hangs off them.
        'writer' => ['name' => 'Writer', 'category' => 'office', 'icon' => 'file', 'blurb' => 'A document that lives in the workspace, not in a download'],
        'sheets' => ['name' => 'Sheets', 'category' => 'office', 'icon' => 'sort', 'blurb' => 'A grid with a formula, shared so nobody works on an old copy'],
        'slides' => ['name' => 'Slides', 'category' => 'office', 'icon' => 'movie', 'blurb' => 'The pitch deck, the same one on every screen it is shown from'],
        'notes' => ['name' => 'Notes', 'category' => 'office', 'icon' => 'clip', 'blurb' => 'The page you keep for yourself, inside the workspace'],
        'calendar' => ['name' => 'Calendar', 'category' => 'office', 'icon' => 'calendar', 'blurb' => 'The shared diary: visits, deadlines, who is away'],
        'tasks' => ['name' => 'Tasks', 'category' => 'office', 'icon' => 'check_circle', 'blurb' => 'The small work nobody has claimed yet'],
        'projects' => ['name' => 'Projects', 'category' => 'office', 'icon' => 'route', 'blurb' => 'Milestones, the people between them, and what slips'],
        'sign' => ['name' => 'Sign', 'category' => 'office', 'icon' => 'bookmark', 'blurb' => 'An agreement sent, read and signed with the date kept'],

        // Talking, meeting and keeping the files in one place.
        'mail' => ['name' => 'Mail', 'category' => 'email-collab', 'icon' => 'envelope', 'blurb' => 'The address this workspace owns, read without leaving the suite'],
        'chat' => ['name' => 'Chat', 'category' => 'email-collab', 'icon' => 'chat', 'blurb' => 'Channels and DMs that stay readable after people move on', 'module' => 'Chat'],
        'meet' => ['name' => 'Meet', 'category' => 'email-collab', 'icon' => 'video', 'blurb' => 'A call that starts from the record you are already looking at', 'module' => 'Calls'],
        'webinar' => ['name' => 'Webinar', 'category' => 'email-collab', 'icon' => 'play', 'blurb' => 'A broadcast to many, with the questions arriving beside it', 'module' => 'Live'],
        'drive' => ['name' => 'Drive', 'category' => 'email-collab', 'icon' => 'download', 'blurb' => 'Files, their versions, and a link that expires when it should'],
        'intranet' => ['name' => 'Company Feed', 'category' => 'email-collab', 'icon' => 'globe', 'blurb' => 'The announcement, and who has actually read it', 'module' => 'Moments'],

        // The apps a workspace builds for itself.
        'creator' => ['name' => 'Creator', 'category' => 'custom', 'icon' => 'apps', 'blurb' => 'A form, a list and a rule — an app of your own, no developer'],
        'canvas' => ['name' => 'Canvas', 'category' => 'custom', 'icon' => 'image', 'blurb' => 'A page for the shop, built by moving blocks'],
        'flow' => ['name' => 'Flow', 'category' => 'custom', 'icon' => 'bolt', 'blurb' => 'When this changes, do that — across apps, not inside one', 'module' => 'Workflow'],
        'query' => ['name' => 'Query', 'category' => 'custom', 'icon' => 'search', 'blurb' => 'Ask in words, get the rows back from every app at once', 'module' => 'Reports'],
        'dashboards' => ['name' => 'Dashboards', 'category' => 'custom', 'icon' => 'campaign', 'blurb' => 'The numbers a workspace is judged on, on one wall', 'module' => 'Analytics'],
        'integrations' => ['name' => 'Integrations', 'category' => 'custom', 'icon' => 'wifi', 'blurb' => 'The outbox, the webhook and the retry when the other side is down', 'module' => 'Integrations'],
        'assistant' => ['name' => 'AI Assistant', 'category' => 'custom', 'icon' => 'sparkles', 'blurb' => 'The helper that reads this workspace and answers from it alone'],
    ];

    /**
     * The launcher order: money first, then selling, then servicing customers.
     * The counter sits beside Books rather than with CRM because every ticket it
     * raises posts straight into the ledger.
     *
     * @var list<string>
     */
    public const ORDER = [self::BOOKS, self::GOLD_POS, self::CRM, self::DESK, self::HELP_CENTER, self::PEOPLE];

    /**
     * The apps a workspace opens with, keyed by its own category.
     *
     * This is a guess about the work, not a licence: it is written once, when the
     * workspace is created, and an owner changes it from there. Only built apps
     * appear, because a tile whose routes do not exist yet would open on a 404.
     * Books is in every set — a workspace that trades keeps a ledger whatever it
     * sells — and the rest follow what the profile actually does: a counter where
     * customers pay at a bench, a help desk where work is promised, People where
     * the payroll is the business.
     *
     * @var array<string, list<string>>
     */
    public const PROFILES = [
        'retail' => [self::BOOKS, self::GOLD_POS, self::CRM],
        'food' => [self::BOOKS, self::GOLD_POS, self::CRM],
        'wholesale' => [self::BOOKS, self::CRM],
        'services' => [self::BOOKS, self::CRM, self::DESK],
        'manufacturing' => [self::BOOKS, self::PEOPLE, self::DESK],
        'logistics' => [self::BOOKS, self::CRM, self::DESK],
        'construction' => [self::BOOKS, self::PEOPLE, self::CRM],
        'education' => [self::BOOKS, self::CRM, self::HELP_CENTER],
        'health' => [self::BOOKS, self::CRM, self::PEOPLE],
        'technology' => [self::BOOKS, self::CRM, self::DESK, self::HELP_CENTER],
        'media' => [self::BOOKS, self::CRM],
        'finance' => [self::BOOKS, self::CRM, self::PEOPLE],
        'other' => [self::BOOKS, self::CRM],
    ];

    public static function has(string $app): bool
    {
        return isset(self::APPS[$app]);
    }

    /**
     * The starter set for a profile. A category the platform has never heard of
     * opens the universal two, so a workspace is never left without an app.
     *
     * @return list<string>
     */
    public static function starterApps(string $category): array
    {
        return self::PROFILES[$category] ?? self::PROFILES['other'];
    }

    /**
     * @return array{name: string, module: string, prefix: string, color: string, write: string, manage: string}
     */
    public static function app(string $app): array
    {
        if (! self::has($app)) {
            throw new \InvalidArgumentException("Unknown suite app [{$app}].");
        }

        return self::APPS[$app];
    }

    public static function name(string $app): string
    {
        return self::APPS[$app]['name'] ?? $app;
    }

    public static function writeRole(string $app): string
    {
        return self::APPS[$app]['write'] ?? 'agent';
    }

    public static function manageRole(string $app): string
    {
        return self::APPS[$app]['manage'] ?? 'manager';
    }

    /**
     * @return list<string>
     */
    public static function slugs(): array
    {
        return self::ORDER;
    }

    /**
     * Whether this app has screens and routes behind it, as opposed to being a
     * tile the launcher promises with.
     */
    public static function isBuilt(string $app): bool
    {
        return self::has($app);
    }

    public static function categoryOf(string $app): ?string
    {
        return self::CATALOG[$app]['category'] ?? null;
    }

    /**
     * The apps the shell keeps to hand down its left edge, each with the one fact a
     * desk needs in order to decide whether to put it there at all.
     *
     * `$state` is the availability the service reports — `open` already answers
     * "may this workspace use the app", not "does this seat hold it", so a viewer
     * still reaches the app they are allowed to read. A planned app is listed too,
     * because a rail entry is the most honest place to say a promise is not
     * delivered yet; it opens its own coming-soon page rather than a dead icon.
     *
     * @param  array<string, array<string, mixed>>  $state  keyed by app slug
     * @return list<array{key: string, name: string, icon: string, built: bool, route: string|null, open: bool, in_plan: bool}>
     */
    public static function rail(array $state = []): array
    {
        $rows = [];

        foreach (self::ORDER as $app) {
            $live = $state[$app] ?? [];

            $rows[] = [
                'key' => $app,
                'name' => self::name($app),
                'icon' => self::CATALOG[$app]['icon'],
                'built' => true,
                'route' => route('suite.app', ['app' => $app]),
                'open' => (bool) ($live['open'] ?? false),
                'in_plan' => (bool) ($live['in_plan'] ?? true),
            ];
        }

        foreach (self::planned() as $app) {
            $rows[] = [
                'key' => $app,
                'name' => self::CATALOG[$app]['name'] ?? $app,
                'icon' => self::CATALOG[$app]['icon'],
                'built' => false,
                'route' => route('suite.preview', ['promise' => $app]),
                'open' => false,
                'in_plan' => true,
            ];
        }

        return $rows;
    }

    /**
     * The unbuilt apps the shell keeps beside the live ones: the three a workspace
     * asks for next — a place to talk, a list to work from, and the helper that
     * reads everything. The full promise list is the Apps page, not the rail.
     *
     * @return list<string>
     */
    public static function planned(): array
    {
        return ['chat', 'tasks', 'assistant'];
    }

    /**
     * What to draw in front of an app's name: the catalogue's line icon where there
     * is one, and the first two initials of the name where a slug has never been
     * catalogued at all.
     *
     * @return array{icon: string|null, initials: string}
     */
    public static function mark(string $app): array
    {
        $initials = collect(preg_split('/\s+/', trim(self::name($app))))->filter()
            ->take(2)
            ->map(fn (string $word): string => Str::substr($word, 0, 1))
            ->implode('');

        return [
            'icon' => self::CATALOG[$app]['icon'] ?? null,
            'initials' => Str::upper($initials) ?: '·',
        ];
    }

    /**
     * The whole catalogue, every entry carrying the display facts the launcher
     * needs and nothing it can act on. Keyed by slug, in draw order.
     *
     * @return array<string, array{key: string, name: string, category: string, icon: string, blurb: string, color: string, built: bool, module: string|null}>
     */
    public static function catalog(): array
    {
        $out = [];

        foreach (self::CATALOG as $app => $row) {
            $built = self::has($app);
            $category = self::CATEGORIES[$row['category']];

            $out[$app] = [
                'key' => $app,
                'name' => $built ? self::name($app) : $row['name'],
                'category' => $row['category'],
                'icon' => $row['icon'],
                'blurb' => $row['blurb'],
                'color' => $category['color'],
                'built' => $built,
                'module' => $built ? self::app($app)['module'] : ($row['module'] ?? null),
            ];
        }

        return $out;
    }

    /**
     * The catalogue already sorted onto its shelves, empty shelves included, so a
     * client never has to group it and can never invent a shelf of its own.
     *
     * @return list<array{key: string, name: string, color: string, icon: string, position: int, total: int, open: int, apps: list<array<string, mixed>>}>
     */
    public static function grouped(): array
    {
        $catalog = self::catalog();
        $groups = [];

        foreach (self::CATEGORIES as $slug => $category) {
            $rows = array_values(array_filter(
                $catalog,
                fn (array $app): bool => $app['category'] === $slug,
            ));

            $groups[] = [
                'key' => $slug,
                'name' => $category['name'],
                'color' => $category['color'],
                'icon' => $category['icon'],
                'position' => $category['position'],
                'total' => count($rows),
                'open' => count(array_filter($rows, fn (array $app): bool => $app['built'])),
                'apps' => $rows,
            ];
        }

        return $groups;
    }
}
