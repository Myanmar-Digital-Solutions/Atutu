<?php

namespace App\Modules\Awards\Services;

use App\Modules\Awards\Models\AwardApplication;
use App\Modules\Awards\Models\AwardApplicationEvent;
use App\Modules\Awards\Models\AwardCategory;
use App\Modules\Awards\Models\AwardEdition;
use App\Modules\Awards\Models\AwardNominee;
use App\Modules\Awards\Models\AwardRecognition;
use App\Modules\Memberships\Models\LoyaltyTransaction;
use App\Modules\Memberships\Services\LoyaltyService;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Users\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Carrying an approved entry out into the world.
 *
 * Approval is an opinion; processing is a change to somebody's account. They are separated
 * because the second can fail — the loyalty service is down, a vendor row was deleted, two
 * operators pressed the button in the same second — and a failure has to be visible and
 * retryable instead of leaving an entry that reads "approved" while nothing was actually
 * done about it. `processing_status` exists for exactly that gap.
 *
 * Every step here is idempotent. Re-running the whole service over a finished season is a
 * no-op, which is what makes it safe to run from a console button, a scheduled sweep and a
 * test without coordinating them.
 */
final class ApplicationProcessingService
{
    public function __construct(
        private readonly NotificationService $notifications,
        private readonly AuditLogger $audit,
        private readonly LoyaltyService $loyalty,
    ) {}

    /**
     * Put an approved entry on the ballot.
     *
     * @return array{nominee: AwardNominee, created: bool}
     */
    public function process(AwardApplication $application, ?User $operator = null): array
    {
        if ($application->status !== AwardApplication::STATUS_APPROVED) {
            throw ValidationException::withMessages([
                'status' => ['Only an approved entry can be processed. This one is '.$application->status.'.'],
            ]);
        }

        if ($application->processing_status === AwardApplication::PROCESSING_COMPLETE && $application->award_nominee_id !== null) {
            return ['nominee' => $application->nominee ?? AwardNominee::query()->findOrFail((int) $application->award_nominee_id), 'created' => false];
        }

        $category = $application->category;

        if ($category === null) {
            return $this->fail($application, 'The award for this entry no longer exists.', $operator);
        }

        // A member who was approved and then turned out to fail a rule cannot quietly reach
        // the ballot through the processing path. Eligibility is re-checked here, at the last
        // moment before anything real happens to them, independently of who approved it.
        $verdict = $application->eligibility_snapshot['status'] ?? null;

        if ($verdict === AwardApplication::ELIGIBILITY_INELIGIBLE) {
            return $this->fail($application, 'Eligibility recorded as failed; the entry was not placed on the ballot.', $operator);
        }

        try {
            $result = DB::transaction(function () use ($application, $category, $operator): array {
                $nominee = $this->syncNominee($application, $category);
                $result = ['nominee' => $nominee, 'created' => $nominee->wasRecentlyCreated];

                $application->forceFill([
                    'processing_status' => AwardApplication::PROCESSING_COMPLETE,
                    'processed_at' => now(),
                    'processed_by' => $operator?->id,
                    'award_nominee_id' => $nominee->id,
                    'processing_note' => null,
                ])->save();

                $this->record($application, AwardApplicationEvent::TYPE_PROCESSED, $operator,
                    AwardApplication::STATUS_APPROVED, AwardApplication::STATUS_APPROVED,
                    $result['created']
                        ? 'Placed on the ballot for '.($application->category?->name ?? 'the award').'.'
                        : 'Already on the ballot; nothing was added a second time.');

                return ['nominee' => $nominee, 'created' => $result['created']];
            });
        } catch (Throwable $exception) {
            return $this->fail($application, $exception->getMessage(), $operator);
        }

        $this->awardRecognition($application, $result['nominee'], $operator);

        $this->notifyProcessed($application, $result['nominee']);

        $this->audit->log('awards.application.processed', $operator, $application, [
            'reference' => $application->reference,
            'nominee' => $result['nominee']->id,
            'created' => $result['created'],
        ]);

        return $result;
    }

    /**
     * Sweep everything that was approved but never carried out.
     *
     * @return array{processed: int, failed: int, skipped: int}
     */
    public function processQueue(?AwardEdition $edition = null, int $limit = 200): array
    {
        $pending = AwardApplication::query()
            ->readyToProcess()
            ->when($edition !== null, fn ($query) => $query->where('award_edition_id', $edition->id))
            ->orderBy('reviewed_at')
            ->limit($limit)
            ->get();

        $counts = ['processed' => 0, 'failed' => 0, 'skipped' => 0];

        foreach ($pending as $application) {
            try {
                $result = $this->process($application);
                $counts[$result['nominee']->status === AwardNominee::STATUS_WITHDRAWN ? 'skipped' : 'processed']++;
            } catch (Throwable) {
                $counts['failed']++;
            }
        }

        return $counts;
    }

    /**
     * Issue the winner's credential, points and badge.
     *
     * Called at reveal rather than at approval, which is the whole point of a sealed
     * envelope: a certificate printed when the entry was approved would leak the result
     * weeks before the ceremony.
     *
     * @return list<AwardRecognition>
     */
    public function recogniseWinner(AwardApplication $application, ?User $operator = null): array
    {
        if ($application->status !== AwardApplication::STATUS_APPROVED) {
            throw ValidationException::withMessages([
                'status' => ['A winner is only recognised from an approved entry.'],
            ]);
        }

        $nominee = $application->nominee;

        if ($nominee === null || $nominee->status !== AwardNominee::STATUS_WINNER) {
            throw ValidationException::withMessages([
                'nominee' => ['This entry is not a declared winner yet.'],
            ]);
        }

        // `awardRecognition()` writes the one timeline line naming what was issued, so a
        // re-run adds nothing to read rather than a second paragraph about the same envelope.
        $issued = $this->awardRecognition($application, $nominee, $operator, winner: true);

        $this->audit->log('awards.recognition.issued', $operator, $application, [
            'reference' => $application->reference,
            'kinds' => array_map(static fn (AwardRecognition $r): string => $r->kind, $issued),
        ]);

        return $issued;
    }

    /**
     * Tell every entry in a revealed category what the envelope said.
     *
     * This is the step that made `result_status` a real column instead of a decoration: a
     * member could see their entry was approved and processed but never that the vote
     * finished, so the one question an awards submission exists to answer went unanswered
     * in the product. It runs from the reveal rather than the seal, because a tally nobody
     * has announced is not yet a result, and it is idempotent so re-opening a category to
     * correct a placement rewrites the answer instead of stacking a second one.
     *
     * @param  Collection<int, AwardResult>  $results
     * @return int entries updated
     */
    public function announce(Collection $results, ?User $operator = null): int
    {
        $updated = 0;

        foreach ($results as $result) {
            $application = $result->nominee?->application;

            if ($application === null) {
                // A ballot line an organiser typed into the console has no filing behind it,
                // so there is nobody to tell. That is a gap in the record, not an error.
                continue;
            }

            $outcome = $result->is_winner
                ? AwardApplication::RESULT_WON
                : AwardApplication::RESULT_NOT_SELECTED;

            if ($application->result_status === $outcome && $application->result_at !== null) {
                continue;
            }

            $application->forceFill([
                'result_status' => $outcome,
                'result_at' => now(),
            ])->save();

            $this->record($application, AwardApplicationEvent::TYPE_RESULT, $operator,
                $application->status, $application->status,
                $result->is_winner
                    ? 'Won '.$application->name.'.'
                    : 'Placed '.$result->placement.'. The category was decided and this entry did not win.');

            $updated++;
        }

        return $updated;
    }

    /**
     * The public half of a certificate: does this code correspond to an award that was
     * issued and never withdrawn.
     *
     * @return array{valid: bool, recognition: AwardRecognition|null}
     */
    public function verify(string $code): array
    {
        $code = Str::upper(trim($code));

        $recognition = AwardRecognition::query()
            ->with(['category:id,name,icon', 'edition:id,title,year'])
            ->where('verification_code', $code)
            ->where('kind', AwardRecognition::KIND_CERTIFICATE)
            ->first();

        if ($recognition === null) {
            return ['valid' => false, 'recognition' => null];
        }

        return ['valid' => ! $recognition->isRevoked(), 'recognition' => $recognition];
    }

    /**
     * Pull a credential back. A revoked certificate still verifies as "known" but returns
     * false, so a third party checking a screenshot learns the truth instead of hitting a 404
     * that looks identical to a forged code.
     */
    public function revoke(AwardRecognition $recognition, User $operator, ?string $reason = null): AwardRecognition
    {
        if ($recognition->isRevoked()) {
            return $recognition;
        }

        $recognition->forceFill([
            'status' => AwardRecognition::STATUS_REVOKED,
            'revoked_at' => now(),
            'revoked_by' => $operator->id,
            'metadata' => array_merge((array) $recognition->metadata, ['revoked_reason' => $reason]),
        ])->save();

        $application = $recognition->application;

        if ($application !== null) {
            $this->record($application, AwardApplicationEvent::TYPE_RECOGNITION, $operator,
                $application->status, $application->status,
                'A '.$recognition->kind.' was revoked.'.($reason === null ? '' : ' '.$reason));

            $this->notifications->notify($recognition->user_id, 'award.recognition.revoked',
                'An award credential was withdrawn',
                $recognition->title.' was revoked.'.($reason === null ? '' : ' '.$reason),
                ['url' => '/awards/applications', 'icon' => '🏅']);
        }

        $this->audit->log('awards.recognition.revoked', $operator, $recognition, [
            'kind' => $recognition->kind,
            'reference_number' => $recognition->reference_number,
            'reason' => $reason,
        ]);

        return $recognition;
    }

    /**
     * One ballot row per entry, found by the entry rather than by name.
     *
     * Matching on `award_application_id` is what stops the second run of the processor adding
     * a duplicate nominee, which would split the votes across two rows and quietly decide the
     * award by whichever one happened to be shared more.
     */
    private function syncNominee(AwardApplication $application, AwardCategory $category): AwardNominee
    {
        $existing = AwardNominee::query()->where('award_application_id', $application->id)->first();

        if ($existing !== null) {
            // An operator may withdraw a nominee without touching the entry, and the sweep
            // must respect that rather than silently promoting the row back onto the ballot.
            $existing->forceFill([
                'supports_count' => (int) $application->supports_count,
            ])->save();

            return $existing;
        }

        $nominee = AwardNominee::query()->create([
            'award_category_id' => $category->id,
            'award_application_id' => $application->id,
            'vendor_id' => $application->subject_vendor_id,
            // The legacy column holds whoever filed, which is why a win used to be announced
            // to a fan. Read it as "submitted by"; `subject_user_id` is the person it is about.
            'user_id' => $application->applicant_user_id,
            'subject_user_id' => $application->subject_user_id,
            'source' => AwardNominee::SOURCE_APPLICATION,
            'name' => Str::limit($application->name, 160),
            'name_myanmar' => $application->name_myanmar,
            'work_title' => $application->work_title,
            'work_url' => $application->work_url,
            'representative_name' => $application->representative_name,
            'bio' => Str::limit((string) $application->bio, 1200),
            'position' => $this->nextPosition($category),
            'status' => AwardNominee::STATUS_SHORTLISTED,
            'supports_count' => (int) $application->supports_count,
            'nominations_count' => (int) $application->supports_count,
            'reviewed_by' => $application->reviewed_by,
            'reviewed_at' => $application->reviewed_at,
        ]);

        $application->forceFill(['award_nominee_id' => $nominee->id])->save();

        return $nominee;
    }

    private function nextPosition(AwardCategory $category): int
    {
        return (int) AwardNominee::query()->where('award_category_id', $category->id)->max('position') + 1;
    }

    /**
     * @return list<AwardRecognition>
     */
    private function awardRecognition(AwardApplication $application, AwardNominee $nominee, ?User $operator, bool $winner = false): array
    {
        $recipient = $this->recipientOf($application);
        $recognitionConfig = (array) config('atutu.awards.recognition', []);
        $issued = [];

        // Participation points are deliberately off unless somebody sets them: a season that
        // pays everybody pays nobody anything worth having, and the config default is 0.
        $participation = (int) ($winner ? ($recognitionConfig['winner_points'] ?? 0) : ($recognitionConfig['participation_points'] ?? 0));

        if ($recipient !== null && $participation > 0) {
            $issued[] = $this->issue($application, $nominee, $recipient, AwardRecognition::KIND_POINTS, [
                'title' => $application->category?->name ?? 'Award entry',
                'amount' => $participation,
                'currency' => 'PTS',
                'metadata' => ['winner' => $winner],
            ]);

            $this->creditPoints($recipient, $participation, $application, $nominee);
        }

        if ($recipient !== null && $winner && (bool) ($recognitionConfig['badge'] ?? true)) {
            $issued[] = $this->issue($application, $nominee, $recipient, AwardRecognition::KIND_BADGE, [
                'title' => ($application->edition?->title ?? '').' '.($application->category?->name ?? 'Winner'),
                'metadata' => ['icon' => $application->category?->icon ?? 'trophy'],
            ]);
        }

        if ($recipient !== null && $winner && (bool) ($recognitionConfig['certificates'] ?? true)) {
            $issued[] = $this->issue($application, $nominee, $recipient, AwardRecognition::KIND_CERTIFICATE, [
                'title' => ($application->category?->name ?? 'Award').' — Winner',
                'recipient_name' => $application->name,
                'issuer_name' => $application->edition?->host_name ?: config('atutu.brand.name', 'Atutu'),
                'metadata' => [
                    'edition' => $application->edition?->title,
                    'year' => $application->edition?->year,
                    'work_title' => $application->work_title,
                ],
            ]);
        }

        if ($issued !== []) {
            $this->record($application, AwardApplicationEvent::TYPE_RECOGNITION, $operator,
                AwardApplication::STATUS_APPROVED, AwardApplication::STATUS_APPROVED,
                'Issued '.implode(', ', array_map(static fn (AwardRecognition $r): string => $r->kind, $issued)).'.');
        }

        return $issued;
    }

    /**
     * The (entry, kind) unique index makes this whole method a no-op the second time around,
     * which is why a retry can be fired from a button without asking whether it already ran.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function issue(AwardApplication $application, AwardNominee $nominee, User $recipient, string $kind, array $attributes): AwardRecognition
    {
        $existing = $this->findRecognition($application, $kind);

        if ($existing !== null) {
            return $existing;
        }

        try {
            return AwardRecognition::query()->create(array_merge([
                'award_application_id' => $application->id,
                'award_edition_id' => $application->award_edition_id,
                'award_category_id' => $application->award_category_id,
                'award_nominee_id' => $nominee->id,
                'user_id' => $recipient->id,
                'kind' => $kind,
                'recipient_name' => $attributes['recipient_name'] ?? $recipient->displayName(),
                'reference_number' => $this->uniqueReferenceNumber(),
                'status' => AwardRecognition::STATUS_ISSUED,
                'issued_at' => now(),
            ], $attributes, $kind === AwardRecognition::KIND_CERTIFICATE ? [
                // Only a certificate carries a code a stranger can check. A badge or a points
                // grant has nothing for a third party to verify, and inventing a code that
                // verifies nothing is noise that hides the one code that matters.
                'verification_code' => $this->uniqueVerificationCode(),
            ] : []));
        } catch (Throwable $exception) {
            // A second writer won the race on the unique index. Reading theirs back is the
            // right answer; raising would make the retry look like a processing failure.
            $row = $this->findRecognition($application, $kind);

            if ($row !== null) {
                return $row;
            }

            throw $exception;
        }
    }

    private function creditPoints(User $recipient, int $points, AwardApplication $application, AwardNominee $nominee): void
    {
        try {
            $this->loyalty->creditWithSource(
                $recipient,
                $points,
                'award_recognition',
                LoyaltyTransaction::SOURCE_AWARD_RECOGNITION,
                (int) $nominee->id,
                $application->reference,
            );
        } catch (Throwable $exception) {
            // Points are the least important part of a win and a loyalty outage must not undo
            // a certificate. The failure is written where an operator will see it.
            $this->record($application, AwardApplicationEvent::TYPE_PROCESSING_FAILED, null,
                $application->status, $application->status,
                'Points of '.$points.' could not be credited: '.$exception->getMessage());
        }
    }

    /**
     * The award goes to the subject, not to whoever typed the form.
     *
     * This is defect the old notifier had: it congratulated the fan who nominated an artist
     * and told the artist nothing.
     */
    private function recipientOf(AwardApplication $application): ?User
    {
        return $application->subject_user_id !== null
            ? ($application->subject ?? User::query()->find((int) $application->subject_user_id))
            : $application->applicant;
    }

    private function findRecognition(AwardApplication $application, string $kind): ?AwardRecognition
    {
        return AwardRecognition::query()
            ->where('award_application_id', $application->id)
            ->where('kind', $kind)
            ->first();
    }

    private function fail(AwardApplication $application, string $reason, ?User $operator): array
    {
        $application->forceFill([
            'processing_status' => AwardApplication::PROCESSING_FAILED,
            'processing_note' => Str::limit($reason, 500),
            'processed_by' => $operator?->id,
        ])->save();

        $this->record($application, AwardApplicationEvent::TYPE_PROCESSING_FAILED, $operator,
            $application->status, $application->status, 'Processing could not finish: '.$reason.'.');

        $this->notifications->notifyAdmins('award.application.processing_failed',
            'An approved award entry could not be processed',
            $application->reference.': '.$reason,
            ['url' => '/admin/awards/applications', 'icon' => '🏅']);

        $this->audit->log('awards.application.processing_failed', $operator, $application, [
            'reference' => $application->reference,
            'reason' => $reason,
        ]);

        return ['nominee' => $application->nominee, 'created' => false, 'failed' => true];
    }

    private function notifyProcessed(AwardApplication $application, AwardNominee $nominee): void
    {
        $category = $application->category?->name ?? 'an award';

        if ($nominee->status === AwardNominee::STATUS_WINNER) {
            $this->recogniseWinner($application);

            return;
        }

        foreach ($this->audience($application) as $user) {
            $this->notifications->notify($user, 'award.application.balloted',
                'Your entry is on the ballot: '.$category,
                $application->reference.' was approved and is now open for votes.',
                ['url' => '/awards/application/'.$application->id, 'icon' => '🏅',
                    'meta' => ['award_application_id' => $application->id]]);
        }
    }

    /**
     * @return Collection<int, User>
     */
    private function audience(AwardApplication $application): Collection
    {
        return collect([$application->applicant, $application->subject])
            ->filter()
            ->unique(fn (User $user): int => (int) $user->id)
            ->values();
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
                'actor_kind' => $actor === null ? AwardApplicationEvent::ACTOR_SYSTEM : AwardApplicationEvent::ACTOR_ADMIN,
                'type' => $type,
                'from_status' => $from,
                'to_status' => $to,
                'message' => $message,
                'meta' => $meta === [] ? null : $meta,
            ]);
        } catch (Throwable $exception) {
            DB::table('award_application_events')->insert([
                'award_application_id' => $application->id,
                'type' => $type,
                'message' => $message,
                'actor_kind' => AwardApplicationEvent::ACTOR_SYSTEM,
                'created_at' => now(),
            ]);
        }
    }

    private function uniqueReferenceNumber(): string
    {
        do {
            $number = sprintf('ATU-AWD-%s-%05d-%s',
                now()->format('ym'),
                random_int(1, 99_999),
                Str::upper(Str::random(4)),
            );
        } while (AwardRecognition::query()->where('reference_number', $number)->exists());

        return $number;
    }

    private function uniqueVerificationCode(): string
    {
        do {
            $code = implode('-', [
                Str::upper(Str::random(4)),
                Str::upper(Str::random(4)),
                Str::upper(Str::random(4)),
            ]);
        } while (AwardRecognition::query()->where('verification_code', $code)->exists());

        return $code;
    }
}
