<?php

declare(strict_types=1);

namespace App\Modules\Territory\Services;

use App\Modules\Territory\Models\GeoDivision;
use App\Modules\Territory\Models\TerritoryAgent;
use App\Modules\Users\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * How a hold on a territory is asked for, granted, and taken back.
 *
 * The rule the whole service exists to protect is the one the `exclusive_key` index
 * protects in the database: an exclusive hold means no other exclusive hold covers
 * that ground. The index can only compare identical `territory_id` values, so the
 * ladder — a state hold sitting above the townships inside it — is checked here, and
 * the index stays as the backstop for two approvals of the same township in the same
 * second, which no read-then-write in PHP can settle.
 */
class TerritoryAgentService
{
    /**
     * A person asks for ground that is not already promised to somebody else. The
     * answer they get before submitting has to be the same one the decision enforces,
     * or the form invites applications it will reject.
     *
     * @return list<GeoDivision>
     */
    public function openTerritories(string $search = ''): array
    {
        $taken = TerritoryAgent::query()
            ->live()
            ->where('kind', TerritoryAgent::KIND_EXCLUSIVE)
            ->pluck('territory_id')
            ->all();

        $blocked = [];

        foreach (array_unique($taken) as $territoryId) {
            foreach (GeoDivision::subtreeIds([(int) $territoryId]) as $down) {
                $blocked[$down] = true;
            }

            $row = GeoDivision::query()->find($territoryId);

            foreach ($row?->path() ?? [] as $ancestor) {
                $blocked[(int) $ancestor->id] = true;
            }
        }

        return GeoDivision::query()
            ->active()
            ->when($search !== '', fn ($query) => $query->where(fn ($inner) => $inner
                ->where('name', 'like', "%{$search}%")
                ->orWhere('name_local', 'like', "%{$search}%")))
            ->orderBy('name')
            ->get()
            ->reject(fn (GeoDivision $row): bool => isset($blocked[(int) $row->id]))
            ->values()
            ->all();
    }

    public function apply(User $user, GeoDivision $territory, string $kind, ?string $note): TerritoryAgent
    {
        $asked = TerritoryAgent::query()
            ->forUser($user->id)
            ->where('territory_id', $territory->id)
            ->where('kind', $kind)
            ->first();

        if ($asked !== null && $asked->status === TerritoryAgent::STATUS_PENDING) {
            throw ValidationException::withMessages([
                'territory_id' => ['This request is already with Atutu for review.'],
            ]);
        }

        if ($asked !== null && $asked->isLive()) {
            throw ValidationException::withMessages([
                'territory_id' => [$kind === TerritoryAgent::KIND_EXCLUSIVE
                    ? 'You already hold this territory.'
                    : 'You already work this territory as an associate.'],
            ]);
        }

        if ($kind === TerritoryAgent::KIND_EXCLUSIVE) {
            $this->guardExclusiveGround($territory, $asked);
        }

        // One row per person, territory and kind: a re-ask after a refusal, a lapse
        // or a suspension reopens the same application instead of stacking a second
        // decision history beside it.
        $application = $asked ?? TerritoryAgent::query()->make([
            'user_id' => $user->id,
            'territory_id' => $territory->id,
            'kind' => $kind,
        ]);

        $application->forceFill([
            'status' => TerritoryAgent::STATUS_PENDING,
            'application_note' => $note,
            'review_note' => null,
            'decided_by' => null,
            'decided_at' => null,
            'appointed_at' => null,
            'expires_at' => null,
            'requested_at' => now(),
        ])->save();

        return $application;
    }

    public function approve(TerritoryAgent $agent, User $admin, ?string $note, ?Carbon $expiresAt = null): TerritoryAgent
    {
        if ($agent->status !== TerritoryAgent::STATUS_PENDING) {
            throw ValidationException::withMessages([
                'status' => ['Only an application under review can be approved.'],
            ]);
        }

        $territory = $agent->territory ?? GeoDivision::query()->find($agent->territory_id);

        if ($territory === null) {
            throw ValidationException::withMessages([
                'territory_id' => ['That territory no longer exists. Approve against a current row.'],
            ]);
        }

        if ($agent->isExclusive()) {
            // Whatever else has run out, an expired holder must stop holding the lock
            // before the next person can take it, or the index refuses the newcomer.
            $this->releaseExpiredOn($territory);
            $this->guardExclusiveGround($territory, $agent);
        }

        $agent->forceFill([
            'status' => TerritoryAgent::STATUS_ACTIVE,
            'review_note' => $note,
            'decided_by' => $admin->id,
            'decided_at' => now(),
            'appointed_at' => now(),
            'expires_at' => $expiresAt,
        ]);

        try {
            $agent->save();
        } catch (QueryException $exception) {
            if (! $this->isDuplicateKey($exception)) {
                throw $exception;
            }

            throw ValidationException::withMessages([
                'territory_id' => ['Another appointment was confirmed for this territory first.'],
            ]);
        }

        return $agent;
    }

    public function reject(TerritoryAgent $agent, User $admin, ?string $note): TerritoryAgent
    {
        return $this->decide($agent, $admin, TerritoryAgent::STATUS_REJECTED, $note);
    }

    public function suspend(TerritoryAgent $agent, User $admin, ?string $note): TerritoryAgent
    {
        if (! $agent->isLive()) {
            throw ValidationException::withMessages([
                'status' => ['Only a live appointment can be suspended.'],
            ]);
        }

        return $this->decide($agent, $admin, TerritoryAgent::STATUS_SUSPENDED, $note);
    }

    public function reinstate(TerritoryAgent $agent, User $admin, ?string $note): TerritoryAgent
    {
        if ($agent->status !== TerritoryAgent::STATUS_SUSPENDED) {
            throw ValidationException::withMessages([
                'status' => ['Only a suspended appointment can be reinstated.'],
            ]);
        }

        if ($agent->isExclusive()) {
            $territory = $agent->territory ?? GeoDivision::query()->find($agent->territory_id);

            if ($territory !== null) {
                $this->guardExclusiveGround($territory, $agent);
            }
        }

        return $this->decide($agent, $admin, TerritoryAgent::STATUS_ACTIVE, $note);
    }

    /**
     * An appointment that has run out is recorded as expired, which also drops its
     * `exclusive_key` and opens the ground for the next holder.
     */
    public function releaseExpiredOn(GeoDivision $territory): int
    {
        $stale = TerritoryAgent::query()
            ->where('territory_id', $territory->id)
            ->where('kind', TerritoryAgent::KIND_EXCLUSIVE)
            ->where('status', TerritoryAgent::STATUS_ACTIVE)
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now())
            ->get();

        foreach ($stale as $agent) {
            $agent->forceFill(['status' => TerritoryAgent::STATUS_EXPIRED])->save();
        }

        return $stale->count();
    }

    /**
     * No live exclusive hold may cover the same ground from above or below, because
     * "အပိုင်စား" promises one representative to the merchants there, not two.
     */
    private function guardExclusiveGround(GeoDivision $territory, ?TerritoryAgent $self): void
    {
        $covered = GeoDivision::subtreeIds([(int) $territory->id]);

        foreach ($territory->path() as $ancestor) {
            $covered[] = (int) $ancestor->id;
        }

        $rival = TerritoryAgent::query()
            ->with(['user', 'territory'])
            ->live()
            ->where('kind', TerritoryAgent::KIND_EXCLUSIVE)
            ->whereIn('territory_id', array_unique($covered))
            ->when($self, fn ($query) => $query->whereKeyNot($self->id))
            ->orderBy('appointed_at')
            ->first();

        if ($rival === null) {
            return;
        }

        throw ValidationException::withMessages([
            'territory_id' => [sprintf(
                '%s is already the exclusive representative for %s, which covers this ground.',
                $rival->user?->displayName() ?? 'Another agent',
                $rival->territory?->fullName() ?? 'a wider territory',
            )],
        ]);
    }

    private function decide(TerritoryAgent $agent, User $admin, string $status, ?string $note): TerritoryAgent
    {
        $agent->forceFill([
            'status' => $status,
            'review_note' => $note,
            'decided_by' => $admin->id,
            'decided_at' => now(),
        ])->save();

        return $agent;
    }

    private function isDuplicateKey(QueryException $exception): bool
    {
        $message = $exception->getMessage();

        return str_contains($message, 'UNIQUE constraint failed')
            || str_contains($message, 'Duplicate entry')
            || str_contains($message, 'SQLSTATE[23000]');
    }
}
