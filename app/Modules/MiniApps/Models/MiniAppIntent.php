<?php

namespace App\Modules\MiniApps\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The audit trail of every cross-app call the broker handled.
 *
 * Money-moving capabilities are only defensible if the platform can say who asked,
 * on whose behalf, what came back and whether the same key was replayed.
 */
class MiniAppIntent extends Model
{
    public const STATUS_SUCCEEDED = 'succeeded';

    public const STATUS_DUPLICATE = 'duplicate';

    public const STATUS_DENIED = 'denied';

    public const STATUS_FAILED = 'failed';

    /**
     * Payload keys never written to the log.
     *
     * @var list<string>
     */
    private const REDACT = [
        'password',
        'otp',
        'token',
        'access_token',
        'refresh_token',
        'secret',
        'nrc',
        'national_registration_card',
        'card_number',
        'cvv',
        'pin',
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'reference',
        'user_id',
        'consumer_slug',
        'provider_slug',
        'capability',
        'payload',
        'idempotency_key',
        'fingerprint',
        'status',
        'message',
        'result',
        'error',
        'duration_ms',
        'request_id',
        'financial',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'result' => 'array',
            'duration_ms' => 'integer',
            'financial' => 'boolean',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeFinancial(Builder $query): Builder
    {
        return $query->where('financial', true);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public static function redact(array $payload): array
    {
        $redacted = [];

        foreach ($payload as $key => $value) {
            $lower = is_string($key) ? strtolower($key) : $key;

            if (is_array($value)) {
                $redacted[$key] = self::redact($value);
                continue;
            }

            $redacted[$key] = is_string($lower) && in_array($lower, self::REDACT, true) ? '[redacted]' : $value;
        }

        return $redacted;
    }
}
