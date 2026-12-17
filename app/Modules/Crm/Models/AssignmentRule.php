<?php

namespace App\Modules\Crm\Models;

use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Support\BusinessSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A standing decision about who a fresh record belongs to.
 *
 * The rule is deliberately narrow: it looks at one field of the record, and if
 * that field says what the rule expects, the record is dealt out among a named
 * pool of seats. Anything cleverer — a queue that re-sorts itself nightly, a
 * pool that changes with the weather — is a different rule checked before this
 * one, because rules are read in order and the first that matches wins.
 *
 * `cursor` is the round-robin's memory and `assigned_count` is its ledger. Both
 * live on the row so a merchant can see, without asking a developer, that the
 * rule they wrote four months ago has handed out 212 leads and last did one on
 * a Tuesday.
 */
class AssignmentRule extends Model
{
    public const SUBJECT_LEAD = 'lead';

    public const SUBJECT_DEAL = 'deal';

    public const SUBJECTS = [
        self::SUBJECT_LEAD,
        self::SUBJECT_DEAL,
    ];

    public const STRATEGY_ROUND_ROBIN = 'round_robin';

    public const STRATEGY_LEAST_LOADED = 'least_loaded';

    public const STRATEGIES = [
        self::STRATEGY_ROUND_ROBIN,
        self::STRATEGY_LEAST_LOADED,
    ];

    public const OPERATOR_ANY = 'any';

    public const OPERATOR_IS = 'is';

    public const OPERATOR_IS_NOT = 'is_not';

    public const OPERATOR_IS_EMPTY = 'is_empty';

    public const OPERATORS = [
        self::OPERATOR_ANY,
        self::OPERATOR_IS,
        self::OPERATOR_IS_NOT,
        self::OPERATOR_IS_EMPTY,
    ];

    public const MAX_POOL = 40;

    protected $connection = BusinessSchema::CONNECTION;

    protected $table = 'crm_assignment_rules';

    protected $fillable = [
        'workspace_id',
        'subject',
        'name',
        'match_field',
        'match_operator',
        'match_value',
        'member_ids',
        'strategy',
        'max_open',
        'position',
        'cursor',
        'is_active',
        'assigned_count',
        'last_assigned_at',
    ];

    protected function casts(): array
    {
        return [
            'member_ids' => 'array',
            'max_open' => 'integer',
            'position' => 'integer',
            'cursor' => 'integer',
            'is_active' => 'boolean',
            'assigned_count' => 'integer',
            'last_assigned_at' => 'datetime',
        ];
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(SuiteWorkspace::class, 'workspace_id');
    }

    /**
     * @param  Builder<static>  $query
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /**
     * A rule with no field to look at accepts everything, which is what a shop
     * that simply splits its leads between its sellers writes.
     */
    public function matches(array $facts): bool
    {
        $field = (string) $this->match_field;

        if ($field === '' || $this->match_operator === self::OPERATOR_ANY) {
            return true;
        }

        $value = trim((string) ($facts[$field] ?? ''));
        $wanted = trim((string) $this->match_value);

        return match ($this->match_operator) {
            self::OPERATOR_IS_EMPTY => $value === '',
            self::OPERATOR_IS_NOT => $value === '' || mb_strtolower($value) !== mb_strtolower($wanted),
            default => $wanted !== '' && mb_strtolower($value) === mb_strtolower($wanted),
        };
    }
}
