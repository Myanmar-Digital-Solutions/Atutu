<?php

namespace App\Modules\MiniApps\Support;

use Illuminate\Support\Carbon;

/**
 * Formatting helpers shared by tile status providers.
 *
 * The label shapes are what members already read on the launcher, so they live in
 * one place instead of drifting per module.
 */
trait BuildsTileStatus
{
    /**
     * @return array{label: string, tone: string, badge: int|null}
     */
    protected function entry(string $label, string $tone = StatusTone::NEUTRAL, ?int $badge = null): array
    {
        return ['label' => $label, 'tone' => $tone, 'badge' => $badge];
    }

    protected function count(int $count, string $singular, ?string $plural = null): string
    {
        return $this->number($count).' '.($count === 1 ? $singular : ($plural ?? $singular.'s'));
    }

    protected function number(int $value): string
    {
        return number_format($value);
    }

    protected function dayLabel(\DateTimeInterface|string $value): string
    {
        $date = Carbon::parse($value)->startOfDay();
        $today = today();

        return match (true) {
            $date->isSameDay($today) => 'today',
            $date->isSameDay($today->copy()->addDay()) => 'tomorrow',
            default => $date->format('j M'),
        };
    }
}
