<?php

namespace App\Modules\Expo\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ExpoStaff extends Model
{
    public const ROLE_OWNER = 'owner';

    public const ROLE_MANAGER = 'manager';

    public const ROLE_SCANNER = 'scanner';

    /**
     * @var list<string>
     */
    public const ROLES = [self::ROLE_OWNER, self::ROLE_MANAGER, self::ROLE_SCANNER];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'expo_event_id',
        'user_id',
        'role',
        'note',
        'is_active',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(ExpoEvent::class, 'expo_event_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
