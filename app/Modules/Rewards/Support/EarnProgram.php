<?php

namespace App\Modules\Rewards\Support;

final class EarnProgram
{
    /**
     * Resolved earning rules for every reward source, in display order.
     *
     * @return array<string, array{label: string, earn_amount: int, points_per_amount: int, enabled: bool}>
     */
    public static function sources(): array
    {
        $defaultEarnAmount = max(1, (int) config('atutu.loyalty.earn_amount', 1000));
        $defaultRate = max(0, (int) config('atutu.loyalty.points_per_amount', 1));
        $sources = [];

        foreach ((array) config('atutu.loyalty.sources', []) as $source => $rule) {
            $rule = (array) $rule;

            $sources[(string) $source] = [
                'label' => (string) ($rule['label'] ?? ucfirst(str_replace('_', ' ', (string) $source))),
                'earn_amount' => max(1, (int) ($rule['earn_amount'] ?? $defaultEarnAmount)),
                'points_per_amount' => max(0, (int) ($rule['points_per_amount'] ?? $defaultRate)),
                'enabled' => (bool) ($rule['enabled'] ?? true),
            ];
        }

        return $sources;
    }

    /**
     * @return array{label: string, earn_amount: int, points_per_amount: int, enabled: bool}
     */
    public static function rule(?string $source): array
    {
        $defaultEarnAmount = max(1, (int) config('atutu.loyalty.earn_amount', 1000));
        $defaultRate = max(0, (int) config('atutu.loyalty.points_per_amount', 1));
        $rule = (array) config('atutu.loyalty.sources.'.((string) $source), []);

        return [
            'label' => (string) ($rule['label'] ?? ucfirst(str_replace('_', ' ', (string) $source))),
            'earn_amount' => max(1, (int) ($rule['earn_amount'] ?? $defaultEarnAmount)),
            'points_per_amount' => max(0, (int) ($rule['points_per_amount'] ?? $defaultRate)),
            'enabled' => (bool) ($rule['enabled'] ?? true),
        ];
    }

    public static function enabled(string $source): bool
    {
        return self::rule($source)['enabled'];
    }

    public static function points(
        int $amount,
        ?string $source = null,
        float $tierMultiplier = 1.0,
        float $membershipMultiplier = 1.0,
    ): int {
        if ($amount <= 0) {
            return 0;
        }

        $rule = self::rule($source);

        if (! $rule['enabled'] || $rule['points_per_amount'] <= 0) {
            return 0;
        }

        return (int) floor(
            ($amount / $rule['earn_amount'])
            * $rule['points_per_amount']
            * max(0.0, $tierMultiplier)
            * max(0.0, $membershipMultiplier),
        );
    }
}
