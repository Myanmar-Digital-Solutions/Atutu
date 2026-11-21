<?php

namespace App\Modules\Accounting\Models;

use App\Modules\Shared\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A typed way to reach a party: phone, email, Telegram, WhatsApp, web.
 *
 * The value is stored encrypted (the platform's existing casts), so channel rows
 * are not a readable contact book in a stolen dump. Encryption trades raw-string
 * search for privacy; lookups by channel happen through the party, not the value.
 */
class PartyContactChannel extends Model
{
    use BelongsToWorkspace;

    public const TYPE_PHONE = 'phone';

    public const TYPE_EMAIL = 'email';

    public const TYPE_TELEGRAM = 'telegram';

    public const TYPE_WHATSAPP = 'whatsapp';

    public const TYPE_WEB = 'web';

    public const TYPE_OTHER = 'other';

    public const TYPES = [self::TYPE_PHONE, self::TYPE_EMAIL, self::TYPE_TELEGRAM, self::TYPE_WHATSAPP, self::TYPE_WEB, self::TYPE_OTHER];

    protected $table = 'party_contact_channels';

    protected $fillable = [
        'party_id',
        'type',
        'value',
        'label',
        'is_primary',
    ];

    protected function casts(): array
    {
        return [
            // One column serves phones and emails alike, so everything is encrypted
            // with the framework cast rather than picking a cast per row.
            'value' => 'encrypted',
            'is_primary' => 'boolean',
        ];
    }

    public function party(): BelongsTo
    {
        return $this->belongsTo(Party::class, 'party_id');
    }

    public function scopeOfType(Builder $query, string $type): Builder
    {
        return $query->where('type', $type);
    }

    public function scopePrimary(Builder $query): Builder
    {
        return $query->where('is_primary', true);
    }
}
