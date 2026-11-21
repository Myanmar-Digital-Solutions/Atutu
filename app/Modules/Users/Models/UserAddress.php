<?php

namespace App\Modules\Users\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UserAddress extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'label',
        'name',
        'phone',
        'address',
        'city',
        'region',
        'postal_code',
        'is_default',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_default' => 'boolean',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * The immutable checkout snapshot stored on an order.
     *
     * @return array{name: string, phone: string, address: string, city: ?string, region: ?string, postal_code: ?string}
     */
    public function snapshot(): array
    {
        return [
            'name' => (string) $this->name,
            'phone' => (string) $this->phone,
            'address' => (string) $this->address,
            'city' => $this->city,
            'region' => $this->region,
            'postal_code' => $this->postal_code,
        ];
    }

    public function displayLabel(): string
    {
        return $this->label ?: ($this->city ?: 'Saved address');
    }
}
