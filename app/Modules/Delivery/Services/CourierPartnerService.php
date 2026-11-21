<?php

namespace App\Modules\Delivery\Services;

use App\Modules\Delivery\Models\CourierPartner;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Shop\Models\Vendor;
use App\Modules\Users\Models\User;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class CourierPartnerService
{
    public function __construct(private readonly NotificationService $notifications) {}

    public function forUser(User $user): ?CourierPartner
    {
        return CourierPartner::query()->where('user_id', $user->id)->first();
    }

    public function activeVendor(User $user): ?Vendor
    {
        $vendor = $user->vendor()->first();

        return $vendor !== null && $vendor->isActive() ? $vendor : null;
    }

    /**
     * @return array<string, mixed>
     */
    public function defaults(): array
    {
        return (array) config('delivery.courier_defaults', []);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function apply(User $user, array $input): CourierPartner
    {
        $vendor = $this->activeVendor($user);

        if ($vendor === null) {
            abort(403, 'An active business profile is required before you can join as a courier partner.');
        }

        $existing = $this->forUser($user);

        if ($existing !== null && $existing->status === CourierPartner::STATUS_ACTIVE) {
            abort(409, 'You are already an active courier partner.');
        }

        if ($existing !== null && $existing->status === CourierPartner::STATUS_SUSPENDED) {
            abort(409, 'Your courier partner account is suspended. Contact support to reactivate it.');
        }

        $defaults = $this->defaults();

        return DB::transaction(function () use ($user, $vendor, $existing, $input, $defaults): CourierPartner {
            $partner = $existing ?? new CourierPartner(['user_id' => $user->id]);

            $partner->fill([
                'vendor_id' => $vendor->id,
                'name' => $input['name'],
                'tagline' => $input['tagline'] ?? null,
                'phone' => $input['phone'],
                'color' => $input['color'] ?? $defaults['color'] ?? '#0d9488',
                'base_fee' => $input['base_fee'] ?? $defaults['base_fee'] ?? 2500,
                'per_kg' => $input['per_kg'] ?? $defaults['per_kg'] ?? 600,
                'per_km' => $input['per_km'] ?? $defaults['per_km'] ?? 220,
                'status' => CourierPartner::STATUS_PENDING,
                'review_note' => null,
                'reviewed_by' => null,
                'reviewed_at' => null,
            ])->save();

            return $partner->fresh(['vendor', 'user']);
        });
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function updateProfile(CourierPartner $partner, array $input): CourierPartner
    {
        if (! in_array($partner->status, [CourierPartner::STATUS_PENDING, CourierPartner::STATUS_ACTIVE], true)) {
            abort(422, 'Only pending or active courier partners can update their profile.');
        }

        $partner->fill(Arr::only($input, [
            'name',
            'tagline',
            'phone',
            'color',
            'base_fee',
            'per_kg',
            'per_km',
        ]))->save();

        return $partner->fresh(['vendor', 'user']);
    }

    public function review(CourierPartner $partner, User $admin, string $action, ?string $note = null): CourierPartner
    {
        if (in_array($action, ['approve', 'reactivate'], true)) {
            if (! $partner->vendor?->isActive()) {
                abort(422, 'This partner\'s business profile is not active. Activate the business profile first.');
            }

            $status = CourierPartner::STATUS_ACTIVE;
        } elseif ($action === 'reject') {
            $status = CourierPartner::STATUS_REJECTED;
        } else {
            $status = CourierPartner::STATUS_SUSPENDED;
        }

        $partner->forceFill([
            'status' => $status,
            'review_note' => $status === CourierPartner::STATUS_REJECTED ? $note : null,
            'reviewed_by' => $admin->id,
            'reviewed_at' => now(),
        ])->save();

        $partner->loadMissing('user');
        $this->notify($partner, $status, $note);

        return $partner->fresh(['user', 'vendor']);
    }

    private function notify(CourierPartner $partner, string $status, ?string $note): void
    {
        if ($partner->user === null) {
            return;
        }

        [$type, $title, $body] = match ($status) {
            CourierPartner::STATUS_ACTIVE => [
                'courier.partner_approved',
                'You are a courier partner',
                'Your courier partner profile is live. Customers can now book you for deliveries.',
            ],
            CourierPartner::STATUS_REJECTED => [
                'courier.partner_rejected',
                'Your courier partner profile needs changes',
                $note ?: 'Review your courier partner application and resubmit it.',
            ],
            default => [
                'courier.partner_suspended',
                'Your courier partner profile is suspended',
                $note ?: 'Your courier partner profile is no longer accepting deliveries.',
            ],
        };

        $this->notifications->notify($partner->user, $type, $title, $body, [
            'courier_partner_id' => $partner->id,
        ]);
    }
}
