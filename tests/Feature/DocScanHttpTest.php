<?php

namespace Tests\Feature;

use App\Modules\Integrations\Ai\Contracts\AiClient;
use App\Modules\Integrations\Ai\Contracts\AiVisionClient;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The scanner's HTTP doors, exercised the way the app exercises them.
 *
 * The service layer is proved in DocScanModuleTest against real bytes. What this file watches is
 * the layer above: that a route exists, that it belongs to the caller, that the JSON the handset
 * reads carries relative paths rather than filesystem ones, and that a door which should be shut
 * answers with a refusal instead of a smaller leak. Every image and file assertion looks at
 * magic bytes, because a 200 whose body is not a picture is the bug a client notices first.
 */
class DocScanHttpTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = '/api/v1/docscan';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
    }

    public function test_a_member_lives_in_the_library_through_the_api(): void
    {
        // Closed before anybody signs in, not merely quieter.
        $this->getJson(self::BASE.'/documents')->assertUnauthorized();
        $this->postJson(self::BASE.'/documents', ['title' => 'Nope'])->assertUnauthorized();

        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->getJson(self::BASE.'/plan')->assertOk()
            ->assertJsonPath('data.limits.documents', 50)
            ->assertJsonPath('data.used.documents', 0)
            ->assertJsonPath('data.premium', false)
            // Inside `data`, not beside it: the handset receives a map-shaped response as the map
            // alone, so an `ocr` sibling would arrive as "not configured" on every server.
            ->assertJsonStructure(['data' => ['pages_left_today', 'ocr' => ['available', 'reason']]]);

        $created = $this->postJson(self::BASE.'/documents', [
            'title' => 'Electricity bill',
            'doc_type' => 'bill',
            'tags' => ['utility', 'March'],
        ])->assertCreated();

        $id = (int) $created->json('data.id');
        $this->assertGreaterThan(0, $id);
        $this->assertSame('Electricity bill', $created->json('data.title'));
        $this->assertSame(['utility', 'March'], $created->json('data.tags'));
        // The client joins this to its own base URL, so a leading slash or a stored path here
        // is the difference between a thumbnail and a blank tile.
        $this->assertSame('docscan/documents/'.$id.'/cover', $created->json('data.cover_path'));
        $this->assertMatchesRegularExpression('/^DSN-\d{6}-[A-Z0-9]{6}$/', (string) $created->json('data.number'));

        $this->getJson(self::BASE.'/documents')->assertOk()
            ->assertJsonPath('data.0.id', $id)
            ->assertJsonPath('meta.scope', 'mine')
            ->assertJsonPath('meta.total', 1);

        $this->getJson(self::BASE.'/documents/'.$id)->assertOk()
            ->assertJsonPath('data.abilities.write', true)
            ->assertJsonPath('data.owner', null)
            ->assertJsonStructure(['data' => ['pages', 'ocr_status'], 'meta' => ['pages_left_today', 'ocr']]);

        $this->patchJson(self::BASE.'/documents/'.$id, ['title' => 'MBE bill March'])
            ->assertOk()
            ->assertJsonPath('data.title', 'MBE bill March');
    }

    public function test_a_page_upload_returns_the_pixels_the_editor_asked_for(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $document = (int) $this->postJson(self::BASE.'/documents', ['title' => 'Receipt'])->json('data.id');

        $page = $this->post(self::BASE.'/documents/'.$document.'/pages', [
            'photo' => $this->photo(),
            'filter' => 'grayscale',
        ])->assertCreated();

        $pageId = (int) $page->json('data.id');
        $this->assertSame('docscan/documents/'.$document.'/pages/'.$pageId.'/image', $page->json('data.image_path'));
        $this->assertSame(1, (int) $page->json('meta.document.page_count'));
        $this->assertGreaterThan(0, (int) $page->json('data.bytes'));

        // The pixels, actually served.
        $image = $this->get('/api/v1/'.$page->json('data.image_path'))->assertOk();
        $this->assertStringStartsWith("\xFF\xD8", (string) $image->getContent());
        $this->assertSame('image/jpeg', $image->headers->get('Content-Type'));
        $this->assertGreaterThan(200, strlen((string) $image->getContent()));

        $cover = $this->get(self::BASE.'/documents/'.$document.'/cover')->assertOk();
        $this->assertStringStartsWith("\xFF\xD8", (string) $cover->getContent(), 'the library cover must be a real JPEG');

        // Rotating re-applies to the untouched photo, so the page changes shape rather than
        // compounding a second lossy pass.
        $before = (string) $this->get(self::BASE.'/documents/'.$document.'/pages/'.$pageId.'/image')->getContent();
        $patched = $this->patchJson(self::BASE.'/documents/'.$document.'/pages/'.$pageId, ['rotation' => 90])->assertOk();
        $this->assertSame(90, (int) $patched->json('data.rotation'));

        $after = (string) $this->get(self::BASE.'/documents/'.$document.'/pages/'.$pageId.'/image')->getContent();
        $this->assertNotSame($before, $after, 'a re-render must produce new bytes');
        $this->assertGreaterThan(200, strlen($after));

        // A second page, then the order is turned around.
        $second = (int) $this->post(self::BASE.'/documents/'.$document.'/pages', ['photo' => $this->photo(900, 1200)])
            ->assertCreated()->json('data.id');

        $this->postJson(self::BASE.'/documents/'.$document.'/pages/order', ['ids' => [$second, $pageId]])
            ->assertOk()
            ->assertJsonPath('data.0.id', $second)
            ->assertJsonPath('data.0.position', 1);

        $this->deleteJson(self::BASE.'/documents/'.$document.'/pages/'.$pageId)
            ->assertOk()
            ->assertJsonPath('data.deleted', true)
            ->assertJsonPath('data.page_count', 1);

        $this->get(self::BASE.'/documents/'.$document.'/pages/'.$pageId.'/image')->assertNotFound();
    }

    public function test_an_annotated_save_without_pixels_is_refused(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $document = (int) $this->postJson(self::BASE.'/documents', ['title' => 'Contract'])->json('data.id');
        $page = (int) $this->post(self::BASE.'/documents/'.$document.'/pages', ['photo' => $this->photo()])->json('data.id');

        // Marks are drawn on the handset. If the server re-rendered from the photo, the words
        // the member typed onto the page would vanish behind their back.
        $refused = $this->patchJson(self::BASE.'/documents/'.$document.'/pages/'.$page, [
            'annotations' => [['kind' => 'text', 'at' => ['x' => 0.3, 'y' => 0.4], 'text' => 'လက်မှတ်']],
        ])->assertStatus(422);

        $this->assertStringContainsString('annotated page image', (string) $refused->json('error.message'));
        $this->assertCount(0, (array) $this->getJson(self::BASE.'/documents/'.$document.'/pages/'.$page)->json('data.annotations'));

        $baked = $this->patch(self::BASE.'/documents/'.$document.'/pages/'.$page, [
            'annotations' => [['kind' => 'ink', 'points' => [['x' => 0.1, 'y' => 0.1], ['x' => 0.4, 'y' => 0.6]]]],
            'render' => UploadedFile::fake()->createWithContent('baked.jpg', $this->photoBytes(800, 1100)),
        ])->assertOk();

        $this->assertCount(1, (array) $baked->json('data.annotations'));
        $this->assertSame(800, (int) $baked->json('data.width'));
        $this->assertSame("\xFF\xD8", substr((string) $this->get(self::BASE.'/documents/'.$document.'/pages/'.$page.'/image')->getContent(), 0, 2));
    }

    public function test_a_stranger_cannot_tell_that_a_document_exists(): void
    {
        $owner = User::factory()->create();
        $stranger = User::factory()->create();
        Sanctum::actingAs($owner);

        $document = (int) $this->postJson(self::BASE.'/documents', ['title' => 'Land deed'])->json('data.id');
        $page = (int) $this->post(self::BASE.'/documents/'.$document.'/pages', ['photo' => $this->photo()])->json('data.id');

        Sanctum::actingAs($stranger);

        // 404 rather than 403: confirming the id exists is itself a fact about the owner's files.
        $this->getJson(self::BASE.'/documents/'.$document)->assertNotFound();
        $this->get(self::BASE.'/documents/'.$document.'/cover')->assertNotFound();
        $this->get(self::BASE.'/documents/'.$document.'/pages/'.$page.'/image')->assertNotFound();
        $this->patchJson(self::BASE.'/documents/'.$document, ['title' => 'Mine now'])->assertNotFound();
        $this->deleteJson(self::BASE.'/documents/'.$document)->assertNotFound();
        $this->getJson(self::BASE.'/documents')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_a_passcode_locks_the_http_doors_until_it_is_typed(): void
    {
        config()->set('atutu.docscan.premium_rank', 1);

        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $document = (int) $this->postJson(self::BASE.'/documents', ['title' => 'National ID'])->json('data.id');
        $page = (int) $this->post(self::BASE.'/documents/'.$document.'/pages', ['photo' => $this->photo()])->json('data.id');

        // A free member is shown the gate rather than given the feature.
        $this->postJson(self::BASE.'/documents/'.$document.'/passcode', ['code' => '491729'])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'validation_error');

        config()->set('atutu.docscan.premium_rank', 0);

        $this->postJson(self::BASE.'/documents/'.$document.'/passcode', ['code' => '491729'])
            ->assertOk()
            ->assertJsonPath('data.locked', true);

        // Typing the code once is the proof of ownership, so the window opens immediately
        // rather than asking the member to type it again to read what they just locked.
        $this->get(self::BASE.'/documents/'.$document.'/pages/'.$page.'/image')->assertOk();

        $this->postJson(self::BASE.'/documents/'.$document.'/lock')->assertOk()->assertJsonPath('data.locked', true);

        $show = $this->getJson(self::BASE.'/documents/'.$document)->assertOk();
        $this->assertTrue((bool) $show->json('data.locked'));
        $this->assertNull($show->json('data.cover_path'), 'a locked document serves no thumbnail');
        $this->assertNull($show->json('data.pages.0.image_path'), 'a locked row carries no path to the pixels');
        $this->assertTrue((bool) $show->json('data.pages.0.locked'));

        // Even the owner's own pixel doors are shut until the code is typed — including the
        // export door, which would otherwise hand over the whole document as a PDF.
        $this->get(self::BASE.'/documents/'.$document.'/pages/'.$page.'/image')->assertForbidden();
        $this->get(self::BASE.'/documents/'.$document.'/cover')->assertForbidden();
        $this->postJson(self::BASE.'/documents/'.$document.'/pages', ['photo' => $this->photo(700, 900)])->assertForbidden();
        $this->postJson(self::BASE.'/documents/'.$document.'/exports', ['kind' => 'pdf'])->assertForbidden();
        $this->getJson(self::BASE.'/documents/'.$document.'/text')->assertForbidden();
        $this->postJson(self::BASE.'/documents/'.$document.'/ocr')->assertForbidden();

        $this->postJson(self::BASE.'/documents/'.$document.'/unlock', ['code' => '111111'])->assertStatus(422);
        $this->postJson(self::BASE.'/documents/'.$document.'/unlock', ['code' => '491729'])
            ->assertOk()
            ->assertJsonPath('data.unlocked', true);

        $this->get(self::BASE.'/documents/'.$document.'/pages/'.$page.'/image')->assertOk();

        // Locking closes the window without removing the code.
        $this->postJson(self::BASE.'/documents/'.$document.'/lock')->assertOk()->assertJsonPath('data.locked', true);
        $this->get(self::BASE.'/documents/'.$document.'/pages/'.$page.'/image')->assertForbidden();

        $this->deleteJson(self::BASE.'/documents/'.$document.'/passcode')->assertOk()->assertJsonPath('data.locked', false);
        $this->get(self::BASE.'/documents/'.$document.'/pages/'.$page.'/image')->assertOk();
    }

    public function test_text_extraction_reports_the_truth_about_a_provider(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $document = (int) $this->postJson(self::BASE.'/documents', ['title' => 'Letter'])->json('data.id');
        $page = (int) $this->post(self::BASE.'/documents/'.$document.'/pages', ['photo' => $this->photo()])->json('data.id');

        // No vision-capable model configured: the answer is a refusal with a reason, and the
        // member's allowance stays untouched.
        $this->app->instance(AiClient::class, new class implements AiClient, AiVisionClient
        {
            public function generate(string $prompt): string { return ''; }

            public function generateJson(string $prompt): array { return []; }

            public function driverName(): string { return 'text-only'; }

            public function supportsVision(): bool { return false; }

            public function generateJsonFromImage(string $prompt, string $image, string $mime): array
            {
                throw new \RuntimeException('must not be called');
            }
        });

        $shut = $this->postJson(self::BASE.'/documents/'.$document.'/pages/'.$page.'/ocr')->assertStatus(202);
        $this->assertSame('unavailable', $shut->json('data.status'));
        $this->assertSame('', $shut->json('data.text'));
        $this->assertFalse((bool) $shut->json('data.charged'));
        $this->assertNotNull($shut->json('data.reason'));
        $this->getJson(self::BASE.'/documents/'.$document.'/text')->assertOk()->assertJsonPath('data.chars', 0);
        $this->getJson(self::BASE.'/documents/'.$document)->assertOk()->assertJsonPath('meta.ocr.available', false);
        $this->getJson(self::BASE.'/plan')->assertOk()->assertJsonPath('data.ocr.available', false);

        $this->app->instance(AiClient::class, new class implements AiClient, AiVisionClient
        {
            public function generate(string $prompt): string { return ''; }

            public function generateJson(string $prompt): array { return []; }

            public function driverName(): string { return 'stub'; }

            public function supportsVision(): bool { return true; }

            public function generateJsonFromImage(string $prompt, string $image, string $mime): array
            {
                return [
                    'blocks' => [['text' => 'MYANMAR WORDS', 'x' => 0.1, 'y' => 0.2, 'w' => 0.6, 'h' => 0.05, 'confidence' => 0.9]],
                    'full_text' => 'MYANMAR WORDS MBE 4412007',
                ];
            }
        });

        $open = $this->postJson(self::BASE.'/documents/'.$document.'/ocr')->assertOk();
        $this->assertSame(1, (int) $open->json('data.read'));
        $this->assertSame(0, (int) $open->json('data.failed'));
        $this->assertGreaterThan(0, (int) $open->json('data.pages.0.chars'));
        // The gateway's state travels inside the row, where the scanner client can read it; a
        // sibling of `data` is envelope metadata and would be dropped before the screen saw it.
        $this->assertTrue((bool) $open->json('data.ocr.available'));
        $this->assertNull($open->json('meta.ocr'));
        $this->getJson(self::BASE.'/plan')->assertOk()->assertJsonPath('data.ocr.available', true);

        $text = $this->getJson(self::BASE.'/documents/'.$document.'/text')->assertOk();
        $this->assertStringContainsString('MYANMAR WORDS', (string) $text->json('data.body'));
        $this->assertSame('done', $text->json('data.ocr_status'));

        // The member corrects a misread number; the search must find the correction.
        $this->patchJson(self::BASE.'/documents/'.$document.'/pages/'.$page.'/text', ['text' => 'MBE 4412007 March'])
            ->assertOk()
            ->assertJsonPath('data.ocr_chars', strlen('MBE 4412007 March'));

        $this->getJson(self::BASE.'/documents/'.$document.'/text')
            ->assertOk()
            ->assertJsonPath('data.pages.0.text', 'MBE 4412007 March');

        $this->getJson(self::BASE.'/documents?q=4412007')->assertOk()->assertJsonPath('meta.total', 1);
        $this->getJson(self::BASE.'/documents?q=999999')->assertOk()->assertJsonPath('meta.total', 0);

        // The .txt export is the same words the member typed, not a re-reading.
        $export = (array) $this->postJson(self::BASE.'/documents/'.$document.'/exports', ['kind' => 'txt'])
            ->assertCreated()->json('data');
        $this->assertTrue((bool) $export['is_readable']);
        $body = (string) $this->get('/api/v1/'.$export['download_path'])->assertOk()->getContent();
        $this->assertStringContainsString('MBE 4412007 March', $body);
    }

    public function test_an_export_downloads_as_a_real_file(): void
    {
        config()->set('atutu.docscan.premium_rank', 1);

        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $first = $this->scan('Invoice one');
        $second = $this->scan('Invoice two');

        $export = $this->postJson(self::BASE.'/documents/'.$first['document'].'/exports', ['kind' => 'pdf'])
            ->assertCreated()
            ->assertJsonPath('data.kind', 'pdf');

        $exportId = (int) $export->json('data.id');
        $this->assertTrue((bool) $export->json('data.is_readable'));
        $this->assertSame('docscan/exports/'.$exportId.'/download', $export->json('data.download_path'));

        $file = $this->get('/api/v1/docscan/exports/'.$exportId.'/download')->assertOk();
        $this->assertStringStartsWith('%PDF', (string) $file->getContent());
        $this->assertStringContainsString('attachment', (string) $file->headers->get('Content-Disposition'));
        $this->assertGreaterThan(600, strlen((string) $file->getContent()));

        // A free member cannot have the bulk door.
        $this->postJson(self::BASE.'/exports/bundle', ['ids' => [$first['document'], $second['document']]])
            ->assertForbidden();

        config()->set('atutu.docscan.premium_rank', 0);

        $bundle = $this->postJson(self::BASE.'/exports/bundle', ['ids' => [$first['document'], $second['document']]])
            ->assertOk();
        $body = (string) $bundle->getContent();
        $this->assertSame('PK', substr($body, 0, 2), 'a bundle must be a real zip');
        $this->assertSame('application/zip', $bundle->headers->get('Content-Type'));
        $this->assertSame('2', $bundle->headers->get('X-Bundled-Documents'));
        $this->assertGreaterThan(600, strlen($body));

        // A scan the member never made is dropped, and the headers say so.
        $missing = $this->postJson(self::BASE.'/exports/bundle', ['ids' => [$first['document'], 999999]])
            ->assertOk();
        $this->assertSame('1', $missing->headers->get('X-Bundled-Documents'));

        // The list, then the row goes with its bytes.
        $this->getJson(self::BASE.'/documents/'.$first['document'].'/exports')
            ->assertOk()
            ->assertJsonPath('data.0.kind', 'pdf');

        $this->deleteJson(self::BASE.'/exports/'.$exportId)->assertOk()->assertJsonPath('data.deleted', true);
        $this->get('/api/v1/docscan/exports/'.$exportId.'/download')->assertNotFound();
    }

    public function test_a_share_link_serves_an_anonymous_reader(): void
    {
        $owner = User::factory()->create();
        Sanctum::actingAs($owner);

        $scan = $this->scan('Quotation 2026-14');
        $link = $this->postJson(self::BASE.'/documents/'.$scan['document'].'/shares', [
            'days' => 7,
            'note' => 'For U Kyaw',
        ])->assertCreated();

        $token = (string) $link->json('data.token');
        $linkId = (int) $link->json('data.id');
        $this->assertMatchesRegularExpression('/^[0-9A-F]{36}$/', $token);
        $this->assertStringContainsString('/docscan/links/'.$token, (string) $link->json('data.url'));
        $this->assertArrayNotHasKey('password_hash', (array) $link->json('data'));
        $this->assertSame('docscan/links/'.$token, $link->json('data.api_path'));

        $this->getJson(self::BASE.'/documents/'.$scan['document'].'/shares')
            ->assertOk()
            ->assertJsonCount(1, 'data');

        // The anonymous reader: no token, no member, one look.
        $public = $this->getJson(self::BASE.'/links/'.$token)->assertOk();
        $this->assertSame('Quotation 2026-14', $public->json('data.document.title'));
        $this->assertSame(1, count((array) $public->json('data.pages')));
        $this->assertSame(1, (int) $public->json('data.share.uses'));
        $this->assertArrayNotHasKey('phone', (array) $public->json('data.document'));

        // A read counts once per page-load, not once per image.
        $again = $this->getJson(self::BASE.'/links/'.$token)->assertOk();
        $this->assertSame(2, (int) $again->json('data.share.uses'));
        $this->get(self::BASE.'/links/'.$token.'/pages/'.$scan['page'].'/image')->assertOk();
        $this->assertSame(2, (int) $this->getJson(self::BASE.'/documents/'.$scan['document'].'/shares')->json('data.0.uses'));

        $image = $this->get(self::BASE.'/links/'.$token.'/pages/'.$scan['page'].'/image')->assertOk();
        $this->assertStringStartsWith("\xFF\xD8", (string) $image->getContent());
        // Symfony rewrites the directive list, so the pair is checked rather than the string.
        $cache = (string) $image->headers->get('Cache-Control');
        $this->assertStringContainsString('no-store', $cache);
        $this->assertStringContainsString('private', $cache);

        $download = $this->get(self::BASE.'/links/'.$token.'/download?kind=pdf')->assertOk();
        $this->assertStringStartsWith('%PDF', (string) $download->getContent());

        // The comment door on a link is a member's door, not an anonymous one. Forgetting the
        // guards is how a test steps somebody out of a session they were acting in.
        $talking = (string) $this->postJson(self::BASE.'/documents/'.$scan['document'].'/shares', ['allow_comment' => true])
            ->assertCreated()->json('data.token');
        $this->app['auth']->forgetGuards();
        $this->postJson(self::BASE.'/links/'.$talking.'/comments', ['body' => 'Received with thanks'])->assertUnauthorized();

        $reader = User::factory()->create();
        Sanctum::actingAs($reader);
        $this->postJson(self::BASE.'/links/'.$talking.'/comments', ['body' => 'Received with thanks'])
            ->assertCreated()
            ->assertJsonPath('data.body', 'Received with thanks');

        // A stranger cannot comment through a link on a document they were never invited to.
        $this->postJson(self::BASE.'/documents/'.$scan['document'].'/comments', ['body' => 'Sneak'])->assertNotFound();

        Sanctum::actingAs($owner);
        $this->getJson(self::BASE.'/documents/'.$scan['document'].'/comments')
            ->assertOk()
            ->assertJsonPath('data.0.author.name', $reader->name);

        $this->deleteJson(self::BASE.'/shares/'.$linkId)->assertOk()->assertJsonPath('data.is_open', false);
        $this->getJson(self::BASE.'/links/'.$token)->assertStatus(422);
    }

    public function test_a_password_and_a_passcode_both_beat_a_link(): void
    {
        config()->set('atutu.docscan.premium_rank', 0);

        $owner = User::factory()->create();
        Sanctum::actingAs($owner);

        $guarded = $this->scan('Quotation');
        $token = (string) $this->postJson(self::BASE.'/documents/'.$guarded['document'].'/shares', ['password' => 'correct-horse'])
            ->assertCreated()
            ->assertJsonPath('data.has_password', true)
            ->json('data.token');

        $this->getJson(self::BASE.'/links/'.$token)->assertStatus(422);
        $this->getJson(self::BASE.'/links/'.$token.'?password=wrong')->assertStatus(422);
        $this->withHeader('X-Share-Password', 'correct-horse')
            ->getJson(self::BASE.'/links/'.$token)
            ->assertOk();

        // A download-only link still refuses the file door when the owner unchecked it.
        $closed = (string) $this->postJson(self::BASE.'/documents/'.$guarded['document'].'/shares', ['allow_download' => false])
            ->assertCreated()->json('data.token');
        $this->get(self::BASE.'/links/'.$closed.'/download')->assertForbidden();

        // Locking a document outranks any link made before the lock.
        $locked = $this->scan('Land deed');
        $open = (string) $this->postJson(self::BASE.'/documents/'.$locked['document'].'/shares', [])->json('data.token');
        $this->getJson(self::BASE.'/links/'.$open)->assertOk();

        $this->postJson(self::BASE.'/documents/'.$locked['document'].'/passcode', ['code' => '730914'])->assertOk();
        $this->getJson(self::BASE.'/links/'.$open)->assertForbidden();

        // And a locked document cannot mint a link at all.
        $this->postJson(self::BASE.'/documents/'.$locked['document'].'/shares', [])->assertStatus(422);
    }

    public function test_a_colleague_sees_a_scan_only_after_answering(): void
    {
        $owner = User::factory()->create(['phone' => '094412345678']);
        $colleague = User::factory()->create(['phone' => '09798887766']);
        Sanctum::actingAs($owner);

        $scan = $this->scan('Joint venture agreement');

        $review = $this->postJson(self::BASE.'/documents/'.$scan['document'].'/reviewers', [
            'phone' => '09 79 888 7766',
            'role' => 'edit',
        ])->assertCreated()->assertJsonPath('data.state', 'invited');

        $reviewId = (int) $review->json('data.id');
        $this->assertSame((int) $colleague->id, (int) $review->json('data.reviewer.id'));
        // The number only travels to the invitee's own copy of the row.
        $this->assertNull($review->json('data.reviewer.phone'));

        $this->getJson(self::BASE.'/documents?scope=review')->assertOk()->assertJsonCount(0, 'data');

        // The owner cannot answer on the invitee's behalf: that would hand out access the
        // colleague never agreed to.
        $this->patchJson(self::BASE.'/reviews/'.$reviewId, ['accept' => true])->assertForbidden();

        Sanctum::actingAs($colleague);

        $this->patchJson(self::BASE.'/reviews/'.$reviewId, ['accept' => true])
            ->assertOk()
            ->assertJsonPath('data.accepted', true);

        $mine = $this->getJson(self::BASE.'/documents?scope=review')->assertOk();
        $this->assertSame($scan['document'], (int) $mine->json('data.0.id'));
        $this->assertSame('edit', $mine->json('data.0.review_role'));
        $this->assertTrue((bool) $mine->json('data.0.abilities.write'));

        // A reviewer may annotate and comment, but not share a document they do not own.
        $this->patchJson(self::BASE.'/documents/'.$scan['document'].'/pages/'.$scan['page'], ['filter' => 'magic'])->assertOk();
        $this->postJson(self::BASE.'/documents/'.$scan['document'].'/comments', [
            'body' => 'Clause 4 needs a date',
            'page_id' => $scan['page'],
            'anchor' => ['x' => 0.5, 'y' => 0.22],
        ])->assertCreated()->assertJsonPath('data.anchor.x', 0.5);

        $this->postJson(self::BASE.'/documents/'.$scan['document'].'/shares', [])->assertForbidden();
        $this->deleteJson(self::BASE.'/documents/'.$scan['document'])->assertForbidden();
        $this->postJson(self::BASE.'/documents/'.$scan['document'].'/passcode', ['code' => '222333'])->assertForbidden();

        $this->getJson(self::BASE.'/documents/'.$scan['document'].'/comments')
            ->assertOk()
            ->assertJsonPath('data.0.author.name', $colleague->name)
            ->assertJsonPath('meta.may_comment', true);

        // The owner can end the seat; then the document is gone from the reviewer's library.
        Sanctum::actingAs($owner);
        $this->deleteJson(self::BASE.'/reviews/'.$reviewId)->assertOk()->assertJsonPath('data.deleted', true);

        Sanctum::actingAs($colleague);
        $this->getJson(self::BASE.'/documents/'.$scan['document'])->assertNotFound();
    }

    /**
     * The seat nobody could find before: an invitation addressed to the member asking, which
     * the library's `scope=review` shelf hides until it is accepted. `reviews/mine` is the door
     * that shows it, and the scan travels with it so the invitee can read what they are being
     * asked about — behind the owner's passcode if the owner set one.
     */
    public function test_an_invitation_is_readable_before_it_is_answered(): void
    {
        $owner = User::factory()->create(['phone' => '09440001122']);
        $colleague = User::factory()->create(['phone' => '09445556677']);

        Sanctum::actingAs($owner);

        $scan = $this->scan('Warehouse lease');
        $this->postJson(self::BASE.'/documents/'.$scan['document'].'/reviewers', [
            'phone' => '09445556677',
            'role' => 'comment',
        ])->assertCreated();

        // The owner holds no invitation, so the door answers their question with nothing.
        $this->getJson(self::BASE.'/reviews/mine')->assertOk()->assertJsonCount(0, 'data');

        Sanctum::actingAs($colleague);

        $mine = $this->getJson(self::BASE.'/reviews/mine')->assertOk();
        $this->assertSame('invited', $mine->json('data.0.review.state'));
        $this->assertSame($scan['document'], (int) $mine->json('data.0.document.id'));
        $this->assertSame($owner->name, $mine->json('data.0.review.invited_by.name'));
        // The number is the invitee's own, so it travels to them and to nobody else.
        $this->assertSame((string) $colleague->fresh()->phone, $mine->json('data.0.review.reviewer.phone'));
        $this->assertSame('Warehouse lease', $mine->json('data.0.document.title'));

        $reviewId = (int) $mine->json('data.0.review.id');

        // A passcode stays the owner's secret, and a seat nobody has answered is not even a door:
        // the scan is invisible to the invitee until they say yes.
        config()->set('atutu.docscan.premium_rank', 0);
        $this->postJson(self::BASE.'/documents/'.$scan['document'].'/passcode', ['code' => '491729'])
            ->assertNotFound();

        Sanctum::actingAs($owner);
        $this->postJson(self::BASE.'/documents/'.$scan['document'].'/passcode', ['code' => '491729'])->assertOk();

        Sanctum::actingAs($colleague);
        $locked = $this->getJson(self::BASE.'/reviews/mine')->assertOk();
        $this->assertTrue((bool) $locked->json('data.0.document.locked'));
        $this->assertNull($locked->json('data.0.document.cover_path'));
        $this->assertNull($locked->json('data.0.document.pages'));

        $this->patchJson(self::BASE.'/reviews/'.$reviewId, ['accept' => true])
            ->assertOk()
            ->assertJsonPath('data.accepted', true);

        $answered = $this->getJson(self::BASE.'/reviews/mine')->assertOk();
        $this->assertTrue((bool) $answered->json('data.0.review.accepted'));
        $this->assertSame('accepted', $answered->json('data.0.review.state'));

        // Withdrawing the seat empties the door rather than leaving a dead row.
        Sanctum::actingAs($owner);
        $this->deleteJson(self::BASE.'/reviews/'.$reviewId)->assertOk();

        Sanctum::actingAs($colleague);
        $this->getJson(self::BASE.'/reviews/mine')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_folders_and_signatures_round_trip(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $folder = (int) $this->postJson(self::BASE.'/folders', ['name' => 'Contracts', 'color' => '#0EA5E9'])
            ->assertCreated()
            ->assertJsonPath('data.name', 'Contracts')
            ->json('data.id');

        $scan = $this->scan('Supply agreement');
        $this->patchJson(self::BASE.'/documents/'.$scan['document'], ['folder_id' => $folder])
            ->assertOk()
            ->assertJsonPath('data.folder_name', 'Contracts');

        $this->getJson(self::BASE.'/folders')->assertOk()->assertJsonPath('data.0.document_count', 1);
        $this->getJson(self::BASE.'/documents?folder='.$folder)->assertOk()->assertJsonPath('meta.total', 1);
        $this->getJson(self::BASE.'/documents?folder=none')->assertOk()->assertJsonPath('meta.total', 0);

        // Somebody else's shelf is not a shelf to grow a branch inside.
        $stranger = User::factory()->create();
        Sanctum::actingAs($stranger);
        $theirs = (int) $this->postJson(self::BASE.'/folders', ['name' => 'Their contracts'])
            ->assertCreated()->json('data.id');
        $this->patchJson(self::BASE.'/folders/'.$folder, ['name' => 'Theirs'])->assertNotFound();
        $this->getJson(self::BASE.'/folders')->assertOk()->assertJsonCount(1, 'data');

        Sanctum::actingAs($user);
        $this->postJson(self::BASE.'/folders', ['name' => 'Nested', 'parent_id' => $theirs])->assertNotFound();
        $names = array_column((array) $this->getJson(self::BASE.'/folders')->assertOk()->json('data'), 'name');
        $this->assertNotContains('Their contracts', $names, 'a folder list is only ever the caller\'s own');

        $this->deleteJson(self::BASE.'/folders/'.$folder)
            ->assertOk()
            ->assertJsonPath('data.deleted', true)
            ->assertJsonPath('data.documents_unfiled', 1);
        $this->getJson(self::BASE.'/documents/'.$scan['document'])->assertOk()->assertJsonPath('data.folder_id', null);

        // The signature pad.
        $png = $this->pngBytes(360, 140);
        $signature = $this->post(self::BASE.'/signatures', [
            'image' => UploadedFile::fake()->createWithContent('sign.png', $png),
            'name' => 'Daily use',
            'created_from' => 'pad',
        ])->assertCreated();

        $sid = (int) $signature->json('data.id');
        // A stored path would be a link around the ownership check, so the client only ever
        // receives the API door and the mime arrives in the response headers.
        $this->assertSame('docscan/signatures/'.$sid.'/image', (string) $signature->json('data.image_path'));
        $this->assertGreaterThan(0, (int) $signature->json('data.width'));
        $this->assertSame(true, (bool) $signature->json('data.is_default'));

        $served = $this->get(self::BASE.'/signatures/'.$sid.'/image')->assertOk();
        $this->assertSame('image/png', $served->headers->get('Content-Type'));
        $this->assertSame("\x89PNG", substr((string) $served->getContent(), 0, 4));

        // A plate photographed off paper keeps its own type. Naming a JPEG
        // `signature.png` survives this server's render door — which reads the row, not
        // the extension — and then lies to every app the member saves the file into.
        $photo = (int) $this->post(self::BASE.'/signatures', [
            'image' => UploadedFile::fake()->createWithContent('plate.jpg', $this->photoBytes(900, 320)),
            'name' => 'Off paper',
            'created_from' => 'image',
        ])->assertCreated()->json('data.id');

        $plates = Storage::disk('local')->files('docscan/'.$user->id.'/0');
        $this->assertNotEmpty(
            array_filter($plates, fn (string $p): bool => str_ends_with($p, '.jpg')),
            'a photographed plate is stored as the JPEG it is',
        );
        $this->assertStringEndsWith('.jpg"', (string) $this->get(self::BASE.'/signatures/'.$photo.'/image')
            ->assertOk()->headers->get('Content-Disposition'));
        $this->assertStringEndsWith('.png"', (string) $this->get(self::BASE.'/signatures/'.$sid.'/image')
            ->assertOk()->headers->get('Content-Disposition'));
        $this->deleteJson(self::BASE.'/signatures/'.$photo)->assertOk();

        // Stamping it on a page is a geometry write plus the handset's own pixels.
        $this->patch(self::BASE.'/documents/'.$scan['document'].'/pages/'.$scan['page'], [
            'signature_id' => $sid,
            'annotations' => [['kind' => 'signature', 'at' => ['x' => 0.6, 'y' => 0.8], 'signature_id' => $sid]],
            'render' => UploadedFile::fake()->createWithContent('signed.jpg', $this->photoBytes(900, 1200)),
        ])->assertOk()->assertJsonPath('data.signature_id', $sid);

        $this->deleteJson(self::BASE.'/signatures/'.$sid)->assertOk();
        $this->get(self::BASE.'/signatures/'.$sid.'/image')->assertNotFound();
    }

    public function test_the_switch_turns_the_whole_vertical_off(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $token = 'ABCDEF0123456789ABCDEF0123456789AB';

        config()->set('atutu.docscan.enabled', false);

        $this->getJson(self::BASE.'/documents')->assertServiceUnavailable();
        $this->postJson(self::BASE.'/documents', ['title' => 'Nope'])->assertServiceUnavailable();
        $this->getJson(self::BASE.'/links/'.$token)->assertServiceUnavailable();
    }

    public function test_a_watermark_carries_the_words_the_phone_drew(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        // The member's own tile only counts where the plan says the mark is theirs; a free
        // member's page always carries the deterrent instead, which is the next test.
        config()->set('atutu.docscan.premium_rank', 0);

        $document = (int) $this->postJson(self::BASE.'/documents', ['title' => 'Land deed'])->json('data.id');
        $page = (int) $this->post(self::BASE.'/documents/'.$document.'/pages', ['photo' => $this->photo()])
            ->assertCreated()->json('data.id');
        $uri = self::BASE.'/documents/'.$document.'/pages/'.$page;

        $before = (string) $this->get($uri.'/image')->getContent();

        $saved = $this->patch($uri, [
            'watermark' => json_encode([
                'text' => '  ကျွန်တော် မူပိုင်  ',
                'opacity' => 0.9,
                'spacing' => 40,
                'angle' => -200,
                // A path the member already has on disk must not be reachable through the
                // map: only an uploaded tile is believed.
                'tile' => 'docscan/1/1/watermark-1.png',
            ]),
            'watermark_tile' => UploadedFile::fake()->createWithContent('watermark.png', $this->pngBytes()),
        ])->assertOk();

        $this->assertSame('ကျွန်တော် မူပိုင်', $saved->json('data.watermark.text'));
        $this->assertSame(0.9, (float) $saved->json('data.watermark.opacity'));
        $this->assertSame(120, (int) $saved->json('data.watermark.spacing'), 'the lattice step has a floor');
        $this->assertSame(-90, (int) $saved->json('data.watermark.angle'), 'the tilt is clamped');
        $this->assertMatchesRegularExpression(
            '#^docscan/'.$user->id.'/'.$document.'/watermark-1\.png$#',
            (string) $saved->json('data.watermark.tile'),
            'the tile must be the stored upload, never the path the request named',
        );

        $after = (string) $this->get($uri.'/image')->getContent();
        $this->assertNotSame($before, $after, 'a watermark must change the pixels');
        $this->assertGreaterThan($this->inkPixels($before), $this->inkPixels($after), 'the tile must be repeated across the page');

        // Fading the same words is a different picture, not a cosmetic field on the row.
        $faint = $this->patchJson($uri, [
            'watermark' => ['text' => 'ကျွန်တော် မူပိုင်', 'opacity' => 0.05, 'spacing' => 120, 'angle' => 0],
        ])->assertOk();
        $this->assertNull($faint->json('data.watermark.tile'), 'a map on its own retires the stale tile');
        Storage::disk('local')->assertMissing((string) $saved->json('data.watermark.tile'));

        $faintPixels = (string) $this->get($uri.'/image')->getContent();
        $this->assertNotSame($after, $faintPixels);
        $this->assertLessThan($this->inkPixels($after), $this->inkPixels($faintPixels), 'a fainter opacity marks less ink');

        // And clearing the words clears the mark.
        $cleared = $this->patchJson($uri, ['watermark' => ['text' => '']])->assertOk();
        $this->assertSame([], $cleared->json('data.watermark'));

        // Deleting the page takes its tile with it.
        $again = $this->patch($uri, [
            'watermark' => json_encode(['text' => 'Copy']),
            'watermark_tile' => UploadedFile::fake()->createWithContent('watermark.png', $this->pngBytes(200, 60)),
        ])->assertOk();
        $tile = (string) $again->json('data.watermark.tile');
        $this->assertNotEmpty($tile);

        $this->deleteJson($uri)->assertOk();
        Storage::disk('local')->assertMissing($tile);
    }

    public function test_a_tile_has_to_stay_the_size_of_a_mark(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        config()->set('atutu.docscan.premium_rank', 0);

        $document = (int) $this->postJson(self::BASE.'/documents', ['title' => 'Deed'])->json('data.id');
        $page = (int) $this->post(self::BASE.'/documents/'.$document.'/pages', [
            'photo' => UploadedFile::fake()->createWithContent('page.jpg', $this->whiteBytes()),
            'auto_crop' => false,
        ])->assertCreated()->json('data.id');
        $uri = self::BASE.'/documents/'.$document.'/pages/'.$page;

        $first = $this->patch($uri, [
            'watermark' => json_encode(['text' => 'Owned']),
            'watermark_tile' => UploadedFile::fake()->createWithContent('watermark.png', $this->pngBytes()),
        ])->assertOk();
        $kept = (string) $first->json('data.watermark.tile');
        $this->assertNotEmpty($kept);

        // A wall of pixels wearing a watermark's clothes is refused, and the tile it replaces
        // is retired too — the words stay, drawn by GD, so the mark is weaker but never absent.
        $wall = $this->pngBytes(2400, 2400);
        $this->assertLessThan(2 * 1024 * 1024, strlen($wall), 'the size ceiling is what refuses this, not the byte ceiling');

        $huge = $this->patch($uri, [
            'watermark' => json_encode(['text' => 'Owned']),
            'watermark_tile' => UploadedFile::fake()->createWithContent('watermark.png', $wall),
        ])->assertOk();
        $this->assertNull($huge->json('data.watermark.tile'), 'a tile bigger than a page is not a tile');
        $this->assertSame('Owned', $huge->json('data.watermark.text'));
        Storage::disk('local')->assertMissing($kept);
        $this->assertGreaterThan(20, $this->inkPixels((string) $this->get($uri.'/image')->getContent()));

        // And a speck is refused the same way, leaving the row's words standing alone.
        $speck = $this->patch($uri, [
            'watermark' => json_encode(['text' => 'Owned']),
            'watermark_tile' => UploadedFile::fake()->createWithContent('watermark.png', $this->pngBytes(4, 4)),
        ])->assertOk();
        $this->assertNull($speck->json('data.watermark.tile'));
    }

    public function test_a_free_member_always_carries_the_atutu_mark(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        config()->set('atutu.docscan.premium_rank', 1);

        $document = (int) $this->postJson(self::BASE.'/documents', ['title' => 'Invoice'])->json('data.id');
        // Blank paper with no edge to find, so every dark pixel on the render can only be a
        // watermark the server put there.
        $page = (int) $this->post(self::BASE.'/documents/'.$document.'/pages', [
            'photo' => UploadedFile::fake()->createWithContent('page.jpg', $this->whiteBytes()),
            'auto_crop' => false,
        ])->assertCreated()->json('data.id');
        $uri = self::BASE.'/documents/'.$document.'/pages/'.$page;

        $deterrent = (string) $this->get($uri.'/image')->getContent();
        $this->assertStringStartsWith("\xFF\xD8", $deterrent);
        $this->assertGreaterThan(20, $this->inkPixels($deterrent), 'a free page leaves the server marked');
        $this->assertGreaterThan(4, $this->inkRows($deterrent), 'the deterrent is tiled, not stamped once');

        // The member may draw their own tile all day; on the free tier it is stored and not used.
        $saved = $this->patch($uri, [
            'watermark' => json_encode(['text' => 'MY OWN', 'opacity' => 1.0, 'spacing' => 160, 'angle' => 0]),
            'watermark_tile' => UploadedFile::fake()->createWithContent('watermark.png', $this->pngBytes()),
        ])->assertOk();
        $this->assertNotNull($saved->json('data.watermark.tile'));

        $stillFree = (string) $this->get($uri.'/image')->getContent();

        // Pay for the same member and the very same row now paints their own words. The
        // deterrent is mid-grey, the member plate is near-black, so the ink itself tells
        // the two renders apart.
        config()->set('atutu.docscan.premium_rank', 0);
        $this->patchJson($uri, ['filter' => 'magic'])->assertOk();
        $paid = (string) $this->get($uri.'/image')->getContent();

        $this->assertNotSame($stillFree, $paid, 'the member tile must be used once the tier allows it');
        $this->assertGreaterThan($this->hardInk($stillFree), $this->hardInk($paid), 'the ink on a paid page is the member plate');
    }

    /**
     * How many sampled pixels the page carries ink on — the honest way to ask whether a
     * watermark was drawn rather than merely whether the bytes changed.
     */
    private function inkPixels(string $jpeg): int
    {
        $image = imagecreatefromstring($jpeg);

        if ($image === false) {
            return 0;
        }

        $dark = 0;

        for ($y = 0; $y < imagesy($image); $y += 4) {
            for ($x = 0; $x < imagesx($image); $x += 4) {
                $colour = imagecolorat($image, $x, $y);

                if (((($colour >> 16) & 255) + (($colour >> 8) & 255) + ($colour & 255)) / 3 < 235) {
                    $dark++;
                }
            }
        }

        imagedestroy($image);

        return $dark;
    }

    /**
     * Rows of the page that carry any ink, which separates a tiled field from one stray mark.
     */
    private function inkRows(string $jpeg): int
    {
        $image = imagecreatefromstring($jpeg);

        if ($image === false) {
            return 0;
        }

        $rows = 0;

        for ($y = 0; $y < imagesy($image); $y += 8) {
            for ($x = 0; $x < imagesx($image); $x += 4) {
                $colour = imagecolorat($image, $x, $y);

                if (((($colour >> 16) & 255) + (($colour >> 8) & 255) + ($colour & 255)) / 3 < 235) {
                    $rows++;
                    break;
                }
            }
        }

        imagedestroy($image);

        return $rows;
    }

    /**
     * Ink dark enough to be a drawn plate rather than the grey ATUTU deterrent, which sits
     * around luma 123 and survives the fade.
     */
    private function hardInk(string $jpeg): int
    {
        $image = imagecreatefromstring($jpeg);

        if ($image === false) {
            return 0;
        }

        $dark = 0;

        for ($y = 0; $y < imagesy($image); $y += 3) {
            for ($x = 0; $x < imagesx($image); $x += 3) {
                $colour = imagecolorat($image, $x, $y);

                if (((($colour >> 16) & 255) + (($colour >> 8) & 255) + ($colour & 255)) / 3 < 100) {
                    $dark++;
                }
            }
        }

        imagedestroy($image);

        return $dark;
    }

    /* ------------------------------------------------------------------ fixtures */

    /**
     * @return array{document: int, page: int}
     */
    private function scan(string $title, int $width = 1200, int $height = 1600): array
    {
        $document = (int) $this->postJson(self::BASE.'/documents', ['title' => $title])->json('data.id');
        $page = (int) $this->post(self::BASE.'/documents/'.$document.'/pages', ['photo' => $this->photo($width, $height)])
            ->assertCreated()->json('data.id');

        return ['document' => $document, 'page' => $page];
    }

    private function photo(int $width = 1200, int $height = 1600): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('page.jpg', $this->photoBytes($width, $height));
    }

    /**
     * A grey desk with a tilted bright sheet, which is what the cropper is being asked to find.
     */
    private function photoBytes(int $width = 1200, int $height = 1600): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, imagecolorallocate($image, 122, 118, 112));

        $margin = (int) min($width, $height) * 0.12;
        imagefilledrectangle($image, $margin, $margin * 2, $width - $margin, $height - $margin * 2, imagecolorallocate($image, 246, 245, 241));

        $ink = imagecolorallocate($image, 40, 40, 44);
        for ($line = 0; $line < 14; $line++) {
            $y = $margin * 2 + 40 + $line * (int) (($height - $margin * 4 - 80) / 14);
            imageline($image, $margin + 30, $y, $width - $margin - 40, $y, $ink);
        }

        ob_start();
        imagejpeg($image, null, 88);
        $bytes = (string) ob_get_clean();
        imagedestroy($image);

        return $bytes;
    }

    /**
     * Blank paper: a white frame with nothing on it.
     */
    private function whiteBytes(int $width = 900, int $height = 1200): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, imagecolorallocate($image, 255, 255, 255));

        ob_start();
        imagejpeg($image, null, 90);
        $bytes = (string) ob_get_clean();
        imagedestroy($image);

        return $bytes;
    }

    private function pngBytes(int $width = 360, int $height = 140): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, imagecolorallocatealpha($image, 0, 0, 0, 127));
        imagearc($image, $width / 2, $height, $width * 0.8, $height * 1.6, 200, 340, imagecolorallocate($image, 16, 22, 31));
        imagearc($image, $width / 2, (int) ($height * 0.9), $width * 0.5, $height, 200, 340, imagecolorallocate($image, 16, 22, 31));

        ob_start();
        imagepng($image, null, 6);
        $bytes = (string) ob_get_clean();
        imagedestroy($image);

        return $bytes;
    }
}
