<?php

namespace App\Modules\GoldPos\Support;

/**
 * ရွှေတွက်နည်း — how a gold shop's arithmetic works.
 *
 * Two authorities, both integers: a weight in whole micrograms and a fineness in
 * whole grams per thousand. Everything a counter ticket shows — the kyattha a
 * customer is selling, the value of a lot, the interest on a pawn — is derived
 * from those two, so no screen can disagree with the ledger about how much gold
 * is on the shelf.
 *
 * The shop-facing names are Myanmar traditional weights, whose published gram
 * values are not whole numbers: one ကျပ်သား (kyattha, the "tical" a gold price is
 * quoted against) is 16.3293 g, and the smallest rung of the ladder, one ပဲသား
 * (petha), is 1.02058 g. A milligram is too coarse to hold either exactly — and
 * a kyattha rounded down to whole milligrams is worth twenty-odd kyat less than
 * the customer was promised, which is an argument at the counter and a shortfall
 * in the ledger. A microgram holds the whole ladder without a remainder, so that
 * is what a weight is stored in. A workspace may restate any rung of it in its
 * own settings, because a shop that has weighed gold its own way for forty years
 * is not going to be corrected by software; it is going to change the setting.
 *
 * Money is whole kyat. Multiplying a weight by a price is therefore the one place
 * a fraction appears, and it is resolved by cancelling each denominator against
 * the numerators before anything is multiplied out: the intermediate values stay
 * inside a 64-bit integer, and the answer rounds exactly once, at the end. Floats
 * never touch a money figure, because a float that has been through a hundred
 * tickets is a hundred small arguments with customers.
 */
final class GoldUnits
{
    /** One kyattha in micrograms: 16.3293 g. */
    public const KYATTHA_UG = 16_329_300;

    public const DEFAULT_UNIT = 'kyattha';

    /**
     * The ladder a shop starts with, heaviest first.
     *
     * These are the published gram values, each rounded to the figure the trade
     * prints, so they do not divide into one another exactly: sixteen petha lands
     * twenty micrograms under a kyattha, which is less than any scale on a
     * bench can see. The peittha does divide — a viss is a hundred kyattha by
     * definition. A lot therefore carries its own weight and the ladder is only
     * how that weight is typed and read, never how it is added up.
     *
     * @var array<string, array{name: string, burmese: string, ug: int}>
     */
    public const UNITS = [
        'peittha' => ['name' => 'Peittha (viss)', 'burmese' => 'ပိဿာ', 'ug' => 1_632_930_000],
        'kyattha' => ['name' => 'Kyattha', 'burmese' => 'ကျပ်သား', 'ug' => 16_329_300],
        'nga_mu' => ['name' => 'Nga mu tha', 'burmese' => 'ငါးမူးသား', 'ug' => 8_164_660],
        'mattha' => ['name' => 'Mattha', 'burmese' => 'မတ်သား', 'ug' => 4_082_330],
        'mu' => ['name' => 'Mu tha', 'burmese' => 'မူးသား', 'ug' => 2_041_170],
        'petha' => ['name' => 'Petha', 'burmese' => 'ပဲသား', 'ug' => 1_020_580],
    ];

    /** Full fineness: the trade's "အရည်စ", 24 carat, a thousand parts of gold. */
    public const PURE = 1000;

    public const MIN_FINENESS = 1;

    public const MAX_FINENESS = 1000;

    /** A keyboard is not asked for more than four decimals of a kyattha. */
    public const MAX_DECIMALS = 4;

    /**
     * The workspace's ladder: the published weights with whatever the shop has
     * restated in its Gold POS settings.
     *
     * @param  array<string, mixed>  $settings
     * @return array<string, array{name: string, burmese: string, ug: int}>
     */
    public static function units(array $settings): array
    {
        $units = self::UNITS;
        $stored = is_array($settings['units'] ?? null) ? $settings['units'] : [];

        foreach ($stored as $key => $micrograms) {
            if (! isset($units[$key])) {
                continue;
            }

            $micrograms = (int) $micrograms;

            if ($micrograms > 0) {
                $units[$key]['ug'] = $micrograms;
            }
        }

        return $units;
    }

    /**
     * @param  array<string, array{name: string, burmese: string, ug: int}>  $units
     * @return array{name: string, burmese: string, ug: int}
     */
    public static function unit(array $units, ?string $key): array
    {
        return $units[$key ?? ''] ?? $units[self::DEFAULT_UNIT] ?? self::UNITS[self::DEFAULT_UNIT];
    }

    /**
     * A quantity typed in one of the shop's units, weighed into micrograms.
     *
     * @param  array<string, array{name: string, burmese: string, ug: int}>  $units
     */
    public static function toMicrograms(array $units, ?string $key, mixed $quantity): int
    {
        $quantity = is_numeric($quantity) ? (float) $quantity : 0.0;

        if ($quantity <= 0) {
            return 0;
        }

        $ug = self::unit($units, $key)['ug'];

        return self::muldiv([self::hundredThousandths($quantity), $ug], [100_000]);
    }

    /**
     * A stored weight, counted out in one of the shop's units.
     *
     * @param  array<string, array{name: string, burmese: string, ug: int}>  $units
     */
    public static function quantity(array $units, ?string $key, int $weightUg, int $decimals = self::MAX_DECIMALS): float
    {
        $ug = self::unit($units, $key)['ug'];

        if ($ug <= 0 || $weightUg <= 0) {
            return 0.0;
        }

        return round($weightUg / $ug, max(0, min(self::MAX_DECIMALS, $decimals)));
    }

    /**
     * How a weight reads on the counter: "1.0000 ကျပ်သား (Kyattha)".
     *
     * @param  array<string, array{name: string, burmese: string, ug: int}>  $units
     */
    public static function format(array $units, ?string $key, int $weightUg, int $decimals = self::MAX_DECIMALS): string
    {
        $unit = self::unit($units, $key);

        return number_format(self::quantity($units, $key, $weightUg, $decimals), $decimals)
            .' '.$unit['burmese'].' ('.$unit['name'].')';
    }

    /**
     * The pure gold inside a piece of jewellery — what a price is really paid for.
     */
    public static function fineWeight(int $weightUg, int $fineness): int
    {
        return self::muldiv([max(0, $weightUg), self::fineness($fineness)], [self::PURE]);
    }

    /**
     * What a fineness reads as in carats, the stamp a customer recognises.
     */
    public static function carat(int $fineness): float
    {
        return round(self::fineness($fineness) * 24 / self::MAX_FINENESS, 2);
    }

    public static function finenessFromCarat(mixed $carat): int
    {
        $carat = is_numeric($carat) ? (float) $carat : 0.0;

        return self::fineness((int) round($carat * self::MAX_FINENESS / 24));
    }

    public static function fineness(int $fineness): int
    {
        return max(self::MIN_FINENESS, min(self::MAX_FINENESS, $fineness));
    }

    /**
     * What a weighed piece is worth against a rate card line.
     *
     * The rate is quoted per kyattha at the fineness the card itself names, so a
     * 22-carat chain priced against a 24-carat card is worth exactly its own fine
     * weight at that card — and a shop that quotes against a 965 card gets the
     * same answer by stating the card's fineness instead.
     */
    public static function value(int $weightUg, int $fineness, int $pricePerKyattha, int $rateFineness): int
    {
        return self::muldiv(
            [max(0, $weightUg), self::fineness($fineness), max(0, $pricePerKyattha)],
            [self::KYATTHA_UG, max(1, self::fineness($rateFineness))],
        );
    }

    /**
     * A share of a whole, rounded once: what part of a melted bar's cost belongs
     * to the weight that came out of the crucible.
     */
    public static function proportion(int $amount, int $of, int $in): int
    {
        return self::muldiv([max(0, $amount), max(0, $of)], [max(1, $in)]);
    }

    /**
     * Interest on a pledge: the shop's monthly rate, counted by the day.
     */
    public static function interest(int $principal, int $rateBps, int $days): int
    {
        return self::muldiv(
            [max(0, $principal), max(0, $rateBps), max(0, $days)],
            [10_000, 30],
        );
    }

    /**
     * A percent of a whole number, rounded once: what a shop lends against a
     * valuation, and what a discount is worth.
     */
    public static function percentOf(int $amount, int $percent): int
    {
        return self::muldiv([max(0, $amount), max(0, $percent)], [100]);
    }

    /**
     * Multiply a list of whole numbers, divide by a list of whole numbers, round
     * once at the end.
     *
     * Every denominator is cancelled against the numerators before anything is
     * multiplied out, so a bar weighed in micrograms priced in kyat never overflows
     * the integer the answer lands in. Whatever cannot be cancelled stays below
     * the line and becomes the rounding step.
     *
     * What is left below the line is then folded into the multiplication a factor
     * at a time, whole part and remainder kept apart. Both stay no larger than the
     * answer, which is why a hundred kilos of scrap priced in kyat resolves
     * exactly instead of wrapping past the largest integer and handing the counter
     * a negative number.
     *
     * @param  list<int>  $numerators
     * @param  list<int>  $denominators
     */
    private static function muldiv(array $numerators, array $denominators): int
    {
        $num = array_values(array_map(static fn (int $value): int => max(0, $value), $numerators));
        $den = array_values(array_filter(
            array_map(static fn (int $value): int => abs($value), $denominators),
            static fn (int $value): bool => $value > 0,
        ));

        foreach (array_keys($den) as $d) {
            foreach ($num as $n => $value) {
                // The divisor shrinks as it is cancelled, so the live value is
                // read each pass, never the one the loop started on.
                if ($value === 0 || $den[$d] === 1) {
                    continue;
                }

                $gcd = self::gcd($value, $den[$d]);
                $num[$n] = intdiv($value, $gcd);
                $den[$d] = intdiv($den[$d], $gcd);

                if ($den[$d] === 1) {
                    break;
                }
            }
        }

        if (in_array(0, $num, true)) {
            return 0;
        }

        $bottom = 1;
        foreach ($den as $value) {
            $bottom *= $value;
        }

        if ($bottom === 1) {
            $top = 1;
            foreach ($num as $value) {
                $top *= $value;
            }

            return $top;
        }

        // Smallest factors first: the remainder below the line is multiplied by
        // each factor next, so the largest number goes in last.
        sort($num);

        $whole = 0;
        $remainder = 1;

        foreach ($num as $factor) {
            $carried = $remainder * $factor;
            $whole = $whole * $factor + intdiv($carried, $bottom);
            $remainder = $carried % $bottom;
        }

        return $remainder * 2 >= $bottom ? $whole + 1 : $whole;
    }

    private static function gcd(int $a, int $b): int
    {
        while ($b !== 0) {
            [$a, $b] = [$b, $a % $b];
        }

        return max(1, $a);
    }

    /**
     * A typed quantity as a whole number of hundred-thousandths, the finest step
     * the counter is asked for. Four decimals of a kyattha is already finer than
     * any scale on a bench reads, and five decimals of a petha is not a real thing.
     */
    private static function hundredThousandths(float $quantity): int
    {
        $scaled = $quantity * 100_000;

        if ($scaled >= PHP_INT_MAX) {
            return PHP_INT_MAX;
        }

        return (int) round($scaled);
    }
}
