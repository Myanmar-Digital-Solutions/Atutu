<?php

namespace App\Modules\Wallet\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Wallet extends Model
{
    public const TYPE_USER = 'user';

    public const TYPE_SYSTEM = 'system';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_FROZEN = 'frozen';

    /**
     * Length of the public wallet number. The first digit is never zero, so a
     * number always reads as this many digits.
     */
    public const NUMBER_LENGTH = 16;

    private const NUMBER_MIN = 1000000000000000;

    private const NUMBER_MAX = 9999999999999999;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'account_number',
        'user_id',
        'type',
        'code',
        'name',
        'balance',
        'currency',
        'status',
        'restricted_at',
        'restriction_reason',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'balance' => 'integer',
            'restricted_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $wallet): void {
            $wallet->account_number ??= static::issueAccountNumber();
        });
    }

    /**
     * A wallet number no one can derive: sixteen random digits, redrawn until
     * no other wallet carries it.
     */
    public static function issueAccountNumber(): string
    {
        do {
            $number = (string) random_int(self::NUMBER_MIN, self::NUMBER_MAX);
        } while (static::query()->where('account_number', $number)->exists());

        return $number;
    }

    /**
     * The digits of a typed wallet number, so the grouped form the app shows
     * can be pasted back in.
     */
    public static function normalizeAccountNumber(string $value): string
    {
        return (string) preg_replace('/\D/', '', trim($value));
    }

    public static function isAccountNumber(string $value): bool
    {
        return strlen(self::normalizeAccountNumber($value)) === self::NUMBER_LENGTH;
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(WalletTransaction::class);
    }

    public function isSystem(): bool
    {
        return $this->type === self::TYPE_SYSTEM;
    }

    public function isRestricted(): bool
    {
        return $this->status === self::STATUS_FROZEN;
    }

    public function label(): string
    {
        return $this->name ?? (string) $this->code;
    }
}
