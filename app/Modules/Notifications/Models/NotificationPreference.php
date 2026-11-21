<?php

namespace App\Modules\Notifications\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An opt-out. Absence of a row means the platform delivers as usual, so a new
 * notification type needs no migration and no backfill.
 */
class NotificationPreference extends Model
{
    public const CHANNEL_IN_APP = 'in_app';

    public const CHANNEL_EMAIL = 'email';

    public const CHANNEL_SMS = 'sms';

    public const CHANNEL_PUSH = 'push';

    public const CHANNELS = [self::CHANNEL_IN_APP, self::CHANNEL_EMAIL, self::CHANNEL_SMS, self::CHANNEL_PUSH];

    protected $table = 'notification_preferences';

    protected $fillable = [
        'channel',
        'type_key',
        'enabled',
    ];

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
