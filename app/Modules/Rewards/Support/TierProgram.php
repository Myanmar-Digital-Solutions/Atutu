<?php

namespace App\Modules\Rewards\Support;

final class TierProgram
{
    /**
     * @return list<array{key: string, name: string, min_spend: int, multiplier: float}>
     */
    public static function tiers(): array
    {
        $tiers = [];

        foreach ((array) config('atutu.loyalty.tiers', []) as $tier) {
            $tiers[] = [
                'key' => (string) ($tier['key'] ?? ''),
                'name' => (string) ($tier['name'] ?? ''),
                'min_spend' => max(0, (int) ($tier['min_spend'] ?? 0)),
                'multiplier' => max(1.0, (float) ($tier['multiplier'] ?? 1.0)),
            ];
        }

        usort($tiers, static fn (array $a, array $b): int => $a['min_spend'] <=> $b['min_spend']);

        if ($tiers === []) {
            $tiers[] = ['key' => 'bronze', 'name' => 'Bronze', 'min_spend' => 0, 'multiplier' => 1.0];
        }

        return $tiers;
    }

    /**
     * @return array{key: string, name: string, min_spend: int, multiplier: float}
     */
    public static function current(int $lifetimeSpend): array
    {
        $current = self::tiers()[0];

        foreach (self::tiers() as $tier) {
            if ($lifetimeSpend >= $tier['min_spend']) {
                $current = $tier;
            }
        }

        return $current;
    }

    /**
     * @return array{key: string, name: string, min_spend: int, multiplier: float}|null
     */
    public static function next(int $lifetimeSpend): ?array
    {
        foreach (self::tiers() as $tier) {
            if ($tier['min_spend'] > $lifetimeSpend) {
                return $tier;
            }
        }

        return null;
    }

    public static function multiplierFor(int $lifetimeSpend): float
    {
        return (float) self::current($lifetimeSpend)['multiplier'];
    }

    /**
     * @return array{
     *     tier: array{key: string, name: string, min_spend: int, multiplier: float},
     *     next_tier: array{key: string, name: string, min_spend: int, multiplier: float}|null,
     *     tier_progress: int,
     *     spend_to_next: int
     * }
     */
    public static function summary(int $lifetimeSpend): array
    {
        $lifetimeSpend = max(0, $lifetimeSpend);
        $tier = self::current($lifetimeSpend);
        $next = self::next($lifetimeSpend);

        if ($next === null) {
            return [
                'tier' => $tier,
                'next_tier' => null,
                'tier_progress' => 100,
                'spend_to_next' => 0,
            ];
        }

        $span = max(1, $next['min_spend'] - $tier['min_spend']);
        $progress = (int) round((($lifetimeSpend - $tier['min_spend']) / $span) * 100);

        return [
            'tier' => $tier,
            'next_tier' => $next,
            'tier_progress' => max(0, min(99, $progress)),
            'spend_to_next' => max(0, $next['min_spend'] - $lifetimeSpend),
        ];
    }
}
