<?php

namespace App\Modules\DocScan\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One colleague invited to look at a scan.
 *
 * A review is a separate row from a share link because it names a person: a link can
 * be forwarded to anyone, whereas an accepted invitation is what lets a member see the
 * document inside their own library and leave a pinned comment on page three.
 */
class DocScanReview extends Model
{

    protected $table = 'docscan_reviews';
    public const ROLE_VIEW = 'view';

    public const ROLE_COMMENT = 'comment';

    public const ROLE_EDIT = 'edit';

    /** @var list<string> */
    public const ROLES = [self::ROLE_VIEW, self::ROLE_COMMENT, self::ROLE_EDIT];

    public const STATE_INVITED = 'invited';

    public const STATE_ACCEPTED = 'accepted';

    public const STATE_DECLINED = 'declined';

    /** @var list<string> */
    public const STATES = [self::STATE_INVITED, self::STATE_ACCEPTED, self::STATE_DECLINED];

    /** @var list<string> */
    protected $fillable = [
        'document_id',
        'reviewer_id',
        'invited_by',
        'role',
        'state',
        'responded_at',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'responded_at' => 'datetime',
        ];
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(DocScanDocument::class, 'document_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewer_id');
    }

    public function inviter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invited_by');
    }

    public function scopeAccepted(Builder $query): Builder
    {
        return $query->where('state', self::STATE_ACCEPTED);
    }

    public function scopePending(Builder $query): Builder
    {
        return $query->where('state', self::STATE_INVITED);
    }

    public function accepted(): bool
    {
        return $this->state === self::STATE_ACCEPTED;
    }

    public function mayEdit(): bool
    {
        return $this->accepted() && $this->role === self::ROLE_EDIT;
    }

    public function mayComment(): bool
    {
        return $this->accepted() && $this->role !== self::ROLE_VIEW;
    }
}
