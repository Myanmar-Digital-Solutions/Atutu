<?php

namespace App\Modules\Assistant\Services;

use App\Modules\Accounting\Http\Controllers\BookController;
use App\Modules\Accounting\Services\DocumentService;
use App\Modules\Assistant\Support\GuideLink;
use App\Modules\Assistant\Support\GuideSearch;
use App\Modules\Assistant\Support\HelpCatalog;
use App\Modules\Authorization\Support\PermissionCatalog;
use App\Modules\Authorization\Support\PermissionResolver;
use App\Modules\Crm\Http\Controllers\CrmDashboardController;
use App\Modules\Desk\Http\Controllers\DeskDashboardController;
use App\Modules\Organization\Models\EmployeeProfile;
use App\Modules\People\Http\Controllers\PeopleController;
use App\Modules\People\Services\LeaveService;
use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Services\WorkspaceService;
use App\Modules\Suite\Support\SuiteAccess;
use App\Modules\Suite\Support\SuiteApps;
use App\Modules\Suite\Support\SuiteAvailability;
use App\Modules\Suite\Support\SuiteContext;
use App\Modules\Suite\Support\SuitePages;
use App\Modules\Wallet\Support\Money;
use Illuminate\Http\JsonResponse;
use Throwable;

/**
 * The questions this guide answers with a number instead of a paragraph.
 *
 * Every figure comes from the endpoint the desk screen itself calls —
 * `PeopleController::dashboard`, `DeskDashboardController::show`,
 * `CrmDashboardController::show`, `BookController::show` — and the sentence that
 * explains how a number was arrived at is handed back by the service that
 * computes it. So "why does On leave say 1" is answered with the same count the
 * People dashboard is showing at that moment, in the same words, and if the two
 * ever disagree the shared method that produced both is the only place to look.
 *
 * A seat that may not read an app gets that app's own lock sentence rather than a
 * guess, which is the same thing the screen would render for it.
 */
class LiveAnswers
{
    /**
     * Phrases that mean the asker wants instructions, not a figure.
     *
     * @var list<string>
     */
    private const HOW_TO = ['how do i', 'how to', 'how do we', 'steps', 'where do i', 'which page', 'can i add', 'how can i'];

    /**
     * The live intents, tried in order, each with the doors its answer links to.
     *
     * `when` is a list of groups and every group must find one of its phrases in the
     * folded question, so "how many people are on leave today" hits both the leave
     * group and the count group while "add a leave type" hits neither.
     *
     * @var array<string, array<string, mixed>>
     */
    public const INTENTS = [
        'my_leave_balance' => [
            'when' => [
                ['leave', 'days', 'ခွင့်ရက်'],
                ['my leave', 'my balance', 'do i have', 'i have left', 'left', 'remaining', 'my allowance', 'balance'],
            ],
            'never' => self::HOW_TO,
            'destinations' => [
                ['app' => 'people', 'page' => 'balances'],
                ['app' => 'people', 'page' => 'leave'],
            ],
        ],
        'pending_leave' => [
            'when' => [
                ['leave', 'absence', 'request'],
                ['pending', 'waiting', 'need approval', 'need review', 'not yet approved', 'to approve'],
            ],
            'never' => self::HOW_TO,
            'destinations' => [
                ['app' => 'people', 'page' => 'leave', 'permission' => 'leave.review'],
            ],
        ],
        'on_leave' => [
            'when' => [
                ['on leave', 'leave today', 'ခွင့်ယူ'],
                ['who', 'how many', 'number', 'today', 'now', 'anyone', 'count', 'why', 'list', 'is', 'say'],
            ],
            'never' => self::HOW_TO,
            'destinations' => [],
        ],
        'attendance_day' => [
            'when' => [
                ['attendance', 'checked in', 'check in', 'present', 'late', 'absent', 'who is in', 'လာရောက်'],
                ['who', 'how many', 'today', 'now', 'count', 'list', 'why', 'rate', 'is'],
            ],
            'never' => self::HOW_TO,
            'destinations' => [],
        ],
        'headcount' => [
            'when' => [
                ['employee', 'employees', 'staff', 'headcount', 'team', 'people', 'workers'],
                ['how many', 'number', 'count', 'total'],
            ],
            'never' => self::HOW_TO,
            'destinations' => [
                ['app' => 'people', 'page' => 'employees', 'permission' => 'employees.view'],
            ],
        ],
        'desk_open' => [
            'when' => [
                ['ticket', 'tickets', 'support', 'complaint'],
                ['how many', 'open', 'overdue', 'unassigned', 'backlog', 'left', 'today', 'waiting'],
            ],
            'never' => self::HOW_TO,
            'destinations' => [
                ['app' => 'desk', 'page' => 'tickets'],
                ['app' => 'desk', 'page' => 'mine'],
            ],
        ],
        'crm_pipeline' => [
            'when' => [
                ['pipeline', 'deal', 'deals', 'forecast'],
                ['how many', 'worth', 'value', 'open', 'total', 'how much'],
            ],
            'never' => self::HOW_TO,
            'destinations' => [
                ['app' => 'crm', 'page' => 'deals'],
                ['app' => 'crm', 'page' => 'forecast', 'permission' => 'deals.forecast'],
            ],
        ],
        'receivables' => [
            'when' => [
                ['owe', 'owed', 'receivable', 'unpaid invoice', 'outstanding', 'overdue invoice', 'debt'],
                ['how much', 'who', 'how many', 'total', 'money'],
            ],
            'never' => self::HOW_TO,
            'destinations' => [
                ['app' => 'accounting', 'page' => 'invoices'],
                ['app' => 'accounting', 'page' => 'payments'],
            ],
        ],
        'money_held' => [
            'when' => [
                ['cash', 'money held', 'bank balance', 'money do we have', 'money in the business', 'wallet balance'],
                ['how much', 'today', 'now', 'total', 'what'],
            ],
            'never' => self::HOW_TO,
            'destinations' => [
                ['app' => 'accounting', 'page' => 'bank'],
                ['app' => 'accounting', 'page' => 'trial-balance'],
            ],
        ],
        'my_access' => [
            'when' => [
                ['my role', 'what can i', 'my permissions', 'am i an admin', 'am i allowed', 'my access', 'what am i'],
            ],
            'never' => self::HOW_TO,
            'destinations' => [
                ['route' => 'suite.members', 'role' => 'admin', 'label' => 'Open Members & roles'],
            ],
        ],
        'plan_apps' => [
            'when' => [
                ['which apps', 'what apps', 'our plan', 'my plan', 'subscribed', 'how many seats', 'who is in the workspace', 'how many members', 'what can this workspace', 'what can our workspace'],
            ],
            'never' => [],
            'destinations' => [
                ['route' => 'suite.apps', 'role' => 'admin', 'label' => 'Open Apps'],
                ['route' => 'suite.plans', 'label' => 'Open Plans & billing'],
            ],
        ],
    ];

    public function __construct(
        private readonly GuideLink $links,
        private readonly SuiteAvailability $availability,
    ) {}

    /**
     * The live intent a question is asking for, if any.
     */
    public static function intent(string $question): ?string
    {
        $phrase = GuideSearch::phrase($question);

        if ($phrase === '') {
            return null;
        }

        foreach (self::INTENTS as $key => $intent) {
            foreach ((array) ($intent['never'] ?? []) as $never) {
                if (str_contains($phrase, (string) $never)) {
                    continue 2;
                }
            }

            $matched = true;

            foreach ((array) $intent['when'] as $group) {
                $hit = false;

                foreach ((array) $group as $needle) {
                    if (str_contains($phrase, (string) $needle)) {
                        $hit = true;

                        break;
                    }
                }

                if (! $hit) {
                    $matched = false;

                    break;
                }
            }

            if ($matched) {
                return $key;
            }
        }

        return null;
    }

    /**
     * Answer a question from live figures, or return null for the catalogue to try.
     *
     * @return array<string, mixed>|null
     */
    public function answer(SuiteContext $context, string $question): ?array
    {
        $intent = self::intent($question);

        if ($intent === null) {
            return null;
        }

        $definition = HelpCatalog::factEntry($intent);
        $fact = $this->fact($context, $intent);

        if ($fact === null) {
            return null;
        }

        return [
            'kind' => 'data',
            'key' => $intent,
            'read_from' => 'screen',
            'title' => $definition['title'] ?? $fact['title'],
            'summary' => $fact['summary'],
            'metrics' => $fact['metrics'],
            'predicate' => $fact['predicate'],
            'destinations' => (array) ($definition['destinations'] ?? self::INTENTS[$intent]['destinations']),
            'source' => $fact['source'],
            'blocked' => $fact['blocked'],
        ];
    }

    /**
     * One figure set, read the way its screen reads it.
     *
     * @return array{title: string, summary: string|null, metrics: list<array{label: string, value: string}>, predicate: string|null, source: string, blocked: string|null}|null
     */
    public function fact(SuiteContext $context, string $name): ?array
    {
        return match ($name) {
            'on_leave', 'people_on_leave' => $this->onLeave($context),
            'attendance_day', 'people_attendance' => $this->attendanceDay($context),
            'headcount' => $this->headcount($context),
            'pending_leave' => $this->pendingLeave($context),
            'my_leave_balance' => $this->myBalance($context),
            'leave_days' => $this->leaveDays($context),
            'desk_open' => $this->deskQueue($context),
            'crm_pipeline' => $this->pipeline($context),
            'receivables' => $this->receivables($context),
            'money_held' => $this->moneyHeld($context),
            'document_totals' => $this->documentTotals($context),
            'my_access' => $this->myAccess($context),
            'plan_apps' => $this->planApps($context),
            default => null,
        };
    }

    /**
     * The People desk payload, read the way the desk reads it.
     *
     * Not memoised on the instance: one answer asks for one figure, and a cached
     * payload would outlive the seat it was read for in a long-lived worker.
     *
     * @return array<string, mixed>|null
     */
    private function people(SuiteContext $context): ?array
    {
        return $this->endpoint($context, SuiteApps::PEOPLE, PeopleController::class, 'dashboard');
    }

    /**
     * @return array<string, mixed>|null
     */
    private function onLeave(SuiteContext $context): ?array
    {
        $people = $this->people($context);
        $summary = (array) ($people['summary'] ?? []);

        if (! isset($summary['on_leave'])) {
            return $this->refused($context, SuiteApps::PEOPLE, 'overview');
        }

        $day = (array) ($people['attendance'] ?? []);
        $roster = (int) (($day['counts']['total'] ?? 0) ?: ($summary['headcount'] ?? 0));

        return [
            'title' => 'Who is on leave right now',
            'summary' => sprintf(
                '%d of %d employed people are on leave on %s.',
                (int) $summary['on_leave'],
                $roster,
                (string) ($day['date'] ?? now()->toDateString()),
            ),
            'metrics' => [
                ['label' => 'On leave', 'value' => (string) (int) $summary['on_leave']],
                ['label' => 'Counted over', 'value' => (string) $roster],
            ],
            'predicate' => $summary['on_leave_window'] ?? null,
            'source' => 'GET suite/people (PeopleController::dashboard)',
            'blocked' => null,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function attendanceDay(SuiteContext $context): ?array
    {
        $people = $this->people($context);
        $attendance = (array) ($people['attendance'] ?? []);

        if ($attendance === []) {
            return $this->refused($context, SuiteApps::PEOPLE, 'attendance', ['app' => 'people', 'page' => 'attendance', 'permission' => 'attendance.view']);
        }

        $counts = (array) $attendance['counts'];
        $settings = (array) $attendance['settings'];
        $window = (array) ($attendance['window'] ?? []);

        $metrics = [];

        foreach (['present' => 'Present', 'late' => 'Late', 'on_leave' => 'On leave', 'absent' => 'Absent', 'not_in' => 'Not yet due', 'checked_in' => 'Checked in, not out'] as $key => $label) {
            $metrics[] = ['label' => $label, 'value' => (string) (int) ($counts[$key] ?? 0)];
        }

        return [
            'title' => sprintf('Attendance for %s', (string) $attendance['date']),
            'summary' => sprintf(
                '%s: %d of %d employed people counted. The day is cut at %s (%s).',
                (string) $attendance['date'],
                (int) ($counts['present'] ?? 0) + (int) ($counts['late'] ?? 0),
                (int) ($counts['total'] ?? 0),
                (string) ($settings['workday_start'] ?? '?'),
                (string) ($attendance['timezone'] ?? 'UTC'),
            ),
            'metrics' => $metrics,
            'predicate' => $window === [] ? null : sprintf(
                'A day is %s to %s in %s, converted to UTC before the timestamps are matched. Late means a check-in after %s plus %d minute(s) of grace. No row is written for an absence: a past day with no record and no approved leave is absent.',
                (string) ($window['from'] ?? ''),
                (string) ($window['to'] ?? ''),
                (string) ($window['timezone'] ?? ''),
                (string) ($settings['workday_start'] ?? ''),
                (int) ($settings['late_grace_minutes'] ?? 0),
            ),
            'source' => 'GET suite/people (PeopleController::dashboard → AttendanceService::day)',
            'blocked' => null,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function headcount(SuiteContext $context): ?array
    {
        $people = $this->people($context);
        $summary = (array) ($people['summary'] ?? []);

        if (! isset($summary['headcount'])) {
            return $this->refused($context, SuiteApps::PEOPLE, 'employees', ['app' => 'people', 'page' => 'employees', 'permission' => 'employees.view']);
        }

        $split = collect((array) ($people['headcount']['by_department'] ?? []))
            ->mapWithKeys(static fn (array $row): array => [(string) ($row['department'] ?? 'Unassigned') => (int) ($row['count'] ?? 0)])
            ->take(4);

        return [
            'title' => 'How many people work here',
            'summary' => sprintf('%d active employee profile(s).', (int) $summary['headcount']),
            'metrics' => array_merge(
                [['label' => 'Active employees', 'value' => (string) (int) $summary['headcount']]],
                $split->map(static fn (int $count, string $name): array => ['label' => $name, 'value' => (string) $count])->values()->all(),
            ),
            'predicate' => 'Counted as EmployeeProfile rows with status active in this workspace — a resigned or suspended person is not in the figure.',
            'source' => 'GET suite/people (PeopleController::dashboard)',
            'blocked' => null,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function pendingLeave(SuiteContext $context): ?array
    {
        $summary = (array) (($this->people($context)['summary'] ?? []));

        if (($summary['pending_leave'] ?? null) === null) {
            return $this->refused($context, SuiteApps::PEOPLE, 'leave', ['app' => 'people', 'page' => 'leave', 'permission' => 'leave.review']);
        }

        return [
            'title' => 'Leave waiting to be decided',
            'summary' => sprintf('%d request(s) are pending.', (int) $summary['pending_leave']),
            'metrics' => [['label' => 'Pending requests', 'value' => (string) (int) $summary['pending_leave']]],
            'predicate' => 'Requests with status pending in this workspace. Pending days already count against an allowance, so two approvers cannot both grant the same week.',
            'source' => 'GET suite/people (PeopleController::dashboard)',
            'blocked' => null,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function myBalance(SuiteContext $context): ?array
    {
        $employee = EmployeeProfile::query()->where('user_id', $context->member()?->user_id)->first();

        if ($employee === null) {
            return [
                'title' => 'My remaining leave',
                'summary' => 'Your seat has no employee profile in this workspace, so there is no balance to read.',
                'metrics' => [],
                'predicate' => null,
                'source' => 'LeaveService::balances',
                'blocked' => null,
            ];
        }

        $types = (array) (app(LeaveService::class)->balances($context, $employee->id)['rows'][0]['types'] ?? []);
        $metrics = [];

        foreach ($types as $type) {
            if (($type['allowance'] ?? null) === null) {
                continue;
            }

            $metrics[] = [
                'label' => (string) $type['name'],
                'value' => sprintf('%d of %d day(s) left', (int) $type['remaining'], (int) $type['allowance'])
                    .(($type['pending'] ?? 0) > 0 ? sprintf(' · %d pending', (int) $type['pending']) : ''),
            ];
        }

        return [
            'title' => 'My remaining leave',
            'summary' => $metrics === []
                ? 'No leave type in this workspace carries an annual allowance, so nothing runs out.'
                : sprintf('This is your %d allowance, counted against the calendar year the days fall in.', count($metrics)),
            'metrics' => $metrics,
            'predicate' => LeaveService::balanceRule(),
            'source' => 'GET suite/people/leave/balances (LeaveService::balances)',
            'blocked' => null,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function leaveDays(SuiteContext $context): ?array
    {
        $types = $context->member() === null ? [] : (array) (app(LeaveService::class)->balances($context, null)['types'] ?? []);
        $capped = count(array_filter($types, static fn (array $type): bool => $type['allowance'] !== null));

        return [
            'title' => 'How leave days are counted',
            'summary' => sprintf('%d leave type(s) exist; %d carry an annual allowance.', count($types), $capped),
            'metrics' => [
                ['label' => 'Leave types', 'value' => (string) count($types)],
                ['label' => 'With an allowance', 'value' => (string) $capped],
            ],
            'predicate' => LeaveService::countingRule(),
            'source' => 'LeaveService::balances + LeaveService::days',
            'blocked' => null,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function deskQueue(SuiteContext $context): ?array
    {
        $overview = (array) ($this->endpoint($context, SuiteApps::DESK, DeskDashboardController::class, 'show')['overview'] ?? []);

        if ($overview === []) {
            return $this->refused($context, SuiteApps::DESK, 'tickets');
        }

        $sla = (array) ($overview['sla'] ?? []);

        return [
            'title' => 'The support queue right now',
            'summary' => sprintf(
                '%d ticket(s) open, %d past their promise, %d with nobody on them.',
                (int) ($overview['open'] ?? 0),
                (int) ($overview['overdue'] ?? 0),
                (int) ($overview['unassigned'] ?? 0),
            ),
            'metrics' => [
                ['label' => 'Open', 'value' => (string) (int) ($overview['open'] ?? 0)],
                ['label' => 'Overdue', 'value' => (string) (int) ($overview['overdue'] ?? 0)],
                ['label' => 'Unassigned', 'value' => (string) (int) ($overview['unassigned'] ?? 0)],
                ['label' => 'Breaching now', 'value' => (string) (int) ($sla['breached_open'] ?? 0)],
            ],
            'predicate' => 'Open means a ticket whose status is still one of the desk’s working statuses; overdue adds a due date in the past, and breach is measured against the SLA policy on the ticket.',
            'source' => 'GET suite/desk (DeskDashboardController::show → ReportsService::overview)',
            'blocked' => null,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function pipeline(SuiteContext $context): ?array
    {
        $summary = (array) ($this->endpoint($context, SuiteApps::CRM, CrmDashboardController::class, 'show')['summary'] ?? []);

        if ($summary === []) {
            return $this->refused($context, SuiteApps::CRM, 'deals');
        }

        $deals = (array) ($summary['deals'] ?? []);
        $currency = (string) ($summary['currency'] ?? Money::priceCode());

        return [
            'title' => 'What the pipeline is worth',
            'summary' => sprintf(
                '%d open deal(s) worth %s; weighted by probability, %s.',
                (int) ($deals['open'] ?? 0),
                Money::format((int) ($deals['open_amount'] ?? 0), $currency),
                Money::format((int) ($deals['weighted_amount'] ?? 0), $currency),
            ),
            'metrics' => [
                ['label' => 'Open deals', 'value' => (string) (int) ($deals['open'] ?? 0)],
                ['label' => 'Open value', 'value' => Money::format((int) ($deals['open_amount'] ?? 0), $currency)],
                ['label' => 'Weighted', 'value' => Money::format((int) ($deals['weighted_amount'] ?? 0), $currency)],
                ['label' => 'Won', 'value' => Money::format((int) ($deals['won_amount'] ?? 0), $currency)],
            ],
            'predicate' => 'Weighted is each open deal’s amount times its probability, truncated to whole currency units — the same figure the forecast screen plots.',
            'source' => 'GET suite/crm (CrmDashboardController::show → ReportsService::summary)',
            'blocked' => null,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function receivables(SuiteContext $context): ?array
    {
        return $this->books($context, 'receivables', static fn (array $board, string $currency): array => [
            'title' => 'Money owed to the business',
            'summary' => sprintf(
                '%d unpaid invoice(s); %s of it past its due date, %s in total still open.',
                (int) $board['receivable_unpaid'],
                Money::format((int) $board['receivable_late'], $currency),
                Money::format((int) $board['receivable'], $currency),
            ),
            'metrics' => [
                ['label' => 'Unpaid invoices', 'value' => (string) (int) $board['receivable_unpaid']],
                ['label' => 'Past due', 'value' => Money::format((int) $board['receivable_late'], $currency)],
                ['label' => 'Receivable balance', 'value' => Money::format((int) $board['receivable'], $currency)],
                ['label' => 'Bills we owe', 'value' => Money::format((int) $board['payable'], $currency)],
            ],
            'predicate' => 'Unpaid counts documents still open with a balance left; past due adds a due date before today. Overdue on the headline card is both sides together, receivables and payables.',
        ]);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function moneyHeld(SuiteContext $context): ?array
    {
        return $this->books($context, 'money_held', static fn (array $board, string $currency): array => [
            'title' => 'Money the business holds',
            'summary' => sprintf('%s sits in the cash, wallet and bank accounts as of %s.', Money::format((int) $board['money_held'], $currency), (string) $board['as_of']),
            'metrics' => [
                ['label' => 'Held now', 'value' => Money::format((int) $board['money_held'], $currency)],
                ['label' => 'This month in', 'value' => Money::format((int) $board['month_income'], $currency)],
                ['label' => 'This month out', 'value' => Money::format((int) $board['month_expenses'], $currency)],
                ['label' => 'Net this month', 'value' => Money::format((int) $board['month_net'], $currency)],
            ],
            'predicate' => 'Held is the signed balance of every money-type account in the chart — cash, banks and the ATT wallet — summed up to today. The twelve-month line starts from the balance the month before the window had.',
        ]);
    }

    /**
     * Both money answers read the same dashboard payload.
     *
     * @param  callable(array<string, mixed>, string): array<string, mixed>  $build
     * @return array<string, mixed>|null
     */
    private function books(SuiteContext $context, string $intent, callable $build): ?array
    {
        $payload = $this->endpoint($context, SuiteApps::BOOKS, BookController::class, 'show');
        $board = (array) ($payload['dashboard'] ?? []);

        if ($board === []) {
            return $this->refused($context, SuiteApps::BOOKS, 'overview');
        }

        return array_merge($build($board, (string) $board['wallet_currency']), [
            'source' => 'GET suite/books (BookController::show → ReportsService::dashboard)',
            'blocked' => null,
        ]);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function documentTotals(SuiteContext $context): ?array
    {
        $currency = $context->workspace()->currencyCode();

        return [
            'title' => 'How a document total is worked out',
            'summary' => sprintf('Money is shown in %s. The wallet itself trades in %s.', Money::label($currency), Money::label(Money::walletCode())),
            'metrics' => [
                ['label' => 'Books currency', 'value' => Money::format(123456, $currency)],
                ['label' => 'Wallet currency', 'value' => Money::format(123456, Money::walletCode())],
            ],
            'predicate' => DocumentService::totalsRule(),
            'source' => 'DocumentService::totals + Money::format',
            'blocked' => null,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function myAccess(SuiteContext $context): ?array
    {
        $member = $context->member();

        if ($member === null) {
            return null;
        }

        $metrics = [
            ['label' => 'Workspace role', 'value' => ucfirst($member->role)],
        ];
        $held = 0;
        $asked = 0;

        foreach (SuiteApps::slugs() as $app) {
            $metrics[] = ['label' => SuiteApps::name($app), 'value' => sprintf(
                '%s · %s',
                $member->roleFor($app),
                SuiteAccess::allows($member, $app, SuiteAccess::ACTION_READ) && $this->availability->isOpen($context->workspace(), $app) ? 'open' : 'closed',
            )];

            foreach (PermissionCatalog::keysFor($app) as $key) {
                $asked++;

                if (app(PermissionResolver::class)->permits($member, $app, $key)) {
                    $held++;
                }
            }
        }

        return [
            'title' => 'What this seat may do',
            'summary' => sprintf('You are %s of this workspace, and you hold %d of %d named permissions across the apps.', $member->isOwner() ? 'the owner' : 'a '.$member->role, $held, $asked),
            'metrics' => $metrics,
            'predicate' => 'A role decides the floor (viewer reads, agent and manager act, admin configures, owner is never refused); a workspace grant or a per-seat allow/deny can narrow or widen a named permission, and a deny always wins.',
            'source' => 'SuiteMember::roleFor + PermissionResolver::permits',
            'blocked' => null,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function planApps(SuiteContext $context): ?array
    {
        $workspace = $context->workspace();
        $states = $this->availability->forWorkspace($workspace);
        $plan = app(WorkspaceService::class)->planName($workspace);
        $open = [];

        foreach ($states as $app => $state) {
            if ($state['open']) {
                $open[] = SuiteApps::name($app);
            }
        }

        return [
            'title' => 'What this workspace is running',
            'summary' => sprintf(
                '%s%s · %d seat(s) · %d of %d apps open.',
                $workspace->name,
                $plan === null ? ' has no paid plan yet' : ' is on '.$plan,
                SuiteMember::query()->where('workspace_id', $workspace->id)->where('status', SuiteMember::STATUS_ACTIVE)->count(),
                count($open),
                count(SuiteApps::slugs()),
            ),
            'metrics' => [
                ['label' => 'Apps open', 'value' => $open === [] ? 'None' : implode(', ', $open)],
                ['label' => 'Apps shut', 'value' => implode(', ', array_map(
                    static fn (string $app): string => SuiteApps::name($app),
                    array_keys(array_filter($states, static fn (array $state): bool => ! $state['open'])),
                )) ?: 'None'],
            ],
            'predicate' => 'An app is open when it is installed for the workspace and a plan that is paying lists it; the launcher shows the same state on every tile.',
            'source' => 'GET suite (SuiteAvailability::forWorkspace)',
            'blocked' => null,
        ];
    }

    /**
     * Ask the endpoint a screen would call, or explain why this seat may not.
     *
     * @param  class-string  $controller
     * @return array<string, mixed>|null
     */
    private function endpoint(SuiteContext $context, string $app, string $controller, string $method): ?array
    {
        $member = $context->member();

        if ($member === null || ! $this->availability->isOpen($context->workspace(), $app) || ! SuiteAccess::allows($member, $app, SuiteAccess::ACTION_READ)) {
            return null;
        }

        try {
            $reply = app()->call([app($controller), $method], ['context' => $context]);
        } catch (Throwable) {
            // A payload this seat cannot have is not the Guide's problem to describe:
            // the caller answers with the lock sentence for the screen instead.
            return null;
        }

        return $reply instanceof JsonResponse ? (array) $reply->getData(true) : (array) $reply;
    }

    /**
     * The answer for a figure this seat is not shown, in the words the screen uses.
     *
     * @param  array<string, mixed>|null  $destination
     * @return array<string, mixed>
     */
    private function refused(SuiteContext $context, string $app, string $page, ?array $destination = null): array
    {
        $door = $destination ?? ['app' => $app, 'page' => $page];
        $gate = $this->links->resolve($context, $door);

        // The reason itself is not repeated here: `withLinks()` renders that door,
        // and the platform's own sentence travels with it.
        return [
            'title' => sprintf('%s › %s', SuiteApps::name($app), SuitePages::name($app, $page)),
            'summary' => $gate['notice'] === null
                ? sprintf('Your seat can open %s, and that screen answered with nothing this workspace shows yet. The Guide reads figures live and will not fill the gap from memory.', $gate['label'])
                : sprintf('The Guide reads this figure live from %s, so it will not guess at it.', SuitePages::name($app, $page)),
            'metrics' => [],
            'predicate' => null,
            'source' => sprintf('%s › %s', SuiteApps::name($app), SuitePages::name($app, $page)),
            'blocked' => $gate['notice'] === null ? null : $gate['state'],
        ];
    }
}
