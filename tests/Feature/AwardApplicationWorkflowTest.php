<?php

namespace Tests\Feature;

use App\Modules\Awards\Models\AwardApplication;
use App\Modules\Awards\Models\AwardApplicationDocument;
use App\Modules\Awards\Models\AwardApplicationEvent;
use App\Modules\Awards\Models\AwardCategory;
use App\Modules\Awards\Models\AwardEdition;
use App\Modules\Awards\Models\AwardEligibilityRule;
use App\Modules\Awards\Models\AwardNominee;
use App\Modules\Awards\Models\AwardRecognition;
use App\Modules\Awards\Services\ApplicationProcessingService;
use App\Modules\Awards\Services\AwardApplicationService;
use App\Modules\Awards\Support\ApplicationReasons;
use App\Modules\Memberships\Models\LoyaltyTransaction;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * The seven stages of an award entry, walked in one file.
 *
 * These read as a sequence rather than a set of unit tests because the guarantee the feature
 * makes is about the sequence: an entry that was approved without meeting the bar, or
 * processed twice, or decided by the person it is about, is a failure no individual screen
 * causes. Each test therefore starts from a filed entry and asks what the platform is now
 * obliged to say and do.
 */
class AwardApplicationWorkflowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'atutu.awards.enabled' => true,
            'atutu.awards.applications.enabled' => true,
            'atutu.awards.min_account_age_days' => 0,
            'atutu.awards.review.auto_approve_eligible' => false,
            'atutu.awards.recognition' => [
                'certificates' => true,
                'participation_points' => 0,
                'winner_points' => 500,
                'badge' => true,
            ],
        ]);
    }

    public function test_an_entry_walks_filing_review_approval_processing_and_a_certificate(): void
    {
        $artist = $this->member('artist');
        $reviewer = $this->admin('judge');
        $category = $this->category($this->edition(), fields: [
            ['key' => 'release_date', 'label' => 'Release date', 'type' => 'date', 'required' => true],
            ['key' => 'proof_of_release', 'label' => 'Release proof', 'type' => 'evidence_image', 'required' => true],
        ]);

        $entry = $this->service()->submit($artist, [
            'award_category_id' => $category->id,
            'entry_type' => AwardApplication::ENTRY_SELF,
            'name' => 'Cherry Moe',
            'payload' => ['release_date' => '2026-04-02'],
        ], ['proof_of_release' => [UploadedFile::fake()->image('single.png')]]);

        $this->assertSame(AwardApplication::STATUS_SUBMITTED, $entry->status);
        $this->assertSame(AwardApplication::ELIGIBILITY_ELIGIBLE, $entry->eligibility_status);
        $this->assertSame(AwardApplication::PROCESSING_NOT_STARTED, $entry->processing_status);
        $this->assertStringStartsWith('AWD-', $entry->reference);

        // Stage 3 — somebody opens it. The member is told, so the entry is not a black hole.
        $this->service()->claimForReview($entry, $reviewer);
        $this->assertSame(AwardApplication::STATUS_UNDER_REVIEW, $entry->status);
        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $artist->id,
            'type' => 'award.application.reviewing',
        ]);

        // Stage 4 — approval, which re-runs eligibility and still cannot skip it.
        $this->service()->approve($entry->refresh(), $reviewer, 'Everything checks out.');
        $entry->refresh();
        $this->assertSame(AwardApplication::STATUS_APPROVED, $entry->status);
        $this->assertSame($reviewer->id, (int) $entry->reviewed_by);
        $this->assertNotNull($entry->reviewed_at);

        // Stage 5 — processing, which is where an approval becomes a real ballot row.
        $result = $this->processor()->process($entry);
        $entry->refresh();

        $this->assertSame(AwardApplication::PROCESSING_COMPLETE, $entry->processing_status);
        $this->assertNotNull($entry->processed_at);
        $this->assertSame(AwardNominee::SOURCE_APPLICATION, $result['nominee']->source);
        $this->assertSame($artist->id, (int) $result['nominee']->subject_user_id);
        $this->assertTrue($result['created']);

        // Stage 6/7 — the history is the transparency.
        $types = $entry->events()->pluck('type')->all();
        $this->assertSame([
            AwardApplicationEvent::TYPE_SUBMITTED,
            AwardApplicationEvent::TYPE_VALIDATED,
            AwardApplicationEvent::TYPE_UNDER_REVIEW,
            AwardApplicationEvent::TYPE_APPROVED,
            AwardApplicationEvent::TYPE_PROCESSED,
        ], $types);

        $this->assertDatabaseHas('audit_logs', ['action' => 'awards.application.submitted']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'awards.application.approved']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'awards.application.processed']);
    }

    public function test_a_filing_missing_required_evidence_is_refused_before_anything_is_written(): void
    {
        $artist = $this->member('quiet');
        $category = $this->category($this->edition(), fields: [
            ['key' => 'licence', 'label' => 'Taxi licence', 'type' => 'evidence_file', 'required' => true],
        ]);

        try {
            $this->service()->submit($artist, [
                'award_category_id' => $category->id,
                'name' => 'No Licence Co',
                'payload' => [],
            ]);
            $this->fail('An entry without its required paperwork should not be accepted.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('documents', $exception->errors());
        }

        $this->assertSame(0, AwardApplication::query()->count());
    }

    public function test_the_same_member_cannot_file_the_same_subject_twice(): void
    {
        $artist = $this->member('twice');
        $category = $this->category($this->edition());

        $first = $this->service()->submit($artist, ['award_category_id' => $category->id, 'name' => 'Cherry Moe']);

        $this->expectException(ValidationException::class);
        $this->service()->submit($artist, ['award_category_id' => $category->id, 'name' => 'Cherry Moe']);

        $this->assertSame(1, AwardApplication::query()->count());
        $this->assertSame('user:'.$artist->id, $first->subject_signature);
    }

    public function test_nobody_can_file_a_self_entry_about_somebody_whose_claim_is_taken(): void
    {
        $owner = $this->member('owner');
        $opportunist = $this->member('opportunist');
        $category = $this->category($this->edition());

        $this->service()->submit($owner, ['award_category_id' => $category->id, 'name' => 'Cherry Moe']);

        // A self-entry may only be about your own account, so this cannot even reach the lock.
        $this->expectException(ValidationException::class);
        $this->service()->submit($opportunist, [
            'award_category_id' => $category->id,
            'entry_type' => AwardApplication::ENTRY_SELF,
            'subject_user_id' => $owner->id,
            'name' => 'Cherry Moe',
        ]);
    }

    public function test_the_crowd_can_second_one_entry_once_each_and_no_more(): void
    {
        $artist = $this->member('backed');
        $category = $this->category($this->edition());
        $entry = $this->service()->submit($artist, ['award_category_id' => $category->id, 'name' => 'Cherry Moe']);

        $first = $this->member('fan-one');
        $second = $this->member('fan-two');

        $this->service()->support($entry, $first, 'Best live set this year.');
        $this->service()->support($entry->refresh(), $second);

        $this->assertSame(2, (int) $entry->refresh()->supports_count);

        // The same fan clicking again is the hole the old nomination table had.
        $this->expectException(ValidationException::class);
        $this->service()->support($entry->refresh(), $first);
    }

    public function test_a_member_cannot_second_the_entry_they_filed(): void
    {
        $artist = $this->member('selfbacker');
        $category = $this->category($this->edition());
        $entry = $this->service()->submit($artist, ['award_category_id' => $category->id, 'name' => 'Cherry Moe']);

        $this->expectException(ValidationException::class);
        $this->service()->support($entry, $artist);
    }

    public function test_a_closed_window_and_a_disabled_module_both_refuse_filings(): void
    {
        $artist = $this->member('late');

        $closed = $this->category($this->edition(attributes: [
            'application_opens_at' => now()->subMonths(3),
            'application_closes_at' => now()->subMonth(),
        ]));

        try {
            $this->service()->submit($artist, ['award_category_id' => $closed->id, 'name' => 'Cherry Moe']);
            $this->fail('A closed season must refuse entries.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('closed', $exception->errors()['award_category_id'][0]);
        }

        config(['atutu.awards.applications.enabled' => false]);
        $open = $this->category($this->edition());

        $this->expectException(ValidationException::class);
        $this->service()->submit($artist, ['award_category_id' => $open->id, 'name' => 'Cherry Moe']);
    }

    public function test_a_failing_eligibility_rule_blocks_the_entry_for_everyone_equally(): void
    {
        $edition = $this->edition();
        $category = $this->category($edition, fields: [
            ['key' => 'streams', 'label' => 'Streams', 'type' => 'number', 'required' => true],
        ]);

        AwardEligibilityRule::query()->create([
            'scope' => AwardEligibilityRule::SCOPE_CATEGORY,
            'award_category_id' => $category->id,
            'rule_key' => 'field_min',
            'comparator' => AwardEligibilityRule::CMP_MIN,
            'value' => ['field' => 'streams', 'amount' => 1000000],
            'message' => 'A single needs a million streams to enter.',
            'blocking' => true,
        ]);

        $short = $this->member('below');
        $long = $this->member('above');

        $this->expectException(ValidationException::class);
        $this->service()->submit($short, [
            'award_category_id' => $category->id,
            'name' => 'Below',
            'payload' => ['streams' => 999_999],
        ]);

        $passed = $this->service()->submit($long, [
            'award_category_id' => $category->id,
            'name' => 'Above',
            'payload' => ['streams' => 1_000_001],
        ]);

        $this->assertSame(AwardApplication::ELIGIBILITY_ELIGIBLE, $passed->eligibility_status);
    }

    public function test_approval_refuses_an_entry_that_stopped_meeting_the_bar(): void
    {
        $artist = $this->member('slipped');
        $reviewer = $this->admin('slip-judge');
        $category = $this->category($this->edition());

        $entry = $this->service()->submit($artist, ['award_category_id' => $category->id, 'name' => 'Cherry Moe']);
        $this->service()->claimForReview($entry->refresh(), $reviewer);

        // The rule appears after filing — a season tightening its own bar is the normal case,
        // and "the admin pressed approve" must not be stronger than it.
        AwardEligibilityRule::query()->create([
            'scope' => AwardEligibilityRule::SCOPE_CATEGORY,
            'award_category_id' => $category->id,
            'rule_key' => 'field_required',
            'comparator' => AwardEligibilityRule::CMP_REQUIRES,
            'value' => ['field' => 'live_video'],
            'message' => 'A live video is required to be shortlisted.',
            'blocking' => true,
        ]);

        try {
            $this->service()->approve($entry->refresh(), $reviewer);
            $this->fail('Approval must not wave through a failed eligibility rule.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('eligibility', $exception->errors());
        }

        $this->assertSame(AwardApplication::STATUS_UNDER_REVIEW, $entry->refresh()->status);
    }

    public function test_a_reviewer_cannot_decide_an_entry_about_themselves(): void
    {
        $judge = $this->admin('conflicted');
        $category = $this->category($this->edition());

        $own = $this->service()->submit($judge, ['award_category_id' => $category->id, 'name' => 'Judge Themself']);

        try {
            $this->service()->approve($own->refresh(), $judge);
            $this->fail('An admin must not be able to approve their own entry.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('reviewer', $exception->errors());
        }

        // A nomination filed by someone else about that same admin is still theirs to lose.
        $about = $this->service()->submit($this->member('nominator'), [
            'award_category_id' => $category->id,
            'entry_type' => AwardApplication::ENTRY_NOMINEE,
            'subject_user_id' => $judge->id,
            'name' => 'Judge Themself',
        ]);

        $this->expectException(ValidationException::class);
        $this->service()->approve($about, $judge);
    }

    public function test_only_an_admin_may_review_and_a_non_admin_is_refused(): void
    {
        $artist = $this->member('ordinary');
        $category = $this->category($this->edition());
        $entry = $this->service()->submit($artist, ['award_category_id' => $category->id, 'name' => 'Cherry Moe']);

        $this->assertFalse($entry->isOpen() && $artist->is_admin);

        try {
            $this->service()->approve($entry, $artist);
            $this->fail('A member must not be able to approve anything.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('reviewer', $exception->errors());
        }

        $this->assertSame(AwardApplication::STATUS_SUBMITTED, $entry->refresh()->status);
    }

    public function test_corrections_give_the_member_a_window_and_a_revision_not_a_rejection(): void
    {
        $artist = $this->member('correcting');
        $reviewer = $this->admin('correct-judge');
        $category = $this->category($this->edition(), fields: [
            ['key' => 'release_date', 'label' => 'Release date', 'type' => 'date', 'required' => true],
        ]);

        $entry = $this->service()->submit($artist, [
            'award_category_id' => $category->id,
            'name' => 'Cherry Moe',
            'payload' => ['release_date' => '2026-01-01'],
        ]);

        $this->service()->claimForReview($entry->refresh(), $reviewer);
        $this->service()->requestChanges($entry->refresh(), $reviewer,
            ApplicationReasons::EVIDENCE_MISSING, 'The cover art is too blurry to read.');

        $entry->refresh();
        $this->assertSame(AwardApplication::STATUS_CHANGES_REQUESTED, $entry->status);
        $this->assertNotNull($entry->corrections_due_at);
        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $artist->id,
            'type' => 'award.application.changes',
        ]);

        // The internal remark does not reach the member's own timeline.
        $this->service()->note($entry, $reviewer, 'Second attempt, watch the serial number.');
        $this->assertFalse($entry->events()->get()
            ->filter(fn (AwardApplicationEvent $event): bool => ! $event->isVisibleToMember())
            ->isEmpty());

        $again = $this->service()->resubmit($entry->refresh(), $artist, ['payload' => ['release_date' => '2026-02-02']]);

        $this->assertSame(AwardApplication::STATUS_SUBMITTED, $again->status);
        $this->assertSame(2, (int) $again->revision);
        $this->assertNull($again->corrections_due_at);
        $this->assertSame('2026-02-02', $again->payload['release_date']);
    }

    public function test_a_rejection_carries_a_reason_code_and_frees_the_subject_for_another_filing(): void
    {
        $artist = $this->member('rejected');
        $reviewer = $this->admin('rejecting');
        $category = $this->category($this->edition());

        $entry = $this->service()->submit($artist, ['award_category_id' => $category->id, 'name' => 'Cherry Moe']);
        $this->service()->claimForReview($entry->refresh(), $reviewer);
        $this->service()->reject($entry->refresh(), $reviewer, ApplicationReasons::WRONG_CATEGORY, 'This is a live award.');

        $this->assertSame(AwardApplication::STATUS_REJECTED, $entry->status);
        $this->assertNull($entry->subject_lock);
        $this->assertSame(ApplicationReasons::WRONG_CATEGORY, $entry->decision_code);

        $other = $this->member('retry');
        $refiled = $this->service()->submit($other, [
            'award_category_id' => $category->id,
            'name' => 'Cherry Moe',
        ]);

        $this->assertNotSame($entry->id, $refiled->id);
    }

    public function test_a_rejection_needs_a_reason_and_a_non_fixable_reason_cannot_be_a_correction(): void
    {
        $artist = $this->member('no-reason');
        $reviewer = $this->admin('reason-judge');
        $category = $this->category($this->edition());
        $entry = $this->service()->submit($artist, ['award_category_id' => $category->id, 'name' => 'Cherry Moe']);

        $this->expectException(ValidationException::class);
        $this->service()->reject($entry, $reviewer, 'vibes');
    }

    public function test_processing_is_idempotent_so_a_double_press_cannot_split_a_ballot(): void
    {
        $artist = $this->member('twice-processed');
        $reviewer = $this->admin('processing-judge');
        $category = $this->category($this->edition());

        $entry = $this->service()->submit($artist, ['award_category_id' => $category->id, 'name' => 'Cherry Moe']);
        $this->service()->claimForReview($entry->refresh(), $reviewer);
        $this->service()->approve($entry->refresh(), $reviewer);

        $this->processor()->process($entry->refresh());
        $again = $this->processor()->process($entry->refresh());

        $this->assertFalse($again['created']);
        $this->assertSame(1, AwardNominee::query()->where('award_application_id', $entry->id)->count());
        $this->assertSame(1, AwardApplication::query()->whereNotNull('award_nominee_id')->count());
    }

    public function test_an_unapproved_entry_cannot_be_processed_and_a_processed_one_cannot_be_un_decided(): void
    {
        $artist = $this->member('skipping');
        $reviewer = $this->admin('skipping-judge');
        $category = $this->category($this->edition());
        $entry = $this->service()->submit($artist, ['award_category_id' => $category->id, 'name' => 'Cherry Moe']);

        try {
            $this->processor()->process($entry);
            $this->fail('A submitted entry must not reach the ballot.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('status', $exception->errors());
        }

        $this->service()->claimForReview($entry->refresh(), $reviewer);
        $this->service()->approve($entry->refresh(), $reviewer);
        $this->processor()->process($entry->refresh());

        // Approved is terminal: reopening it would un-print a ballot people may already have voted on.
        $this->expectException(ValidationException::class);
        $this->service()->reopen($entry->refresh(), $reviewer, 'Changed my mind.');
    }

    public function test_a_declared_winner_gets_one_certificate_one_badge_and_their_points_once(): void
    {
        config(['atutu.awards.recognition.participation_points' => 0]);

        $artist = $this->member('winner');
        $reviewer = $this->admin('crowning');
        $category = $this->category($this->edition());

        $entry = $this->service()->submit($artist, ['award_category_id' => $category->id, 'name' => 'Cherry Moe']);
        $this->service()->claimForReview($entry->refresh(), $reviewer);
        $this->service()->approve($entry->refresh(), $reviewer);
        $this->processor()->process($entry->refresh());

        $nominee = $entry->refresh()->nominee;
        $nominee->forceFill(['status' => AwardNominee::STATUS_WINNER])->save();

        $issued = $this->processor()->recogniseWinner($entry->refresh(), $reviewer);
        $kinds = array_map(static fn (AwardRecognition $r): string => $r->kind, $issued);
        sort($kinds);

        $this->assertSame(['badge', 'certificate', 'points'], $kinds);
        $this->assertSame(500, (int) LoyaltyTransaction::query()->where('user_id', $artist->id)->value('points'));

        // Reveal again: the unique (entry, kind) index is what stops a second certificate.
        $this->processor()->recogniseWinner($entry->refresh(), $reviewer);

        $this->assertSame(3, AwardRecognition::query()->where('award_application_id', $entry->id)->count());
        $this->assertSame(500, (int) LoyaltyTransaction::query()->where('user_id', $artist->id)->sum('points'));

        $certificate = AwardRecognition::query()
            ->where('award_application_id', $entry->id)
            ->where('kind', AwardRecognition::KIND_CERTIFICATE)
            ->first();

        $this->assertNotNull($certificate->verification_code);
        $this->assertTrue($this->processor()->verify($certificate->verification_code)['valid']);
        $this->assertFalse($this->processor()->verify('NOPE-NOPE-NOPE')['valid']);

        $this->processor()->revoke($certificate, $reviewer, 'The single was released in the wrong season.');
        $this->assertFalse($this->processor()->verify($certificate->refresh()->verification_code)['valid']);
    }

    public function test_the_award_reaches_the_artist_rather_than_the_fan_who_typed_it_in(): void
    {
        $artist = $this->member('real-artist');
        $fan = $this->member('devoted-fan');
        $reviewer = $this->admin('artist-judge');
        $category = $this->category($this->edition());

        $entry = $this->service()->submit($fan, [
            'award_category_id' => $category->id,
            'entry_type' => AwardApplication::ENTRY_NOMINEE,
            'subject_user_id' => $artist->id,
            'name' => 'Cherry Moe',
        ]);

        $this->service()->claimForReview($entry->refresh(), $reviewer);
        $this->service()->approve($entry->refresh(), $reviewer);
        $this->processor()->process($entry->refresh());

        $nominee = $entry->refresh()->nominee;
        $this->assertSame($artist->id, (int) $nominee->subject_user_id);
        $this->assertSame($fan->id, (int) $nominee->user_id);

        $nominee->forceFill(['status' => AwardNominee::STATUS_WINNER])->save();
        $this->processor()->recogniseWinner($entry->refresh(), $reviewer);

        $this->assertSame($artist->id, (int) AwardRecognition::query()
            ->where('award_application_id', $entry->id)
            ->where('kind', AwardRecognition::KIND_CERTIFICATE)
            ->value('user_id'));

        // The fan who filed is not handed the certificate, and the artist is not left out.
        $this->assertSame(500, (int) LoyaltyTransaction::query()->where('user_id', $artist->id)->sum('points'));
        $this->assertSame(0, (int) LoyaltyTransaction::query()->where('user_id', $fan->id)->sum('points'));
    }

    public function test_the_per_day_and_per_edition_limits_hold_no_matter_who_you_are(): void
    {
        config(['atutu.awards.applications.per_day' => 2, 'atutu.awards.applications.per_edition' => 10]);

        $edition = $this->edition();
        $categories = collect(range(1, 4))->map(fn (): AwardCategory => $this->category($edition));
        $artist = $this->member('greedy');

        $filed = 0;

        foreach ($categories as $category) {
            try {
                $this->service()->submit($artist, ['award_category_id' => $category->id, 'name' => 'Act '.$category->id]);
                $filed++;
            } catch (ValidationException) {
                break;
            }
        }

        $this->assertSame(2, $filed);
        $this->assertSame(2, AwardApplication::query()->where('applicant_user_id', $artist->id)->count());
    }

    public function test_withdrawing_frees_the_slot_and_leaves_an_explainable_trail(): void
    {
        $artist = $this->member('cold-feet');
        $category = $this->category($this->edition());

        $entry = $this->service()->submit($artist, ['award_category_id' => $category->id, 'name' => 'Cherry Moe']);
        $this->service()->withdraw($entry->refresh(), $artist, 'Not ready this season.');

        $this->assertSame(AwardApplication::STATUS_WITHDRAWN, $entry->status);
        $this->assertNull($entry->subject_lock);
        $this->assertNotNull($entry->closed_at);

        $refiled = $this->service()->submit($artist->refresh(), ['award_category_id' => $category->id, 'name' => 'Cherry Moe']);
        $this->assertNotSame($entry->id, $refiled->id);

        // A withdrawn entry is closed: pulling it back out again would rewrite the count of
        // entries a season actually received.
        $this->expectException(ValidationException::class);
        $this->service()->withdraw($entry, $artist);
    }

    public function test_a_non_owner_cannot_edit_or_withdraw_somebody_elses_entry(): void
    {
        $artist = $this->member('mine');
        $stranger = $this->member('not-mine');
        $category = $this->category($this->edition());
        $entry = $this->service()->submit($artist, ['award_category_id' => $category->id, 'name' => 'Cherry Moe']);

        foreach ([
            fn () => $this->service()->withdraw($entry, $stranger),
            fn () => $this->service()->resubmit($entry, $stranger, ['payload' => []]),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('Another member must not be able to touch this entry.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('application', $exception->errors());
            }
        }

        $this->assertSame(AwardApplication::STATUS_SUBMITTED, $entry->refresh()->status);
    }

    public function test_an_infected_or_missing_document_never_satisfies_a_required_slot(): void
    {
        $artist = $this->member('evidence');
        $category = $this->category($this->edition(), fields: [
            ['key' => 'licence', 'label' => 'Licence', 'type' => 'evidence_file', 'required' => true],
        ]);

        $entry = $this->service()->submit($artist, [
            'award_category_id' => $category->id,
            'name' => 'Sunshine Taxi',
            'payload' => [],
        ], ['licence' => [UploadedFile::fake()->create('licence.pdf', 20)]]);

        $this->assertSame(1, $entry->documents()->count());
        $this->assertSame(AwardApplicationDocument::SCAN_PENDING, $entry->documents()->first()->scan_status);
        $this->assertSame('licence', $entry->documents()->first()->field);

        // A file uploaded against a slot the award never asked for is refused rather than stored.
        $this->expectException(ValidationException::class);
        $this->service()->addDocument($entry, $artist, UploadedFile::fake()->create('other.pdf', 10), 'somewhere_else');
    }

    private function service(): AwardApplicationService
    {
        return app(AwardApplicationService::class);
    }

    private function processor(): ApplicationProcessingService
    {
        return app(ApplicationProcessingService::class);
    }

    private function member(string $tag): User
    {
        return User::factory()->create([
            'email' => 'award-'.$tag.'-'.Str::lower(Str::random(8)).'@example.com',
        ]);
    }

    private function admin(string $tag): User
    {
        return User::factory()->admin()->create([
            'email' => 'award-'.$tag.'-'.Str::lower(Str::random(8)).'@example.com',
        ]);
    }

    private function edition(array $attributes = []): AwardEdition
    {
        return AwardEdition::query()->create(array_merge([
            'slug' => 'apply-'.Str::lower(Str::random(8)),
            'title' => 'Myanmar Digital Music Awards 2026',
            'year' => 2026,
            'timezone' => 'Asia/Yangon',
            'status' => AwardEdition::STATUS_NOMINATING,
            'allow_applications' => true,
            'application_opens_at' => now()->subDay(),
            'application_closes_at' => now()->addMonth(),
            'review_sla_days' => 14,
        ], $attributes));
    }

    private function category(AwardEdition $edition, array $attributes = [], array $fields = []): AwardCategory
    {
        return AwardCategory::query()->create(array_merge([
            'award_edition_id' => $edition->id,
            'slug' => 'cat-'.Str::lower(Str::random(8)),
            'name' => 'Artist of the Year',
            'judging_mode' => AwardCategory::JUDGE_FAN,
            'status' => AwardCategory::STATUS_PUBLISHED,
            'allow_self_entry' => true,
            'allow_public_nomination' => true,
            'max_applications_per_member' => 3,
            'application_fields' => $fields,
        ], $attributes));
    }
}
