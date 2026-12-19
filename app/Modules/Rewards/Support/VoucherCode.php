<?php

declare(strict_types=1);

namespace App\Modules\Rewards\Support;

use App\Modules\Rewards\Models\RewardVoucher;
use Illuminate\Support\Str;

/**
 * Voucher codes are typed at the till, so they stay short and unambiguous:
 * no O/0 or I/1 lookalikes, a brand prefix, and a uniqueness check before issue.
 */
final class VoucherCode
{
    private const ALPHABET = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';

    public static function generate(string $prefix = 'CR', int $length = 10): string
    {
        $prefix = Str::upper(Str::substr($prefix, 0, 6));

        do {
            $code = $prefix.'-'.self::random($length);
        } while (RewardVoucher::query()->where('code', $code)->exists());

        return $code;
    }

    private static function random(int $length): string
    {
        $alphabet = self::ALPHABET;
        $code = '';

        for ($i = 0; $i < $length; $i++) {
            $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        return $code;
    }
}