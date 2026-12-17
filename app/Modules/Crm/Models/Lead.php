<?php

namespace App\Modules\Crm\Models;

use App\Modules\Accounting\Models\Party;
use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Support\BusinessSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A name that might become a customer.
 *
 * A lead is the only place an unqualified stranger is kept: it is not a contact,
 * has no balance and cannot be invoiced. Converting it is the moment the Books
 * party list gains a row, and that moment is recorded rather than repeated.
 *
 * `STATUSES` and `SOURCES` are the defaults a workspace that has configured
 * nothing falls back to. A workspace that has configured them reads them from
 * crm_lead_statuses / crm_lead_sources — see LeadConfigService — so the constants
 * are the floor of the vocabulary, not the whole of it.
 */
class Lead extends Model
{
    use SoftDeletes;

    public const STATUS_NEW = 'new';

    public const STATUS_CONTACTED = 'contacted';

    public const STATUS_QUALIFIED = 'qualified';

    public const STATUS_UNQUALIFIED = 'unqualified';

    public const STATUS_DUPLICATE = 'duplicate';

    public const STATUS_CONVERTED = 'converted';

    public const STATUSES = [
        self::STATUS_NEW,
        self::STATUS_CONTACTED,
        self::STATUS_QUALIFIED,
        self::STATUS_UNQUALIFIED,
        self::STATUS_DUPLICATE,
        self::STATUS_CONVERTED,
    ];

    /**
     * The statuses a funnel counts as still in play, before a workspace has said
     * otherwise: a duplicate, a lost cause and an already-converted name are not
     * work, and an unworked list that shows them makes every number on the
     * dashboard read better than it is.
     */
    public const WORKABLE_STATUSES = [
        self::STATUS_NEW,
        self::STATUS_CONTACTED,
        self::STATUS_QUALIFIED,
    ];

    public const SOURCES = [
        'website',
        'referral',
        'market',
        'social',
        'walk_in',
        'advertisement',
        'exhibition',
        'other',
    ];

    /**
     * The rating a seller gives a lead, in stars. Zero means nobody has looked at
     * it yet, which is not the same as one.
     */
    public const MAX_RATING = 5;

    protected $connection = BusinessSchema::CONNECTION;

    protected $table = 'crm_leads';

    protected $fillable = [
        'workspace_id',
        'number',
        'name',
        'first_name',
        'last_name',
        'company',
        'email',
        'phone',
        'mobile',
        'website',
        'source',
        'status',
        'industry',
        'country',
        'state',
        'city',
        'address',
        'rating',
        'score',
        'annual_revenue',
        'employees',
        'value',
        'currency',
        'notes',
        'owner_member_id',
        'party_id',
        'converted_at',
        'qualified_at',
        'converted_by',
        'duplicate_of_lead_id',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'value' => 'integer',
            'annual_revenue' => 'integer',
            'employees' => 'integer',
            'rating' => 'integer',
            'score' => 'integer',
            'converted_at' => 'datetime',
            'qualified_at' => 'datetime',
            'deleted_at' => 'datetime',
        ];
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(SuiteWorkspace::class, 'workspace_id');
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(SuiteMember::class, 'owner_member_id');
    }

    public function party(): BelongsTo
    {
        return $this->belongsTo(Party::class, 'party_id');
    }

    public function deals(): HasMany
    {
        return $this->hasMany(Deal::class, 'lead_id');
    }

    public function activities(): HasMany
    {
        return $this->hasMany(Activity::class, 'lead_id');
    }

    public function history(): HasMany
    {
        return $this->hasMany(LeadHistory::class, 'lead_id');
    }

    public function conversion(): HasOne
    {
        return $this->hasOne(LeadConversion::class, 'lead_id');
    }

    public function duplicateOf(): BelongsTo
    {
        return $this->belongsTo(self::class, 'duplicate_of_lead_id');
    }

    /**
     * Leads still being worked, or, when a workspace has arranged its own
     * statuses, the ones it marked as work.
     *
     * @param  list<string>|null  $workable
     */
    public function scopeWorkable(Builder $query, ?array $workable = null): Builder
    {
        return $query->whereIn('status', $workable === [] || $workable === null
            ? self::WORKABLE_STATUSES
            : $workable);
    }

    public function isConverted(): bool
    {
        return $this->status === self::STATUS_CONVERTED;
    }

    /**
     * The two halves a form collects, read back as the one name a list shows.
     *
     * A lead typed with only a first name is still a name, and a full name built
     * from halves keeps `name` — the column every relation, filter and payload
     * already reads — from disagreeing with what the seller entered.
     */
    public function fullName(): string
    {
        $parts = array_filter([(string) $this->first_name, (string) $this->last_name], static fn ($part) => $part !== '');

        return $parts === [] ? (string) $this->name : implode(' ', $parts);
    }
}
