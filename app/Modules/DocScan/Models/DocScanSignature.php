<?php

namespace App\Modules\DocScan\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A saved stroke of a member's hand, reusable across documents.
 *
 * Storing the ink once instead of per signature block is what makes "sign the next
 * ten pages" one tap rather than ten drawings. The PNG is transparent, so it composites
 * onto any page tone without leaving a white box behind.
 */
class DocScanSignature extends Model
{

    protected $table = 'docscan_signatures';
    public const FROM_PAD = 'pad';

    public const FROM_IMAGE = 'image';

    public const FROM_TYPED = 'typed';

    /** @var list<string> */
    public const SOURCES = [self::FROM_PAD, self::FROM_IMAGE, self::FROM_TYPED];

    /** @var list<string> */
    protected $fillable = [
        'user_id',
        'name',
        'path',
        'mime',
        'bytes',
        'width',
        'height',
        'ink_color',
        'created_from',
        'is_default',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'bytes' => 'integer',
            'width' => 'integer',
            'height' => 'integer',
            'is_default' => 'boolean',
        ];
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function scopeFor(Builder $query, User $user): Builder
    {
        return $query->where('user_id', $user->id);
    }
}
