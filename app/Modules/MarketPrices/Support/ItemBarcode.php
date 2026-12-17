<?php

namespace App\Modules\MarketPrices\Support;

/**
 * The one wording a retail code is stored and looked up in.
 *
 * Every barcode on a Myanmar shop shelf is the same number printed at a different
 * length: 00614141000012 is the UPC-A 614141000012 with its country zero in front.
 * Left-padding to GTIN-14 is what makes two prints of one product land on one
 * catalogue row, and it keeps the lookup a plain indexed equality instead of a
 * function the planner cannot use.
 *
 * The check digit is verified because cameras mis-read, and a mis-read that happens
 * to land on a different real product would show a member a price for a thing they
 * never pointed the phone at.
 */
class ItemBarcode
{
    /** EAN-8, UPC-A, EAN-13, GTIN-14 — the lengths a GTIN is actually printed at. */
    private const LENGTHS = [8, 12, 13, 14];

    private const CANONICAL_LENGTH = 14;

    /**
     * The stored form, or null when the value is not a barcode at all.
     */
    public static function normalize(?string $value): ?string
    {
        $digits = preg_replace('/[\s\-.]+/', '', trim((string) $value)) ?? '';

        if (! ctype_digit($digits) || ! in_array(strlen($digits), self::LENGTHS, true) || ! self::valid($digits)) {
            return null;
        }

        return str_pad($digits, self::CANONICAL_LENGTH, '0', STR_PAD_LEFT);
    }

    /**
     * GTIN mod-10: the check digit counts once, then weights alternate three and one
     * moving left, whatever length the code is printed at.
     */
    public static function valid(string $digits): bool
    {
        $sum = 0;

        foreach (array_reverse(str_split($digits)) as $position => $digit) {
            $sum += $position % 2 === 0 ? (int) $digit : (int) $digit * 3;
        }

        return $sum % 10 === 0;
    }
}
