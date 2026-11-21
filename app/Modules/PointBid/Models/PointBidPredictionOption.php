<?php

namespace App\Modules\PointBid\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PointBidPredictionOption extends Model
{
    public const OUTCOME_YES = 'yes';

    public const OUTCOME_NO = 'no';

    public const OUTCOME_SOLD = 'sold';

    public const OUTCOME_NOT_SOLD = 'not_sold';

    protected $table = 'pointbid_prediction_options';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'pointbid_prediction_id',
        'label',
        'min_value',
        'max_value',
        'outcome',
        'position',
        'is_winning',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'min_value' => 'integer',
            'max_value' => 'integer',
            'position' => 'integer',
            'is_winning' => 'boolean',
        ];
    }

    public function prediction(): BelongsTo
    {
        return $this->belongsTo(PointBidPrediction::class, 'pointbid_prediction_id');
    }

    public function containsPrice(int $price): bool
    {
        if ($this->min_value !== null && $price < (int) $this->min_value) {
            return false;
        }

        if ($this->max_value !== null && $price > (int) $this->max_value) {
            return false;
        }

        return true;
    }
}
