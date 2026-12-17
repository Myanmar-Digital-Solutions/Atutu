<?php

namespace App\Modules\Accounting\Models;

use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Support\BusinessSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One thing that happened to a document outside the ledger.
 *
 * Append-only on purpose: what was sent, to whom and whether the mail server
 * took it is evidence, and evidence that can be edited is worth nothing in a
 * dispute. A failed send is recorded like a successful one — the absence of a
 * message is exactly what an argument about late payment turns on.
 */
class DocumentEvent extends Model
{
    public const KIND_ISSUED = 'issued';

    public const KIND_SENT = 'sent';

    public const KIND_REMINDED = 'reminded';

    public const KIND_VIEWED = 'viewed';

    public const KIND_PRINTED = 'printed';

    public const KIND_PAID = 'paid';

    public const KIND_VOIDED = 'voided';

    public const KINDS = [
        self::KIND_ISSUED,
        self::KIND_SENT,
        self::KIND_REMINDED,
        self::KIND_VIEWED,
        self::KIND_PRINTED,
        self::KIND_PAID,
        self::KIND_VOIDED,
    ];

    public const CHANNEL_DESK = 'desk';

    public const CHANNEL_EMAIL = 'email';

    public const CHANNEL_PORTAL = 'portal';

    public const CHANNEL_PRINT = 'print';

    public const CHANNELS = [
        self::CHANNEL_DESK,
        self::CHANNEL_EMAIL,
        self::CHANNEL_PORTAL,
        self::CHANNEL_PRINT,
    ];

    public const STATUS_SENT = 'sent';

    public const STATUS_PENDING = 'pending';

    public const STATUS_FAILED = 'failed';

    public const STATUSES = [self::STATUS_SENT, self::STATUS_PENDING, self::STATUS_FAILED];

    protected $connection = BusinessSchema::CONNECTION;

    protected $table = 'accounting_document_events';

    protected $fillable = [
        'workspace_id',
        'document_id',
        'template_id',
        'kind',
        'channel',
        'to',
        'subject',
        'body',
        'status',
        'error',
        'created_by',
        'sent_at',
    ];

    protected function casts(): array
    {
        return [
            'sent_at' => 'datetime',
        ];
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(SuiteWorkspace::class, 'workspace_id');
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class, 'document_id');
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(DocumentTemplate::class, 'template_id');
    }

    /**
     * The messages a person should read first: the ones that left the building.
     */
    public function scopeOutbound(Builder $query): Builder
    {
        return $query->whereIn('channel', [self::CHANNEL_EMAIL, self::CHANNEL_PORTAL]);
    }

    public function isFailure(): bool
    {
        return $this->status === self::STATUS_FAILED;
    }
}
