<?php

namespace App\Modules\Awards\Support;

use App\Modules\Awards\Models\AwardApplication;
use App\Modules\Users\Models\User;

/**
 * The one place that knows which review moves are legal.
 *
 * Every write path in the awards application workflow asks this class before it touches a
 * row, so "an approval that skipped review" or "a decided entry reopened by accident" cannot
 * be produced by whichever controller happened to be edited last. The map is the policy; the
 * services are only its clerks.
 *
 * Withdrawal is available right up until a decision is made, and never after: a member who
 * could withdraw an approved entry would be able to delete the record of a public decision.
 */
final class ApplicationWorkflow
{
    public const SUBMITTED = AwardApplication::STATUS_SUBMITTED;

    public const UNDER_REVIEW = AwardApplication::STATUS_UNDER_REVIEW;

    public const CHANGES_REQUESTED = AwardApplication::STATUS_CHANGES_REQUESTED;

    public const APPROVED = AwardApplication::STATUS_APPROVED;

    public const REJECTED = AwardApplication::STATUS_REJECTED;

    public const WITHDRAWN = AwardApplication::STATUS_WITHDRAWN;

    /**
     * @var array<string, list<string>>
     */
    public const TRANSITIONS = [
        self::SUBMITTED => [
            self::UNDER_REVIEW,
            self::CHANGES_REQUESTED,
            self::APPROVED,
            self::REJECTED,
            self::WITHDRAWN,
        ],
        self::UNDER_REVIEW => [
            self::CHANGES_REQUESTED,
            self::APPROVED,
            self::REJECTED,
            self::WITHDRAWN,
        ],
        // A corrections round trip returns to `submitted`, which is what restarts the
        // reviewer's clock and puts the entry back at the correct place in the queue.
        self::CHANGES_REQUESTED => [
            self::SUBMITTED,
            self::REJECTED,
            self::WITHDRAWN,
        ],
        self::REJECTED => [
            // Only an appeal through an operator, and it lands back under review rather
            // than straight at approved, so a reversal is still a reviewed decision.
            self::UNDER_REVIEW,
        ],
        self::APPROVED => [],
        self::WITHDRAWN => [],
    ];

    /** Moves a member may cause themselves; everything else belongs to a reviewer. */
    public const MEMBER_TARGETS = [
        self::WITHDRAWN,
        self::SUBMITTED,
    ];

    public static function canGo(string $from, string $to): bool
    {
        return in_array($to, self::TRANSITIONS[$from] ?? [], true);
    }

    /**
     * @return list<string>
     */
    public static function nextStates(string $from): array
    {
        return self::TRANSITIONS[$from] ?? [];
    }

    public static function isTerminal(string $status): bool
    {
        return self::nextStates($status) === [];
    }

    public static function isMemberTarget(string $to): bool
    {
        return in_array($to, self::MEMBER_TARGETS, true);
    }

    /**
     * A member may not decide their own entry, and neither may the person the entry is
     * about — a self-filed application reviewed by its own author is the one conflict of
     * interest an awards show cannot explain away.
     */
    public static function mayReview(?User $reviewer, ?int $applicantId, ?int $subjectId): bool
    {
        if ($reviewer === null || ! $reviewer->isAdmin()) {
            return false;
        }

        if ($applicantId !== null && (int) $reviewer->id === $applicantId) {
            return false;
        }

        return ! ($subjectId !== null && (int) $reviewer->id === $subjectId);
    }
}
