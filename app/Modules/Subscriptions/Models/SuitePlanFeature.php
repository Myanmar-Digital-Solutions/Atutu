<?php

namespace App\Modules\Subscriptions\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SuitePlanFeature extends Model
{
    protected $table = 'suite_plan_features';

    protected $fillable = [
        'plan_id',
        'app',
        'key',
        'value',
        'value_numeric',
    ];

    protected function casts(): array
    {
        return [
            'value_numeric' => 'integer',
        ];
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(SuitePlan::class, 'plan_id');
    }
}
