<?php

namespace App\Modules\Legal\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A dated entry on a matter: a note, a hearing, or a document filed.
 *
 * One table for all three because the lawyer's record is a single running diary —
 * what happened and when — and the `kind` only decides which of the extra columns
 * carry a value.
 */
class LegalUpdate extends Model
{
    public const KIND_NOTE = 'note';

    public const KIND_HEARING = 'hearing';

    public const KIND_FILING = 'filing';

    public const KIND_OUTCOME = 'outcome';

    public const KINDS = [
        self::KIND_NOTE,
        self::KIND_HEARING,
        self::KIND_FILING,
        self::KIND_OUTCOME,
    ];

    public const APPEARANCE_IN_PERSON = 'in_person';

    public const APPEARANCE_WRITTEN = 'written';

    public const APPEARANCES = [self::APPEARANCE_IN_PERSON, self::APPEARANCE_WRITTEN];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'legal_matter_id',
        'author_id',
        'kind',
        'body',
        'hearing_at',
        'court',
        'appearance',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'hearing_at' => 'datetime',
        ];
    }

    public function matter(): BelongsTo
    {
        return $this->belongsTo(LegalMatter::class, 'legal_matter_id');
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }

    public function isHearing(): bool
    {
        return $this->kind === self::KIND_HEARING;
    }
}
