<?php

namespace App\Modules\Crm\Models;

use App\Modules\Accounting\Models\Document;
use App\Modules\Accounting\Models\Party;
use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Support\BusinessSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Money in play: somebody, something, an amount and a stage.
 *
 * Closing a deal is not a ledger event. A won deal may bill — and billing writes
 * a document, which is the only way revenue reaches Books — so the pipeline can
 * be worked hard without the same ATT ever being counted twice.
 */
class Deal extends Model
{
    public const STATUS_OPEN = 'open';

    public const STATUS_WON = 'won';

    public const STATUS_LOST = 'lost';

    public const STATUSES = [
        self::STATUS_OPEN,
        self::STATUS_WON,
        self::STATUS_LOST,
    ];

    protected $connection = BusinessSchema::CONNECTION;

    protected $table = 'crm_deals';

    protected $fillable = [
        'workspace_id',
        'name',
        'pipeline_id',
        'stage_id',
        'lead_id',
        'party_id',
        'owner_member_id',
        'amount',
        'currency',
        'probability',
        'expected_close_on',
        'status',
        'lost_reason',
        'won_document_id',
        'notes',
        'closed_at',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'probability' => 'integer',
            'expected_close_on' => 'date',
            'closed_at' => 'datetime',
        ];
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(SuiteWorkspace::class, 'workspace_id');
    }

    public function pipeline(): BelongsTo
    {
        return $this->belongsTo(Pipeline::class, 'pipeline_id');
    }

    public function stage(): BelongsTo
    {
        return $this->belongsTo(Stage::class, 'stage_id');
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class, 'lead_id');
    }

    public function party(): BelongsTo
    {
        return $this->belongsTo(Party::class, 'party_id');
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(SuiteMember::class, 'owner_member_id');
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class, 'won_document_id');
    }

    public function activities(): HasMany
    {
        return $this->hasMany(Activity::class, 'deal_id');
    }

    public function scopeOpen(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_OPEN);
    }

    public function isOpen(): bool
    {
        return $this->status === self::STATUS_OPEN;
    }

    /**
     * What this deal is worth once the stage's odds are applied, in whole ATT.
     */
    public function weightedAmount(): int
    {
        return (int) floor((int) $this->amount * (int) $this->probability / 100);
    }
}
