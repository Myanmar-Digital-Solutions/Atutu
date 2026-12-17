<?php

namespace App\Modules\Awards\Services;

use App\Modules\Awards\Models\AwardApplication;
use App\Modules\Awards\Models\AwardCategory;
use App\Modules\Awards\Models\AwardEdition;
use App\Modules\Awards\Support\ApplicationFields;
use App\Modules\Awards\Support\AwardVerticals;
use App\Modules\Shop\Models\Vendor;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The gate a filing walks through before anything is written.
 *
 * Kept apart from `EligibilityService` because they answer different questions. Eligibility
 * asks "does this entry meet the published bar?" and is allowed to say no as a decision the
 * member can appeal with better facts. This asks "is this filing even a legal request?" —
 * closed window, duplicate, over quota — and says no as a validation error, because a
 * duplicate entry is not a member who failed a rule, it is the same entry filed twice.
 *
 * Both answers are produced the same way for every member and every vertical, which is what
 * makes the workflow one workflow.
 */
final class ApplicationValidator
{
    public function __construct(
        private readonly EligibilityService $eligibility,
        private readonly AwardVerticals $verticals,
    ) {}

    public function assertEnabled(): void
    {
        if (! (bool) config('atutu.awards.applications.enabled', true)) {
            throw ValidationException::withMessages([
                'award_category_id' => ['Award entries are paused right now. Please try again later.'],
            ]);
        }
    }

    /**
     * The category must belong to an edition that is actually collecting entries.
     */
    public function assertAccepting(AwardCategory $category): void
    {
        $edition = $category->edition;

        if ($edition === null) {
            throw ValidationException::withMessages([
                'award_category_id' => ['That award is not part of a ceremony.'],
            ]);
        }

        if (! $edition->allow_applications) {
            throw ValidationException::withMessages([
                'award_category_id' => ['This ceremony is not accepting entries.'],
            ]);
        }

        if (! $category->applicationsOpen()) {
            $opens = $category->application_starts_at ?? $edition->application_opens_at;
            $closes = $category->application_ends_at ?? $edition->application_closes_at;

            // Telling the member when they can act is the difference between a rule and a
            // wall. A bare "closed" is what generates the support tickets.
            throw ValidationException::withMessages([
                'award_category_id' => [match (true) {
                    $opens !== null && now()->lt($opens) => 'Entries open '.$opens->format('j M Y').'.',
                    $closes !== null && now()->gte($closes) => 'Entries for this award closed '.$closes->diffForHumans().'.',
                    default => 'Entries are not open for this award right now.',
                }],
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed> the normalised submission
     */
    public function assertShape(AwardCategory $category, User $applicant, array $data): array
    {
        $entryType = (string) ($data['entry_type'] ?? AwardApplication::ENTRY_SELF);

        if (! in_array($entryType, AwardApplication::ENTRY_TYPES, true)) {
            throw ValidationException::withMessages([
                'entry_type' => ['Choose whether you are entering yourself or somebody else.'],
            ]);
        }

        if (! $category->acceptsEntryType($entryType)) {
            throw ValidationException::withMessages([
                'entry_type' => [$entryType === AwardApplication::ENTRY_SELF
                    ? 'This award is open to nominations by other members only.'
                    : 'This award only takes entries from the artist or business themselves.'],
            ]);
        }

        if ($entryType === AwardApplication::ENTRY_SELF && $this->subjectUserId($data) !== null
            && $this->subjectUserId($data) !== (int) $applicant->id) {
            throw ValidationException::withMessages([
                'subject_user_id' => ['A self-entry can only be about your own account.'],
            ]);
        }

        $this->assertVertical($category);

        return $data;
    }

    public function assertVertical(AwardCategory $category): void
    {
        if (! $this->verticals->isKnown($category->vertical)) {
            throw ValidationException::withMessages([
                'vertical' => ['That part of Atutu cannot host an award yet.'],
            ]);
        }
    }

    /**
     * How many entries this member already holds in a scope, counting filings and the
     * crowd-support they have given, since both consume the same allowance.
     *
     * @return array{category: int, edition: int, today: int, supports_today: int,
     *               category_limit: int, edition_limit: int, day_limit: int, support_day_limit: int}
     */
    public function quota(User $user, ?AwardCategory $category = null, ?AwardEdition $edition = null): array
    {
        $mine = fn (string $column = 'award_category_id', ?int $id = null): Builder => AwardApplication::query()
            ->where('applicant_user_id', $user->id)
            ->where('status', '!=', AwardApplication::STATUS_WITHDRAWN)
            ->when($id !== null, fn (Builder $query) => $query->where($column, $id));

        return [
            'category' => $category === null ? 0 : (int) $mine('award_category_id', $category->id)->count(),
            'edition' => $edition === null ? 0 : (int) $mine('award_edition_id', $edition->id)->count(),
            'today' => (int) AwardApplication::query()
                ->where('applicant_user_id', $user->id)
                ->whereDate('created_at', today())
                ->count(),
            'supports_today' => (int) $this->supportsToday($user),
            'category_limit' => (int) ($category?->max_applications_per_member
                ?: config('atutu.awards.applications.per_category', 3)),
            'edition_limit' => max(1, (int) config('atutu.awards.applications.per_edition', 10)),
            'day_limit' => max(1, (int) config('atutu.awards.applications.per_day', 3)),
            'support_day_limit' => max(1, (int) config('atutu.awards.applications.supports_per_day', 20)),
        ];
    }

    public function assertQuota(User $user, AwardCategory $category, AwardEdition $edition): void
    {
        $quota = $this->quota($user, $category, $edition);

        // Each limit says what it limited, because "you cannot submit" without a number
        // attached is indistinguishable from a bug to the member reading it.
        if ($quota['category'] >= $quota['category_limit']) {
            throw ValidationException::withMessages([
                'award_category_id' => ['You already have '.$quota['category_limit'].' entries in this award.'],
            ]);
        }

        if ($quota['edition'] >= $quota['edition_limit']) {
            throw ValidationException::withMessages([
                'award_category_id' => ['You may enter up to '.$quota['edition_limit'].' categories in this ceremony.'],
            ]);
        }

        if ($quota['today'] >= $quota['day_limit']) {
            throw ValidationException::withMessages([
                'award_category_id' => ['You can file '.$quota['day_limit'].' entries a day. Come back tomorrow.'],
            ]);
        }
    }

    /**
     * A member seconding an entry that already exists is not filing — they are backing it,
     * and that backing is what `AwardApplicationSupport` counts against the allowance.
     */
    public function assertSupportQuota(User $user): void
    {
        $quota = $this->quota($user);

        if ($quota['supports_today'] >= $quota['support_day_limit']) {
            throw ValidationException::withMessages([
                'support' => ['You have used all '.$quota['support_day_limit'].' of today\'s supports.'],
            ]);
        }
    }

    /**
     * @param  list<string>  $uploadedFields
     */
    public function assertEvidence(AwardCategory $category, array $payload, array $uploadedFields): void
    {
        $missing = ApplicationFields::missingEvidenceSlots($category->fieldSchema(), $payload, $uploadedFields);

        if ($missing !== []) {
            throw ValidationException::withMessages([
                'documents' => ['Please attach: '.implode(', ', $missing).'.'],
            ]);
        }
    }

    /**
     * The published eligibility bar, evaluated and refused before a row is ever written.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed> the snapshot, so it can be stored with the entry
     */
    public function assertEligible(
        AwardCategory $category,
        User $applicant,
        ?User $subject,
        array $payload,
        Collection $uploadedFields,
    ): array {
        $verdict = $this->eligibility->evaluate($category, $applicant, $subject, $payload, $uploadedFields);

        if ($verdict['status'] !== AwardApplication::ELIGIBILITY_ELIGIBLE) {
            $reasons = Collection::make($verdict['checks'])
                ->where('state', EligibilityService::FAIL)
                ->pluck('detail')
                ->filter()
                ->take(3)
                ->values()
                ->all();

            throw ValidationException::withMessages([
                'eligibility' => $reasons === []
                    ? ['This entry does not meet the published eligibility rules.']
                    : $reasons,
            ]);
        }

        return $verdict;
    }

    /**
     * One member, one live entry per subject per category.
     *
     * A withdrawal or a rejection frees the slot — the member fixed something or is entitled
     * to try again next season — but an entry still in flight may not be filed a second time.
     * Pointing at the existing id is deliberate: "you already entered this" with a link to the
     * entry is actionable, whereas "duplicate" alone reads as a lost submission.
     */
    public function assertNoDuplicate(AwardCategory $category, User $applicant, string $signature): void
    {
        $existing = AwardApplication::query()
            ->where('award_category_id', $category->id)
            ->where('applicant_user_id', $applicant->id)
            ->where('subject_signature', $signature)
            ->whereIn('status', AwardApplication::OPEN_STATUSES)
            ->latest('id')
            ->first();

        if ($existing !== null) {
            throw ValidationException::withMessages([
                'subject' => ['You already have an entry open for this award. Its reference is '.$existing->id.'.'],
            ]);
        }
    }

    /**
     * A self-entry claims the subject for the whole platform: nobody else may file about you.
     *
     * This is the rule `subject_lock` encodes. It is checked here as well so the member gets
     * a sentence rather than a database error, and re-checked by the unique index because two
     * members pressing submit in the same second is exactly when the sentence is skipped.
     */
    public function assertSubjectUnclaimed(AwardCategory $category, string $signature): void
    {
        $claimed = AwardApplication::query()
            ->where('subject_lock', AwardApplication::lockFor((int) $category->id, $signature))
            ->exists();

        if ($claimed) {
            throw ValidationException::withMessages([
                'subject' => ['This entry is already claimed by its own owner. Only they can file for this award.'],
            ]);
        }
    }

    /**
     * The subject of an entry, resolved to a stable signature.
     *
     * Resolution order is deliberate: a known Atutu account wins over a vendor over a typed
     * name, because "Sunshine Bakery" typed by two people is one subject only if the system
     * can see past the spelling — and an account id is the only spelling that never drifts.
     *
     * @param  array<string, mixed>  $data
     */
    public function signature(AwardCategory $category, array $data, string $name): string
    {
        return AwardApplication::signatureFor(
            $this->subjectUserId($data),
            $this->subjectVendorId($data),
            $name,
        );
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function subjectUserId(array $data): ?int
    {
        $id = $data['subject_user_id'] ?? null;

        return is_numeric($id) && (int) $id > 0 ? (int) $id : null;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function subjectVendorId(array $data): ?int
    {
        $id = $data['subject_vendor_id'] ?? null;

        return is_numeric($id) && (int) $id > 0 ? (int) $id : null;
    }

    public function vendorOwnedBy(int $vendorId, User $user): bool
    {
        return Vendor::query()->whereKey($vendorId)->where('user_id', $user->id)->exists();
    }

    private function supportsToday(User $user): int
    {
        return DB::table('award_application_supports')
            ->where('user_id', $user->id)
            ->whereDate('created_at', today())
            ->count();
    }
}
