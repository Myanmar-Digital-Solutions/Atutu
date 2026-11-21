<?php

namespace App\Modules\Simulation\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line of a citizen's life journal — including the choices they declined.
 *
 * Skips are written for the same reason an engine log keeps its cache misses: an
 * empty hour can mean "nothing was urgent" or "the shop had no stock", and only a
 * recorded refusal distinguishes them. Rows are the audit trail that ties every
 * simulated amount back to a real entity in a real module.
 */
class SimAction extends Model
{
    public const OUTCOME_ACTED = 'acted';

    public const OUTCOME_SKIPPED = 'skipped';

    public const OUTCOME_FAILED = 'failed';

    public const CATEGORY_WORK = 'work';

    public const CATEGORY_FOOD = 'food';

    public const CATEGORY_HOUSING = 'housing';

    public const CATEGORY_LEISURE = 'leisure';

    public const CATEGORY_SOCIAL = 'social';

    public const CATEGORY_ERRAND = 'errand';

    /**
     * @var list<string>
     */
    public const CATEGORIES = [
        self::CATEGORY_WORK,
        self::CATEGORY_FOOD,
        self::CATEGORY_HOUSING,
        self::CATEGORY_LEISURE,
        self::CATEGORY_SOCIAL,
        self::CATEGORY_ERRAND,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'citizen_id',
        'run_id',
        'category',
        'action_key',
        'module',
        'outcome',
        'title',
        'narrative',
        'amount',
        'currency',
        'entity_type',
        'entity_id',
        'counterparty_user_id',
        'score',
        'duration_minutes',
        'needs',
        'metadata',
        'error',
        'sim_at',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'score' => 'float',
            'duration_minutes' => 'integer',
            'needs' => 'array',
            'metadata' => 'array',
            'sim_at' => 'datetime',
        ];
    }

    public function citizen(): BelongsTo
    {
        return $this->belongsTo(SimCitizen::class, 'citizen_id');
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(SimRun::class);
    }

    public function counterparty(): BelongsTo
    {
        return $this->belongsTo(User::class, 'counterparty_user_id');
    }

    public function scopeRecentFirst(Builder $query): void
    {
        $query->orderByDesc('sim_at')->orderByDesc('id');
    }

    public function isMoneyOut(): bool
    {
        return $this->amount < 0;
    }
}
