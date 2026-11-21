<?php

namespace App\Modules\Trade\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TradeDisputeEvidence extends Model
{
    public const TYPE_TEXT = 'text';

    public const TYPE_PHOTO = 'photo';

    public const TYPE_DOCUMENT = 'document';

    public const TYPES = [self::TYPE_TEXT, self::TYPE_PHOTO, self::TYPE_DOCUMENT];

    public const UPDATED_AT = null;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'dispute_id',
        'uploaded_by',
        'type',
        'body',
        'file_path',
    ];

    public function dispute(): BelongsTo
    {
        return $this->belongsTo(TradeDispute::class, 'dispute_id');
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }
}
