<?php

namespace App\Modules\Suite\Http\Controllers;

use App\Modules\Applications\Services\ApplicationRegistry;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Subscriptions\Models\SuitePlan;
use App\Modules\Subscriptions\Models\SuiteSubscription;
use App\Modules\Subscriptions\Services\SuiteSubscriptionService;
use App\Modules\Suite\Http\Middleware\EnsureSuiteWebWorkspace;
use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Screens\SuiteScreen;
use App\Modules\Suite\Services\WorkspaceService;
use App\Modules\Suite\Support\SuiteAccess;
use App\Modules\Suite\Support\SuiteApps;
use App\Modules\Suite\Support\SuiteContext;
use App\Modules\Suite\Support\SuitePages;
use App\Modules\Suite\Support\SuiteSettings;
use App\Modules\Wallet\Models\Wallet;
use App\Modules\Wallet\Support\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * The Business Suite as a person uses it in a browser: the launcher the suite
 * opens on, the seats and switches that run a workspace, and the door into each
 * app.
 *
 * Nothing here decides policy. The tenant, the entitlement and the role floor
 * come from the same services the API runs, so the screens cannot show a thing
 * a token-holding client would be refused.
 */
class SuiteWebController extends Controller
{
    public function __construct(
        private readonly WorkspaceService $workspaces,
        private readonly ApplicationRegistry $registry,
        private readonly SuiteSubscriptionService $billing,
        private readonly AuditLogger $audits,
    ) {}

    /**
     * The dashboard the suite opens on: the workspace's own numbers first, then the
     * apps this person starred, then the shelves — the last so the page still answers
     * "what is here at all" once the tiles and the strip are read.
     */
    public function home(Request $request): View
    {
        $summary = $this->workspaces->summary(
            $request->user(),
            session()->get(EnsureSuiteWebWorkspace::SESSION_KEY),
        );

        $groups = $this->shelves($summary);

        // Read off the same merged rows the shelves use: a tile needs the
        // catalogue's blurb and the workspace's open state together, or the
        // front row renders a shape the rest of the launcher does not.
        $recent = array_merge(...array_map(
            fn (array $shelf): array => array_filter(
                $shelf['apps'],
                fn (array $tile): bool => $tile['built'] && $tile['open'] && $tile['favorite'],
            ),
            $groups,
        ));

        return view('suite.launcher', [
            'summary' => $summary,
            'groups' => $groups,
            'recent' => array_values($recent),
            'kpis' => $this->dashboardTiles($summary),
        ]);
    }

    /**
     * Every app the suite promises in one list, built or not, with this workspace's
     * state on each row. The launcher shows what a person works in; this answers the
     * question a launcher cannot — what else is there, and what is it for.
     */
    public function apps(Request $request): View
    {
        $summary = $this->workspaces->summary(
            $request->user(),
            session()->get(EnsureSuiteWebWorkspace::SESSION_KEY),
        );

        $query = trim((string) $request->query('q'));
        $shelf = trim((string) $request->query('shelf'));

        $rows = [];
        $shelves = [];

        foreach ($this->shelves($summary) as $group) {
            $shelves[] = [
                'key' => $group['key'],
                'name' => $group['name'],
                'total' => $group['total'],
                'open' => $group['open'],
            ];

            if ($shelf !== '' && strcasecmp($shelf, $group['key']) !== 0) {
                continue;
            }

            foreach ($group['apps'] as $tile) {
                if ($query !== '' && stripos($tile['name'].' '.$tile['blurb'], $query) === false) {
                    continue;
                }

                $rows[] = $tile + ['shelf' => $group['name']];
            }
        }

        return view('suite.apps', [
            'rows' => $rows,
            'query' => $query,
            'shelf' => $shelf,
            'shelves' => $shelves,
            'summary' => $summary,
            'total' => count(SuiteApps::CATALOG),
            // The rail sends an app that is not open yet here, so the row it came for
            // is the one the page has to show rather than the first on the list.
            'focus' => (string) $request->query('app'),
        ]);
    }

    /**
     * The four numbers a workspace is judged on, each with the denominator that
     * makes it mean something: seats against the plan's allowance, open apps
     * against the six that run, days against the renewal.
     *
     * @param  array<string, mixed>  $summary
     * @return list<array<string, mixed>>
     */
    private function dashboardTiles(array $summary): array
    {
        $seats = $summary['seats'] ?? ['used' => 0, 'allowed' => 0, 'remaining' => 0, 'plan' => null];
        $apps = collect($summary['apps']);
        $holders = collect($summary['members'] ?? []);
        $billing = $summary['billing'] ?? [];
        $open = $apps->where('open', true)->count();

        return [
            [
                'key' => 'seats',
                'label' => 'Seats used',
                'icon' => 'users',
                'value' => number_format($seats['used']).'/'.number_format($seats['allowed']),
                'hint' => $seats['remaining'] > 0
                    ? $seats['remaining'].' still free to give · '.($seats['plan'] ?? 'free allowance')
                    : 'No seat left on '.($seats['plan'] ?? 'this allowance'),
                'percent' => $seats['allowed'] > 0 ? min(100, (int) round($seats['used'] / $seats['allowed'] * 100)) : null,
                'route' => route('suite.members'),
            ],
            [
                'key' => 'apps',
                'label' => 'Apps open',
                'icon' => 'grid',
                'value' => $open.'/'.count(SuiteApps::slugs()),
                'hint' => count(SuiteApps::CATALOG).' promised · '.($open === 0 ? 'nothing runs yet' : $apps->where('open', false)->where('enabled', true)->count().' held by the plan'),
                'percent' => count(SuiteApps::slugs()) > 0 ? (int) round($open / count(SuiteApps::slugs()) * 100) : null,
                'route' => route('suite.apps'),
            ],
            [
                'key' => 'plan',
                'label' => 'Plan',
                'icon' => 'receipt',
                'value' => $billing['plan']['name'] ?? 'None',
                'hint' => match (true) {
                    ($billing['paywall'] ?? false) && ! ($billing['licensed'] ?? false) => 'The suite needs a paid plan',
                    ($billing['days_left'] ?? null) === null => 'Runs on the free allowance',
                    default => number_format($billing['days_left']).' days to renewal',
                },
                'percent' => null,
                'route' => route('suite.plans'),
            ],
            [
                'key' => 'people',
                'label' => 'People in it',
                'icon' => 'briefcase',
                'value' => number_format(count($summary['members'] ?? [])),
                'hint' => $holders->isEmpty()
                    ? 'No seat to read yet'
                    : $holders->where('role', SuiteMember::ROLE_OWNER)->count().' owner · '
                        .$holders->where('role', SuiteMember::ROLE_ADMIN)->count().' admin · '
                        .$holders->whereNotIn('role', [SuiteMember::ROLE_OWNER, SuiteMember::ROLE_ADMIN])->count().' to work',
                'percent' => null,
                'route' => route('suite.members'),
            ],
        ];
    }

    public function create(): View
    {
        return view('suite.create', [
            'categories' => SuiteWorkspace::CATEGORIES,
            'currencies' => SuiteWorkspace::CURRENCIES,
            'starters' => SuiteApps::APPS,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $this->workspaceRules($request);

        $workspace = $this->workspaces->create($request->user(), $validated);

        session()->put(EnsureSuiteWebWorkspace::SESSION_KEY, (int) $workspace->id);

        return redirect()->route('suite.home')
            ->with('suite_notice', $workspace->name.' is open. Invite your team from Members.');
    }

    public function organization(SuiteContext $context): View
    {
        $workspace = $context->workspace();
        $member = $context->member();

        $blurbs = SuiteApps::catalog();

        return view('suite.organization', [
            'workspace' => $workspace,
            'member' => $member,
            'seats' => $this->workspaces->seats($workspace),
            'categories' => SuiteWorkspace::CATEGORIES,
            'currencies' => SuiteWorkspace::CURRENCIES,
            'apps' => array_map(fn (array $row): array => [
                ...$row,
                'blurb' => $blurbs[$row['key']]['blurb'] ?? '',
            ], $this->workspaces->appPayload($workspace, $member)),
        ]);
    }

    public function updateOrganization(Request $request, SuiteContext $context): RedirectResponse
    {
        $member = $context->member();

        abort_unless($member->atLeast(SuiteMember::ROLE_ADMIN), 403, 'Only an admin or the owner can change the workspace details.');

        $this->workspaces->update($context->workspace(), $member, $this->workspaceRules($request));

        return back()->with('suite_notice', 'Workspace details saved.');
    }

    /**
     * The door into an app, and into one page of it. The launcher only links here for
     * a built app, and the read gate has already been cleared by the route middleware.
     *
     * A page is a route segment, not a permission: every one of them reads through the
     * endpoint the mobile client calls, so the seat that may not see a row on a phone
     * does not see it here either. When that endpoint refuses, the screen says which
     * switch would open it instead of showing an empty table.
     */
    public function app(Request $request, SuiteContext $context, string $app): View
    {
        $this->assertKnownApp($app);

        $screen = SuitePages::screen($app);

        if ($screen === null) {
            return $this->promise($app);
        }

        $page = SuitePages::resolve($app, $request->route('page'));

        abort_unless(SuitePages::has($app, $page), 404, 'There is no '.$page.' page in '.SuiteApps::name($app).'.');

        try {
            return app($screen)->handle($request, $context, $page);
        } catch (HttpExceptionInterface $refusal) {
            if ($refusal->getStatusCode() !== 403) {
                throw $refusal;
            }

            return view('suite.app.denied', [
                'app' => $app,
                'appName' => SuiteApps::name($app),
                'page' => $page,
                'pageTitle' => SuitePages::name($app, $page),
                'reason' => $refusal->getMessage(),
                'workspace' => $context->workspace(),
                'member' => $context->member(),
                'canManage' => SuiteAccess::allows($context->member(), $app, SuiteAccess::ACTION_MANAGE),
            ]);
        }
    }

    /**
     * One page of an app the suite promises but has not built. It is a real address so
     * a tile is never a dead end, and it holds no numbers of its own so it can never
     * read as a screen that works.
     */
    public function preview(Request $request, SuiteContext $context, string $promise): View|RedirectResponse
    {
        if (SuiteApps::has($promise)) {
            return redirect()->route('suite.app', ['app' => $promise]);
        }

        abort_unless(array_key_exists($promise, SuiteApps::CATALOG), 404, 'Atutu has not promised an app by that name.');

        return $this->promise($promise);
    }

    /**
     * @param  class-string<SuiteScreen>|null  $screen
     */
    private function promise(string $app): View
    {
        $row = SuiteApps::catalog()[$app];
        $pages = SuitePages::forApp($app) !== []
            ? array_column(SuitePages::forApp($app), 'name')
            : SuitePages::planned($app);

        // Named rather than counted: the page says which apps a person may open now,
        // and a number on a promise page would be the first thing to go stale.
        $ready = collect(SuitePages::ready())->map(fn (string $slug): string => SuiteApps::name($slug))->values()->all();

        return view('suite.app.planned', [
            'app' => $app,
            'appName' => $row['name'],
            'blurb' => $row['blurb'],
            'category' => SuiteApps::CATEGORIES[$row['category']]['name'],
            'icon' => $row['icon'],
            'color' => $row['color'],
            'module' => $row['module'],
            'prefix' => SuiteApps::has($app) ? SuiteApps::app($app)['prefix'] : null,
            'pages' => $pages,
            'ready' => $ready,
            'built' => $row['built'],
        ]);
    }

    public function members(SuiteContext $context): View
    {
        $workspace = $context->workspace();

        return view('suite.members', [
            'workspace' => $workspace,
            'member' => $context->member(),
            'members' => SuiteMember::query()
                ->where('workspace_id', $workspace->id)
                ->with(['user', 'inviter'])
                ->orderByRaw("case role when 'owner' then 0 when 'admin' then 1 when 'manager' then 2 when 'agent' then 3 else 4 end")
                ->orderBy('id')
                ->get(),
            'seats' => $this->workspaces->seats($workspace),
            'roles' => array_values(array_diff(SuiteMember::ROLES, [SuiteMember::ROLE_OWNER])),
        ]);
    }

    public function invite(Request $request, SuiteContext $context): RedirectResponse
    {
        $validated = $request->validate([
            'phone' => ['nullable', 'string', 'max:40'],
            'username' => ['nullable', 'string', 'max:80'],
            'role' => ['required', 'string', 'in:'.implode(',', array_diff(SuiteMember::ROLES, [SuiteMember::ROLE_OWNER]))],
            'job_title' => ['nullable', 'string', 'max:120'],
        ], [
            'role.required' => 'Choose what this person may do.',
        ]);

        if (trim((string) ($validated['phone'] ?? '')) === '' && trim((string) ($validated['username'] ?? '')) === '') {
            throw ValidationException::withMessages([
                'phone' => ['Give a phone number or an @username to invite.'],
            ]);
        }

        $this->workspaces->invite(
            $context->workspace(),
            $context->member(),
            $validated['phone'] ?? null,
            $validated['username'] ?? null,
            $validated['role'],
            $validated['job_title'] ?? null,
        );

        return back()->with('suite_notice', 'They now hold a seat here.');
    }

    public function updateMember(Request $request, SuiteContext $context, SuiteMember $member): RedirectResponse
    {
        abort_unless((int) $member->workspace_id === $context->id(), 404);

        $validated = $request->validate([
            'role' => ['required', 'string', 'in:'.implode(',', array_diff(SuiteMember::ROLES, [SuiteMember::ROLE_OWNER]))],
            'job_title' => ['nullable', 'string', 'max:120'],
        ]);

        $this->workspaces->updateRole(
            $context->workspace(),
            $context->member(),
            $member,
            $validated['role'],
            $validated['job_title'] ?? null,
        );

        return back()->with('suite_notice', 'Seat updated.');
    }

    public function updateMemberApps(Request $request, SuiteContext $context, SuiteMember $member): RedirectResponse
    {
        abort_unless((int) $member->workspace_id === $context->id(), 404);

        $validated = $request->validate([
            'app_roles' => ['present', 'array'],
            'app_roles.*' => ['nullable', 'string', 'in:'.implode(',', SuiteMember::ROLES)],
        ]);

        $this->workspaces->updateAppRoles(
            $context->workspace(),
            $context->member(),
            $member,
            $validated['app_roles'],
        );

        return back()->with('suite_notice', 'Per-app roles saved.');
    }

    public function removeMember(SuiteContext $context, SuiteMember $member): RedirectResponse
    {
        abort_unless((int) $member->workspace_id === $context->id(), 404);

        $this->workspaces->remove($context->workspace(), $context->member(), $member);

        return back()->with('suite_notice', 'Their seat is gone.');
    }

    /**
     * One app's switches, rendered from the schema the app itself publishes so a
     * screen never invents a key nothing reads.
     */
    public function settings(SuiteContext $context, string $app): View
    {
        $this->assertKnownApp($app);

        $context->require($app, SuiteAccess::ACTION_MANAGE);

        return view('suite.settings', [
            'app' => $app,
            'appName' => SuiteApps::name($app),
            'schema' => SuiteSettings::schemaFor($app),
            'values' => $context->settings($app, SuiteSettings::defaults($app)),
        ]);
    }

    public function updateSettings(Request $request, SuiteContext $context, string $app): RedirectResponse
    {
        $this->assertKnownApp($app);

        $context->require($app, SuiteAccess::ACTION_MANAGE);

        $bag = $request->input('settings', []);

        // A ladder typed as "22, 20, 18" is the same answer the app stores as a
        // list, and a form has no other natural way to ask for one.
        foreach (SuiteSettings::schemaFor($app) as $field) {
            $key = $field['key'];

            if (is_string($bag[$key] ?? null) && in_array($field['type'], [SuiteSettings::TYPE_INT_LIST], true)) {
                $bag[$key] = array_values(array_filter(
                    array_map('trim', explode(',', $bag[$key])),
                    static fn (string $part): bool => $part !== '',
                ));
            }
        }

        $request->merge(['settings' => $bag]);
        $request->validate(SuiteSettings::rules($app));

        $context->putSettings($app, SuiteSettings::clean($app, $bag));

        return back()->with('suite_notice', SuiteApps::name($app).' settings saved.');
    }

    /**
     * An app is switched on and off by a person who runs the workspace, never by
     * whoever happens to be looking at the launcher.
     */
    public function toggleApp(Request $request, SuiteContext $context, string $app): RedirectResponse
    {
        $this->assertKnownApp($app);

        $member = $context->member();

        abort_unless($member->atLeast(SuiteMember::ROLE_ADMIN), 403, 'Only an admin or the owner can open and close apps.');

        $validated = $request->validate(['open' => ['required', 'boolean']]);

        $workspace = $context->workspace();

        if ($validated['open']) {
            $this->registry->enable($workspace, $app, $member);
        } else {
            $this->registry->disable($workspace, $app, $member);
        }

        return back()->with('suite_notice', SuiteApps::name($app).(($validated['open']) ? ' is open.' : ' is closed.'));
    }

    public function toggleFavorite(Request $request, SuiteContext $context, string $app): RedirectResponse
    {
        $this->assertKnownApp($app);

        $validated = $request->validate(['favorite' => ['required', 'boolean']]);

        $workspace = $context->workspace();

        // Starring is personal ordering, not permission, so any seat may do it.
        if ($validated['favorite']) {
            $this->registry->favorite($workspace, (int) Auth::id(), $app);
        } else {
            $this->registry->unfavorite($workspace, (int) Auth::id(), $app);
        }

        return back();
    }

    /* ------------------------------------------------------------------
     * Paying for the suite. A plan is what opens an app, so the bill sits in the
     * launcher's own navigation and runs through the same service the API does:
     * the signed-in person's wallet pays, and only an admin or the owner may
     * spend the business's money on it.
     * ------------------------------------------------------------------ */

    public function plans(SuiteContext $context): View
    {
        $workspace = $context->workspace();

        return view('suite.plans', [
            'workspace' => $workspace,
            'member' => $context->member(),
            'billing' => $this->billing->status($workspace),
            'balance' => (int) (Wallet::query()->where('user_id', $context->member()->user_id)->value('balance') ?? 0),
            'seats' => $this->workspaces->seats($workspace),
        ]);
    }

    public function subscribe(Request $request, SuiteContext $context, SuitePlan $plan): RedirectResponse
    {
        $this->assertCanBill($context);

        try {
            $subscription = $this->billing->subscribe($request->user(), $context->workspace(), $plan);
        } catch (ValidationException $error) {
            return back()->withErrors($error->errors());
        }

        $this->audit($request, 'suite.plan_subscribed', $subscription);

        return redirect()->route('suite.plans')->with('suite_notice', $this->openLine($subscription));
    }

    public function renew(Request $request, SuiteContext $context): RedirectResponse
    {
        $this->assertCanBill($context);

        try {
            $subscription = $this->billing->renew($request->user(), $context->workspace());
        } catch (ValidationException $error) {
            return back()->withErrors($error->errors());
        }

        $this->audit($request, 'suite.plan_renewed', $subscription);

        return redirect()->route('suite.plans')->with('suite_notice', $this->openLine($subscription));
    }

    public function cancel(Request $request, SuiteContext $context): RedirectResponse
    {
        $this->assertCanBill($context);

        try {
            $subscription = $this->billing->cancel($request->user(), $context->workspace());
        } catch (ValidationException $error) {
            return back()->withErrors($error->errors());
        }

        $this->audit($request, 'suite.plan_cancelled', $subscription);

        return redirect()->route('suite.plans')
            ->with('suite_notice', 'The plan is cancelled, and the apps it sells are closed from now on.');
    }

    private function assertCanBill(SuiteContext $context): void
    {
        abort_unless(
            $context->member()->atLeast(SuiteMember::ROLE_ADMIN),
            403,
            'Only an admin or the owner can pay for the suite.',
        );
    }

    private function audit(Request $request, string $action, SuiteSubscription $subscription): void
    {
        $this->audits->log($action, $request->user(), $subscription, [
            'workspace_id' => (int) $subscription->workspace_id,
            'suite_plan_id' => $subscription->suite_plan_id === null ? null : (int) $subscription->suite_plan_id,
            'price_paid' => (int) $subscription->price_paid,
        ]);
    }

    private function openLine(SuiteSubscription $subscription): string
    {
        $ends = $subscription->current_period_end?->format('j M Y') ?? 'further notice';

        return ($subscription->plan?->name ?? 'The plan').' is open until '.$ends
            .((int) $subscription->price_paid > 0
                ? ' — '.Money::format((int) $subscription->price_paid, (string) $subscription->currency).' paid from your wallet.'
                : '.');
    }

    /**
     * The launcher's shelves with this workspace's open/locked state folded into
     * each tile: a planned app says what it will do, a built one says whether you
     * may use it and what a seat inside it can change.
     *
     * @param  array<string, mixed>  $summary
     * @return list<array<string, mixed>>
     */
    private function shelves(array $summary): array
    {
        $state = [];

        foreach ($summary['apps'] as $row) {
            $state[$row['key']] = $row;
        }

        return array_map(function (array $group) use ($state): array {
            $group['apps'] = array_map(function (array $tile) use ($state): array {
                $live = $state[$tile['key']] ?? null;

                return array_merge($tile, [
                    'open' => $live['open'] ?? false,
                    'enabled' => $live['enabled'] ?? false,
                    'locked_reason' => $live['locked_reason'] ?? null,
                    'role' => $live['role'] ?? null,
                    'can_write' => $live['can_write'] ?? false,
                    'can_manage' => $live['can_manage'] ?? false,
                    'favorite' => $live['favorite'] ?? false,
                    // A built app the seat may not open stays where it is; a promised one
                    // has its own page, so no tile on the shelf is a dead end.
                    'route' => $tile['built']
                        ? route('suite.app', ['app' => $tile['key']])
                        : route('suite.preview', ['promise' => $tile['key']]),
                ]);
            }, $group['apps']);

            return $group;
        }, SuiteApps::grouped());
    }

    private function assertKnownApp(string $app): void
    {
        if (! SuiteApps::has($app)) {
            abort(404, 'Unknown suite application ['.$app.'].');
        }
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function workspaceRules(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:160'],
            'category' => ['nullable', 'string', 'in:'.implode(',', SuiteWorkspace::CATEGORIES)],
            'industry' => ['nullable', 'string', 'max:80'],
            'description' => ['nullable', 'string', 'max:1000'],
            'phone' => ['nullable', 'string', 'max:40'],
            'email' => ['nullable', 'email', 'max:160'],
            'address' => ['nullable', 'string', 'max:300'],
            'website' => ['nullable', 'string', 'max:255'],
            'tax_registration_number' => ['nullable', 'string', 'max:60'],
            'currency' => ['nullable', 'string', 'in:'.implode(',', array_keys(SuiteWorkspace::CURRENCIES))],
            'timezone' => ['nullable', 'string', 'max:64'],
            'fiscal_month_start' => ['nullable', 'integer', 'between:1,12'],
            'apps' => ['sometimes', 'array', 'min:1'],
            'apps.*' => ['string', 'in:'.implode(',', SuiteApps::slugs())],
        ], [
            'apps.min' => 'Choose at least one app — a workspace with nothing open cannot be used.',
            'apps.*.in' => 'That app is not part of the Business Suite yet.',
        ]);
    }
}
