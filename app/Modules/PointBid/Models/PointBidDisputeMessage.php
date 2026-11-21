<?php

namespace App\Modules\PointBid\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PointBidDisputeMessage extends Model
{
    protected $table = 'pointbid_dispute_messages';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'pointbid_dispute_id',
        'user_id',
        'body',
        'internal',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'internal' => 'boolean',
        ];
    }

    public function dispute(): BelongsTo
    {
        return $this->belongsTo(PointBidDispute::class, 'pointbid_dispute_id');
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
