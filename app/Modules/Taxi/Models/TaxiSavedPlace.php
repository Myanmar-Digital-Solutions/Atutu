<?php

namespace App\Modules\Taxi\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TaxiSavedPlace extends Model
{
    public const TYPE_HOME = 'home';

    public const TYPE_WORK = 'work';

    public const TYPE_CUSTOM = 'custom';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'label',
        'type',
        'address',
        'latitude',
        'longitude',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'latitude' => 'float',
            'longitude' => 'float',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
