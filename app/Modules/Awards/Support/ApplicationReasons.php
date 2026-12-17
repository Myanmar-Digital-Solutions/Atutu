<?php

namespace App\Modules\Awards\Support;

/**
 * The closed list of reasons a reviewer is allowed to give.
 *
 * Free text is where inconsistent decisions hide: two reviewers, two wordings, and nobody
 * can tell whether the same rule was applied to both members. A code per decision makes
 * rejections comparable across the platform and gives the member something they can act on,
 * while the note still carries the detail. Rejection and corrections both require one.
 */
final class ApplicationReasons
{
    public const INCOMPLETE_INFORMATION = 'incomplete_information';

    public const EVIDENCE_MISSING = 'evidence_missing';

    public const EVIDENCE_UNVERIFIABLE = 'evidence_unverifiable';

    public const OUTSIDE_ELIGIBILITY_PERIOD = 'outside_eligibility_period';

    public const NOT_ELIGIBLE_PROFILE = 'not_eligible_profile';

    public const WRONG_CATEGORY = 'wrong_category';

    public const DUPLICATE_ENTRY = 'duplicate_entry';

    public const NO_SUBJECT_CONSENT = 'no_subject_consent';

    public const BREACHES_RULES = 'breaches_rules';

    public const CATEGORY_FULL = 'category_full';

    public const OTHER = 'other';

    /**
     * @var list<string>
     */
    public const CODES = [
        self::INCOMPLETE_INFORMATION,
        self::EVIDENCE_MISSING,
        self::EVIDENCE_UNVERIFIABLE,
        self::OUTSIDE_ELIGIBILITY_PERIOD,
        self::NOT_ELIGIBLE_PROFILE,
        self::WRONG_CATEGORY,
        self::DUPLICATE_ENTRY,
        self::NO_SUBJECT_CONSENT,
        self::BREACHES_RULES,
        self::CATEGORY_FULL,
        self::OTHER,
    ];

    /**
     * @var array<string, string>
     */
    private const LABELS = [
        self::INCOMPLETE_INFORMATION => 'The form is missing information we need.',
        self::EVIDENCE_MISSING => 'Required supporting documents or images were not provided.',
        self::EVIDENCE_UNVERIFIABLE => 'The evidence provided could not be verified.',
        self::OUTSIDE_ELIGIBILITY_PERIOD => 'The work falls outside the eligible period.',
        self::NOT_ELIGIBLE_PROFILE => 'The entry does not meet the published eligibility rules.',
        self::WRONG_CATEGORY => 'The entry belongs in a different category.',
        self::DUPLICATE_ENTRY => 'An entry for this subject and category already exists.',
        self::NO_SUBJECT_CONSENT => 'The artist or business being entered has not consented.',
        self::BREACHES_RULES => 'The entry breaches the published award rules.',
        self::CATEGORY_FULL => 'This category has reached its nominee limit.',
        self::OTHER => 'See the reviewer note for details.',
    ];

    /**
     * Reasons that may be used to ask a member for something, as opposed to close the file.
     *
     * @var list<string>
     */
    public const CORRECTABLE = [
        self::INCOMPLETE_INFORMATION,
        self::EVIDENCE_MISSING,
        self::EVIDENCE_UNVERIFIABLE,
        self::NO_SUBJECT_CONSENT,
        self::WRONG_CATEGORY,
        self::OTHER,
    ];

    public static function isValid(?string $code): bool
    {
        return $code !== null && in_array($code, self::CODES, true);
    }

    public static function label(?string $code): string
    {
        return self::LABELS[(string) $code] ?? self::LABELS[self::OTHER];
    }

    /**
     * @return array<string, string>
     */
    public static function all(): array
    {
        return self::LABELS;
    }

    /**
     * Whether a member can still fix this, which is what decides between "revise and
     * resend" on their screen and a polite dead end.
     */
    public static function isCorrectable(?string $code): bool
    {
        return $code !== null && in_array($code, self::CORRECTABLE, true);
    }
}
