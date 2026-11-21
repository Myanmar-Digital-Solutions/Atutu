<?php

namespace App\Modules\Trade\Models;

use App\Modules\MiniApps\Models\Business;
use App\Modules\Shop\Models\Vendor;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class TradeOrganization extends Model
{
    public const KIND_COMPANY = 'company';

    public const KIND_GOVERNMENT = 'government';

    public const KIND_NGO = 'ngo';

    public const KIND_INDIVIDUAL = 'individual';

    public const KINDS = [
        self::KIND_COMPANY,
        self::KIND_GOVERNMENT,
        self::KIND_NGO,
        self::KIND_INDIVIDUAL,
    ];

    public const VERIFICATION_UNVERIFIED = 'unverified';

    public const VERIFICATION_PENDING = 'pending';

    public const VERIFICATION_VERIFIED = 'verified';

    public const VERIFICATION_REJECTED = 'rejected';

    public const VERIFICATION_EXPIRED = 'expired';

    public const VERIFICATION_SUSPENDED = 'suspended';

    public const VERIFICATION_STATUSES = [
        self::VERIFICATION_UNVERIFIED,
        self::VERIFICATION_PENDING,
        self::VERIFICATION_VERIFIED,
        self::VERIFICATION_REJECTED,
        self::VERIFICATION_EXPIRED,
        self::VERIFICATION_SUSPENDED,
    ];

    public const TIER_STANDARD = 'standard';

    public const TIER_VERIFIED = 'verified';

    public const TIER_GOLD = 'gold';

    public const TIER_GOVERNMENT = 'government';

    public const TIERS = [
        self::TIER_STANDARD,
        self::TIER_VERIFIED,
        self::TIER_GOLD,
        self::TIER_GOVERNMENT,
    ];

    public const STATUS_ACTIVE = 'active';

    public const STATUS_SUSPENDED = 'suspended';

    public const STATUS_CLOSED = 'closed';

    public const STATUSES = [
        self::STATUS_ACTIVE,
        self::STATUS_SUSPENDED,
        self::STATUS_CLOSED,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'kind',
        'name',
        'legal_name',
        'slug',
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
        'verification_status',
        'verified_at',
        'verification_expires_at',
        'tier',
        'status',
        'commission_bps_override',
        'require_order_approval',
        'rating_avg',
        'rating_count',
        'orders_count',
        'response_rate_bps',
        'business_id',
        'vendor_id',
        'created_by',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'established_year' => 'integer',
            'verified_at' => 'datetime',
            'verification_expires_at' => 'datetime',
            'require_order_approval' => 'boolean',
            'rating_avg' => 'float',
            'rating_count' => 'integer',
            'orders_count' => 'integer',
            'commission_bps_override' => 'integer',
            'response_rate_bps' => 'integer',
        ];
    }

    public function members(): HasMany
    {
        return $this->hasMany(TradeOrganizationMember::class, 'organization_id');
    }

    public function activeMembers(): HasMany
    {
        return $this->members()->where('status', TradeOrganizationMember::STATUS_ACTIVE);
    }

    public function verifications(): HasMany
    {
        return $this->hasMany(TradeVerification::class, 'organization_id')->latest('id');
    }

    public function supplierProfile(): HasOne
    {
        return $this->hasOne(TradeSupplierProfile::class, 'organization_id');
    }

    public function products(): HasMany
    {
        return $this->hasMany(TradeProduct::class, 'organization_id');
    }

    public function rfqs(): HasMany
    {
        return $this->hasMany(TradeRfq::class, 'buyer_org_id');
    }

    public function quotes(): HasMany
    {
        return $this->hasMany(TradeQuote::class, 'supplier_org_id');
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class, 'business_id');
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class, 'vendor_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function isVerified(): bool
    {
        return $this->verification_status === self::VERIFICATION_VERIFIED
            && ($this->verification_expires_at === null || $this->verification_expires_at->isFuture());
    }

    public function canTrade(): bool
    {
        return $this->status === self::STATUS_ACTIVE && $this->isVerified();
    }

    /**
     * Directory-facing completeness of the public supplier profile. Only
     * fields buyers can see are scored, so hiding private KYB data never
     * lowers the score.
     *
     * @return array{score: int, missing: list<string>}
     */
    public function supplierProfileCompleteness(): array
    {
        $profile = $this->relationLoaded('supplierProfile')
            ? $this->supplierProfile
            : $this->supplierProfile()->first();

        $checks = [
            'name' => filled($this->name),
            'description' => filled($this->description),
            'country_code' => filled($this->country_code),
            'city' => filled($this->city),
            'logo_url' => filled($this->logo_url),
            'website' => filled($this->website),
            'established_year' => $this->established_year !== null,
            'employee_count_band' => filled($this->employee_count_band),
            'business_type' => $profile?->business_type !== null,
            'main_markets' => ! empty($profile?->main_markets),
            'certifications' => ! empty($profile?->certifications),
            'port_of_loading' => filled($profile?->port_of_loading),
            'incoterms' => ! empty($profile?->incoterms),
            'payment_terms' => ! empty($profile?->payment_terms),
            'lead_time_days' => $profile?->lead_time_days !== null,
            'capabilities' => filled($profile?->capabilities),
        ];

        $missing = array_keys(array_filter($checks, fn (bool $filled) => ! $filled));

        return [
            'score' => (int) round(((count($checks) - count($missing)) / count($checks)) * 100),
            'missing' => array_values($missing),
        ];
    }

    public function roleFor(User $user): ?string
    {
        if ($this->relationLoaded('members')) {
            $member = $this->members->firstWhere('user_id', $user->id);

            return $member?->status === TradeOrganizationMember::STATUS_ACTIVE ? $member->role : null;
        }

        return $this->activeMembers()->where('user_id', $user->id)->value('role');
    }

    public function memberFor(User $user): ?TradeOrganizationMember
    {
        if ($this->relationLoaded('members')) {
            return $this->members->firstWhere('user_id', $user->id);
        }

        return $this->members()->where('user_id', $user->id)->first();
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_ACTIVE);
    }

    public function scopeVerified(Builder $query): Builder
    {
        return $query->where('verification_status', self::VERIFICATION_VERIFIED)
            ->where(fn (Builder $query) => $query
                ->whereNull('verification_expires_at')
                ->orWhere('verification_expires_at', '>=', now()));
    }
}
