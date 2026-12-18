<?php

namespace App\Modules\Jobs\Services;

use App\Modules\Jobs\Models\JobTeam;
use App\Modules\Jobs\Models\JobTeamEngagement;
use App\Modules\Jobs\Models\JobTeamMember;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Owns the crew lifecycle: public profile, membership, payout weights and
 * the inventory of discoverable crews. Money never moves here - settlements
 * are handled by TeamEconomyService so every credit still goes through the
 * double-entry wallet ledger.
 */
class JobTeamService
{
    /**
     * @var list<string>
     */
    public const DAYS = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'];

    public function __construct(
        private readonly NotificationService $notifications,
    ) {}

    public function maxMembers(): int
    {
        return max(2, (int) config('atutu.jobs.teams.max_members', 50));
    }

    public function maxPayoutMembers(): int
    {
        return max(2, (int) config('atutu.jobs.teams.max_payout_members', 25));
    }

    public function defaultCurrency(): string
    {
        return (string) config('atutu.jobs.teams.currency', config('atutu.jobs.currency', 'MMK'));
    }

    public function inviteTtl(): ?int
    {
        $days = (int) config('atutu.jobs.teams.invite_ttl_days', 0);

        return $days > 0 ? $days : null;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function create(User $owner, array $attributes): JobTeam
    {
        $team = DB::transaction(function () use ($owner, $attributes): JobTeam {
            $team = JobTeam::query()->create([
                'owner_id' => $owner->id,
                'name' => trim((string) $attributes['name']),
                'profession' => trim((string) $attributes['profession']),
                'headline' => $this->nullable($attributes['headline'] ?? null),
                'description' => $this->nullable($attributes['description'] ?? null),
                'about' => $this->nullable($attributes['about'] ?? null),
                'skills' => $this->normaliseList($attributes['skills'] ?? [], 20, 40),
                'languages' => $this->normaliseList($attributes['languages'] ?? [], 10, 40),
                'service_area' => $this->nullable($attributes['service_area'] ?? null),
                'city' => $this->nullable($attributes['city'] ?? null),
                'country_code' => $this->countryCode($attributes['country_code'] ?? null),
                'latitude' => $this->coordinate($attributes['latitude'] ?? null),
                'longitude' => $this->coordinate($attributes['longitude'] ?? null),
                'availability' => $this->normaliseAvailability($attributes['availability'] ?? []),
                'min_rate' => $this->money($attributes['min_rate'] ?? null),
                'max_rate' => $this->money($attributes['max_rate'] ?? null),
                'currency' => strtoupper((string) ($attributes['currency'] ?? $this->defaultCurrency())),
                'avatar_url' => $this->nullable($attributes['avatar_url'] ?? null),
                'cover_url' => $this->nullable($attributes['cover_url'] ?? null),
                'visibility' => $this->visibility($attributes['visibility'] ?? null),
                'is_active' => (bool) ($attributes['is_active'] ?? true),
            ]);

            $this->assertRateRange($team);

            JobTeamMember::query()->create([
                'team_id' => $team->id,
                'user_id' => $owner->id,
                'role' => JobTeam::ROLE_OWNER,
                'title' => $this->nullable($attributes['headline'] ?? null),
                'skills' => $this->normaliseList($attributes['skills'] ?? [], 20, 40),
                'availability' => $this->normaliseAvailability($attributes['availability'] ?? []),
                'payout_bps' => 0,
                'is_public' => true,
                'status' => JobTeam::STATUS_ACTIVE,
                'joined_at' => now(),
            ]);

            return $team;
        });

        return $team->load(['owner', 'activeMembers.user']);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function update(User $actor, JobTeam $team, array $attributes): JobTeam
    {
        if (! $team->isOwnedBy($actor)) {
            abort(403);
        }

        $updates = [];

        foreach (['name', 'profession'] as $field) {
            if (array_key_exists($field, $attributes) && trim((string) $attributes[$field]) !== '') {
                $updates[$field] = trim((string) $attributes[$field]);
            }
        }

        foreach (['headline', 'description', 'about', 'service_area', 'city', 'avatar_url', 'cover_url'] as $field) {
            if (array_key_exists($field, $attributes)) {
                $updates[$field] = $this->nullable($attributes[$field]);
            }
        }

        if (array_key_exists('skills', $attributes)) {
            $updates['skills'] = $this->normaliseList($attributes['skills'], 20, 40);
        }

        if (array_key_exists('languages', $attributes)) {
            $updates['languages'] = $this->normaliseList($attributes['languages'], 10, 40);
        }

        if (array_key_exists('availability', $attributes)) {
            $updates['availability'] = $this->normaliseAvailability($attributes['availability']);
        }

        if (array_key_exists('country_code', $attributes)) {
            $updates['country_code'] = $this->countryCode($attributes['country_code']);
        }

        if (array_key_exists('latitude', $attributes)) {
            $updates['latitude'] = $this->coordinate($attributes['latitude']);
        }

        if (array_key_exists('longitude', $attributes)) {
            $updates['longitude'] = $this->coordinate($attributes['longitude']);
        }

        if (array_key_exists('min_rate', $attributes)) {
            $updates['min_rate'] = $this->money($attributes['min_rate']);
        }

        if (array_key_exists('max_rate', $attributes)) {
            $updates['max_rate'] = $this->money($attributes['max_rate']);
        }

        if (array_key_exists('currency', $attributes) && $attributes['currency'] !== null) {
            $updates['currency'] = strtoupper((string) $attributes['currency']);
        }

        if (array_key_exists('visibility', $attributes) && $attributes['visibility'] !== null) {
            $updates['visibility'] = $this->visibility($attributes['visibility']);
        }

        if (array_key_exists('is_active', $attributes)) {
            $updates['is_active'] = (bool) $attributes['is_active'];
        }

        if (isset($updates['name']) && $updates['name'] !== $team->name) {
            $updates['slug'] = JobTeam::uniqueSlug($updates['name'], $team->id);
        }

        if ($updates !== []) {
            $team->forceFill($updates)->save();
        }

        $this->assertRateRange($team->refresh());

        return $team->refresh()->load(['owner', 'activeMembers.user']);
    }

    public function join(User $user, string $code): JobTeam
    {
        $team = JobTeam::query()
            ->where('invite_code', strtoupper(trim($code)))
            ->where('is_active', true)
            ->first();

        if ($team === null || $team->isSuspended()) {
            throw ValidationException::withMessages([
                'invite_code' => ['This invite code is invalid or the team is inactive.'],
            ]);
        }

        $ttl = $this->inviteTtl();

        if ($ttl !== null && $team->created_at !== null && $team->created_at->lt(now()->subDays($ttl))) {
            throw ValidationException::withMessages([
                'invite_code' => ['This invite code has expired. Ask the crew lead for a new one.'],
            ]);
        }

        $membership = JobTeamMember::query()
            ->where('team_id', $team->id)
            ->where('user_id', $user->id)
            ->first();

        if ($membership !== null && $membership->isActive()) {
            throw ValidationException::withMessages([
                'invite_code' => ['You are already a member of this team.'],
            ]);
        }

        if ($team->activeMembers()->count() >= $this->maxMembers()) {
            throw ValidationException::withMessages([
                'invite_code' => ['This team is full.'],
            ]);
        }

        DB::transaction(function () use ($team, $user, $membership): void {
            if ($membership === null) {
                JobTeamMember::query()->create([
                    'team_id' => $team->id,
                    'user_id' => $user->id,
                    'role' => JobTeam::ROLE_MEMBER,
                    'status' => JobTeam::STATUS_ACTIVE,
                    'payout_bps' => 0,
                    'is_public' => true,
                    'joined_at' => now(),
                ]);
            } else {
                $membership->forceFill([
                    'role' => JobTeam::ROLE_MEMBER,
                    'status' => JobTeam::STATUS_ACTIVE,
                    'joined_at' => now(),
                ])->save();
            }
        });

        if ($team->owner_id !== $user->id) {
            $this->notifications->notify(
                $team->owner_id,
                'job.team_member_joined',
                'New team member',
                $user->displayName().' joined '.$team->name.'.',
                ['team_id' => $team->id, 'user_id' => $user->id],
            );
        }

        return $team->refresh()->load(['owner', 'activeMembers.user']);
    }

    public function leave(User $user, JobTeam $team): JobTeam
    {
        $membership = JobTeamMember::query()
            ->where('team_id', $team->id)
            ->where('user_id', $user->id)
            ->where('status', JobTeam::STATUS_ACTIVE)
            ->first();

        if ($membership === null) {
            throw ValidationException::withMessages([
                'team' => ['You are not an active member of this team.'],
            ]);
        }

        if ($membership->role === JobTeam::ROLE_OWNER) {
            throw ValidationException::withMessages([
                'team' => ['The owner cannot leave their own team.'],
            ]);
        }

        if ($membership->payout_bps > 0 && $this->teamHasOpenEngagements($team)) {
            throw ValidationException::withMessages([
                'team' => ['You have open crew work. Finish or hand it over before leaving.'],
            ]);
        }

        $membership->forceFill(['status' => JobTeam::STATUS_LEFT, 'payout_bps' => 0])->save();

        $this->notifications->notify(
            $team->owner_id,
            'job.team_member_left',
            'Team member left',
            $user->displayName().' left '.$team->name.'.',
            ['team_id' => $team->id, 'user_id' => $user->id],
        );

        return $team->refresh()->load(['owner', 'activeMembers.user']);
    }

    public function remove(User $owner, JobTeam $team, User $member): JobTeam
    {
        if (! $team->isOwnedBy($owner)) {
            abort(403);
        }

        if ($member->id === $team->owner_id) {
            throw ValidationException::withMessages([
                'member' => ['The owner cannot be removed from the team.'],
            ]);
        }

        $membership = JobTeamMember::query()
            ->where('team_id', $team->id)
            ->where('user_id', $member->id)
            ->where('status', JobTeam::STATUS_ACTIVE)
            ->first();

        if ($membership === null) {
            throw ValidationException::withMessages([
                'member' => ['This user is not an active team member.'],
            ]);
        }

        $membership->forceFill(['status' => JobTeam::STATUS_LEFT, 'payout_bps' => 0])->save();

        $this->notifications->notify(
            $member->id,
            'job.team_member_removed',
            'Removed from team',
            'You were removed from '.$team->name.'.',
            ['team_id' => $team->id],
        );

        return $team->refresh()->load(['owner', 'activeMembers.user']);
    }

    /**
     * A member edits their own crew card; the lead edits any card and is the
     * only person who can set payout weights. Weight changes are rejected when
     * they would exceed 100% so a settlement can never over-allocate.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function updateMember(User $actor, JobTeam $team, User $member, array $attributes): JobTeamMember
    {
        $isOwner = $team->isOwnedBy($actor);
        $isSelf = $actor->id === $member->id;

        if (! $isOwner && ! $isSelf) {
            abort(403);
        }

        $membership = JobTeamMember::query()
            ->where('team_id', $team->id)
            ->where('user_id', $member->id)
            ->where('status', JobTeam::STATUS_ACTIVE)
            ->first();

        if ($membership === null) {
            throw ValidationException::withMessages([
                'member' => ['This user is not an active team member.'],
            ]);
        }

        $updates = [];

        if (array_key_exists('title', $attributes)) {
            $updates['title'] = $this->nullable($attributes['title']);
        }

        if (array_key_exists('skills', $attributes)) {
            $updates['skills'] = $this->normaliseList($attributes['skills'], 20, 40);
        }

        if (array_key_exists('availability', $attributes)) {
            $updates['availability'] = $this->normaliseAvailability($attributes['availability']);
        }

        if (array_key_exists('hourly_rate', $attributes)) {
            $updates['hourly_rate'] = $this->money($attributes['hourly_rate']);
        }

        if (array_key_exists('is_public', $attributes)) {
            $updates['is_public'] = (bool) $attributes['is_public'];
        }

        if (array_key_exists('payout_bps', $attributes)) {
            if (! $isOwner) {
                throw ValidationException::withMessages([
                    'payout_bps' => ['Only the crew lead can change payout weights.'],
                ]);
            }

            if ($membership->role === JobTeam::ROLE_OWNER) {
                throw ValidationException::withMessages([
                    'payout_bps' => ['The lead keeps the remainder of every split; the lead cannot hold a fixed share.'],
                ]);
            }

            $bps = max(0, min(10000, (int) $attributes['payout_bps']));
            $allocated = (int) JobTeamMember::query()
                ->where('team_id', $team->id)
                ->where('status', JobTeam::STATUS_ACTIVE)
                ->where('role', '!=', JobTeam::ROLE_OWNER)
                ->where('user_id', '!=', $member->id)
                ->sum('payout_bps');

            if ($bps + $allocated > 10000) {
                throw ValidationException::withMessages([
                    'payout_bps' => ['Payout weights would exceed 100%. Reduce another member first.'],
                ]);
            }

            $updates['payout_bps'] = $bps;
        }

        if ($updates !== []) {
            $membership->forceFill($updates)->save();
        }

        return $membership->refresh()->load('user');
    }

    /**
     * The snapshot used by settlement. The lead always takes the remainder so
     * the plan is exactly 10000 bps without floating point drift.
     *
     * @return list<array{user_id: int, role: string, bps: int, name: string}>
     */
    public function payoutPlan(JobTeam $team): array
    {
        $members = JobTeamMember::query()
            ->where('team_id', $team->id)
            ->where('status', JobTeam::STATUS_ACTIVE)
            ->orderByRaw("case when role = 'owner' then 0 else 1 end")
            ->orderBy('id')
            ->with('user')
            ->limit($this->maxPayoutMembers())
            ->get();

        if ($members->isEmpty()) {
            return [];
        }

        $membersOnly = $members->where('role', '!=', JobTeam::ROLE_OWNER);
        $reserved = (int) $membersOnly->sum('payout_bps');

        if ($reserved > 10000) {
            $reserved = 10000;
        }

        $plan = [];

        foreach ($members as $member) {
            $isLead = $member->role === JobTeam::ROLE_OWNER;
            $plan[] = [
                'user_id' => (int) $member->user_id,
                'role' => $isLead ? 'lead' : 'member',
                'bps' => $isLead ? 10000 - $reserved : (int) $member->payout_bps,
                'name' => $member->user?->displayName() ?? 'Crew member',
            ];
        }

        return $plan;
    }

    /**
     * Split an amount by a payout plan. The last paid row absorbs the rounding
     * remainder, so the sum of the shares equals the input exactly.
     *
     * @param  list<array{user_id: int, role: string, bps: int, name?: string}>  $plan
     * @return list<array{user_id: int, role: string, bps: int, amount: int}>
     */
    public function splitAmount(int $amount, array $plan): array
    {
        if ($amount <= 0 || $plan === []) {
            return [];
        }

        $rows = array_values(array_filter($plan, fn (array $row) => (int) $row['bps'] > 0));

        if ($rows === []) {
            return [];
        }

        $totalBps = (int) array_sum(array_map(fn (array $row) => (int) $row['bps'], $rows));
        $shares = [];
        $allocated = 0;

        foreach ($rows as $index => $row) {
            $bps = (int) $row['bps'];
            $isLast = $index === count($rows) - 1;
            $share = $isLast
                ? $amount - $allocated
                : (int) floor($amount * $bps / max($totalBps, 1));

            $share = max(0, $share);
            $allocated += $share;

            $shares[] = [
                'user_id' => (int) $row['user_id'],
                'role' => (string) $row['role'],
                'bps' => $bps,
                'amount' => $share,
            ];
        }

        return $shares;
    }

    /**
     * Public crew directory.
     *
     * @param  array<string, mixed>  $filters
     * @return array{teams: Collection<int, JobTeam>, total: int, next_before_id: ?int}
     */
    public function search(array $filters, ?User $viewer = null): array
    {
        $limit = (int) ($filters['limit'] ?? config('atutu.jobs.teams.list_limit', 24));
        $limit = max(1, min(60, $limit));

        $query = JobTeam::query()
            ->public()
            ->with('owner')
            ->withCount([
                'activeMembers as members_count' => fn (Builder $query) => $query->where('is_public', true),
            ])
            ->when($viewer !== null, fn (Builder $query) => $query->withExists([
                'activeMembers as is_member' => fn (Builder $query) => $query->where('user_id', $viewer->id),
            ]));

        $this->applySearchFilters($query, $filters);

        $sort = (string) ($filters['sort'] ?? 'rating');

        match ($sort) {
            'newest' => $query->orderByDesc('id'),
            'earnings' => $query->orderByDesc('total_earnings')->orderByDesc('rating_avg')->orderByDesc('id'),
            'reviews' => $query->orderByDesc('reviews_count')->orderByDesc('rating_avg')->orderByDesc('id'),
            default => $query
                ->orderByDesc('rating_avg')
                ->orderByDesc('reviews_count')
                ->orderByDesc('completed_engagements')
                ->orderByDesc('id'),
        };

        $total = (clone $query)->count();

        if (isset($filters['before_id'])) {
            $query->where('id', '<', (int) $filters['before_id']);
        }

        $teams = $query->limit($limit)->get();

        return [
            'teams' => $teams,
            'total' => $total,
            'next_before_id' => $teams->count() === $limit ? $teams->last()?->id : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function applySearchFilters(Builder $query, array $filters): void
    {
        $term = isset($filters['q']) ? trim((string) $filters['q']) : '';

        if ($term !== '') {
            $like = '%'.addcslashes($term, '%_\\').'%';

            $query->where(function (Builder $query) use ($like): void {
                $query->where('name', 'like', $like)
                    ->orWhere('profession', 'like', $like)
                    ->orWhere('headline', 'like', $like)
                    ->orWhere('description', 'like', $like)
                    ->orWhere('about', 'like', $like)
                    ->orWhere('city', 'like', $like)
                    ->orWhere('service_area', 'like', $like);
            });
        }

        if (isset($filters['profession']) && trim((string) $filters['profession']) !== '') {
            $query->where('profession', 'like', '%'.addcslashes(trim((string) $filters['profession']), '%_\\').'%');
        }

        if (isset($filters['city']) && trim((string) $filters['city']) !== '') {
            $query->where('city', 'like', '%'.addcslashes(trim((string) $filters['city']), '%_\\').'%');
        }

        if (isset($filters['skill']) && trim((string) $filters['skill']) !== '') {
            $skill = '%'.addcslashes(Str::lower(trim((string) $filters['skill'])), '%_\\').'%';
            $wrapped = $query->getQuery()->grammar->wrap('skills');
            $query->whereRaw('lower('.$wrapped.') like ?', [$skill]);
        }

        if (! empty($filters['verified'])) {
            $query->where('is_verified', true);
        }

        if (! empty($filters['available'])) {
            $query->whereNotNull('availability');
        }

        if (isset($filters['min_rating']) && (float) $filters['min_rating'] > 0) {
            $query->where('rating_avg', '>=', (float) $filters['min_rating']);
        }

        if (isset($filters['country_code']) && trim((string) $filters['country_code']) !== '') {
            $query->where('country_code', strtoupper(trim((string) $filters['country_code'])));
        }
    }

    public function findPublic(string $slug): ?JobTeam
    {
        return JobTeam::query()
            ->public()
            ->where(function (Builder $query) use ($slug): void {
                $query->where('slug', $slug);

                if (ctype_digit($slug)) {
                    $query->orWhere('id', (int) $slug);
                }
            })
            ->with(['owner'])
            ->withCount(['activeMembers as members_count'])
            ->first();
    }

    public function verify(JobTeam $team, ?User $admin, bool $verified = true): JobTeam
    {
        $team->forceFill([
            'is_verified' => $verified,
            'verified_at' => $verified ? now() : null,
            'verified_by' => $verified ? $admin?->id : null,
        ])->save();

        if ($verified) {
            $this->notifications->notify(
                $team->owner_id,
                'job.team_verified',
                'Crew verified',
                $team->name.' is now a verified crew on Atutu.',
                ['team_id' => $team->id],
            );
        }

        return $team->refresh();
    }

    public function suspend(JobTeam $team, ?string $reason = null): JobTeam
    {
        $team->forceFill([
            'suspended_at' => now(),
            'suspension_reason' => $this->nullable($reason),
            'is_active' => false,
        ])->save();

        $this->notifications->notify(
            $team->owner_id,
            'job.team_suspended',
            'Crew suspended',
            $team->name.' was suspended'.($reason ? ': '.$reason : '.'),
            ['team_id' => $team->id],
        );

        return $team->refresh();
    }

    public function reactivate(JobTeam $team): JobTeam
    {
        $team->forceFill([
            'suspended_at' => null,
            'suspension_reason' => null,
            'is_active' => true,
        ])->save();

        $this->notifications->notify(
            $team->owner_id,
            'job.team_reactivated',
            'Crew reactivated',
            $team->name.' is active again.',
            ['team_id' => $team->id],
        );

        return $team->refresh();
    }

    public function recalculateRating(JobTeam $team): JobTeam
    {
        $reviews = $team->publishedReviews()->get(['rating']);

        $team->forceFill([
            'rating_avg' => $reviews->isEmpty() ? 0 : round((float) $reviews->avg('rating'), 2),
            'reviews_count' => $reviews->count(),
        ])->save();

        return $team;
    }

    private function teamHasOpenEngagements(JobTeam $team): bool
    {
        return JobTeamEngagement::query()
            ->where('team_id', $team->id)
            ->whereIn('status', [
                JobTeamEngagement::STATUS_ACCEPTED,
                JobTeamEngagement::STATUS_IN_PROGRESS,
            ])
            ->exists();
    }

    private function assertRateRange(JobTeam $team): void
    {
        if ($team->min_rate !== null && $team->max_rate !== null && $team->min_rate > $team->max_rate) {
            throw ValidationException::withMessages([
                'min_rate' => ['The minimum rate cannot be higher than the maximum rate.'],
            ]);
        }
    }

    /**
     * @return list<string>
     */
    public function normaliseList(mixed $values, int $max = 20, int $maxLength = 40): array
    {
        if (is_string($values)) {
            $values = preg_split('/[,;]+/', $values) ?: [];
        }

        if (! is_array($values)) {
            return [];
        }

        $normalised = [];
        $seen = [];

        foreach ($values as $value) {
            $value = trim((string) $value);

            if ($value === '' || mb_strlen($value) > $maxLength) {
                continue;
            }

            $key = Str::lower($value);

            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $normalised[] = $value;

            if (count($normalised) >= $max) {
                break;
            }
        }

        return $normalised;
    }

    /**
     * @return list<array{day: string, from: string, to: string}>
     */
    public function normaliseAvailability(mixed $availability): array
    {
        if (! is_array($availability)) {
            return [];
        }

        $normalised = [];

        foreach ($availability as $row) {
            if (! is_array($row)) {
                continue;
            }

            $day = Str::lower(trim((string) ($row['day'] ?? '')));

            if (! in_array($day, self::DAYS, true)) {
                continue;
            }

            $from = $this->time($row['from'] ?? null);
            $to = $this->time($row['to'] ?? null);

            if ($from === null || $to === null) {
                continue;
            }

            $normalised[$day] = ['day' => $day, 'from' => $from, 'to' => $to];
        }

        $ordered = [];

        foreach (self::DAYS as $day) {
            if (isset($normalised[$day])) {
                $ordered[] = $normalised[$day];
            }
        }

        return $ordered;
    }

    private function time(mixed $value): ?string
    {
        $value = trim((string) $value);

        if (preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', $value) !== 1) {
            return null;
        }

        return $value;
    }

    private function visibility(mixed $value): string
    {
        $value = strtolower(trim((string) $value));

        return in_array($value, [JobTeam::VISIBILITY_PUBLIC, JobTeam::VISIBILITY_UNLISTED], true)
            ? $value
            : JobTeam::VISIBILITY_PUBLIC;
    }

    private function countryCode(mixed $value): ?string
    {
        $value = strtoupper(trim((string) $value));

        return strlen($value) === 2 ? $value : null;
    }

    private function coordinate(mixed $value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }

        $value = (float) $value;

        return is_finite($value) ? $value : null;
    }

    private function money(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        return max(0, (int) $value);
    }

    private function nullable(mixed $value): ?string
    {
        $value = $value === null ? null : trim((string) $value);

        return $value === '' ? null : $value;
    }
}
