<?php

namespace App\Modules\Suite\Services;

use App\Modules\Applications\Models\ApplicationFavorite;
use App\Modules\Applications\Services\ApplicationRegistry;
use App\Modules\BusinessAccounts\Services\BusinessAccountService;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Shared\Support\BlindIndex;
use App\Modules\Shop\Models\Vendor;
use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteSetting;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Support\SuiteApps;
use App\Modules\Suite\Support\SuiteAvailability;
use App\Modules\Suite\Support\SuiteSettings;
use App\Modules\Users\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Creating, joining and staffing a workspace.
 *
 * Membership is the only tenant authority the suite recognises: every record a
 * person touches is scoped by the workspace row resolved here, never by an id that
 * came in with the payload.
 */
class WorkspaceService
{
    /** How many slug candidates one workspace name may try before it is refused. */
    private const SLUG_ATTEMPTS = 25;

    public function __construct(
        private readonly NotificationService $notifications,
        private readonly BusinessAccountService $accounts,
        private readonly SuiteAvailability $availability,
        private readonly ApplicationRegistry $registry,
    ) {}

    /**
     * @return Collection<int, SuiteWorkspace>
     */
    public function workspaces(User $user): Collection
    {
        return SuiteWorkspace::query()
            ->whereHas('members', fn ($query) => $query
                ->where('user_id', $user->id)
                ->where('status', SuiteMember::STATUS_ACTIVE))
            ->orderBy('name')
            ->get();
    }

    public function memberFor(SuiteWorkspace $workspace, User $user): ?SuiteMember
    {
        return SuiteMember::query()
            ->where('workspace_id', $workspace->id)
            ->where('user_id', $user->id)
            ->first();
    }

    /**
     * The workspace a request acts in: the requested one when the caller holds a
     * seat there, otherwise their most senior seat, otherwise nothing.
     *
     * @return array{0: SuiteWorkspace, 1: SuiteMember}|null
     */
    public function resolve(User $user, ?int $workspaceId = null): ?array
    {
        $query = SuiteMember::query()
            ->with('workspace')
            ->where('user_id', $user->id)
            ->where('status', SuiteMember::STATUS_ACTIVE);

        if ($workspaceId !== null) {
            $member = $query->where('workspace_id', $workspaceId)->first();

            // A workspace the caller has no seat in is reported exactly like one
            // that does not exist, so the suite never confirms an id it will not open.
            if ($member === null || $member->workspace === null) {
                return null;
            }

            return [$member->workspace, $member];
        }

        // The most senior seat wins, so an owner who also holds a weaker seat
        // elsewhere never lands there. The CASE is spelled out because FIELD() is
        // MySQL-only and the suite is tested on SQLite.
        $member = $query
            ->orderByRaw("case role when 'owner' then 0 when 'admin' then 1 when 'manager' then 2 when 'agent' then 3 else 4 end")
            ->orderByDesc('id')
            ->first();

        return $member === null || $member->workspace === null
            ? null
            : [$member->workspace, $member];
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function create(User $user, array $attributes): SuiteWorkspace
    {
        $name = trim((string) ($attributes['name'] ?? ''));

        if (mb_strlen($name) < 2) {
            throw ValidationException::withMessages(['name' => ['Give the workspace a name of at least 2 characters.']]);
        }

        $slug = $this->uniqueSlug($name);

        for ($attempt = 1; ; $attempt++) {
            try {
                $workspace = $this->insertWorkspace($user, $attributes, $name, $slug);

                break;
            } catch (Throwable $exception) {
                // The unique index, not the lookup above, is the final say: two
                // sellers who claim the same name in the same second must not
                // leave one of them facing a database error.
                if (! $this->isSlugClash($exception) || $attempt >= self::SLUG_ATTEMPTS) {
                    throw $exception;
                }

                $slug = $this->uniqueSlug($name, $attempt + 1);
            }
        }

        $this->notifications->notify(
            $user,
            'suite.workspace',
            $workspace->name.' is ready',
            'Your workspace is set up. Invite your team from Business Suite > Members.',
            ['workspace_id' => (int) $workspace->id],
        );

        return $workspace;
    }

    public function update(SuiteWorkspace $workspace, SuiteMember $actor, array $attributes): SuiteWorkspace
    {
        $this->assertRoleAtLeast($actor, SuiteMember::ROLE_ADMIN);

        $workspace->fill(array_filter([
            'name' => $this->text($attributes['name'] ?? null, 160),
            'category' => in_array((string) ($attributes['category'] ?? ''), SuiteWorkspace::CATEGORIES, true)
                ? (string) $attributes['category']
                : null,
            'industry' => array_key_exists('industry', $attributes) ? $this->text($attributes['industry'], 80) : null,
            'description' => array_key_exists('description', $attributes) ? $this->text($attributes['description'], 1000) : null,
            'phone' => array_key_exists('phone', $attributes) ? $this->text($attributes['phone'], 40) : null,
            'email' => array_key_exists('email', $attributes) ? $this->text($attributes['email'], 160) : null,
            'address' => array_key_exists('address', $attributes) ? $this->text($attributes['address'], 300) : null,
            'website' => array_key_exists('website', $attributes) ? $this->text($attributes['website'], 255) : null,
            'tax_registration_number' => array_key_exists('tax_registration_number', $attributes)
                ? $this->text($attributes['tax_registration_number'], 60)
                : null,
            'timezone' => array_key_exists('timezone', $attributes) ? $this->text($attributes['timezone'], 64) : null,
        ], static fn ($value): bool => $value !== null));

        if (array_key_exists('fiscal_month_start', $attributes)) {
            $workspace->fiscal_month_start = min(12, max(1, (int) $attributes['fiscal_month_start']));
        }

        // Deliberately outside the fill() above: an absent or blank currency means
        // "keep the default", never "leave the column empty".
        if (array_key_exists('currency', $attributes)) {
            $workspace->currency = $this->currency($attributes['currency']);
        }

        $workspace->save();

        return $workspace;
    }

    /**
     * Seat someone by the phone or @username they sign in with.
     */
    public function invite(
        SuiteWorkspace $workspace,
        SuiteMember $actor,
        ?string $phone,
        ?string $username,
        string $role,
        ?string $jobTitle = null,
    ): SuiteMember {
        $this->assertRoleAtLeast($actor, SuiteMember::ROLE_ADMIN);

        $role = $this->assertRole($role);

        $target = $this->findByContact($phone, $username);

        $field = trim((string) $phone) !== '' ? 'phone' : 'username';

        if ($target === null) {
            throw ValidationException::withMessages([
                $field => ['No Atutu account uses that phone number or username.'],
            ]);
        }

        if ($target->id === $actor->user_id) {
            throw ValidationException::withMessages([$field => ['You already hold a seat in this workspace.']]);
        }

        $existing = $this->memberFor($workspace, $target);

        if ($existing !== null && $existing->status !== SuiteMember::STATUS_SUSPENDED) {
            throw ValidationException::withMessages([
                $field => [($target->name ?: 'That account').' is already a member of this workspace.'],
            ]);
        }

        $member = DB::transaction(function () use ($workspace, $target, $actor, $role, $jobTitle, $existing, $field): SuiteMember {
            // The cap is checked against a locked workspace row. Two admins who
            // invite in the same instant would each count a team the other has
            // not written yet, and the plan would end up paying for seats it
            // does not cover.
            SuiteWorkspace::query()->whereKey($workspace->id)->lockForUpdate()->first();

            $seats = $this->seats($workspace);

            if ($existing === null && $seats['remaining'] <= 0) {
                throw ValidationException::withMessages([
                    $field => ['A '.($seats['plan'] ?? 'free').' plan covers '.$seats['allowed'].' seats. Upgrade the business plan to add your team.'],
                ]);
            }

            if ($existing !== null) {
                $existing->forceFill([
                    'role' => $role,
                    'status' => SuiteMember::STATUS_ACTIVE,
                    'job_title' => $jobTitle ?? $existing->job_title,
                    'invited_by' => $actor->user_id,
                    'joined_at' => now(),
                ])->save();

                return $existing;
            }

            return SuiteMember::query()->create([
                'workspace_id' => $workspace->id,
                'user_id' => $target->id,
                'role' => $role,
                'status' => SuiteMember::STATUS_ACTIVE,
                'job_title' => $jobTitle,
                'invited_by' => $actor->user_id,
                'joined_at' => now(),
            ]);
        });

        $this->notifications->notify(
            $target,
            'suite.workspace',
            'You have a seat in '.$workspace->name,
            'You joined as '.ucfirst($role).'. Open Business Suite to start.',
            ['workspace_id' => (int) $workspace->id, 'role' => $role],
        );

        return $member;
    }

    public function updateRole(
        SuiteWorkspace $workspace,
        SuiteMember $actor,
        SuiteMember $member,
        string $role,
        ?string $jobTitle = null,
    ): SuiteMember {
        $this->assertRoleAtLeast($actor, SuiteMember::ROLE_ADMIN);

        $role = $this->assertRole($role);

        if ($member->isOwner()) {
            throw ValidationException::withMessages(['role' => ['The workspace owner keeps the owner role.']]);
        }

        if ($actor->id === $member->id && ! $actor->isOwner()) {
            throw ValidationException::withMessages(['role' => ['Only the owner can change your role.']]);
        }

        $member->forceFill([
            'role' => $role,
            'job_title' => $jobTitle ?? $member->job_title,
        ])->save();

        return $member;
    }

    /**
     * Per-app role overrides, e.g. an agent who manages Books.
     *
     * @param  array<string, string|null>  $appRoles
     */
    public function updateAppRoles(
        SuiteWorkspace $workspace,
        SuiteMember $actor,
        SuiteMember $member,
        array $appRoles,
    ): SuiteMember {
        $this->assertRoleAtLeast($actor, SuiteMember::ROLE_ADMIN);

        $clean = [];

        foreach ($appRoles as $app => $role) {
            $app = (string) $app;

            if (! SuiteApps::has($app)) {
                throw ValidationException::withMessages(['app_roles' => ['Unknown suite app ['.$app.'].']]);
            }

            if ($role === null || $role === '') {
                continue;
            }

            $clean[$app] = $this->assertRole((string) $role);
        }

        $member->forceFill(['app_roles' => $clean === [] ? null : $clean])->save();

        return $member;
    }

    public function remove(SuiteWorkspace $workspace, SuiteMember $actor, SuiteMember $member): void
    {
        $this->assertRoleAtLeast($actor, SuiteMember::ROLE_ADMIN);

        if ($member->isOwner()) {
            throw ValidationException::withMessages(['member' => ['The workspace owner cannot be removed.']]);
        }

        $member->delete();
    }

    /**
     * A non-owner can walk out; the owner has to hand the workspace over first, so
     * a ledger full of posted journals is never left without somebody to answer for it.
     */
    public function leave(SuiteWorkspace $workspace, SuiteMember $member): void
    {
        if ($member->isOwner()) {
            throw ValidationException::withMessages([
                'member' => ['Transfer ownership before you leave this workspace.'],
            ]);
        }

        $member->delete();
    }

    /**
     * @param  array<string, string|null>  $appRoles
     */
    public function transferOwnership(
        SuiteWorkspace $workspace,
        SuiteMember $actor,
        User $next,
    ): SuiteMember {
        if (! $actor->isOwner()) {
            throw ValidationException::withMessages(['member' => ['Only the owner can hand the workspace over.']]);
        }

        $target = $this->memberFor($workspace, $next);

        if ($target === null) {
            throw ValidationException::withMessages(['member' => ['That person is not a member of this workspace.']]);
        }

        return DB::transaction(function () use ($workspace, $actor, $target): SuiteMember {
            $actor->forceFill(['role' => SuiteMember::ROLE_ADMIN])->save();
            $target->forceFill(['role' => SuiteMember::ROLE_OWNER])->save();
            $workspace->forceFill(['owner_id' => $target->user_id])->save();

            $this->notifications->notify(
                (int) $target->user_id,
                'suite.workspace',
                'You now own '.$workspace->name,
                'Ownership of the workspace was transferred to you.',
                ['workspace_id' => (int) $workspace->id, 'role' => SuiteMember::ROLE_OWNER],
            );

            return $target;
        });
    }

    /**
     * @return array{used: int, allowed: int, remaining: int, plan: string|null}
     */
    public function seats(SuiteWorkspace $workspace): array
    {
        $used = SuiteMember::query()->where('workspace_id', $workspace->id)->count();
        $allowed = $this->seatLimit($workspace);

        return [
            'used' => $used,
            'allowed' => $allowed,
            'remaining' => max(0, $allowed - $used),
            'plan' => $this->planName($workspace),
        ];
    }

    public function seatLimit(SuiteWorkspace $workspace): int
    {
        return $this->planName($workspace) === null
            ? max(1, (int) config('atutu.suite.free_seats', 3))
            : max(1, (int) config('atutu.suite.paid_seats', 15));
    }

    /**
     * A workspace counts as paid through any linked vendor holding a current
     * subscription, because business plans are bought against the seller account.
     */
    public function planName(SuiteWorkspace $workspace): ?string
    {
        if ($workspace->business_id === null) {
            return null;
        }

        $vendors = Vendor::query()
            ->where('status', Vendor::STATUS_ACTIVE)
            ->whereHas('businesses', fn ($query) => $query->where('businesses.id', $workspace->business_id))
            ->get();

        foreach ($vendors as $vendor) {
            $name = $this->accounts->currentSubscription($vendor)?->plan?->name;

            if ($name !== null && trim($name) !== '') {
                return $name;
            }
        }

        return null;
    }

    /**
     * The launcher payload: who you are where, which apps that opens, and the seat
     * picture. Per-app counters come from each app's own status service so the
     * suite never has to know how a ticket or an invoice is stored.
     *
     * `apps` lists every registered app, whether this workspace can open it or not.
     * A closed or unentitled app is still reported, with `locked_reason` saying
     * which of the two refused it: an owner who turns an app off has to see the
     * tile to turn it back on, and hiding it would strand the switch. `open` is
     * what a seat may act on, and the same rule is enforced server-side by
     * EnsureSuiteWorkspace, so a client that ignores the flag gets a 403.
     *
     * `catalog` is the whole suite grouped into its seven shelves — it is the same
     * for every workspace and holds no tenant data, so it is sent even when there
     * is no seat to open anything yet.
     *
     * @return array<string, mixed>
     */
    public function summary(User $user, ?int $workspaceId = null): array
    {
        $workspaces = $this->workspaces($user)
            ->map(fn (SuiteWorkspace $workspace): array => [
                'id' => (int) $workspace->id,
                'name' => $workspace->name,
                'slug' => $workspace->slug,
                'category' => $workspace->category,
                'currency' => $workspace->currencyCode(),
            ])
            ->values()
            ->all();

        $resolved = $this->resolve($user, $workspaceId);

        if ($resolved === null) {
            // A workspace that was asked for by name and cannot be opened is a
            // refusal, not an empty screen: silently falling back to another seat
            // would show a client numbers it never asked for.
            abort_if($workspaceId !== null, 403, 'You do not hold a seat in that workspace.');

            return [
                'workspace' => null,
                'workspaces' => $workspaces,
                'apps' => [],
                'members' => [],
                'seats' => null,
                ...self::cataloguePayload(),
            ];
        }

        [$workspace, $member] = $resolved;

        return [
            'workspace' => [
                'id' => (int) $workspace->id,
                'name' => $workspace->name,
                'slug' => $workspace->slug,
                'category' => $workspace->category,
                'industry' => $workspace->industry,
                'currency' => $workspace->currencyCode(),
                'timezone' => $workspace->timezone,
                'fiscal_month_start' => $workspace->fiscalYearStartMonth(),
                'tax_registration_number' => $workspace->tax_registration_number,
                'business_id' => $workspace->business_id === null ? null : (int) $workspace->business_id,
                'role' => $member->role,
                'is_owner' => $member->isOwner(),
            ],
            'workspaces' => $workspaces,
            'apps' => $this->appPayload($workspace, $member),
            'seats' => $this->seats($workspace),
            'members' => SuiteMember::query()
                ->where('workspace_id', $workspace->id)
                ->with('user')
                ->orderByRaw("case role when 'owner' then 0 when 'admin' then 1 when 'manager' then 2 when 'agent' then 3 else 4 end")
                ->get()
                ->map(fn (SuiteMember $item): array => [
                    'id' => (int) $item->id,
                    'user_id' => (int) $item->user_id,
                    'name' => $item->user?->name,
                    'avatar_url' => $item->user?->avatar_url,
                    'role' => $item->role,
                    'status' => $item->status,
                    'job_title' => $item->job_title,
                    'app_roles' => $item->app_roles ?? [],
                    'joined_at' => $item->joined_at?->toIso8601String(),
                    'is_self' => (int) $item->user_id === (int) $user->id,
                ])
                ->values()
                ->all(),
            ...self::cataloguePayload(),
        ];
    }

    /**
     * Every registered app with what this seat may do in it and whether the
     * workspace may open it at all. Public because the app control screen shows
     * the same rows the launcher does — one shape, so the two cannot disagree
     * about what is switched on.
     *
     * @return list<array<string, mixed>>
     */
    public function appPayload(SuiteWorkspace $workspace, SuiteMember $member): array
    {
        $availability = $this->availability->forWorkspace($workspace);

        // Starred for ordering only, and per person: whose launcher leads with
        // Desk is theirs to decide, so this never widens what a seat may open.
        $favorites = ApplicationFavorite::query()
            ->where('workspace_id', $workspace->id)
            ->where('user_id', $member->user_id)
            ->pluck('app')
            ->flip();

        // What each app is customised with, and the keys it will accept: the
        // owner panel builds its forms from this instead of inventing names and
        // writing JSON nothing reads. One query for the whole workspace.
        $stored = SuiteSetting::query()
            ->where('workspace_id', $workspace->id)
            ->get()
            ->keyBy('app');

        return array_map(fn (string $app): array => [
            'key' => $app,
            'name' => SuiteApps::name($app),
            'color' => SuiteApps::app($app)['color'],
            'category' => SuiteApps::categoryOf($app),
            'role' => $member->roleFor($app),
            'can_write' => $member->canInApp($app, SuiteApps::writeRole($app)),
            'can_manage' => $member->canInApp($app, SuiteApps::manageRole($app)),
            'open' => $availability[$app]['open'],
            'enabled' => $availability[$app]['enabled'],
            'in_plan' => $availability[$app]['in_plan'],
            'locked_reason' => $availability[$app]['locked_reason'],
            'favorite' => isset($favorites[$app]),
            'settings' => SuiteSettings::merged($app, (array) ($stored[$app]->settings ?? [])),
            'settings_schema' => SuiteSettings::schemaFor($app),
            'api_prefix' => '/api/v1/'.SuiteApps::app($app)['prefix'],
        ], SuiteApps::slugs());
    }

    /**
     * The seven shelves and the app tiles that sit on them. Static structure, so
     * it is read from the registry rather than from a table.
     *
     * @return array{categories: list<array<string, mixed>>, catalog: list<array<string, mixed>>}
     */
    private static function cataloguePayload(): array
    {
        return [
            'categories' => array_values(array_map(fn (array $group): array => [
                'key' => $group['key'],
                'name' => $group['name'],
                'color' => $group['color'],
                'icon' => $group['icon'],
                'total' => $group['total'],
                'open' => $group['open'],
            ], SuiteApps::grouped())),
            'catalog' => array_values(SuiteApps::catalog()),
        ];
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function insertWorkspace(User $user, array $attributes, string $name, string $slug): SuiteWorkspace
    {
        return DB::transaction(function () use ($user, $attributes, $name, $slug): SuiteWorkspace {
            $workspace = SuiteWorkspace::query()->create([
                'name' => $name,
                'slug' => $slug,
                'category' => in_array((string) ($attributes['category'] ?? ''), SuiteWorkspace::CATEGORIES, true)
                    ? (string) $attributes['category']
                    : 'other',
                'industry' => $this->text($attributes['industry'] ?? null, 80),
                'description' => $this->text($attributes['description'] ?? null, 1000),
                'phone' => $this->text($attributes['phone'] ?? null, 40),
                'email' => $this->text($attributes['email'] ?? null, 160),
                'address' => $this->text($attributes['address'] ?? null, 300),
                'website' => $this->text($attributes['website'] ?? null, 255),
                'tax_registration_number' => $this->text($attributes['tax_registration_number'] ?? null, 60),
                'currency' => $this->currency($attributes['currency'] ?? null),
                'timezone' => $this->text($attributes['timezone'] ?? null, 64) ?: 'Asia/Yangon',
                'fiscal_month_start' => min(12, max(1, (int) ($attributes['fiscal_month_start'] ?? 4))),
                'owner_id' => $user->id,
            ]);

            $seat = SuiteMember::query()->create([
                'workspace_id' => $workspace->id,
                'user_id' => $user->id,
                'role' => SuiteMember::ROLE_OWNER,
                'status' => SuiteMember::STATUS_ACTIVE,
                'job_title' => $this->text($attributes['job_title'] ?? null, 120),
                'joined_at' => now(),
            ]);

            $this->openStarterApps($workspace, $seat, $attributes);

            return $workspace;
        });
    }

    /**
     * Switch on the apps this workspace's profile points at.
     *
     * Writing the first enablement row moves the tenant into explicit mode, so
     * the apps left out here are closed rather than unmentioned — which is the
     * point: a fish shop should not find HR and a help desk waiting for it on the
     * first morning simply because the platform has them. The owner runs the
     * switches from here; the profile is asked once, at creation, and never again,
     * so changing the category later cannot silently close an app in use.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function openStarterApps(SuiteWorkspace $workspace, SuiteMember $seat, array $attributes): void
    {
        $apps = array_key_exists('apps', $attributes)
            ? array_values(array_unique((array) $attributes['apps']))
            : SuiteApps::starterApps($workspace->category);

        foreach ($apps as $app) {
            $this->registry->enable($workspace, (string) $app, $seat);
        }
    }

    private function isSlugClash(Throwable $exception): bool
    {
        $message = (string) $exception->getMessage();

        return str_contains($message, 'slug')
            && (str_contains($message, 'SQLSTATE[23000]')
                || str_contains($message, 'Duplicate entry')
                || str_contains($message, 'UNIQUE constraint failed'));
    }

    /**
     * A free address for this workspace name. `$start` is the retry number: the
     * first go takes the plain slug, the second takes `name-2`, and so on.
     */
    private function uniqueSlug(string $name, int $start = 1): string
    {
        $base = Str::slug($name) ?: 'workspace';
        $index = max(1, $start);
        $slug = $index > 1 ? $base.'-'.$index : $base;

        while (SuiteWorkspace::query()->where('slug', $slug)->exists()) {
            $index++;
            $slug = $base.'-'.$index;
        }

        return $slug;
    }

    private function assertRoleAtLeast(SuiteMember $actor, string $role): void
    {
        if (! $actor->atLeast($role)) {
            throw ValidationException::withMessages([
                'member' => ['Only a workspace '.strtolower($role).' or the owner can manage members.'],
            ]);
        }
    }

    private function assertRole(string $role): string
    {
        $role = strtolower(trim($role));

        if (! in_array($role, SuiteMember::ROLES, true)) {
            throw ValidationException::withMessages([
                'role' => ['Choose a role from viewer, agent, manager, admin or owner.'],
            ]);
        }

        if ($role === SuiteMember::ROLE_OWNER) {
            throw ValidationException::withMessages([
                'role' => ['Ownership is handed over separately, not granted on an invite.'],
            ]);
        }

        return $role;
    }

    private function findByContact(?string $phone, ?string $username): ?User
    {
        $phone = trim((string) $phone);
        $username = trim((string) $username);

        if ($phone !== '') {
            $user = User::query()->where('phone_index', BlindIndex::phone($phone))->first();

            if ($user !== null) {
                return $user;
            }
        }

        if ($username !== '') {
            return User::query()->where('username_index', BlindIndex::username($username))->first();
        }

        return null;
    }

    private function text(mixed $value, int $max): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, $max);
    }

    /**
     * The currency a workspace keeps its books in. Anything the suite does not
     * know lands back on the platform default rather than an empty column, so a
     * hand-edited body cannot leave a ledger whose amounts carry no label.
     */
    private function currency(mixed $value): string
    {
        $code = strtoupper(trim((string) $value));

        return array_key_exists($code, SuiteWorkspace::CURRENCIES)
            ? $code
            : SuiteWorkspace::defaultCurrency();
    }
}
