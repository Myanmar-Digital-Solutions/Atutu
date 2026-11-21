<?php

namespace App\Modules\MiniApps\Platform;

use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Support\CarbonInterface;

/**
 * The one answer every mini app needs before it shows a price: what is this member?
 *
 * Mingalarpar tiers and generic membership plans used to be parallel concepts, so
 * each app decided eligibility on its own. An entitlement flattens both onto a
 * rank scale and records where it came from.
 */
final class Entitlement implements Arrayable
{
    public const SOURCE_NONE = 'none';

    public const SOURCE_CARD = 'mingalarpar';

    public const SOURCE_MEMBERSHIP = 'membership';

    /**
     * @param  array<string, mixed>  $perks
     */
    private function __construct(
        public readonly string $source,
        public readonly string $key,
        public readonly string $label,
        public readonly int $rank,
        public readonly ?\DateTimeInterface $expiresAt = null,
        public readonly array $perks = [],
    ) {}

    /**
     * @param  array<string, mixed>  $perks
     */
    public static function make(string $source, string $key, string $label, int $rank, ?\DateTimeInterface $expiresAt = null, array $perks = []): self
    {
        return new self($source, $key, $label, $rank, $expiresAt, $perks);
    }

    public static function none(): self
    {
        return new self(self::SOURCE_NONE, 'none', 'Member', 0);
    }

    public function holds(): bool
    {
        return $this->source !== self::SOURCE_NONE;
    }

    public function reaches(int $minimumRank): bool
    {
        return $this->rank >= $minimumRank;
    }

    public function expiresSoon(int $days = 14): bool
    {
        if ($this->expiresAt === null) {
            return false;
        }

        $expires = CarbonInterface::instance($this->expiresAt)->startOfDay();

        return $expires->lessThanOrEqualTo(today()->copy()->addDays($days));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'source' => $this->source,
            'key' => $this->key,
            'label' => $this->label,
            'rank' => $this->rank,
            'expires_at' => $this->expiresAt?->format('Y-m-d'),
            'perks' => $this->perks,
        ];
    }
}
