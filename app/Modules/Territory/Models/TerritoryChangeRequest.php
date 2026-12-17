<?php

declare(strict_types=1);

namespace App\Modules\Territory\Models;

use App\Modules\Shared\Models\Concerns\KeepsPlatformConnection;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What an agent asked for instead of being allowed to do it themselves.
 *
 * A representative may keep their own book, and may not delete a listing or redraw a
 * township. That refusal is only defensible if it comes with the reason and a next
 * step, so every blocked action files this row: which guard stopped them
 * (`reason_code`), what the record looked like at the time
 * (`condition_snapshot` + `condition_note`), and what they wanted it to become
 * (`proposed_payload`). An admin then decides, and the decision — not the agent's
 * hope — is what changes the platform.
 *
 * `pending_key` is the same trick as `TerritoryAgent::$exclusive_key`: neither MySQL
 * nor SQLite has a partial unique index, so the row writes its own key while it is
 * still awaiting a decision and NULLs it once one lands. Two identical open requests
 * from the same person cannot both sit in the queue; the same merchant can be asked
 * about again after the first answer.
 */
class TerritoryChangeRequest extends Model
{
    use KeepsPlatformConnection;

    public const ACTION_EDIT = 'edit';

    public const ACTION_DELETE = 'delete';

    public const ACTION_CREATE = 'create';

    public const ACTION_MOVE = 'move';

    /**
     * @var list<string>
     */
    public const ACTIONS = [
        self::ACTION_EDIT,
        self::ACTION_DELETE,
        self::ACTION_CREATE,
        self::ACTION_MOVE,
    ];

    /**
     * @var array<string, string>
     */
    public const ACTION_LABELS = [
        self::ACTION_EDIT => 'Change the record',
        self::ACTION_DELETE => 'Remove the record',
        self::ACTION_CREATE => 'Add a record',
        self::ACTION_MOVE => 'Move it to another territory',
    ];

    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_NEEDS_INFO = 'needs_info';

    public const STATUS_WITHDRAWN = 'withdrawn';

    /**
     * What an admin may answer with. `withdrawn` is the agent's own word, not a
     * decision, and `pending` is the absence of one.
     *
     * @var list<string>
     */
    public const DECISIONS = [
        self::STATUS_APPROVED,
        self::STATUS_REJECTED,
        self::STATUS_NEEDS_INFO,
    ];

    /**
     * @var array<string, string>
     */
    public const STATUS_LABELS = [
        self::STATUS_PENDING => 'With Atutu',
        self::STATUS_APPROVED => 'Approved',
        self::STATUS_REJECTED => 'Refused',
        self::STATUS_NEEDS_INFO => 'More information asked',
        self::STATUS_WITHDRAWN => 'Withdrawn',
    ];

    public const ENTITY_BUSINESS = 'business';

    public const ENTITY_AREA = 'area';

    public const ENTITY_GEO_DIVISION = 'geo_division';

    public const ENTITY_LINK = 'territory_business_link';

    /**
     * @var list<string>
     */
    public const ENTITIES = [
        self::ENTITY_BUSINESS,
        self::ENTITY_AREA,
        self::ENTITY_GEO_DIVISION,
        self::ENTITY_LINK,
    ];

    /**
     * Why the platform stopped the agent, in the platform's own words.
     *
     * These are not categories someone invented for the screen. Each one names a guard
     * that already refuses the write, so a card can say what really blocked it and an
     * admin can see which rule the request is arguing with.
     *
     * @var array<string, array{label: string, local: string, what: string}>
     */
    public const REASONS = [
        'platform_owned' => [
            'label' => 'The platform owns this record',
            'local' => 'Platform က ပိုင်ဆိုင်သည်',
            'what' => 'A representative keeps their own book of facts, not the record itself.',
        ],
        'seller_owned' => [
            'label' => 'The listing belongs to its seller',
            'local' => 'စာရင်းသည် ရောင်းသူ၏ ပစ္စည်း',
            'what' => 'Only the account holder may change what the public sees about their shop.',
        ],
        'imported_field' => [
            'label' => 'Field comes from the map snapshot',
            'local' => 'မြေပုံ အချက်အလက်မှ တွဲဖက်လာသည်',
            'what' => 'Names and coordinates refreshed from OpenStreetMap are corrected at the platform.',
        ],
        'has_appointments' => [
            'label' => 'A representative holds this ground',
            'local' => 'ကိုယ်စားလှယ် တစ်ဦး ထားရှိနေသည်',
            'what' => 'An appointment rests on the territory row it is made against.',
        ],
        'exclusive_ground' => [
            'label' => 'Exclusive ground is already promised',
            'local' => 'အပိုင်စား နယ်မြေ သတ်မှတ်ပြီး',
            'what' => 'One exclusive representative per territory is the promise made to merchants there.',
        ],
        'merchants_filed' => [
            'label' => 'Merchants are filed under it',
            'local' => 'စျေးဆိုင်များ ဤနယ်မြေအောက်တွင်ရှိ',
            'what' => 'Records pointing at a territory have to be re-filed before it changes shape.',
        ],
        'children_below' => [
            'label' => 'Territories sit below it',
            'local' => 'အောက်နယ်မြေများ ရှိနေသည်',
            'what' => 'A rung of the ladder cannot move while rungs hang from it.',
        ],
        'outside_fence' => [
            'label' => 'Outside the boundary you represent',
            'local' => 'သင့်နယ်နိမိတ် အပြင်ဘက်',
            'what' => 'Authority stops at the fence drawn around your territory.',
        ],
        'not_your_book' => [
            'label' => 'Another representative wrote it',
            'local' => 'အခြားကိုယ်စားလှယ်၏ မှတ်တမ်း',
            'what' => 'A colleague\'s notes about a merchant are theirs, even on shared ground.',
        ],
        'needs_second_pair' => [
            'label' => 'Destructive change needs a second decision',
            'local' => 'ဖျက်ရန် အဆင့်နှစ်ခု လိုအပ်',
            'what' => 'Removals and boundary redraws are reviewed by someone who did not file them.',
        ],
    ];

    protected $table = 'territory_change_requests';

    protected $fillable = [
        'user_id',
        'agent_id',
        'territory_id',
        'entity_type',
        'entity_id',
        'entity_name',
        'action',
        'reason_code',
        'status',
        'request_note',
        'condition_note',
        'condition_snapshot',
        'proposed_payload',
        'requested_at',
        'decided_by',
        'decided_at',
        'decision_note',
        'applied_at',
    ];

    protected $casts = [
        'condition_snapshot' => 'array',
        'proposed_payload' => 'array',
        'requested_at' => 'datetime',
        'decided_at' => 'datetime',
        'applied_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::saving(function (self $request): void {
            $request->forceFill([
                'pending_key' => $request->status === self::STATUS_PENDING ? $request->openKey() : null,
            ]);
        });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function agent(): BelongsTo
    {
        return $this->belongsTo(TerritoryAgent::class, 'agent_id');
    }

    public function territory(): BelongsTo
    {
        return $this->belongsTo(GeoDivision::class, 'territory_id');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function scopePending(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_PENDING);
    }

    public function scopeForEntity(Builder $query, string $entityType, ?int $entityId): Builder
    {
        return $query->where('entity_type', $entityType)->where('entity_id', $entityId);
    }

    /**
     * @return array{label: string, local: string, what: string}
     */
    public static function reason(string $code): array
    {
        return static::REASONS[$code] ?? [
            'label' => 'The platform stopped this',
            'local' => 'Platform က ခွင့်မပြု',
            'what' => 'Ask, and an admin will look at the case.',
        ];
    }

    public function reasonLabel(): string
    {
        return static::reason($this->reason_code)['label'];
    }

    public function reasonLocal(): string
    {
        return static::reason($this->reason_code)['local'];
    }

    public function reasonExplanation(): string
    {
        return static::reason($this->reason_code)['what'];
    }

    public function actionLabel(): string
    {
        return static::ACTION_LABELS[$this->action] ?? $this->action;
    }

    public function statusLabel(): string
    {
        return static::STATUS_LABELS[$this->status] ?? $this->status;
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    public function isDecided(): bool
    {
        return in_array($this->status, [self::STATUS_APPROVED, self::STATUS_REJECTED], true);
    }

    /**
     * The one open ask this person may have about this row and this action.
     */
    public function openKey(): string
    {
        return sprintf('user-%d|%s:%s|%s', (int) $this->user_id, $this->entity_type, (int) ($this->entity_id ?? 0), $this->action);
    }

    /**
     * What the queue row is about, even after the record has been renamed or retired.
     */
    public function subjectLabel(): string
    {
        $type = match ($this->entity_type) {
            self::ENTITY_BUSINESS => 'Listing',
            self::ENTITY_AREA => 'Area',
            self::ENTITY_GEO_DIVISION => 'Territory',
            self::ENTITY_LINK => 'Book entry',
            default => ucfirst($this->entity_type),
        };

        return $type.($this->entity_name !== null ? ' · '.$this->entity_name : ' #'.($this->entity_id ?? 'new'));
    }
}
