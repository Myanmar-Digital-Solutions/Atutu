<?php

namespace App\Modules\Trade\Services;

use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Trade\Models\TradeOrganization;
use App\Modules\Trade\Models\TradeOrganizationMember;
use App\Modules\Trade\Models\TradeSupplierProfile;
use App\Modules\Users\Models\User;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class OrganizationService
{
    /**
     * @var list<string>
     */
    private const PROFILE_FIELDS = [
        'kind',
        'name',
        'legal_name',
        'country_code',
        'registration_no',
        'tax_id',
        'trade_license_no',
        'gov_agency_code',
        'gov_level',
        'established_year',
        'website',
        'logo_url',
        'description',
        'address',
        'city',
        'region',
        'postal_code',
        'contact_name',
        'contact_phone',
        'contact_email',
        'employee_count_band',
        'annual_revenue_band',
    ];

    /**
     * @var list<string>
     */
    private const SUPPLIER_FIELDS = [
        'business_type',
        'year_established',
        'factory_area_sqm',
        'employee_count',
        'production_lines',
        'main_markets',
        'certifications',
        'port_of_loading',
        'incoterms',
        'payment_terms',
        'lead_time_days',
        'sample_available',
        'oem_odm',
        'capabilities',
    ];

    public function __construct(
        private readonly TradeAuditService $audit,
        private readonly NotificationService $notifications,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function create(User $creator, array $attributes): TradeOrganization
    {
        return DB::transaction(function () use ($creator, $attributes): TradeOrganization {
            $organization = TradeOrganization::query()->create([
                ...Arr::only($attributes, self::PROFILE_FIELDS),
                'kind' => $attributes['kind'] ?? TradeOrganization::KIND_COMPANY,
                'country_code' => strtoupper((string) ($attributes['country_code'] ?? 'MM')),
                'slug' => $this->uniqueSlug((string) $attributes['name']),
                'verification_status' => TradeOrganization::VERIFICATION_UNVERIFIED,
                'tier' => TradeOrganization::TIER_STANDARD,
                'status' => TradeOrganization::STATUS_ACTIVE,
                'created_by' => $creator->id,
            ]);

            $organization->members()->create([
                'user_id' => $creator->id,
                'role' => TradeOrganizationMember::ROLE_OWNER,
                'status' => TradeOrganizationMember::STATUS_ACTIVE,
                'joined_at' => now(),
            ]);

            $this->audit->record(
                $organization,
                'organization.created',
                $creator,
                (int) $organization->id,
                null,
                $organization->status,
            );

            return $organization->refresh();
        });
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function update(User $actor, TradeOrganization $organization, array $attributes): TradeOrganization
    {
        $organization->fill(Arr::only($attributes, self::PROFILE_FIELDS));

        if (isset($attributes['country_code'])) {
            $organization->country_code = strtoupper((string) $attributes['country_code']);
        }

        $organization->save();

        $this->audit->record($organization, 'organization.updated', $actor, (int) $organization->id);

        return $organization->refresh();
    }

    public function addMember(
        User $actor,
        TradeOrganization $organization,
        int $userId,
        string $role = TradeOrganizationMember::ROLE_VIEWER,
        ?string $title = null,
    ): TradeOrganizationMember {
        $this->assertRole($role);

        $user = User::query()->whereKey($userId)->whereNull('deactivated_at')->first();

        if ($user === null) {
            throw ValidationException::withMessages([
                'user_id' => ['That user is not available.'],
            ]);
        }

        if ($organization->members()->where('user_id', $userId)->exists()) {
            throw ValidationException::withMessages([
                'user_id' => ['That user is already a member of this organization.'],
            ]);
        }

        $member = $organization->members()->create([
            'user_id' => $user->id,
            'role' => $role,
            'title' => $title,
            'status' => TradeOrganizationMember::STATUS_INVITED,
            'invited_by' => $actor->id,
            'invited_at' => now(),
        ]);

        $this->audit->record($member, 'organization.member_invited', $actor, (int) $organization->id, null, $member->status, null, [
            'user_id' => $user->id,
            'role' => $role,
        ]);

        $this->notifications->notify(
            $user->id,
            'trade.organization_invite',
            'Trade organization invitation',
            $actor->displayName().' invited you to join '.$organization->name.'.',
            [
                'trade_organization_id' => $organization->id,
                'trade_organization_member_id' => $member->id,
            ],
        );

        return $member->load(['user', 'organization']);
    }

    public function acceptInvitation(User $user, TradeOrganizationMember $member): TradeOrganizationMember
    {
        if ($member->user_id !== $user->id) {
            abort(403);
        }

        if ($member->status !== TradeOrganizationMember::STATUS_INVITED) {
            throw ValidationException::withMessages([
                'member' => ['This invitation is no longer open.'],
            ]);
        }

        $member->forceFill([
            'status' => TradeOrganizationMember::STATUS_ACTIVE,
            'joined_at' => now(),
        ])->save();

        $this->audit->record($member, 'organization.member_joined', $user, (int) $member->organization_id, TradeOrganizationMember::STATUS_INVITED, $member->status);

        return $member->refresh();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function updateMember(
        User $actor,
        TradeOrganization $organization,
        TradeOrganizationMember $member,
        array $attributes,
    ): TradeOrganizationMember {
        if ((int) $member->organization_id !== (int) $organization->id) {
            abort(404);
        }

        if (isset($attributes['role'])) {
            $role = (string) $attributes['role'];
            $this->assertRole($role);

            if ($member->role === TradeOrganizationMember::ROLE_OWNER && $role !== TradeOrganizationMember::ROLE_OWNER) {
                $this->guardLastOwner($organization);
            }

            $member->role = $role;
        }

        if (isset($attributes['title'])) {
            $member->title = $attributes['title'];
        }

        if (isset($attributes['capabilities']) && is_array($attributes['capabilities'])) {
            $member->capabilities = $attributes['capabilities'];
        }

        if (isset($attributes['status'])) {
            $status = (string) $attributes['status'];

            if (! in_array($status, TradeOrganizationMember::STATUSES, true)) {
                throw ValidationException::withMessages([
                    'status' => ['Choose a valid member status.'],
                ]);
            }

            if ($status !== TradeOrganizationMember::STATUS_ACTIVE && $member->role === TradeOrganizationMember::ROLE_OWNER) {
                $this->guardLastOwner($organization);
            }

            $member->status = $status;
        }

        $member->save();

        $this->audit->record($member, 'organization.member_updated', $actor, (int) $organization->id, null, $member->status, null, [
            'role' => $member->role,
        ]);

        return $member->refresh()->load('user');
    }

    public function removeMember(
        User $actor,
        TradeOrganization $organization,
        TradeOrganizationMember $member,
    ): TradeOrganizationMember {
        if ((int) $member->organization_id !== (int) $organization->id) {
            abort(404);
        }

        if ($member->role === TradeOrganizationMember::ROLE_OWNER) {
            $this->guardLastOwner($organization);
        }

        $member->forceFill(['status' => TradeOrganizationMember::STATUS_REMOVED])->save();

        $this->audit->record($member, 'organization.member_removed', $actor, (int) $organization->id, null, $member->status);

        return $member->refresh();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function upsertSupplierProfile(
        User $actor,
        TradeOrganization $organization,
        array $attributes,
    ): TradeSupplierProfile {
        if (isset($attributes['business_type'])
            && ! in_array($attributes['business_type'], TradeSupplierProfile::TYPES, true)) {
            throw ValidationException::withMessages([
                'business_type' => ['Choose a valid supplier business type.'],
            ]);
        }

        $profile = $organization->supplierProfile()->firstOrNew();

        $profile->fill([
            ...Arr::only($attributes, self::SUPPLIER_FIELDS),
            'organization_id' => $organization->id,
        ]);

        $profile->save();

        $this->audit->record($profile, 'organization.supplier_profile_updated', $actor, (int) $organization->id);

        return $profile->refresh();
    }

    private function guardLastOwner(TradeOrganization $organization): void
    {
        $owners = $organization->members()
            ->where('role', TradeOrganizationMember::ROLE_OWNER)
            ->where('status', TradeOrganizationMember::STATUS_ACTIVE)
            ->count();

        if ($owners <= 1) {
            throw ValidationException::withMessages([
                'role' => ['An organization must keep at least one active owner.'],
            ]);
        }
    }

    private function assertRole(string $role): void
    {
        if (! in_array($role, TradeOrganizationMember::ROLES, true)) {
            throw ValidationException::withMessages([
                'role' => ['Choose a valid organization role.'],
            ]);
        }
    }

    private function uniqueSlug(string $name): string
    {
        $base = Str::slug($name);
        $base = $base === '' ? 'organization' : $base;

        $slug = $base;
        $suffix = 2;

        while (TradeOrganization::query()->where('slug', $slug)->exists()) {
            $slug = $base.'-'.$suffix;
            $suffix++;
        }

        return $slug;
    }
}
