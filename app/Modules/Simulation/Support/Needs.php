<?php

namespace App\Modules\Simulation\Support;

/**
 * The wants that move a citizen.
 *
 * Every need runs 0..100 where 100 means "this is hurting". Keeping the scale
 * identical across needs is what lets the scorer add them up without unit
 * juggling; money is the exception and is derived from the wallet instead of
 * decaying, so a citizen who spends carelessly feels it immediately.
 */
final class Needs
{
    public const ENERGY = 'energy';

    public const HUNGER = 'hunger';

    public const MONEY = 'money';

    public const SOCIAL = 'social';

    public const LEISURE = 'leisure';

    public const SHELTER = 'shelter';

    public const GROWTH = 'growth';

    /** Points added per simulated hour of being awake. */
    public const HOURLY_RISE = [
        self::ENERGY => 5.0,
        self::HUNGER => 5.5,
        self::SOCIAL => 2.2,
        self::LEISURE => 3.0,
        self::SHELTER => 0.5,
        self::GROWTH => 1.0,
    ];

    /**
     * @return array<string, float>
     */
    public static function defaults(): array
    {
        return [
            self::ENERGY => 20,
            self::HUNGER => 30,
            self::MONEY => 25,
            self::SOCIAL => 25,
            self::LEISURE => 20,
            self::SHELTER => 10,
            self::GROWTH => 15,
        ];
    }

    /**
     * @return array<string, float>
     */
    public static function normalize(?array $needs): array
    {
        $out = [];

        foreach (self::defaults() as $key => $fallback) {
            $value = $needs[$key] ?? $fallback;
            $out[$key] = round(max(0, min(100, (float) $value)), 2);
        }

        return $out;
    }

    public static function clamp(float $value): float
    {
        return round(max(0, min(100, $value)), 2);
    }

    /**
     * How loudly a need shouts: linear below the "rising" band, steep on top of it,
     * so a citizen finishes a task before going hunting for a movie ticket.
     */
    public static function urgency(float $value): float
    {
        $rising = (float) config('atutu.simulation.needs.rising_at', 55);
        $critical = (float) config('atutu.simulation.needs.critical_at', 78);

        if ($value >= $critical) {
            return min(1.0, 0.6 + (($value - $critical) / max(1, 100 - $critical)) * 0.4);
        }

        if ($value >= $rising) {
            return 0.25 + (($value - $rising) / max(1, $critical - $rising)) * 0.35;
        }

        return ($value / max(1, $rising)) * 0.25;
    }
}
