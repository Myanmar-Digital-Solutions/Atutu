<?php

namespace App\Modules\Simulation\Support;

/**
 * Deterministic randomness for one citizen's day.
 *
 * A draw is keyed by (citizen seed, simulated date, label), never by wall-clock
 * time or process state, so replaying the same simulated day with the same code
 * produces the same lives. That property is the only way a surprising journal
 * entry can be reproduced and fixed.
 */
final class Randomness
{
    public function __construct(private readonly int $seed, private readonly string $date) {}

    public static function for(int $citizenSeed, string $date): self
    {
        return new self($citizenSeed, $date);
    }

    public function float(string $label): float
    {
        // crc32 spans 32 bits, so the divisor must too — PHP_INT_MAX here would
        // squash every draw to zero and every citizen would behave identically.
        return (crc32($this->seed.'|'.$this->date.'|'.$label) & 0x7FFFFFFF) / 0x7FFFFFFF;
    }

    public function between(string $label, int $min, int $max): int
    {
        if ($max <= $min) {
            return $min;
        }

        return $min + min($max - $min, (int) floor($this->float($label) * ($max - $min + 1)));
    }

    public function chance(string $label, float $probability): bool
    {
        return $this->float($label) < $probability;
    }

    /**
     * @template T
     *
     * @param  list<T>  $options
     * @return T|null
     */
    public function pick(string $label, array $options): mixed
    {
        if ($options === []) {
            return null;
        }

        $index = (int) floor($this->float($label) * count($options)) % count($options);

        return $options[$index];
    }

    /**
     * A symmetric -1..1 perturbation used by the scorer so two citizens with the
     * same needs still diverge.
     */
    public function drift(string $label): float
    {
        return ($this->float($label) * 2) - 1;
    }
}
