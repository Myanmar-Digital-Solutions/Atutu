<?php

namespace Tests\Feature;

use App\Modules\Awards\Models\AwardApplication;
use App\Modules\Awards\Models\AwardApplicationDocument;
use App\Modules\Awards\Models\AwardCategory;
use App\Modules\Awards\Models\AwardEdition;
use App\Modules\Awards\Models\AwardNominee;
use App\Modules\Awards\Models\AwardRecognition;
use App\Modules\Awards\Models\AwardRound;
use App\Modules\Awards\Models\AwardVote;
use App\Modules\Awards\Services\ResultService;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The member's HTTP surface for awards entries.
 *
 * These tests are deliberately thin on business logic — the workflow file covers that — and
 * heavy on the two things only the routes can prove: that a filing URL reaches the filing
 * controller instead of the ceremony catalogue that shares its prefix, and that a document
 * belonging to somebody else is not readable through any of them.
 */
class AwardApplicationApiTest extends TestCase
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

        Storage::fake('local');
    }

    public function test_the_member_routes_win_against_the_ceremony_catalogue(): void
    {
        $member = $this->member();
        Sanctum::actingAs($member);

        // `applications` and `recognitions` are both legal edition slugs, so a route that
        // collides here answers 404 from the catalogue and the member sees a broken screen
        // rather than a routing mistake.
        $this->getJson('/api/awards/applications/meta')
            ->assertOk()
            ->assertJsonStructure(['data' => ['verticals', 'entry_types', 'reasons', 'quota', 'categories']]);

        $this->getJson('/api/awards/applications/mine')
            ->assertOk()
            ->assertJsonStructure(['data', 'meta' => ['total', 'counts', 'quota']]);

        $this->getJson('/api/awards/my/recognitions')->assertOk()->assertJsonPath('data', []);

        $this->getJson('/api/awards/applications/999999')->assertNotFound();
    }

    public function test_filing_requires_a_session(): void
    {
        $this->postJson('/api/awards/applications', ['award_category_id' => 1])->assertUnauthorized();
        $this->getJson('/api/awards/applications/mine')->assertUnauthorized();
    }

    public function test_a_member_files_an_entry_with_evidence_over_multipart(): void
    {
        $member = $this->member();
        $category = $this->category($this->edition(), fields: [
            ['key' => 'release_date', 'label' => 'Release date', 'type' => 'date', 'required' => true],
            ['key' => 'proof_of_release', 'label' => 'Release proof', 'type' => 'evidence_image', 'required' => true],
        ]);

        Sanctum::actingAs($member);

        $response = $this->post('/api/awards/applications', [
            'award_category_id' => $category->id,
            'entry_type' => AwardApplication::ENTRY_SELF,
            'name' => 'Cherry Moe',
            'payload' => ['release_date' => '2026-04-02'],
            'evidence' => ['proof_of_release' => UploadedFile::fake()->image('single.png')],
        ], ['Idempotency-Key' => 'filed-'.Str::lower(Str::random(10))]);

        $response->assertCreated()
            ->assertJsonPath('data.status', AwardApplication::STATUS_SUBMITTED)
            ->assertJsonPath('data.eligibility_status', AwardApplication::ELIGIBILITY_ELIGIBLE)
            ->assertJsonPath('data.is_mine', true);

        $id = (int) $response->json('data.id');

        $this->assertDatabaseHas('award_applications', [
            'id' => $id,
            'applicant_user_id' => $member->id,
            'award_category_id' => $category->id,
        ]);

        $this->assertDatabaseHas('award_application_documents', [
            'award_application_id' => $id,
            'field' => 'proof_of_release',
            'kind' => AwardApplicationDocument::KIND_IMAGE,
        ]);
    }

    public function test_a_filing_missing_declared_evidence_is_refused_before_anything_is_written(): void
    {
        $member = $this->member();
        $category = $this->category($this->edition(), fields: [
            ['key' => 'proof_of_release', 'label' => 'Release proof', 'type' => 'evidence_image', 'required' => true],
        ]);

        Sanctum::actingAs($member);

        $this->post('/api/awards/applications', [
            'award_category_id' => $category->id,
            'name' => 'Cherry Moe',
        ])->assertStatus(422)->assertJsonValidationErrors(['documents']);

        $this->assertSame(0, AwardApplication::query()->count());
    }

    public function test_the_category_schema_validates_the_free_form_payload(): void
    {
        $member = $this->member();
        $category = $this->category($this->edition(), fields: [
            ['key' => 'release_date', 'label' => 'Release date', 'type' => 'date', 'required' => true],
        ]);

        Sanctum::actingAs($member);

        $this->post('/api/awards/applications', [
            'award_category_id' => $category->id,
            'name' => 'Cherry Moe',
            'payload' => ['release_date' => 'not-a-date'],
        ])->assertStatus(422)->assertJsonValidationErrors(['payload.release_date']);

        $this->assertSame(0, AwardApplication::query()->count());
    }

    public function test_a_second_filing_of_the_same_subject_is_refused_with_the_open_reference(): void
    {
        $member = $this->member();
        $category = $this->category($this->edition());

        Sanctum::actingAs($member);

        $first = $this->postJson('/api/awards/applications', [
            'award_category_id' => $category->id,
            'name' => 'Cherry Moe',
        ])->assertCreated()->json('data.reference');

        $this->postJson('/api/awards/applications', [
            'award_category_id' => $category->id,
            'name' => 'Cherry Moe',
        ])->assertStatus(422);

        $this->assertSame(1, AwardApplication::query()->count());
        $this->assertNotNull($first);
    }

    public function test_the_detail_screen_shows_the_stage_the_evidence_and_the_timeline(): void
    {
        $member = $this->member();
        $application = $this->filed($member);

        Sanctum::actingAs($member);

        $this->getJson('/api/awards/applications/'.$application->id)
            ->assertOk()
            ->assertJsonPath('data.id', $application->id)
            ->assertJsonPath('data.status', AwardApplication::STATUS_SUBMITTED)
            ->assertJsonPath('data.eligibility.status', AwardApplication::ELIGIBILITY_ELIGIBLE)
            ->assertJsonPath('data.documents.0.field', 'proof_of_release')
            ->assertJsonPath('data.timeline.0.type', 'submitted')
            ->assertJsonPath('data.actions.0', 'withdraw')
            // The evidence URL is the authorising route, not a path on a disk.
            ->assertJsonPath('data.documents.0.url', route('awards.applications.evidence', $application->documents->first()->id));

        $this->getJson('/api/awards/applications/'.$application->id.'/timeline')
            ->assertOk()
            ->assertJsonPath('meta.status', AwardApplication::STATUS_SUBMITTED);
    }

    public function test_another_member_cannot_read_a_filing_or_its_evidence(): void
    {
        $owner = $this->member();
        $stranger = $this->member();
        $application = $this->filed($owner);
        $document = $application->documents->first();

        Sanctum::actingAs($stranger);

        // A 404, not a 403: "this entry exists but you may not see it" is itself information
        // about another member's filing.
        $this->getJson('/api/awards/applications/'.$application->id)->assertNotFound();
        $this->getJson('/api/awards/applications/'.$application->id.'/timeline')->assertNotFound();
        $this->getJson('/api/awards/applications/evidence/'.$document->id)->assertNotFound();

        Sanctum::actingAs($owner);

        $this->getJson('/api/awards/applications/evidence/'.$document->id)
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff');
    }

    public function test_the_subject_of_an_entry_sees_it_without_having_filed_it(): void
    {
        $filer = $this->member();
        $subject = $this->member();
        $category = $this->category($this->edition());

        Sanctum::actingAs($filer);

        $application = AwardApplication::query()->create([
            'reference' => 'AWD-TEST-'.$category->award_edition_id.'-'.Str::upper(Str::random(6)),
            'award_edition_id' => $category->award_edition_id,
            'award_category_id' => $category->id,
            'entry_type' => AwardApplication::ENTRY_NOMINEE,
            'applicant_user_id' => $filer->id,
            'subject_user_id' => $subject->id,
            'subject_signature' => 'u'.$subject->id,
            'name' => $subject->name,
            'status' => AwardApplication::STATUS_SUBMITTED,
        ]);

        Sanctum::actingAs($subject);

        $this->getJson('/api/awards/applications/'.$application->id)
            ->assertOk()
            ->assertJsonPath('data.is_subject', true)
            ->assertJsonPath('data.is_mine', false);
    }

    public function test_a_member_backs_somebody_elses_entry_once_and_can_take_it_back(): void
    {
        $filer = $this->member();
        $backer = $this->member();
        $category = $this->category($this->edition());

        $application = AwardApplication::query()->create([
            'reference' => 'AWD-TEST-'.$category->award_edition_id.'-'.Str::upper(Str::random(6)),
            'award_edition_id' => $category->award_edition_id,
            'award_category_id' => $category->id,
            'entry_type' => AwardApplication::ENTRY_NOMINEE,
            'applicant_user_id' => $filer->id,
            'subject_signature' => 'name:Some Band',
            'name' => 'Some Band',
            'status' => AwardApplication::STATUS_SUBMITTED,
        ]);

        Sanctum::actingAs($backer);

        $this->postJson('/api/awards/applications/'.$application->id.'/support')
            ->assertCreated()
            ->assertJsonPath('data.supports_count', 1)
            ->assertJsonPath('meta.created', true);

        // A second click is a refusal, not a silent no-op: the count is the thing a campaign
        // is competing on, so a member is told their backing was already recorded.
        $this->postJson('/api/awards/applications/'.$application->id.'/support')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['support']);

        $this->assertSame(1, $application->refresh()->supports_count);

        $this->getJson('/api/awards/applications/'.$application->id)
            ->assertOk()
            ->assertJsonPath('data.supported_by_me', true)
            // A backer is not the owner: the paperwork stays the filer's.
            ->assertJsonPath('data.documents', [])
            ->assertJsonPath('data.timeline', []);

        $this->deleteJson('/api/awards/applications/'.$application->id.'/support')
            ->assertOk()
            ->assertJsonPath('data.supports_count', 0);
    }

    /**
     * Seconding an entry makes you a reader of its progress, not a holder of its paperwork.
     */
    public function test_a_backer_can_follow_an_entry_but_cannot_read_its_evidence(): void
    {
        $filer = $this->member();
        $backer = $this->member();
        $application = $this->filed($filer);
        $category = $this->category($this->edition());

        $nominee_entry = AwardApplication::query()->create([
            'reference' => 'AWD-TEST-'.$category->award_edition_id.'-'.Str::upper(Str::random(6)),
            'award_edition_id' => $category->award_edition_id,
            'award_category_id' => $category->id,
            'entry_type' => AwardApplication::ENTRY_NOMINEE,
            'applicant_user_id' => $filer->id,
            'subject_signature' => 'name:Some Band',
            'name' => 'Some Band',
            'status' => AwardApplication::STATUS_SUBMITTED,
        ]);

        Sanctum::actingAs($backer);

        $this->postJson('/api/awards/applications/'.$nominee_entry->id.'/support')->assertCreated();

        $this->getJson('/api/awards/applications/'.$nominee_entry->id)
            ->assertOk()
            ->assertJsonPath('data.supported_by_me', true)
            ->assertJsonPath('data.documents', [])
            ->assertJsonPath('data.payload', null)
            ->assertJsonPath('data.eligibility', null);

        $this->getJson('/api/awards/applications/evidence/'.$application->documents->first()->id)
            ->assertNotFound();
    }

    public function test_a_backer_cannot_withdraw_the_entry_they_seconded(): void
    {
        $filer = $this->member();
        $backer = $this->member();
        $application = $this->filed($filer);

        Sanctum::actingAs($backer);

        $this->postJson('/api/awards/applications/'.$application->id.'/withdraw')->assertStatus(422);

        $this->assertSame(AwardApplication::STATUS_SUBMITTED, $application->refresh()->status);
    }

    public function test_filing_lets_a_member_withdraw_and_frees_the_subject_again(): void
    {
        $member = $this->member();
        $category = $this->category($this->edition());

        Sanctum::actingAs($member);

        $id = $this->postJson('/api/awards/applications', [
            'award_category_id' => $category->id,
            'name' => 'Cherry Moe',
        ])->assertCreated()->json('data.id');

        $this->postJson('/api/awards/applications/'.$id.'/withdraw', ['note' => 'Wrong category.'])
            ->assertOk()
            ->assertJsonPath('data.status', AwardApplication::STATUS_WITHDRAWN);

        // The lock is released, so the same member may file the correct one.
        $this->postJson('/api/awards/applications', [
            'award_category_id' => $category->id,
            'name' => 'Cherry Moe',
        ])->assertCreated();
    }

    public function test_evidence_can_be_added_and_removed_while_the_entry_is_the_members_to_change(): void
    {
        $member = $this->member();
        $application = $this->filed($member);

        Sanctum::actingAs($member);

        $added = $this->post('/api/awards/applications/'.$application->id.'/documents', [
            'url' => 'https://example.com/stream',
            'field' => 'proof_of_release',
            'caption' => 'Official audio stream',
        ])->assertCreated()->json('data');

        $this->assertSame(AwardApplicationDocument::KIND_LINK, $added['kind']);

        $this->deleteJson('/api/awards/applications/'.$application->id.'/documents/'.$added['id'])
            ->assertOk()
            ->assertJsonPath('data.removed', (int) $added['id']);

        $this->assertDatabaseMissing('award_application_documents', ['id' => $added['id']]);
    }

    public function test_evidence_must_be_a_picture_or_a_document_whatever_its_name_says(): void
    {
        $member = $this->member();
        $application = $this->filed($member);

        Sanctum::actingAs($member);

        // A .php upload renamed to look harmless is still refused, and nothing is written:
        // the review screen serves evidence back inline, so the file type has to be checked
        // before it lands on the disk rather than when a reviewer opens it.
        $this->post('/api/awards/applications/'.$application->id.'/documents', [
            'file' => UploadedFile::fake()->create('licence.png', 4, 'application/x-php'),
            'field' => 'proof_of_release',
        ])->assertStatus(422)->assertJsonValidationErrors('file');

        $this->assertDatabaseMissing('award_application_documents', [
            'award_application_id' => $application->id,
            'original_name' => 'licence.png',
        ]);
    }

    public function test_a_non_renderable_piece_of_evidence_downloads_instead_of_opening(): void
    {
        $member = $this->member();
        $category = $this->category($this->edition(), fields: [
            ['key' => 'bundle', 'label' => 'Archive', 'type' => 'evidence_file', 'required' => true],
        ]);

        Sanctum::actingAs($member);

        $id = $this->post('/api/awards/applications', [
            'award_category_id' => $category->id,
            'name' => 'Wild Flag',
            'evidence' => ['bundle' => UploadedFile::fake()->create('bundle.zip', 8)],
        ], ['Idempotency-Key' => 'zip-'.Str::lower(Str::random(10))])->assertCreated()->json('data.id');

        $document = AwardApplicationDocument::query()->where('award_application_id', (int) $id)->firstOrFail();

        $response = $this->get('/api/awards/applications/evidence/'.$document->id)->assertOk();

        // A zip is legitimate evidence, but it is not something the browser tab renders.
        $this->assertStringStartsWith('attachment', (string) $response->headers->get('Content-Disposition'));
        $this->assertSame('application/zip', $response->headers->get('Content-Type'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
    }

    public function test_a_public_certificate_check_answers_without_a_session(): void
    {
        $winner = $this->member();
        $category = $this->category($this->edition());
        $application = $this->application($winner, $category, 'Cherry Moe', AwardNominee::STATUS_WINNER);

        $recognition = AwardRecognition::query()->create([
            'reference_number' => 'ATU-AWD-VERIFY-00001',
            'verification_code' => 'ATU-CERT-VERIFY',
            'award_application_id' => $application->id,
            'award_edition_id' => $application->award_edition_id,
            'award_category_id' => $application->award_category_id,
            'user_id' => $winner->id,
            'kind' => AwardRecognition::KIND_CERTIFICATE,
            'title' => 'Artist of the Year 2026',
            'recipient_name' => 'Cherry Moe',
            'issuer_name' => 'Atutu',
            'status' => AwardRecognition::STATUS_ISSUED,
            'issued_at' => now(),
        ]);

        $this->getJson('/api/awards/certificates/ATU-CERT-VERIFY')
            ->assertOk()
            ->assertJsonPath('data.valid', true)
            ->assertJsonPath('data.recipient_name', 'Cherry Moe');

        $recognition->forceFill([
            'status' => AwardRecognition::STATUS_REVOKED,
            'revoked_at' => now(),
        ])->save();

        // Known-but-withdrawn answers in the body rather than a 404, so somebody reading a
        // screenshot learns the truth instead of assuming the code was never issued.
        $this->getJson('/api/awards/certificates/ATU-CERT-VERIFY')
            ->assertOk()
            ->assertJsonPath('data.valid', false);

        $this->getJson('/api/awards/certificates/ATU-CERT-NOPE')
            ->assertOk()
            ->assertJsonPath('data.valid', false);
    }

    /**
     * The result stage has to reach the filing: an entry that was approved and balloted but
     * never told its owner what the envelope said leaves the one question an awards entry
     * exists to answer sitting in the database unread.
     */
    public function test_revealing_a_category_writes_the_outcome_back_to_every_filing_in_it(): void
    {
        $artist = $this->member();
        $runner_filer = $this->member();
        $operator = $this->admin();

        $edition = $this->edition(['status' => AwardEdition::STATUS_VOTING]);
        $category = $this->category($edition);
        $round = $this->round($edition, $category);

        $winner = $this->application($artist, $category, 'Cherry Moe', AwardNominee::STATUS_SHORTLISTED);
        $runner = $this->application($runner_filer, $category, 'Saw Moe', AwardNominee::STATUS_SHORTLISTED);

        $this->vote($winner->nominee, $round, 9);
        $this->vote($runner->nominee, $round, 2);

        $results = app(ResultService::class)->seal($category, $round, $operator);

        // Sealed is not yet decided: nothing is published, and no member is told anything.
        $this->assertNull($winner->refresh()->result_status);
        $this->assertNull($runner->refresh()->result_status);

        app(ResultService::class)->reveal($results->firstWhere('is_winner', true), $operator);

        $this->assertSame(AwardApplication::RESULT_WON, $winner->refresh()->result_status);
        $this->assertSame(AwardApplication::RESULT_NOT_SELECTED, $runner->refresh()->result_status);
        $this->assertNotNull($winner->result_at);

        Sanctum::actingAs($artist);

        $this->getJson('/api/awards/applications/'.$winner->id)
            ->assertOk()
            ->assertJsonPath('data.result.is_winner', true)
            ->assertJsonPath('data.result.status', AwardApplication::RESULT_WON);

        $this->getJson('/api/awards/applications/'.$runner->id)->assertNotFound();

        Sanctum::actingAs($runner_filer);

        $this->getJson('/api/awards/applications/'.$runner->id)
            ->assertOk()
            ->assertJsonPath('data.result.is_winner', false)
            ->assertJsonPath('data.timeline.0.type', 'result');

        // A second reveal of the same category must not stack a second answer.
        $again = app(ResultService::class)->seal($category, $round, $operator);
        app(ResultService::class)->reveal($again->firstWhere('is_winner', true), $operator);

        $this->assertSame(1, $runner->refresh()->events()->where('type', 'result')->count());
    }

    private function filed(User $member): AwardApplication
    {
        $category = $this->category($this->edition(), fields: [
            ['key' => 'proof_of_release', 'label' => 'Release proof', 'type' => 'evidence_image', 'required' => true],
        ]);

        Sanctum::actingAs($member);

        $id = $this->post('/api/awards/applications', [
            'award_category_id' => $category->id,
            'name' => 'Cherry Moe',
            'evidence' => ['proof_of_release' => UploadedFile::fake()->image('single.png')],
        ], ['Idempotency-Key' => 'filed-'.Str::lower(Str::random(10))])
            ->assertCreated()
            ->json('data.id');

        return AwardApplication::query()->with('documents')->findOrFail((int) $id);
    }

    private function application(User $filer, AwardCategory $category, string $name, string $nomineeStatus): AwardApplication
    {
        $application = AwardApplication::query()->create([
            'reference' => 'AWD-TEST-'.$category->award_edition_id.'-'.Str::upper(Str::random(6)),
            'award_edition_id' => $category->award_edition_id,
            'award_category_id' => $category->id,
            'entry_type' => AwardApplication::ENTRY_SELF,
            'applicant_user_id' => $filer->id,
            'subject_user_id' => $filer->id,
            'subject_signature' => 'u'.$filer->id,
            'name' => $name,
            'status' => AwardApplication::STATUS_APPROVED,
            'processing_status' => AwardApplication::PROCESSING_COMPLETE,
        ]);

        $nominee = AwardNominee::query()->create([
            'award_category_id' => $category->id,
            'award_application_id' => $application->id,
            'user_id' => $filer->id,
            'subject_user_id' => $filer->id,
            'name' => $name,
            'status' => $nomineeStatus,
        ]);

        $application->forceFill(['award_nominee_id' => $nominee->id])->save();

        return $application->refresh();
    }

    private function vote(AwardNominee $nominee, AwardRound $round, int $weight): void
    {
        AwardVote::query()->create([
            'award_round_id' => $round->id,
            'award_nominee_id' => $nominee->id,
            'user_id' => $nominee->user_id,
            'source' => AwardVote::SOURCE_FREE,
            'weight' => $weight,
            'vote_day' => now()->toDateString(),
        ]);
    }

    private function member(): User
    {
        return User::factory()->create([
            'email' => 'api-'.Str::lower(Str::random(8)).'@example.com',
        ]);
    }

    private function admin(): User
    {
        return User::factory()->admin()->create([
            'email' => 'api-admin-'.Str::lower(Str::random(8)).'@example.com',
        ]);
    }

    private function edition(array $attributes = []): AwardEdition
    {
        return AwardEdition::query()->create(array_merge([
            'slug' => 'api-'.Str::lower(Str::random(8)),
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

    private function round(AwardEdition $edition, AwardCategory $category): AwardRound
    {
        return AwardRound::query()->create([
            'award_edition_id' => $edition->id,
            'award_category_id' => $category->id,
            'name' => 'Fan vote',
            'kind' => AwardRound::KIND_VOTE,
            'status' => AwardRound::STATUS_CLOSED,
            'starts_at' => now()->subDays(2),
            'ends_at' => now()->subDay(),
            'free_votes_per_member' => 1,
            'votes_per_att' => 1,
            'weight_multiplier' => 1,
        ]);
    }
}
