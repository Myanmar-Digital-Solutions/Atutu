<?php

namespace App\Modules\Chat\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LocationShareUpdate extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'location_share_id',
        'user_id',
        'latitude',
        'longitude',
        'accuracy_m',
        'heading',
        'speed_kph',
        'recorded_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'latitude' => 'float',
            'longitude' => 'float',
            'accuracy_m' => 'float',
            'heading' => 'float',
            'speed_kph' => 'float',
            'recorded_at' => 'datetime',
        ];
    }

    public function share(): BelongsTo
    {
        return $this->belongsTo(LocationShare::class, 'location_share_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
