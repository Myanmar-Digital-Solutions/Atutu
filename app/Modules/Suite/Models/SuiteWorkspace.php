<?php

namespace App\Modules\Suite\Models;

use App\Modules\MiniApps\Models\Business;
use App\Modules\Shared\Models\Concerns\KeepsPlatformConnection;
use App\Modules\Shop\Models\Vendor;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A company inside the suite: the tenant every suite record is keyed by.
 *
 * `business_id` is an optional link to the public directory profile, so a seller
 * can run one identity for both without their books becoming browsable.
 */
class SuiteWorkspace extends Model
{
    use KeepsPlatformConnection;

    public const STATUS_ACTIVE = 'active';

    public const STATUS_SUSPENDED = 'suspended';

    /**
     * What the platform may hold a workspace at. A workspace recorded as suspended
     * is refused by both suite gates, so the switch on the operator console is the
     * merchant's lock-out and not a label.
     *
     * @var list<string>
     */
    public const STATUSES = [self::STATUS_ACTIVE, self::STATUS_SUSPENDED];

    public const CATEGORIES = [
        'retail', 'wholesale', 'food', 'services', 'manufacturing', 'logistics',
        'construction', 'education', 'health', 'technology', 'media', 'finance', 'other',
    ];

    /**
     * The codes a workspace may keep its books in. A suite ledger converts
     * nothing, so the choice is only the label every amount in the workspace
     * carries — hence the directory's own list rather than a second one here.
     *
     * @var array<string, string>
     */
    public const CURRENCIES = Business::CURRENCIES;

    protected $table = 'suite_workspaces';

    protected $fillable = [
        'name',
        'slug',
        'category',
        'industry',
        'description',
        'phone',
        'email',
        'address',
        'website',
        'logo_url',
        'tax_registration_number',
        'currency',
        'timezone',
        'fiscal_month_start',
        'status',
        'owner_id',
        'business_id',
    ];

    protected function casts(): array
    {
        return [
            'fiscal_month_start' => 'integer',
        ];
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function directory(): BelongsTo
    {
        return $this->belongsTo(Business::class, 'business_id');
    }

    public function members(): HasMany
    {
        return $this->hasMany(SuiteMember::class, 'workspace_id');
    }

    public function settings(): HasMany
    {
        return $this->hasMany(SuiteSetting::class, 'workspace_id');
    }

    public function vendors(): BelongsToMany
    {
        return $this->belongsToMany(
            Vendor::class,
            'business_vendor',
            'business_id',
            'vendor_id',
        );
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_ACTIVE);
    }

    /**
     * Only an explicit suspension locks the tenant: a row written without a status,
     * which is what the backfill and the fixtures leave, is a workspace in business.
     */
    public function isSuspended(): bool
    {
        return $this->status === self::STATUS_SUSPENDED;
    }

    public function fiscalYearStartMonth(): int
    {
        return min(12, max(1, (int) $this->fiscal_month_start));
    }

    /**
     * What a workspace opens with when it has not chosen: the market price
     * currency, so a Myanmar shop keeps its books in kyat and reads them as Ks.
     */
    public static function defaultCurrency(): string
    {
        return strtoupper(trim((string) config('atutu.suite.currency', 'MMK')));
    }

    /**
     * Books are kept in the market price currency unless the workspace picked
     * its own; the wallet the money eventually lands in is always ATT.
     */
    public function currencyCode(): string
    {
        return strtoupper(trim((string) $this->currency)) ?: self::defaultCurrency();
    }
}
