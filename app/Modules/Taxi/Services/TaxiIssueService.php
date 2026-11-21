<?php

namespace App\Modules\Taxi\Services;

use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Taxi\Models\TaxiRide;
use App\Modules\Taxi\Models\TaxiRideIssue;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;

class TaxiIssueService
{
    public function __construct(private readonly NotificationService $notifications) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(User $user, TaxiRide $ride, array $data): TaxiRideIssue
    {
        $driverUserId = $ride->driver?->user_id;
        $isRider = (int) $ride->rider_id === (int) $user->id;
        $isDriver = $driverUserId !== null && (int) $driverUserId === (int) $user->id;

        if (! $isRider && ! $isDriver) {
            throw ValidationException::withMessages([
                'ride' => ['You can only report an issue on a ride you took part in.'],
            ]);
        }

        if (in_array($ride->status, [TaxiRide::STATUS_SCHEDULED, TaxiRide::STATUS_SEARCHING], true)) {
            throw ValidationException::withMessages([
                'ride' => ['Support issues can be raised once a driver is assigned.'],
            ]);
        }

        $max = max(1, (int) config('atutu.taxi.issues.max_open_per_ride', 3));
        $open = TaxiRideIssue::query()
            ->where('ride_id', $ride->id)
            ->where('user_id', $user->id)
            ->whereIn('status', [TaxiRideIssue::STATUS_OPEN, TaxiRideIssue::STATUS_IN_REVIEW])
            ->count();

        if ($open >= $max) {
            throw ValidationException::withMessages([
                'issue' => ['You already have open reports on this ride. Our team will follow up.'],
            ]);
        }

        $issue = TaxiRideIssue::query()->create([
            'ride_id' => $ride->id,
            'user_id' => $user->id,
            'type' => (string) $data['type'],
            'subject' => trim((string) $data['subject']),
            'description' => trim((string) $data['description']),
            'status' => TaxiRideIssue::STATUS_OPEN,
            'metadata' => [
                'role' => $isRider ? 'rider' : 'driver',
                'ride_code' => $ride->code,
            ],
        ]);

        $ride->events()->create([
            'actor_id' => $user->id,
            'type' => 'issue_reported',
            'message' => 'A '.str_replace('_', ' ', $issue->type).' issue was reported.',
            'data' => ['issue_id' => $issue->id],
        ]);

        $this->notifications->notifyAdmins(
            'taxi.issue',
            'New taxi support issue',
            $issue->subject,
            [
                'issue_id' => $issue->id,
                'ride_id' => $ride->id,
                'ride_code' => $ride->code,
                'type' => $issue->type,
            ],
        );

        return $issue->fresh(['ride']);
    }

    /**
     * @return Collection<int, TaxiRideIssue>
     */
    public function forUser(User $user, int $limit = 30): Collection
    {
        return TaxiRideIssue::query()
            ->with(['ride'])
            ->where('user_id', $user->id)
            ->latest('id')
            ->limit(max(1, min(100, $limit)))
            ->get();
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Collection<int, TaxiRideIssue>
     */
    public function adminList(array $filters = [], int $limit = 50): Collection
    {
        return TaxiRideIssue::query()
            ->with(['ride', 'user'])
            ->when(
                isset($filters['status']) && $filters['status'] !== 'all',
                fn ($query) => $query->where('status', $filters['status']),
            )
            ->when(
                isset($filters['type']) && $filters['type'] !== 'all',
                fn ($query) => $query->where('type', $filters['type']),
            )
            ->latest('id')
            ->limit(max(1, min(200, $limit)))
            ->get();
    }

    public function resolve(
        User $admin,
        TaxiRideIssue $issue,
        string $status,
        ?string $resolution,
    ): TaxiRideIssue {
        if (! in_array($status, [
            TaxiRideIssue::STATUS_IN_REVIEW,
            TaxiRideIssue::STATUS_RESOLVED,
            TaxiRideIssue::STATUS_REJECTED,
        ], true)) {
            throw ValidationException::withMessages([
                'status' => ['Choose in_review, resolved or rejected.'],
            ]);
        }

        $issue->forceFill([
            'status' => $status,
            'resolution' => $resolution !== null && trim($resolution) !== '' ? trim($resolution) : $issue->resolution,
            'resolved_by' => in_array($status, [TaxiRideIssue::STATUS_RESOLVED, TaxiRideIssue::STATUS_REJECTED], true)
                ? $admin->id
                : null,
            'resolved_at' => in_array($status, [TaxiRideIssue::STATUS_RESOLVED, TaxiRideIssue::STATUS_REJECTED], true)
                ? now()
                : null,
        ])->save();

        if (in_array($status, [TaxiRideIssue::STATUS_RESOLVED, TaxiRideIssue::STATUS_REJECTED], true)) {
            $this->notifications->notify(
                (int) $issue->user_id,
                'taxi.issue_updated',
                'Support issue '.$status,
                $resolution !== null && trim($resolution) !== ''
                    ? trim($resolution)
                    : 'Our team has updated your taxi support issue.',
                ['issue_id' => $issue->id, 'ride_id' => $issue->ride_id, 'status' => $status],
            );
        }

        return $issue->fresh(['ride', 'user']);
    }

    /**
     * @return array<string, mixed>
     */
    public function payload(TaxiRideIssue $issue): array
    {
        return [
            'id' => $issue->id,
            'ride_id' => $issue->ride_id,
            'ride_code' => $issue->ride?->code,
            'type' => $issue->type,
            'subject' => $issue->subject,
            'description' => $issue->description,
            'status' => $issue->status,
            'resolution' => $issue->resolution,
            'created_at' => optional($issue->created_at)->toIso8601String(),
            'resolved_at' => optional($issue->resolved_at)->toIso8601String(),
        ];
    }
}
