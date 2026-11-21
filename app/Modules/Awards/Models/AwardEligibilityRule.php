<?php

namespace App\Modules\Awards\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A published eligibility condition, evaluated the same way for every member.
 *
 * Rules are rows rather than `if` statements in a controller for one reason: an award that
 * cannot show the rule it applied, to whom, and when, is not an award. Each rule resolves at
 * the narrowest scope that names it — global, then vertical, then edition, then category —
 * so a category can raise a bar without anybody editing code, and every member inside that
 * category still meets the identical bar.
 *
 * The set a member met is copied into `award_applications.eligibility_snapshot` at filing,
 * so editing a rule mid-season changes the next filing and never rewrites the last decision.
 */
class AwardEligibilityRule extends Model
{
    public const SCOPE_GLOBAL = 'global';

    public const SCOPE_VERTICAL = 'vertical';

    public const SCOPE_EDITION = 'edition';

    public const SCOPE_CATEGORY = 'category';

    public const SCOPES = [
        self::SCOPE_GLOBAL,
        self::SCOPE_VERTICAL,
        self::SCOPE_EDITION,
        self::SCOPE_CATEGORY,
    ];

    /** Narrowest wins, so a category override beats a platform-wide floor. */
    public const SCOPE_PRECEDENCE = [
        self::SCOPE_CATEGORY,
        self::SCOPE_EDITION,
        self::SCOPE_VERTICAL,
        self::SCOPE_GLOBAL,
    ];

    public const CMP_MIN = 'min';

    public const CMP_MAX = 'max';

    public const CMP_EQUALS = 'equals';

    public const CMP_ONE_OF = 'one_of';

    public const CMP_REQUIRES = 'requires';

    public const CMP_BEFORE = 'before';

    public const CMP_AFTER = 'after';

    public const COMPARATORS = [
        self::CMP_MIN,
        self::CMP_MAX,
        self::CMP_EQUALS,
        self::CMP_ONE_OF,
        self::CMP_REQUIRES,
        self::CMP_BEFORE,
        self::CMP_AFTER,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'scope',
        'vertical',
        'award_edition_id',
        'award_category_id',
        'rule_key',
        'comparator',
        'value',
        'message',
        'blocking',
        'active',
        'position',
        'created_by',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'value' => 'array',
            'blocking' => 'boolean',
            'active' => 'boolean',
            'position' => 'integer',
        ];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(AwardCategory::class, 'award_category_id');
    }

    public function edition(): BelongsTo
    {
        return $this->belongsTo(AwardEdition::class, 'award_edition_id');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('active', true);
    }

    /**
     * Two rules carrying the same key are not a hierarchy, they are an accident. The
     * narrower scope answers and the broader one is discarded, so the outcome never depends
     * on which row the database happened to read first.
     */
    public function supersedes(string $existingScope): bool
    {
        return array_search($this->scope, self::SCOPE_PRECEDENCE, true)
            < array_search($existingScope, self::SCOPE_PRECEDENCE, true);
    }

    public function label(): string
    {
        return trim((string) ($this->message ?: str_replace('_', ' ', $this->rule_key)));
    }
}
