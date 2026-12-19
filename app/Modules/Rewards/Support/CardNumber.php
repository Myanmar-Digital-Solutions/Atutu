<?php

declare(strict_types=1);

namespace App\Modules\Rewards\Support;

use App\Modules\Rewards\Models\RewardMemberCard;

/**
 * The physical card number, printed on the card and scanned at the till. It is
 * issued once and never reused: a replacement gets its own number.
 */
final class CardNumber
{
    public static function generate(int $length = 12): string
    {
        $length = max(6, min(20, $length));

        do {
            $number = 'CR'.self::digits($length);
        } while (RewardMemberCard::query()->where('card_number', $number)->exists());

        return $number;
    }

    private static function digits(int $length): string
    {
        $number = '';

        for ($i = 0; $i < $length; $i++) {
            $number .= (string) random_int(0, 9);
        }

        return $number;
    }
}