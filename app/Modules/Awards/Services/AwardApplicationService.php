<?php

namespace App\Modules\Awards\Services;

use App\Modules\Awards\Models\AwardApplication;
use App\Modules\Awards\Models\AwardApplicationDocument;
use App\Modules\Awards\Models\AwardApplicationEvent;
use App\Modules\Awards\Models\AwardApplicationSupport;
use App\Modules\Awards\Models\AwardCategory;
use App\Modules\Awards\Support\ApplicationFields;
use App\Modules\Awards\Support\ApplicationReasons;
use App\Modules\Awards\Support\ApplicationWorkflow;
use App\Modules\Awards\Support\AwardApplicationMedia;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shop\Models\Vendor;
use App\Modules\Users\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * The only place an award entry changes state.
 *
 * Every stage of the workflow — filing, correcting, seconding, deciding, withdrawing — runs
 * through this class, and every one of them does the same four things in the same order:
 * guard the transition, write the row, append to the timeline, tell the people concerned.
 * A stage that skipped one of those four is how an award ends up approved that nobody can
 * explain, so there is exactly one code path and it is not optional.
 *
 * Two rules are enforced here rather than in a controller because controllers get added:
 * approval re-runs eligibility (an entry can become ineligible between filing and decision,
 * and "the admin said yes" is not a substitute for "the member met the bar"), and a reviewer
 * may never decide an entry about themselves.
 */
final class AwardApplicationService
{
    public function __construct(
        private readonly ApplicationValidator $validator,
        private readonly EligibilityService $eligibility,
        private readonly AwardApplicationMedia $media,
        private readonly NotificationService $notifications,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * File an entry. Validation happens before the first INSERT so a rejected filing leaves
     * no half-built application for the member to wonder about later.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, list<UploadedFile>>  $files  keyed by evidence slot
     */
    public function submit(User $applicant, array $data, array $files = []): AwardApplication
    {
        $this->validator->assertEnabled();

        $category = $this->category((int) ($data['award_category_id'] ?? 0));
        $edition = $category->edition;

        if ($edition === null) {
            throw ValidationException::withMessages([
                'award_category_id' => ['That award is not part of a ceremony.'],
            ]);
        }

        $this->validator->assertAccepting($category);
        $this->validator->assertShape($category, $applicant, $data);
        $this->validator->assertQuota($applicant, $category, $edition);

        $payload = $this->payloadFor($category, $data);
        $subject = $this->resolveSubject($category, $applicant, $data, $payload);
        $name = $this->subjectName($data, $payload, $subject, $applicant);
        $signature = AwardApplication::signatureFor(
            $subject?->id,
            $this->validator->subjectVendorId($data),
            $name,
        );

        $this->validator->assertNoDuplicate($category, $applicant, $signature);
        $this->validator->assertEvidence($category, $payload, array_keys($files));

        // The lock is only claimed by a self-entry: a crowd is allowed to second the same
        // artist through separate filings, and a single unique column must not pretend
        // otherwise or the second fan gets an error instead of a counted support.
        $entryType = (string) ($data['entry_type'] ?? AwardApplication::ENTRY_SELF);

        // A self-entry claims the subject for the category: nobody else may file about you.
        // The crowd seconding the same artist through separate filings are not filing, they
        // are backing, so a nominee entry leaves the lock free.
        if ($entryType === AwardApplication::ENTRY_SELF) {
            $this->validator->assertSubjectUnclaimed($category, $signature);
        }

        $verdict = $this->validator->assertEligible($category, $applicant, $subject, $payload, $this->slotNames($files));

        $application = DB::transaction(function () use (
            $applicant, $category, $edition, $data, $payload, $subject, $name, $signature, $entryType, $files, $verdict,
        ): AwardApplication {
            $application = AwardApplication::query()->create([
                'reference' => $this->uniqueReference((int) $edition->id),
                'award_edition_id' => $edition->id,
                'award_category_id' => $category->id,
                'vertical' => $category->vertical,
                'entry_type' => $entryType,
                'applicant_user_id' => $applicant->id,
                'subject_user_id' => $subject?->id,
                'subject_vendor_id' => $this->validator->subjectVendorId($data),
                'subject_signature' => $signature,
                'subject_lock' => $entryType === AwardApplication::ENTRY_SELF
                    ? AwardApplication::lockFor((int) $category->id, $signature)
                    : null,
                'name' => Str::limit($name, 160),
                'name_myanmar' => filled($data['name_myanmar'] ?? null) ? Str::limit((string) $data['name_myanmar'], 160) : null,
                'work_title' => filled($data['work_title'] ?? null) ? Str::limit((string) $data['work_title'], 200) : null,
                'work_url' => filled($data['work_url'] ?? null) ? Str::limit((string) $data['work_url'], 500) : null,
                'representative_name' => filled($data['representative_name'] ?? null) ? Str::limit((string) $data['representative_name'], 160) : null,
                'city' => filled($data['city'] ?? null) ? Str::limit((string) $data['city'], 120) : null,
                'bio' => filled($data['bio'] ?? null) ? Str::limit((string) $data['bio'], 4000) : null,
                'payload' => $payload,
                'eligibility_snapshot' => $verdict,
                'eligibility_status' => $verdict['status'],
                'status' => AwardApplication::STATUS_SUBMITTED,
                'revision' => 1,
            ]);

            $this->storeAll($application, $applicant, $files);

            $this->record($application, AwardApplicationEvent::TYPE_SUBMITTED, $applicant,
                null, AwardApplication::STATUS_SUBMITTED,
                'Entry received. Reference '.$application->reference.'.');

            $this->record($application, $verdict['status'] === AwardApplication::ELIGIBILITY_ELIGIBLE
                ? AwardApplicationEvent::TYPE_VALIDATED
                : AwardApplicationEvent::TYPE_VALIDATION_FAILED, null,
                AwardApplication::STATUS_SUBMITTED, AwardApplication::STATUS_SUBMITTED,
                $verdict['status'] === AwardApplication::ELIGIBILITY_ELIGIBLE
                    ? 'Eligibility checks passed when the entry was filed.'
                    : 'Eligibility flags: '.implode(', ', $verdict['failed']).'.',
                ['failed' => $verdict['failed']]);

            return $application;
        });

        $this->notifyStage($application, 'submitted');
        $this->audit->log('awards.application.submitted', $applicant, $application, [
            'reference' => $application->reference,
            'category' => $category->id,
            'vertical' => $application->vertical,
            'eligibility' => $verdict['status'],
        ]);

        return $this->maybeAutoApprove($application);
    }

    /**
     * Answer a request for corrections. The entry keeps its identity and gains a revision so
     * the reviewer can see this is round two, and the previous answers stay in the payload
     * history rather than being overwritten silently.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, list<UploadedFile>>  $files
     */
    public function resubmit(AwardApplication $application, User $applicant, array $data, array $files = []): AwardApplication
    {
        $this->assertOwner($application, $applicant);

        if (! in_array($application->status, [AwardApplication::STATUS_CHANGES_REQUESTED, AwardApplication::STATUS_SUBMITTED], true)) {
            throw ValidationException::withMessages([
                'status' => ['This entry is '.$application->status.' and cannot be edited.'],
            ]);
        }

        if ($application->correctionsLapsed()) {
            throw ValidationException::withMessages([
                'status' => ['The window to answer corrections closed '.$application->corrections_due_at->diffForHumans().'. Ask the organisers to reopen it.'],
            ]);
        }

        $category = $application->category;

        if ($category === null) {
            throw ValidationException::withMessages([
                'award_category_id' => ['That award no longer exists.'],
            ]);
        }

        $this->validator->assertEnabled();
        $this->validator->assertShape($category, $applicant, array_merge($application->toArray(), $data));

        // Answers already given survive a correction round; only the slots the member
        // actually re-typed change. Silently blanking a field they filled last month would
        // make every correction worse than the one it fixes.
        $payload = $this->payloadFor($category, ['payload' => array_merge(
            (array) $application->payload,
            (array) ($data['payload'] ?? []),
        )]);
        $subject = $application->subject;
        $verdict = $this->validator->assertEligible($category, $applicant, $subject, $payload, $this->slotNames($files));

        DB::transaction(function () use ($application, $applicant, $payload, $files, $verdict): void {
            $from = $application->status;

            $application->forceFill([
                'payload' => $payload,
                'eligibility_snapshot' => $verdict,
                'eligibility_status' => $verdict['status'],
                'status' => AwardApplication::STATUS_SUBMITTED,
                'revision' => (int) $application->revision + 1,
                'corrections_due_at' => null,
            ])->save();

            $this->storeAll($application, $applicant, $files);

            $this->record($application, AwardApplicationEvent::TYPE_RESUBMITTED, $applicant,
                $from, AwardApplication::STATUS_SUBMITTED,
                'Corrections answered (revision '.$application->revision.'). The reviewer\'s clock restarted.');
        });

        $this->notifyStage($application, 'resubmitted');
        $this->audit->log('awards.application.resubmitted', $applicant, $application, [
            'reference' => $application->reference,
            'revision' => $application->revision,
            'eligibility' => $verdict['status'],
        ]);

        return $this->maybeAutoApprove($application);
    }

    public function addDocument(AwardApplication $application, User $actor, UploadedFile $file, ?string $slot = null, ?string $caption = null): AwardApplicationDocument
    {
        $this->assertEditable($application, $actor);

        $schema = $application->category?->fieldSchema() ?? [];
        $slot = $slot === null ? null : ApplicationFields::keyify($slot);
        $field = $slot === null ? null : ApplicationFields::field($schema, $slot);

        if ($slot !== null && $field === null) {
            throw ValidationException::withMessages([
                'field' => ['This award has no evidence slot called "'.$slot.'".'],
            ]);
        }

        $document = DB::transaction(function () use ($application, $actor, $file, $slot, $caption, $field): AwardApplicationDocument {
            $document = $this->store($application, $actor, $file, $slot, $caption, $field);

            $this->record($application, AwardApplicationEvent::TYPE_DOCUMENT_ADDED, $actor,
                $application->status, $application->status,
                'Attached '.($slot ?? 'supporting material').': '.$document->original_name);

            return $document;
        });

        $this->audit->log('awards.application.document_added', $actor, $application, [
            'reference' => $application->reference,
            'document' => $document->id,
            'slot' => $slot,
        ]);

        return $document;
    }

    /**
     * A link counts as evidence too — a streaming single proves its own release.
     */
    public function addLink(AwardApplication $application, User $actor, string $url, ?string $slot = null, ?string $caption = null): AwardApplicationDocument
    {
        $this->assertEditable($application, $actor);

        $document = AwardApplicationDocument::query()->create([
            'award_application_id' => $application->id,
            'uploaded_by' => $actor->id,
            'field' => $slot === null ? null : Str::slug($slot),
            'kind' => AwardApplicationDocument::KIND_LINK,
            'url' => Str::limit($url, 600),
            'caption' => $caption === null ? null : Str::limit($caption, 300),
            'scan_status' => AwardApplicationDocument::SCAN_SKIPPED,
        ]);

        $this->record($application, AwardApplicationEvent::TYPE_DOCUMENT_ADDED, $actor,
            $application->status, $application->status, 'Linked '.$document->url);

        return $document;
    }

    public function removeDocument(AwardApplication $application, User $actor, AwardApplicationDocument $document): void
    {
        $this->assertEditable($application, $actor);

        if ((int) $document->award_application_id !== (int) $application->id) {
            throw ValidationException::withMessages([
                'document' => ['That file does not belong to this entry.'],
            ]);
        }

        $document->delete();

        $this->record($application, AwardApplicationEvent::TYPE_DOCUMENT_REMOVED, $actor,
            $application->status, $application->status, 'Removed '.$document->reference().'.');

        $this->audit->log('awards.application.document_removed', $actor, $application, [
            'reference' => $application->reference,
            'slot' => $document->field,
        ]);
    }

    /**
     * Second an entry somebody else filed. This is the old fan nomination, and it is the
     * thing the quota hole lived in: support is a row with a unique (entry, member) index,
     * so the same fan cannot count twice, and it never touches the entry's own status.
     */
    public function support(AwardApplication $application, User $member, ?string $reason = null): AwardApplicationSupport
    {
        if (! $application->isOpen() || $application->status === AwardApplication::STATUS_WITHDRAWN) {
            throw ValidationException::withMessages([
                'support' => ['This entry is closed and can no longer be supported.'],
            ]);
        }

        $this->validator->assertSupportQuota($member);

        if ((int) $application->applicant_user_id === (int) $member->id) {
            throw ValidationException::withMessages([
                'support' => ['You filed this entry yourself — supporting it would be counting twice.'],
            ]);
        }

        $support = DB::transaction(function () use ($application, $member, $reason): ?AwardApplicationSupport {
            // The read and the write are one statement on a unique index, so two requests that
            // race each other cannot both insert. One of them loses at the database, which is
            // the only way a double-clicked button cannot quietly become two supporters.
            $support = AwardApplicationSupport::query()->firstOrCreate([
                'award_application_id' => $application->id,
                'user_id' => $member->id,
            ], [
                'reason' => $reason === null ? null : Str::limit($reason, 300),
            ]);

            // A row that already existed is a second, deliberate click rather than a race, and
            // a client retrying its own request is handled upstream by the idempotency key. The
            // allowance is per member per entry, so saying so is the honest answer.
            if (! $support->wasRecentlyCreated) {
                throw ValidationException::withMessages([
                    'support' => ['You already supported this entry.'],
                ]);
            }

            $application->increment('supports_count');

            $this->record($application, AwardApplicationEvent::TYPE_SUPPORTED, $member,
                $application->status, $application->status,
                'A member seconded this entry.',
                ['supports_count' => (int) $application->supports_count]);

            return $support;
        });

        if ($support !== null) {
            $this->notifySupporters($application, $member);
        }

        return $support;
    }

    public function unsupport(AwardApplication $application, User $member): void
    {
        $support = AwardApplicationSupport::query()
            ->where('award_application_id', $application->id)
            ->where('user_id', $member->id)
            ->first();

        if ($support === null) {
            return;
        }

        $support->delete();
        $application->decrement('supports_count');

        $this->record($application, AwardApplicationEvent::TYPE_SUPPORTED, $member,
            $application->status, $application->status, 'A member withdrew their support.');
    }

    public function withdraw(AwardApplication $application, User $actor, ?string $note = null): AwardApplication
    {
        $this->assertOwner($application, $actor);
        $this->assertTransition($application, AwardApplication::STATUS_WITHDRAWN);

        if (! $application->isOpen()) {
            throw ValidationException::withMessages([
                'status' => ['A decided entry cannot be withdrawn.'],
            ]);
        }

        $from = $application->status;

        $application->forceFill([
            'status' => AwardApplication::STATUS_WITHDRAWN,
            'closed_at' => now(),
            // Freeing the lock is what lets the member (or anyone) file this subject again.
            'subject_lock' => null,
        ])->save();

        $this->record($application, AwardApplicationEvent::TYPE_WITHDRAWN, $actor,
            $from, AwardApplication::STATUS_WITHDRAWN,
            'Withdrawn by the member.'.($note === null ? '' : ' '.$note));

        $this->notifyStage($application, 'withdrawn');
        $this->audit->log('awards.application.withdrawn', $actor, $application, ['reference' => $application->reference]);

        return $application;
    }

    public function claimForReview(AwardApplication $application, User $reviewer): AwardApplication
    {
        $this->assertReviewer($application, $reviewer);
        $this->assertTransition($application, AwardApplication::STATUS_UNDER_REVIEW);

        if (! $application->isAwaitingReview()) {
            throw ValidationException::withMessages([
                'status' => ['This entry is not waiting for a reviewer.'],
            ]);
        }

        $from = $application->status;

        $application->forceFill(['status' => AwardApplication::STATUS_UNDER_REVIEW])->save();

        $this->record($application, AwardApplicationEvent::TYPE_UNDER_REVIEW, $reviewer,
            $from, AwardApplication::STATUS_UNDER_REVIEW,
            'A reviewer opened this entry.');

        $this->notifyStage($application, 'under_review');
        $this->audit->log('awards.application.under_review', $reviewer, $application, ['reference' => $application->reference]);

        return $application;
    }

    /**
     * Send it back rather than deciding it. `changes_requested` is the humane answer to an
     * incomplete file — a rejection with "evidence missing" costs the member a season, the
     * same request with a window costs them an afternoon.
     */
    public function requestChanges(AwardApplication $application, User $reviewer, string $code, ?string $note = null): AwardApplication
    {
        $this->assertReviewer($application, $reviewer);
        $this->assertTransition($application, AwardApplication::STATUS_CHANGES_REQUESTED);
        $this->assertReason($code, correctable: true);

        $days = max(1, (int) config('atutu.awards.review.corrections_days', 14));
        $from = $application->status;

        $application->forceFill([
            'status' => AwardApplication::STATUS_CHANGES_REQUESTED,
            'reviewed_by' => $reviewer->id,
            'reviewed_at' => now(),
            'decision_code' => $code,
            'decision_note' => $note === null ? null : Str::limit($note, 2000),
            'corrections_due_at' => now()->addDays($days),
        ])->save();

        $this->record($application, AwardApplicationEvent::TYPE_CHANGES_REQUESTED, $reviewer,
            $from, AwardApplication::STATUS_CHANGES_REQUESTED,
            ApplicationReasons::label($code).'. You have '.$days.' days to answer.',
            ['code' => $code, 'due_at' => $application->corrections_due_at?->toIso8601String()]);

        $this->notifyStage($application, 'changes_requested');
        $this->audit->log('awards.application.changes_requested', $reviewer, $application, [
            'reference' => $application->reference,
            'code' => $code,
        ]);

        return $application;
    }

    /**
     * Approve. Eligibility is re-evaluated here, at the moment of the decision, and a failed
     * bar stops the approval — the point of the whole class.
     */
    public function approve(AwardApplication $application, User $reviewer, ?string $note = null): AwardApplication
    {
        $this->assertReviewer($application, $reviewer);
        $this->assertTransition($application, AwardApplication::STATUS_APPROVED);

        $category = $application->category;
        $applicant = $application->applicant;

        if ($category === null || $applicant === null) {
            throw ValidationException::withMessages([
                'eligibility' => ['The award or the member behind this entry no longer exists, so it cannot be approved.'],
            ]);
        }

        $verdict = $this->eligibility->evaluate(
            $category,
            $applicant,
            $application->subject,
            (array) $application->payload,
            $application->documents->pluck('field')->filter(),
        );

        if ($verdict['status'] !== AwardApplication::ELIGIBILITY_ELIGIBLE) {
            throw ValidationException::withMessages([
                'eligibility' => ['This entry no longer meets the eligibility rules: '.implode(', ', $verdict['failed']).'.'],
            ]);
        }

        $this->assertCategoryCapacity($application);

        $from = $application->status;

        DB::transaction(function () use ($application, $reviewer, $note, $from, $verdict): void {
            $application->forceFill([
                'status' => AwardApplication::STATUS_APPROVED,
                'reviewed_by' => $reviewer->id,
                'reviewed_at' => now(),
                'decision_code' => null,
                'decision_note' => $note === null ? null : Str::limit($note, 2000),
                'eligibility_snapshot' => $verdict,
                'eligibility_status' => $verdict['status'],
                'corrections_due_at' => null,
                'processing_status' => AwardApplication::PROCESSING_NOT_STARTED,
            ])->save();

            $this->record($application, AwardApplicationEvent::TYPE_APPROVED, $reviewer,
                $from, AwardApplication::STATUS_APPROVED,
                'Approved. The entry now goes into the ballot.',
                ['processing' => AwardApplication::PROCESSING_NOT_STARTED]);
        });

        $this->notifyStage($application, 'approved');
        $this->audit->log('awards.application.approved', $reviewer, $application, [
            'reference' => $application->reference,
            'eligibility' => $verdict['status'],
        ]);

        return $application;
    }

    public function reject(AwardApplication $application, User $reviewer, string $code, ?string $note = null): AwardApplication
    {
        $this->assertReviewer($application, $reviewer);
        $this->assertTransition($application, AwardApplication::STATUS_REJECTED);
        $this->assertReason($code, correctable: false);

        $from = $application->status;

        $application->forceFill([
            'status' => AwardApplication::STATUS_REJECTED,
            'reviewed_by' => $reviewer->id,
            'reviewed_at' => now(),
            'decision_code' => $code,
            'decision_note' => $note === null ? null : Str::limit($note, 2000),
            'corrections_due_at' => null,
            'closed_at' => now(),
            'subject_lock' => null,
        ])->save();

        $this->record($application, AwardApplicationEvent::TYPE_REJECTED, $reviewer,
            $from, AwardApplication::STATUS_REJECTED,
            'Not approved: '.ApplicationReasons::label($code).'.',
            ['code' => $code]);

        $this->notifyStage($application, 'rejected');
        $this->audit->log('awards.application.rejected', $reviewer, $application, [
            'reference' => $application->reference,
            'code' => $code,
        ]);

        return $application;
    }

    /**
     * Put a decided entry back in front of a reviewer. Allowed from `rejected` only, which is
     * what keeps an approved-and-already-processed entry from being un-decided into a ballot
     * people have already voted in.
     */
    public function reopen(AwardApplication $application, User $reviewer, ?string $note = null): AwardApplication
    {
        $this->assertReviewer($application, $reviewer);
        $this->assertTransition($application, AwardApplication::STATUS_UNDER_REVIEW);

        if ($application->status !== AwardApplication::STATUS_REJECTED) {
            throw ValidationException::withMessages([
                'status' => ['Only a rejected entry can be reopened. An approved one has already been processed.'],
            ]);
        }

        $from = $application->status;

        $application->forceFill([
            'status' => AwardApplication::STATUS_UNDER_REVIEW,
            'closed_at' => null,
            'decision_code' => null,
            'decision_note' => null,
        ])->save();

        $this->record($application, AwardApplicationEvent::TYPE_REOPENED, $reviewer,
            $from, AwardApplication::STATUS_UNDER_REVIEW,
            'Reopened for review.'.($note === null ? '' : ' '.$note));

        $this->notifyStage($application, 'reopened');
        $this->audit->log('awards.application.reopened', $reviewer, $application, ['reference' => $application->reference]);

        return $application;
    }

    /**
     * An internal remark. Goes on the audit record and the reviewer's timeline, never the
     * member's — this is where a reviewer writes "the licence photo is unreadable" to whoever
     * picks the file up next without that sentence reaching the applicant as a decision.
     */
    public function note(AwardApplication $application, User $reviewer, string $message): void
    {
        $this->assertReviewer($application, $reviewer);

        $this->record($application, AwardApplicationEvent::TYPE_NOTE, $reviewer,
            $application->status, $application->status, Str::limit($message, 2000));

        $this->audit->log('awards.application.noted', $reviewer, $application, ['reference' => $application->reference]);
    }

    public function reviewDocument(AwardApplicationDocument $document, User $reviewer, string $state, ?string $note = null): AwardApplicationDocument
    {
        if (! in_array($state, [AwardApplicationDocument::REVIEW_ACCEPTED, AwardApplicationDocument::REVIEW_REJECTED], true)) {
            throw ValidationException::withMessages([
                'review_state' => ['Choose accepted or rejected.'],
            ]);
        }

        $application = $document->application ?? AwardApplication::query()->findOrFail((int) $document->award_application_id);

        $this->assertReviewer($application, $reviewer);

        $document->forceFill([
            'review_state' => $state,
            'review_note' => $note === null ? null : Str::limit($note, 300),
        ])->save();

        $this->record($application, AwardApplicationEvent::TYPE_DOCUMENT_REVIEWED, $reviewer,
            $application->status, $application->status,
            $document->reference().' was '.$state.' by a reviewer.');

        return $document;
    }

    /**
     * The opt-in shortcut for a season that wants same-second acceptances. It still calls
     * `approve()`, so a system approval carries the same eligibility re-check, event, audit
     * line and notification as a human one — a fast lane, not a different set of rules.
     */
    private function maybeAutoApprove(AwardApplication $application): AwardApplication
    {
        if (! (bool) config('atutu.awards.review.auto_approve_eligible', false)) {
            return $application;
        }

        if ($application->eligibility_status !== AwardApplication::ELIGIBILITY_ELIGIBLE) {
            return $application;
        }

        $system = $this->systemReviewer();

        if ($system === null || ! ApplicationWorkflow::mayReview($system, (int) $application->applicant_user_id, $application->subject_user_id)) {
            return $application;
        }

        try {
            return $this->approve($application, $system, 'Auto-approved: every published eligibility rule passed on filing.');
        } catch (ValidationException) {
            // A category that is full, or a rule that moved since filing, simply leaves the
            // entry in the queue. The automation must never be a reason an entry disappears.
            return $application->refresh();
        }
    }

    private function systemReviewer(): ?User
    {
        return User::query()->where('is_admin', true)->orderBy('id')->first();
    }

    private function category(int $id): AwardCategory
    {
        $category = AwardCategory::query()->with('edition')->find($id);

        if ($category === null) {
            throw ValidationException::withMessages([
                'award_category_id' => ['Choose an award to enter.'],
            ]);
        }

        return $category;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function payloadFor(AwardCategory $category, array $data): array
    {
        $schema = $category->fieldSchema();
        $declared = ApplicationFields::validationRules($schema);
        $answers = (array) ($data['payload'] ?? []);

        if ($declared === []) {
            return $answers;
        }

        // Validated here rather than trusting the caller, because the same schema has to hold
        // whether the entry arrived from the web client, the API or an operator's back-office.
        $allowed = [];

        foreach ($schema as $field) {
            $key = (string) $field['key'];

            if (array_key_exists($key, $answers)) {
                $allowed[$key] = $answers[$key];
            }
        }

        $validated = validator(
            ['payload' => $allowed],
            $declared,
        )->validate();

        return (array) ($validated['payload'] ?? []);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function resolveSubject(AwardCategory $category, User $applicant, array $data, array $payload): ?User
    {
        $entryType = (string) ($data['entry_type'] ?? AwardApplication::ENTRY_SELF);
        $id = $this->validator->subjectUserId($data);

        if ($entryType === AwardApplication::ENTRY_SELF) {
            return $applicant;
        }

        if ($id !== null) {
            $subject = User::query()->find($id);

            if ($subject === null) {
                throw ValidationException::withMessages([
                    'subject_user_id' => ['That Atutu member could not be found.'],
                ]);
            }

            return $subject;
        }

        // A business nominated by name is still a member's business if a vendor record
        // resolves to one, and linking it means the owner sees the entry instead of hearing
        // about it a season later.
        $vendorId = $this->validator->subjectVendorId($data);

        if ($vendorId !== null) {
            $vendor = Vendor::query()->find($vendorId);

            if ($vendor === null) {
                throw ValidationException::withMessages([
                    'subject_vendor_id' => ['That business could not be found.'],
                ]);
            }

            return $vendor->user_id === null ? null : User::query()->find((int) $vendor->user_id);
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $payload
     */
    private function subjectName(array $data, array $payload, ?User $subject, User $applicant): string
    {
        foreach ([
            $data['name'] ?? null,
            $payload['name'] ?? null,
            $payload['business_name'] ?? null,
            $payload['artist_name'] ?? null,
        ] as $candidate) {
            if (filled($candidate)) {
                return trim((string) $candidate);
            }
        }

        return trim((string) ($subject?->display_name ?? $applicant->display_name));
    }

    /**
     * @param  array<string, list<UploadedFile>>  $files
     * @return array<string, UploadedFile>
     */
    private function flatten(array $files): array
    {
        $out = [];

        foreach ($files as $slot => $group) {
            foreach ((array) $group as $file) {
                if ($file instanceof UploadedFile) {
                    $out[(string) $slot] = $file;
                }
            }
        }

        return $out;
    }

    /**
     * @param  array<string, list<UploadedFile>>  $files
     * @return Collection<int, string>
     */
    private function slotNames(array $files): Collection
    {
        return collect(array_keys($files))
            ->map(fn (string $slot): string => ApplicationFields::keyify($slot))
            ->filter()
            ->values();
    }

    /**
     * @param  array<string, list<UploadedFile>>  $files
     */
    private function storeAll(AwardApplication $application, User $actor, array $files): void
    {
        $schema = $application->category?->fieldSchema() ?? [];

        foreach ($this->flatten($files) as $slot => $file) {
            $slot = ApplicationFields::keyify((string) $slot) ?: null;

            $this->store($application, $actor, $file, $slot, null,
                $slot === null ? null : ApplicationFields::field($schema, $slot));
        }
    }

    /**
     * @param  array<string, mixed>|null  $field  the declared schema slot, if the file answers one
     */
    private function store(
        AwardApplication $application,
        User $actor,
        UploadedFile $file,
        ?string $slot,
        ?string $caption = null,
        ?array $field = null,
    ): AwardApplicationDocument {
        // Checked before the write, because an upload that lands on the disk and is then
        // refused is a file nobody can see and nothing will ever delete.
        $this->assertEvidenceCount($application);

        $stored = $this->media->store($file, (int) $application->id);

        return AwardApplicationDocument::query()->create([
            'award_application_id' => $application->id,
            'uploaded_by' => $actor->id,
            'field' => $slot,
            'kind' => ApplicationFields::kindFor($field, $stored['mime']),
            'disk' => $this->media->disk(),
            'path' => $stored['path'],
            'original_name' => Str::limit($file->getClientOriginalName(), 200),
            'mime' => $stored['mime'],
            'size_kb' => $stored['size_kb'],
            'checksum' => $stored['checksum'],
            'caption' => $caption === null ? null : Str::limit($caption, 300),
            'scan_status' => AwardApplicationDocument::SCAN_PENDING,
        ]);
    }

    private function assertEvidenceCount(AwardApplication $application): void
    {
        $limit = max(1, (int) config('atutu.awards.applications.evidence_max_count', 8));

        $count = AwardApplicationDocument::query()
            ->where('award_application_id', $application->id)
            ->whereNotNull('path')
            ->count();

        if ($count >= $limit) {
            throw ValidationException::withMessages([
                'documents' => ['An entry can carry '.$limit.' files. Remove one before adding another.'],
            ]);
        }
    }

    private function assertOwner(AwardApplication $application, User $actor): void
    {
        if ((int) $application->applicant_user_id !== (int) $actor->id && ! (bool) $actor->is_admin) {
            throw ValidationException::withMessages([
                'application' => ['This is not your entry.'],
            ]);
        }
    }

    private function assertEditable(AwardApplication $application, User $actor): void
    {
        $this->assertOwner($application, $actor);

        if (! in_array($application->status, [AwardApplication::STATUS_SUBMITTED, AwardApplication::STATUS_CHANGES_REQUESTED], true)) {
            throw ValidationException::withMessages([
                'status' => ['A '.$application->status.' entry can no longer be changed.'],
            ]);
        }

        if ($application->correctionsLapsed()) {
            throw ValidationException::withMessages([
                'status' => ['The window to answer corrections has closed.'],
            ]);
        }
    }

    private function assertReviewer(AwardApplication $application, User $reviewer): void
    {
        if (! ApplicationWorkflow::mayReview($reviewer, (int) $application->applicant_user_id, $application->subject_user_id)) {
            // One message for "not an admin" and "you are the subject", so a non-admin cannot
            // learn who the subject of somebody else's entry is by watching which error they get.
            throw ValidationException::withMessages([
                'reviewer' => ['You may not review this entry.'],
            ]);
        }
    }

    private function assertTransition(AwardApplication $application, string $to): void
    {
        if (! ApplicationWorkflow::canGo((string) $application->status, $to)) {
            throw ValidationException::withMessages([
                'status' => ['An entry that is '.$application->status.' cannot become '.$to.'.'],
            ]);
        }
    }

    private function assertReason(string $code, bool $correctable): void
    {
        if (! ApplicationReasons::isValid($code)) {
            throw ValidationException::withMessages([
                'decision_code' => ['Choose a reason for this decision.'],
            ]);
        }

        if ($correctable && ! ApplicationReasons::isCorrectable($code)) {
            throw ValidationException::withMessages([
                'decision_code' => ['"'.ApplicationReasons::label($code).'" is a reason to reject, not to send back.'],
            ]);
        }
    }

    /**
     * A category with a cap is full once it holds that many approved entries. Counting
     * approved rather than filed is what makes the cap mean "shortlist size" instead of
     * "we stop accepting before we have anything to judge".
     */
    private function assertCategoryCapacity(AwardApplication $application): void
    {
        $cap = (int) ($application->category?->max_nominees ?? 0);

        if ($cap <= 0) {
            return;
        }

        $approved = AwardApplication::query()
            ->where('award_category_id', $application->award_category_id)
            ->where('status', AwardApplication::STATUS_APPROVED)
            ->whereKeyNot($application->id)
            ->count();

        if ($approved >= $cap) {
            throw ValidationException::withMessages([
                'category' => ['This award already has '.$cap.' approved entries. Rejected or withdrawn one first.'],
            ]);
        }
    }

    private function uniqueReference(int $editionId): string
    {
        $prefix = 'AWD-'.$editionId.'-';

        do {
            $reference = $prefix.Str::upper(Str::random(5));
        } while (AwardApplication::query()->where('reference', $reference)->exists());

        return $reference;
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    private function record(
        AwardApplication $application,
        string $type,
        ?User $actor,
        ?string $from,
        ?string $to,
        ?string $message,
        array $meta = [],
    ): void {
        try {
            AwardApplicationEvent::query()->create([
                'award_application_id' => $application->id,
                'actor_id' => $actor?->id,
                'actor_kind' => $actor === null
                    ? AwardApplicationEvent::ACTOR_SYSTEM
                    : ((bool) $actor->is_admin && $type !== AwardApplicationEvent::TYPE_SUPPORTED
                        ? AwardApplicationEvent::ACTOR_ADMIN
                        : AwardApplicationEvent::ACTOR_MEMBER),
                'type' => $type,
                'from_status' => $from,
                'to_status' => $to,
                'message' => $message,
                'meta' => $meta === [] ? null : $meta,
            ]);
        } catch (Throwable $exception) {
            // The timeline is the transparency guarantee, but a broken append must not undo a
            // decision that is already committed — the log line and the audit row remain.
            Log::warning('Award application timeline write failed.', [
                'application' => $application->id,
                'type' => $type,
                'error' => $exception->getMessage(),
            ]);
        }
    }

    private function notifyStage(AwardApplication $application, string $stage): void
    {
        $category = $application->category?->name ?? 'an award';
        $edition = $application->edition?->title;
        $link = $this->linkFor($application);

        $copy = match ($stage) {
            'submitted' => ['award.application.submitted', 'Entry received: '.$category,
                'Your entry '.$application->reference.' is with the organisers.'.($edition ? ' ('.$edition.')' : '')],
            'resubmitted' => ['award.application.resubmitted', 'Corrections received: '.$category,
                'Revision '.$application->revision.' of '.$application->reference.' is back in review.'],
            'under_review' => ['award.application.reviewing', 'Someone is reading your entry: '.$category,
                $application->reference.' moved to under review.'],
            'changes_requested' => ['award.application.changes', 'The organisers need something from you',
                ($application->decision_note ?: ApplicationReasons::label($application->decision_code))
                .' — answer by '.$application->corrections_due_at?->format('j M Y').'.'],
            'approved' => ['award.application.approved', 'Your entry is on the ballot: '.$category,
                $application->reference.' was approved and is now open for votes.'],
            'rejected' => ['award.application.rejected', 'Your entry was not approved: '.$category,
                'Reason: '.ApplicationReasons::label($application->decision_code).'.'.($application->decision_note ? ' '.$application->decision_note : '')],
            'withdrawn' => ['award.application.withdrawn', 'Entry withdrawn: '.$category,
                $application->reference.' is closed.'],
            'reopened' => ['award.application.reopened', 'Your entry is under review again: '.$category,
                $application->reference.' was reopened.'],
            default => ['award.application.updated', 'Award entry updated', $application->reference.' changed.'],
        };

        $recipients = collect([$application->applicant_user_id, $application->subject_user_id])
            ->filter()
            ->unique();

        foreach ($recipients as $userId) {
            // The subject of a rejection is not told their nomination was declined in the
            // same words as the person who filed it; they did not write the application.
            if (! $application->isSelfEntry() && (int) $userId === (int) $application->subject_user_id
                && in_array($stage, ['rejected', 'withdrawn', 'changes_requested'], true)) {
                $this->notifications->notify($userId, 'award.nominated.update', 'An entry about you changed',
                    'Somebody entered you for '.$category.', and its status is now '.$application->status.'.', $link);

                continue;
            }

            $this->notifications->notify($userId, $copy[0], $copy[1], $copy[2], $link);
        }

        if (in_array($stage, ['submitted', 'resubmitted', 'changes_requested'], true)) {
            $this->notifications->notifyAdmins('award.application.needs_review',
                'Award entry needs a decision',
                $application->reference.' ('.$category.') is waiting.', $link);
        }
    }

    private function notifySupporters(AwardApplication $application, User $member): void
    {
        if ((int) $application->applicant_user_id === (int) $member->id) {
            return;
        }

        $this->notifications->notify($application->applicant_user_id, 'award.application.supported',
            'Someone seconded your entry',
            $application->supports_count.' member'.($application->supports_count === 1 ? '' : 's').' have backed '.$application->reference.'.',
            $this->linkFor($application));
    }

    /**
     * @return array<string, mixed>
     */
    private function linkFor(AwardApplication $application): array
    {
        return [
            'url' => '/awards/application/'.$application->id,
            'icon' => '🏅',
            'meta' => ['award_application_id' => $application->id, 'reference' => $application->reference],
        ];
    }
}
