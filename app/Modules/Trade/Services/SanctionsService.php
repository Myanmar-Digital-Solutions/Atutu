<?php

namespace App\Modules\Trade\Services;

use App\Modules\Trade\Models\TradeOrganization;
use App\Modules\Trade\Models\TradeRiskFlag;
use App\Modules\Trade\Models\TradeSanctionsEntry;
use App\Modules\Trade\Models\TradeScreeningResult;
use App\Modules\Users\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Name-and-alias screening against the local sanctions list. A hit is stored
 * as a potential match; only a compliance reviewer can confirm or clear it,
 * so screening never blocks trade by itself.
 */
class SanctionsService
{
    public function __construct(private readonly TradeAuditService $audit) {}

    public function screenOrganization(?User $actor, TradeOrganization $organization): TradeScreeningResult
    {
        return $this->screen(
            $actor,
            (string) $organization->name,
            array_values(array_filter([
                (string) $organization->legal_name,
            ])),
            (int) $organization->id,
            $organization->getMorphClass(),
            (int) $organization->getKey(),
        );
    }

    /**
     * @param  list<string>  $aliases
     */
    public function screen(
        ?User $actor,
        string $name,
        array $aliases,
        ?int $organizationId,
        string $subjectType,
        int $subjectId,
    ): TradeScreeningResult {
        [$best, $score] = $this->match($name, $aliases);
        $threshold = max(1, (int) config('atutu.trades.risk.match_threshold', 80));
        $status = $best !== null && $score >= $threshold
            ? TradeScreeningResult::STATUS_POTENTIAL
            : TradeScreeningResult::STATUS_CLEAR;

        $result = TradeScreeningResult::query()->create([
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'organization_id' => $organizationId,
            'matched_entry_id' => $best?->id,
            'status' => $status,
            'score' => $score,
            'screened_by' => $actor?->id,
            'screened_at' => now(),
            'metadata' => [
                'checked_name' => $name,
                'threshold' => $threshold,
            ],
        ]);

        $this->audit->record($result, 'screening.recorded', $actor, $organizationId, null, $status, null, [
            'score' => $score,
            'matched_entry_id' => $best?->id,
        ]);

        return $result;
    }

    public function review(User $reviewer, TradeScreeningResult $result, string $status, ?string $note = null): TradeScreeningResult
    {
        if (! in_array($status, [
            TradeScreeningResult::STATUS_CLEAR,
            TradeScreeningResult::STATUS_CONFIRMED,
        ], true)) {
            throw ValidationException::withMessages([
                'status' => ['Choose clear or confirmed.'],
            ]);
        }

        $from = $result->status;

        $result->forceFill([
            'status' => $status,
            'metadata' => array_merge((array) $result->metadata, [
                'reviewed_by' => $reviewer->id,
                'reviewed_at' => now()->toIso8601String(),
                'review_note' => $note,
            ]),
        ])->save();

        $this->audit->record($result, 'screening.reviewed', $reviewer, $result->organization_id, $from, $status, $note);

        if ($status === TradeScreeningResult::STATUS_CONFIRMED) {
            $this->raiseFlag($reviewer, $result);
        }

        return $result->refresh()->load(['matchedEntry', 'organization', 'screener']);
    }

    /**
     * Latest screening for an organization, used by risk evaluation.
     */
    public function latestForOrganization(TradeOrganization $organization): ?TradeScreeningResult
    {
        return TradeScreeningResult::query()
            ->where('subject_type', $organization->getMorphClass())
            ->where('subject_id', $organization->getKey())
            ->latest('id')
            ->first();
    }

    /**
     * @param  list<string>  $aliases
     * @return array{0: TradeSanctionsEntry|null, 1: int}
     */
    private function match(string $name, array $aliases): array
    {
        $names = array_values(array_filter(array_map(
            fn ($value) => TradeSanctionsEntry::normalize((string) $value),
            array_merge([$name], $aliases),
        )));

        if ($names === []) {
            return [null, 0];
        }

        $tokenSets = array_map(fn (string $value) => array_values(array_unique(explode(' ', $value))), $names);
        $best = null;
        $bestScore = 0;

        /** @var Collection<int, TradeSanctionsEntry> $entries */
        $entries = TradeSanctionsEntry::query()->active()->get();

        foreach ($entries as $entry) {
            $candidates = array_values(array_unique(array_merge(
                [TradeSanctionsEntry::normalize((string) $entry->name)],
                $entry->normalizedAliases(),
            )));

            foreach ($candidates as $candidate) {
                if ($candidate === '') {
                    continue;
                }

                $score = 0;

                foreach ($names as $index => $value) {
                    if ($value === $candidate) {
                        $score = max($score, 100);
                    } elseif (str_contains(' '.$value.' ', ' '.$candidate.' ')) {
                        $score = max($score, 90);
                    } else {
                        $candidateTokens = array_values(array_unique(explode(' ', $candidate)));

                        if (count($candidateTokens) >= 2
                            && array_diff($candidateTokens, $tokenSets[$index]) === []) {
                            $score = max($score, 85);
                        }
                    }
                }

                if ($score > $bestScore) {
                    $bestScore = $score;
                    $best = $entry;
                }
            }
        }

        return [$best, $bestScore];
    }

    private function raiseFlag(User $reviewer, TradeScreeningResult $result): void
    {
        $exists = TradeRiskFlag::query()
            ->where('subject_type', $result->subject_type)
            ->where('subject_id', $result->subject_id)
            ->where('signal', TradeRiskFlag::SIGNAL_SANCTIONS_MATCH)
            ->where('status', TradeRiskFlag::STATUS_OPEN)
            ->exists();

        if ($exists) {
            return;
        }

        $flag = TradeRiskFlag::query()->create([
            'subject_type' => $result->subject_type,
            'subject_id' => $result->subject_id,
            'organization_id' => $result->organization_id,
            'signal' => TradeRiskFlag::SIGNAL_SANCTIONS_MATCH,
            'severity' => TradeRiskFlag::SEVERITY_CRITICAL,
            'status' => TradeRiskFlag::STATUS_OPEN,
            'details' => [
                'screening_id' => $result->id,
                'matched_entry_id' => $result->matched_entry_id,
                'score' => $result->score,
            ],
        ]);

        $this->audit->record($flag, 'risk.flagged', $reviewer, $result->organization_id, null, TradeRiskFlag::STATUS_OPEN, null, [
            'signal' => TradeRiskFlag::SIGNAL_SANCTIONS_MATCH,
        ]);
    }
}
