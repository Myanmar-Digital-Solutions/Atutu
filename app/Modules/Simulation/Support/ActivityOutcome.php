<?php

namespace App\Modules\Simulation\Support;

/**
 * What an activity decided and what it cost.
 *
 * A skip is a first-class result: the engine writes it to the journal so an empty
 * evening can be told apart from a broken one. `satisfied` is how an activity
 * reports the needs it actually relieved, which may be less than it promised when
 * only three cinema seats were left.
 */
final class ActivityOutcome
{
    /**
     * @param  array<string, float>  $satisfied
     * @param  array<string, mixed>  $metadata
     */
    private function __construct(
        public readonly string $outcome,
        public readonly string $title,
        public readonly ?string $narrative = null,
        public readonly int $amount = 0,
        public readonly ?string $entityType = null,
        public readonly ?int $entityId = null,
        public readonly ?int $counterpartyUserId = null,
        public readonly int $durationMinutes = 0,
        public readonly array $satisfied = [],
        public readonly array $metadata = [],
        public readonly ?string $error = null,
    ) {}

    /**
     * @param  array<string, mixed>  $metadata
     * @param  array<string, float>  $satisfied
     */
    public static function acted(
        string $title,
        int $amount = 0,
        ?string $narrative = null,
        ?string $entityType = null,
        ?int $entityId = null,
        ?int $counterpartyUserId = null,
        int $durationMinutes = 0,
        array $satisfied = [],
        array $metadata = [],
    ): self {
        return new self(
            outcome: 'acted',
            title: $title,
            narrative: $narrative,
            amount: $amount,
            entityType: $entityType,
            entityId: $entityId,
            counterpartyUserId: $counterpartyUserId,
            durationMinutes: $durationMinutes,
            satisfied: $satisfied,
            metadata: $metadata,
        );
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    public static function skipped(string $title, string $reason, array $metadata = []): self
    {
        return new self(outcome: 'skipped', title: $title, narrative: $reason, metadata: ['reason' => $reason] + $metadata);
    }

    public static function failed(string $title, string $error): self
    {
        return new self(outcome: 'failed', title: $title, error: mb_substr($error, 0, 300));
    }

    public function withNarrative(?string $narrative): self
    {
        if ($narrative === null || $narrative === $this->narrative) {
            return $this;
        }

        return new self(
            outcome: $this->outcome,
            title: $this->title,
            narrative: $narrative,
            amount: $this->amount,
            entityType: $this->entityType,
            entityId: $this->entityId,
            counterpartyUserId: $this->counterpartyUserId,
            durationMinutes: $this->durationMinutes,
            satisfied: $this->satisfied,
            metadata: $this->metadata,
            error: $this->error,
        );
    }

    public function isActed(): bool
    {
        return $this->outcome === 'acted';
    }
}
