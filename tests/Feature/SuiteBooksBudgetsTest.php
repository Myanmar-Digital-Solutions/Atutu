<?php

namespace Tests\Feature;

use App\Modules\Accounting\Models\Journal;
use App\Modules\Accounting\Services\ChartOfAccounts;
use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The other half of reading a book of accounts: what the merchant meant to spend
 * or earn, kept beside what the ledger says actually happened.
 *
 * A budget is a number about a number. It must never post, never move a balance
 * and never make a document owed differently, so every test here reads the plan
 * and the untouched ledger in the same breath.
 */
class SuiteBooksBudgetsTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_plan_is_written_without_the_ledger_moving_at_all(): void
    {
        [$workspace, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        $rent = $this->chart()[ChartOfAccounts::RENT];

        $budget = $this->postJson($this->books('budgets'), [
            'account_id' => $rent,
            'period_start' => $this->year(),
            'amount' => 120000,
            'notes' => 'The shop rent I told my wife about.',
        ])->assertCreated()->json('data.budget');

        $this->assertSame($rent, $budget['account_id']);
        $this->assertSame('5400', $budget['code']);
        $this->assertSame(120000, $budget['amount']);
        $this->assertFalse((bool) $budget['is_split'], 'Nothing was split by month, so the year is only an average.');
        $this->assertSame($this->year().'-01-01', $budget['period_start']);
        $this->assertSame($this->year().'-12-31', $budget['period_end']);
        $this->assertSame('The shop rent I told my wife about.', $budget['notes']);

        // A plan is a promise, not a posting.
        $this->assertSame(0, Journal::query()->where('workspace_id', $workspace->id)->count());
        $this->assertSame(0, $this->accountBalance(ChartOfAccounts::RENT));
        $this->assertTrue($this->getJson($this->books('reports/trial-balance'))->assertOk()->json('data.balanced'));
    }

    public function test_an_account_gets_one_plan_for_the_same_months(): void
    {
        [, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        $rent = $this->chart()[ChartOfAccounts::RENT];
        $this->budget($rent, ['period_start' => $this->year(), 'amount' => 120000]);

        // The same months a second time would make the variance a matter of which
        // plan the report happened to read first.
        $this->assertFieldError(
            $this->postJson($this->books('budgets'), ['account_id' => $rent, 'period_start' => $this->year(), 'amount' => 90000]),
            'account_id',
        );

        // A different stretch of time is a different promise, and is allowed.
        $this->budget($rent, ['period_start' => (string) (Carbon::today()->year + 1), 'amount' => 130000]);
    }

    public function test_a_year_written_as_one_number_is_spread_over_its_twelve_months(): void
    {
        [, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        $rent = $this->chart()[ChartOfAccounts::RENT];
        $this->budget($rent, ['period_start' => $this->year(), 'amount' => 120000]);

        $report = $this->getJson($this->books('reports/budget-vs-actual?from='.$this->year().'-01-01&to='.$this->year().'-12-31'))
            ->assertOk()
            ->json('data');

        $this->assertCount(12, $report['months']);
        $this->assertSame(120000, $report['budget']);
        $this->assertSame(0, $report['actual']);
        $this->assertSame(-120000, $report['variance'], 'A plan nothing happened against is a year of unspent promise.');

        $row = $report['rows'][0];
        $this->assertSame('5400', $row['code']);
        $this->assertSame(120000, $row['budget']);
        $this->assertSame(10000, $row['monthly'][0]['budget'], 'An even spread is twelve equal months.');
        $this->assertSame(0, $row['used_percent']);

        // Reading one day in the middle of a month reads that month whole: plans
        // are written monthly, and the alternative is a report where the calendar
        // decides whether the shop is over budget.
        $today = Carbon::today()->toDateString();

        $month = $this->getJson($this->books('reports/budget-vs-actual?from='.$today.'&to='.$today))->assertOk()->json('data');

        $this->assertSame(10000, $month['rows'][0]['budget']);
        $this->assertCount(1, $month['months']);
    }

    public function test_written_out_months_are_the_plan_and_a_month_left_out_is_zero(): void
    {
        [, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        $year = Carbon::today()->year;
        $rent = $this->chart()[ChartOfAccounts::RENT];

        $budget = $this->postJson($this->books('budgets'), [
            'account_id' => $rent,
            'period_start' => (string) $year,
            'amount' => 999999,
            'lines' => [
                ['month' => $year.'-01', 'amount' => 30000],
                ['month' => $year.'-02-01', 'amount' => 20000],
            ],
        ])->assertCreated()->json('data.budget');

        $this->assertTrue((bool) $budget['is_split']);
        $this->assertSame(50000, $budget['amount'], 'The months are the plan, so their total wins over the typed period figure.');
        $this->assertSame([$year.'-01-01', $year.'-02-01'], array_column($budget['lines'], 'month'));

        $row = $this->getJson($this->books('reports/budget-vs-actual?from='.$year.'-01-01&to='.$year.'-12-31'))
            ->assertOk()
            ->json('data.rows.0');

        $this->assertSame(50000, $row['budget']);
        $this->assertSame(30000, $row['monthly'][0]['budget']);
        $this->assertSame(0, $row['monthly'][2]['budget'], 'A month nobody wrote a figure for is a month the shop planned nothing.');
    }

    public function test_a_month_outside_the_plan_is_refused_rather_than_silently_dropped(): void
    {
        [, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        $rent = $this->chart()[ChartOfAccounts::RENT];

        $this->assertFieldError(
            $this->postJson($this->books('budgets'), [
                'account_id' => $rent,
                'period_start' => $this->year(),
                'period_end' => Carbon::today()->format('Y-m'),
                'lines' => [['month' => (string) (Carbon::today()->year + 1), 'amount' => 5000]],
            ]),
            'lines.0.month',
        );

        $this->assertFieldError(
            $this->postJson($this->books('budgets'), ['account_id' => $rent, 'period_start' => 'not a year']),
            'period_start',
        );

        // A plan that ends before it starts is a typo, not a zero-length year.
        $this->assertFieldError(
            $this->postJson($this->books('budgets'), [
                'account_id' => $rent,
                'period_start' => $this->year().'-06',
                'period_end' => $this->year().'-03',
                'amount' => 5000,
            ]),
            'period_end',
        );
    }

    public function test_the_variance_is_the_ledger_answering_the_plan(): void
    {
        [, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        $chart = $this->chart();
        $today = Carbon::today();
        $window = 'from='.$today->toDateString().'&to='.$today->toDateString();

        $this->budget($chart[ChartOfAccounts::RENT], [
            'period_start' => $today->format('Y-m'),
            'period_end' => $today->format('Y-m'),
            'amount' => 12000,
        ]);

        // The bill arrives: 19,400 of electricity against a 12,000 plan.
        $this->postJson($this->books('documents'), [
            'kind' => 'expense',
            'paid_account_id' => $chart[ChartOfAccounts::CASH],
            'issue' => true,
            'items' => [['description' => 'Shop electricity', 'quantity' => 1, 'unit_price' => 19400, 'expense_account_id' => $chart[ChartOfAccounts::RENT]]],
        ])->assertCreated();

        $report = $this->getJson($this->books('reports/budget-vs-actual?'.$window))->assertOk()->json('data');
        $row = $report['rows'][0];

        $this->assertSame(12000, $row['budget']);
        $this->assertSame(19400, $row['actual']);
        $this->assertSame(7400, $row['variance']);
        $this->assertSame(162, $row['used_percent']);
        $this->assertTrue((bool) $row['is_over']);
        $this->assertSame(7400, $report['variance']);

        // The plan never touched the book: the bill is what moved, once.
        $this->assertSame(19400, $this->accountBalance(ChartOfAccounts::RENT));
        $this->assertSame(1, Journal::query()->count());
        $this->assertTrue($this->getJson($this->books('reports/trial-balance'))->assertOk()->json('data.balanced'));
    }

    public function test_an_income_plan_is_over_when_less_than_promised_came_in(): void
    {
        [, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        $today = Carbon::today();
        $sales = $this->chart()[ChartOfAccounts::REVENUE];

        $this->budget($sales, [
            'period_start' => $today->format('Y-m'),
            'period_end' => $today->format('Y-m'),
            'amount' => 100000,
        ]);

        $party = (int) $this->postJson($this->books('parties'), ['kind' => 'customer', 'name' => 'Shwe Ling'])
            ->assertCreated()
            ->json('data.party.id');

        $this->postJson($this->books('documents'), [
            'kind' => 'invoice',
            'party_id' => $party,
            'issue' => true,
            'items' => [['description' => 'Teak table', 'quantity' => 1, 'unit_price' => 60000]],
        ])->assertCreated();

        $row = $this->getJson($this->books('reports/budget-vs-actual?from='.$today->toDateString().'&to='.$today->toDateString()))
            ->assertOk()
            ->json('data.rows.0');

        // The direction flips: spending past a plan is over, and earning under one
        // is over too, because both mean the month did not do what it was told to.
        $this->assertSame(60000, $row['actual']);
        $this->assertSame(-40000, $row['variance']);
        $this->assertSame(60, $row['used_percent']);
        $this->assertTrue((bool) $row['is_over']);
    }

    public function test_editing_a_plan_leaves_every_figure_that_was_booked_alone(): void
    {
        [, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        $chart = $this->chart();
        $today = Carbon::today();
        $window = 'from='.$today->toDateString().'&to='.$today->toDateString();

        $id = $this->budget($chart[ChartOfAccounts::RENT], [
            'period_start' => $today->format('Y-m'),
            'period_end' => $today->format('Y-m'),
            'amount' => 12000,
        ]);

        $bill = $this->postJson($this->books('documents'), [
            'kind' => 'expense',
            'paid_account_id' => $chart[ChartOfAccounts::CASH],
            'issue' => true,
            'items' => [['description' => 'Shop electricity', 'quantity' => 1, 'unit_price' => 19400, 'expense_account_id' => $chart[ChartOfAccounts::RENT]]],
        ])->assertCreated()->json('data.document');

        $before = $this->getJson($this->books('reports/budget-vs-actual?'.$window))->assertOk()->json('data');

        // Only the note: the months and the amount stay, because a patch that
        // leaves something out means the same plan, not a reset one.
        $this->patchJson($this->books('budgets/'.$id), ['notes' => 'Chased up after the rainy season.'])->assertOk();

        $after = $this->getJson($this->books('reports/budget-vs-actual?'.$window))->assertOk()->json('data');

        $this->assertSame($before['budget'], $after['budget']);
        $this->assertSame($before['actual'], $after['actual']);
        $this->assertSame('Chased up after the rainy season.', $after['rows'][0]['notes']);

        // The plan itself moves when it is told to.
        $this->patchJson($this->books('budgets/'.$id), ['amount' => 25000])->assertOk();

        $row = $this->getJson($this->books('reports/budget-vs-actual?'.$window))->assertOk()->json('data.rows.0');
        $this->assertSame(25000, $row['budget']);
        $this->assertSame(19400, $row['actual']);
        $this->assertFalse((bool) $row['is_over'], 'The same bill is under a bigger plan.');

        // And the bill behind it is exactly the bill it was.
        $read = $this->getJson($this->books('documents/'.$bill['id']))->assertOk()->json('data.document');
        $this->assertSame(19400, $read['grand_total']);
        $this->assertSame(0, $read['balance']);
    }

    public function test_a_viewer_may_read_the_plans_but_not_write_one(): void
    {
        [$workspace, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        $rent = $this->chart()[ChartOfAccounts::RENT];
        $id = $this->budget($rent, ['period_start' => $this->year(), 'amount' => 120000]);

        $viewer = $this->seat($workspace, SuiteMember::ROLE_VIEWER);

        Sanctum::actingAs($viewer->user);

        $this->assertCount(1, $this->getJson($this->books('budgets?from='.$this->year().'-01-01&to='.$this->year().'-12-31'))->assertOk()->json('data'));
        $this->postJson($this->books('budgets'), ['account_id' => $rent, 'period_start' => $this->year(), 'amount' => 1])->assertForbidden();

        Sanctum::actingAs($owner);

        // Deleting a plan is the manager's call, and after it nothing in the book
        // has changed, because a plan was never in the book.
        $this->deleteJson($this->books('budgets/'.$id))->assertOk();
        $this->assertEmpty($this->getJson($this->books('budgets'))->assertOk()->json('data'));
        $this->assertTrue($this->getJson($this->books('reports/trial-balance'))->assertOk()->json('data.balanced'));
    }

    public function test_a_plan_is_measured_over_its_own_months_when_no_window_is_given(): void
    {
        [, $owner] = $this->workspace();

        Sanctum::actingAs($owner);

        $chart = $this->chart();
        $today = Carbon::today();

        $this->budget($chart[ChartOfAccounts::RENT], ['period_start' => $this->year(), 'amount' => 120000]);

        $row = $this->getJson($this->books('reports/budget-vs-actual'))->assertOk()->json('data.rows.0');

        // The year was planned, but only the months that have gone can be
        // measured against it: November is eleven twelfths of the plan.
        $this->assertSame(120000, $row['plan'], 'The plan is the whole year, whatever has happened in it.');
        $this->assertSame((int) $today->month * 10000, $row['budget']);
        $this->assertSame(0, $row['actual']);
        $this->assertSame(0, $row['used_percent']);

        // A plan for a month that has not started yet has nothing to be measured
        // against, which is a true thing to say about it.
        $this->budget($chart[ChartOfAccounts::UTILITIES], [
            'period_start' => $today->copy()->addMonth()->format('Y-m'),
            'period_end' => $today->copy()->addMonth()->format('Y-m'),
            'amount' => 5000,
        ]);

        $rows = $this->getJson($this->books('reports/budget-vs-actual'))->assertOk()->json('data.rows');
        $ahead = collect($rows)->firstWhere('code', ChartOfAccounts::UTILITIES);

        $this->assertSame(0, $ahead['budget']);
        $this->assertNull($ahead['used_percent']);
    }

    /**
     * The desk half of the slice, checked as wiring rather than as pixels: the
     * screen the Books desk opens has to be both named by a control and built by
     * the shell, and every address it calls has to be an endpoint the api
     * answers.
     */
    public function test_the_desk_offers_the_budget_screen_and_it_reaches_the_api(): void
    {
        $client = (string) file_get_contents(public_path('web/app.js'));

        preg_match('/const MINI_SKELETON_VIEWS = new Set\(\[(.*?)\]\);/s', $client, $skeletons);
        $this->assertNotEmpty($skeletons[1] ?? '', 'The shell no longer keeps the views that load with a skeleton.');

        preg_match_all("/case '(suite-[a-z-]+)':/", $client, $built);
        preg_match_all("/name: '(suite-[a-z-]+)'/", $client, $offered);

        foreach (array_unique($offered[1]) as $name) {
            $this->assertContains($name, $built[1], "The desk opens {$name}, but nothing builds it.");
        }

        $this->assertMatchesRegularExpression("/'suite-budget-form'/", $skeletons[1], 'The budget form loads with no skeleton.');

        $answering = collect(Route::getRoutes()->getRoutes())
            ->flatMap(static function ($route): array {
                $uri = ltrim($route->uri(), '/');

                return collect($route->methods())
                    ->reject(static fn (string $method): bool => $method === 'HEAD')
                    ->map(static fn (string $method): string => "{$method} {$uri}")
                    ->all();
            })->all();

        foreach ([
            'GET api/v1/suite/accounting/budgets',
            'POST api/v1/suite/accounting/budgets',
            'GET api/v1/suite/accounting/budgets/{budget}',
            'PATCH api/v1/suite/accounting/budgets/{budget}',
            'DELETE api/v1/suite/accounting/budgets/{budget}',
            'GET api/v1/suite/accounting/reports/budget-vs-actual',
        ] as $endpoint) {
            $this->assertContains($endpoint, $answering, "The desk calls {$endpoint}, but the api does not answer it.");
        }

        foreach ([
            "value: 'budgets'",
            "'Plan an account'",
            "'suite-budget-form'",
            "'/suite/accounting/reports/budget-vs-actual'",
            "{ value: 'budget-vs-actual', label: 'Budget vs actual', controls: 'range' }",
            "/suite/accounting/budgets/\${row.budget_id}`, { method: 'DELETE' }",
        ] as $needle) {
            $this->assertStringContainsString($needle, $client, "The Books desk no longer contains: {$needle}");
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function budget(int $account, array $attributes): int
    {
        return (int) $this->postJson($this->books('budgets'), array_merge(['account_id' => $account], $attributes))
            ->assertCreated()
            ->json('data.budget.id');
    }

    /**
     * @return array<string, int>
     */
    private function chart(): array
    {
        return collect($this->getJson($this->books('accounts'))->assertOk()->json('data'))
            ->mapWithKeys(static fn (array $row): array => [$row['code'] => (int) $row['id']])
            ->all();
    }

    private function accountBalance(string $code): int
    {
        return (int) collect($this->getJson($this->books('accounts'))->assertOk()->json('data'))
            ->firstWhere('code', $code)['balance'];
    }

    private function assertFieldError($response, string $field): void
    {
        $response->assertUnprocessable();

        $details = (array) $response->json('error.details');
        $fields = isset($details['fields']) && is_array($details['fields']) ? $details['fields'] : $details;

        $this->assertArrayHasKey($field, $fields);
    }

    private function year(): string
    {
        return (string) Carbon::today()->year;
    }

    private function books(string $path = ''): string
    {
        return '/api/v1/suite/accounting'.($path === '' ? '' : '/'.$path);
    }

    private function seat(SuiteWorkspace $workspace, string $role): SuiteMember
    {
        $user = User::factory()->create([
            'phone' => '0979'.random_int(1000000, 9999999),
            'username' => 'seat-'.uniqid(),
        ]);

        return SuiteMember::query()->create([
            'workspace_id' => $workspace->id,
            'user_id' => $user->id,
            'role' => $role,
            'status' => SuiteMember::STATUS_ACTIVE,
        ]);
    }

    /**
     * @return array{0: SuiteWorkspace, 1: User}
     */
    private function workspace(): array
    {
        $owner = User::factory()->create([
            'phone' => '0979000'.random_int(10000, 99999),
            'username' => 'budgets-'.uniqid(),
        ]);

        $workspace = SuiteWorkspace::query()->create([
            'name' => 'First Co',
            'slug' => 'first-co-'.uniqid(),
            'category' => 'retail',
            'owner_id' => $owner->id,
            'currency' => 'ATT',
        ]);

        SuiteMember::query()->create([
            'workspace_id' => $workspace->id,
            'user_id' => $owner->id,
            'role' => SuiteMember::ROLE_OWNER,
            'status' => SuiteMember::STATUS_ACTIVE,
        ]);

        return [$workspace->fresh(), $owner];
    }
}
