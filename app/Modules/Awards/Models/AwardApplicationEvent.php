<?php

namespace App\Modules\Awards\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Append-only history of one entry, and the answer to "why did this take so long?".
 *
 * The application's own columns only ever hold the latest state, which is what a list
 * screen needs and what an audit needs not to be. Every state change writes a row here with
 * who caused it, and nothing updates these rows afterwards — the same argument that keeps
 * `award_votes` append-only applies to the decision that follows the vote.
 */
class AwardApplicationEvent extends Model
{
    public const UPDATED_AT = null;

    public const TYPE_SUBMITTED = 'submitted';

    public const TYPE_RESUBMITTED = 'resubmitted';

    public const TYPE_VALIDATED = 'validated';

    public const TYPE_VALIDATION_FAILED = 'validation_failed';

    public const TYPE_UNDER_REVIEW = 'under_review';

    public const TYPE_CHANGES_REQUESTED = 'changes_requested';

    public const TYPE_APPROVED = 'approved';

    public const TYPE_REJECTED = 'rejected';

    public const TYPE_WITHDRAWN = 'withdrawn';

    public const TYPE_REOPENED = 'reopen';

    public const TYPE_SUPPORTED = 'supported';

    public const TYPE_DOCUMENT_ADDED = 'document_added';

    public const TYPE_DOCUMENT_REMOVED = 'document_removed';

    public const TYPE_DOCUMENT_REVIEWED = 'document_reviewed';

    public const TYPE_PROCESSED = 'processed';

    public const TYPE_PROCESSING_FAILED = 'processing_failed';

    public const TYPE_RESULT = 'result';

    public const TYPE_RECOGNITION = 'recognition';

    public const TYPE_NOTE = 'note';

    public const ACTOR_MEMBER = 'member';

    public const ACTOR_ADMIN = 'admin';

    public const ACTOR_SYSTEM = 'system';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'award_application_id',
        'actor_id',
        'actor_kind',
        'type',
        'from_status',
        'to_status',
        'message',
        'meta',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'meta' => 'array',
            'created_at' => 'datetime',
        ];
    }

    public function application(): BelongsTo
    {
        return $this->belongsTo(AwardApplication::class, 'award_application_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id')->withTrashed();
    }

    /**
     * Whether the member is entitled to read this line of their own file. Internal reviewer
     * chatter is kept on the record for the audit and kept off the member's timeline.
     */
    public function isVisibleToMember(): bool
    {
        return $this->type !== self::TYPE_NOTE;
    }
}
