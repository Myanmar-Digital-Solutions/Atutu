<?php

namespace App\Modules\Awards\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AwardJuryScore extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'award_round_id',
        'award_nominee_id',
        'juror_id',
        'score',
        'note',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'score' => 'decimal:2',
        ];
    }

    public function round(): BelongsTo
    {
        return $this->belongsTo(AwardRound::class, 'award_round_id');
    }

    public function nominee(): BelongsTo
    {
        return $this->belongsTo(AwardNominee::class, 'award_nominee_id');
    }

    public function juror(): BelongsTo
    {
        return $this->belongsTo(User::class, 'juror_id');
    }
}
