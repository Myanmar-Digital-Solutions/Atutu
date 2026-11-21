<?php

namespace App\Modules\Delivery\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DeliveryEvent extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'delivery_id',
        'user_id',
        'status',
        'label',
        'note',
        'latitude',
        'longitude',
        'client_id',
        'occurred_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'latitude' => 'float',
            'longitude' => 'float',
            'occurred_at' => 'datetime',
        ];
    }

    public function delivery(): BelongsTo
    {
        return $this->belongsTo(Delivery::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function statusLabel(): string
    {
        return Delivery::STATUSES[$this->status]
            ?? Delivery::EVENT_LABELS[$this->status]
            ?? Delivery::RECEIPT_STATUSES[$this->status]
            ?? ucfirst($this->status);
    }
}
