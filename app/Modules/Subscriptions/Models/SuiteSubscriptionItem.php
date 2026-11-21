<?php

namespace App\Modules\Subscriptions\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SuiteSubscriptionItem extends Model
{
    public const KIND_ADDON_APP = 'addon_app';

    public const KIND_EXTRA_SEATS = 'extra_seats';

    protected $table = 'suite_subscription_items';

    protected $fillable = [
        'kind',
        'app',
        'quantity',
        'price',
        'currency',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'price' => 'integer',
        ];
    }

    public function subscription(): BelongsTo
    {
        return $this->belongsTo(SuiteSubscription::class, 'subscription_id');
    }
}
