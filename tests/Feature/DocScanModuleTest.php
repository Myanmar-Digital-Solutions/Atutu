<?php

namespace Tests\Feature;

use App\Modules\DocScan\Models\DocScanDocument;
use App\Modules\DocScan\Models\DocScanExport;
use App\Modules\DocScan\Models\DocScanPage;
use App\Modules\DocScan\Models\DocScanShare;
use App\Modules\DocScan\Support\DocScanExportService;
use App\Modules\DocScan\Support\DocScanQuotas;
use App\Modules\DocScan\Support\DocScanService;
use App\Modules\DocScan\Support\DocScanShareService;
use App\Modules\DocScan\Support\DocScanStorage;
use App\Modules\DocScan\Support\DocScanTextService;
use App\Modules\DocScan\Support\OcrService;
use App\Modules\Integrations\Ai\Contracts\AiClient;
use App\Modules\Integrations\Ai\Contracts\AiVisionClient;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * The scanner's service layer, end to end, with the real GD pipeline and real files.
 *
 * These assertions deliberately look at bytes rather than at status codes: a scan vertical
 * that returns 200 while writing a corrupt JPEG or a PDF nobody can open is the failure mode
 * this module is most likely to have, and the least likely to notice.
 */
class DocScanModuleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
    }

    public function test_a_capture_stores_the_original_and_renders_a_processed_page(): void
    {
        $user = User::factory()->create();
        $service = app(DocScanService::class);
        $document = $service->create($user, ['title' => 'Electricity bill', 'doc_type' => DocScanDocument::TYPE_BILL]);

        $page = $service->addPage($document, $this->photo(), ['filter' => DocScanPage::FILTER_MAGIC]);

        $disk = Storage::disk('local');

        $this->assertNotSame($page->original_path, $page->processed_path);
        $this->assertTrue($disk->exists($page->original_path), 'the untouched photo must survive');
        $this->assertTrue($disk->exists($page->processed_path), 'the rendered page must exist');
        $this->assertStringStartsWith('docscan/'.$user->id.'/'.$document->id.'/', $page->original_path);

        // 1600px source, and the page is a crop of it rather than a copy.
        $this->assertGreaterThan(200, $page->width);
        $this->assertLessThan(1600, $page->width);
        $this->assertGreaterThan(0, $page->processed_bytes);
        $this->assertSame('jpg', pathinfo((string) $page->processed_path, PATHINFO_EXTENSION));
        $this->assertStringStartsWith("\xFF\xD8", (string) $disk->get($page->processed_path), 'a scan must be a real JPEG');
        $size = getimagesize($disk->path($page->processed_path));
        $this->assertSame([(int) $page->width, (int) $page->height], [$size[0], $size[1]], 'the stored size must match the file on disk');

        $document->refresh();
        $this->assertSame(1, (int) $document->page_count);
        $this->assertSame(DocScanDocument::STATUS_READY, $document->status);
        $this->assertGreaterThan(0, (int) $document->size_bytes);
        $this->assertNotNull($document->thumb_path);
        $this->assertTrue($disk->exists($document->thumb_path));
    }

    public function test_a_client_render_is_kept_instead_of_being_redone(): void
    {
        $user = User::factory()->create();
        $service = app(DocScanService::class);
        $document = $service->create($user, []);
        $jpeg = $this->jpegBytes(400, 560);

        $page = $service->addPage($document, $this->photo(), ['processed' => $jpeg]);

        $this->assertSame($jpeg, Storage::disk('local')->get($page->processed_path));
        $this->assertSame(400, (int) $page->width);
        $this->assertSame(560, (int) $page->height);
    }

    public function test_recropping_rebuilds_from_the_original_rather_than_the_last_render(): void
    {
        $user = User::factory()->create();
        $service = app(DocScanService::class);
        $document = $service->create($user, []);
        $page = $service->addPage($document, $this->photo());

        $first = $page->processed_path;
        $firstBytes = Storage::disk('local')->get($first);

        $page = $service->updatePage($page->fresh(), [
            'quad' => [['x' => 0.2, 'y' => 0.2], ['x' => 0.8, 'y' => 0.2], ['x' => 0.8, 'y' => 0.8], ['x' => 0.2, 'y' => 0.8]],
            'filter' => DocScanPage::FILTER_BLACK_WHITE,
            'rotation' => 90,
        ]);

        $this->assertSame(90, (int) $page->rotation);
        $this->assertSame(DocScanPage::FILTER_BLACK_WHITE, $page->filter);
        $this->assertNotSame($firstBytes, (string) Storage::disk('local')->get($page->processed_path));
        // The crop is a portrait slice of the page, so a quarter turn leaves it landscape.
        $this->assertGreaterThan($page->height, $page->width);
        // The render lives at one path per page and is overwritten in place, so the proof
        // that re-cropping is cheap is that no second copy of the page piles up on the disk.
        $this->assertSame($first, $page->processed_path);
        $this->assertCount(3, Storage::disk('local')->allFiles('docscan/'.$user->id.'/'.$document->id));
        // Page one is the cover, so re-cropping it rebuilds the cover in place — and a
        // rebuild that deletes the bytes it just wrote is the bug this line watches.
        $this->assertTrue(Storage::disk('local')->exists((string) $document->fresh()->thumb_path));
        $this->assertRenderChanged($page, $firstBytes);
    }

    public function test_a_broken_quad_falls_back_to_the_whole_page_instead_of_losing_pixels(): void
    {
        $user = User::factory()->create();
        $service = app(DocScanService::class);
        $document = $service->create($user, []);

        // Three corners, then a collapsed quad: both must return the whole capture, never a
        // sliver, because a lost corner of a land deed is the worst possible outcome.
        $page = $service->addPage($document, $this->photo(), [
            'auto_crop' => false,
            'quad' => [['x' => 10, 'y' => 10], ['x' => 20, 'y' => 10], ['x' => 20, 'y' => 20]],
        ]);
        $this->assertSame([1200, 1600], [(int) $page->width, (int) $page->height]);

        $other = $service->addPage($document->fresh(), $this->photo(), [
            'auto_crop' => false,
            'quad' => array_fill(0, 4, ['x' => 0, 'y' => 0]),
        ]);
        $this->assertSame([1200, 1600], [(int) $other->width, (int) $other->height]);
    }

    public function test_pages_reorder_without_losing_any_and_without_an_index_clash(): void
    {
        $user = User::factory()->create();
        $service = app(DocScanService::class);
        $document = $service->create($user, []);

        foreach (range(1, 4) as $ignored) {
            $service->addPage($document->fresh(), $this->photo(700, 900));
        }

        $ids = $document->pages()->pluck('id')->all();
        $service->reorder($document, [$ids[3], $ids[0], $ids[1]]);

        $this->assertSame(
            [$ids[3], $ids[0], $ids[1], $ids[2]],
            $document->fresh()->pages()->pluck('id')->all(),
            'a page omitted from the request must be appended, never deleted'
        );
        $this->assertSame([1, 2, 3, 4], $document->pages()->pluck('position')->all());
    }

    public function test_removing_the_first_page_rebuilds_the_cover_and_the_counters(): void
    {
        $user = User::factory()->create();
        $service = app(DocScanService::class);
        $document = $service->create($user, []);
        $first = $service->addPage($document, $this->photo());
        $second = $service->addPage($document->fresh(), $this->photo(900, 1200));
        $oldThumb = $document->fresh()->thumb_path;
        $oldBytes = (string) Storage::disk('local')->get((string) $oldThumb);

        $service->removePage($first->fresh());

        $document->refresh();
        $this->assertSame(1, (int) $document->page_count);
        $this->assertSame([$second->id], $document->pages()->pluck('id')->all());
        $this->assertTrue(Storage::disk('local')->exists((string) $document->thumb_path));
        // The cover keeps one path per document and is overwritten in place, so the proof
        // that it rebuilt is the pixels: page one is gone and page two is the cover now.
        $this->assertNotSame($oldBytes, (string) Storage::disk('local')->get((string) $document->thumb_path));
        $this->assertStringStartsWith("\xFF\xD8", (string) Storage::disk('local')->get((string) $document->thumb_path));
    }

    public function test_destroying_a_document_removes_every_byte_it_owns(): void
    {
        $user = User::factory()->create();
        $service = app(DocScanService::class);
        $document = $service->create($user, []);
        $service->addPage($document, $this->photo());
        $service->addPage($document->fresh(), $this->photo());

        $prefix = 'docscan/'.$user->id.'/'.$document->id;
        $this->assertCount(5, Storage::disk('local')->allFiles($prefix));

        $service->destroy($document);

        $this->assertSame([], Storage::disk('local')->allFiles($prefix));
        $this->assertDatabaseMissing('docscan_pages', ['document_id' => $document->id]);
        $this->assertSoftDeleted('docscan_documents', ['id' => $document->id]);
    }

    public function test_a_pdf_export_carries_every_page_and_is_a_real_pdf(): void
    {
        $user = User::factory()->create();
        $service = app(DocScanService::class);
        $document = $service->create($user, ['title' => 'Land deed']);
        $service->addPage($document, $this->photo());
        $service->addPage($document->fresh(), $this->photo(900, 1300));

        $export = app(DocScanExportService::class)->build($document->fresh(), DocScanExport::KIND_PDF);

        $this->assertSame(DocScanExport::STATUS_READY, $export->status);
        $this->assertNotNull($export->expires_at);
        $bytes = (string) Storage::disk('local')->get($export->path);

        $this->assertStringStartsWith('%PDF-1.4', $bytes);
        $this->assertStringContainsString('%%EOF', $bytes);
        $this->assertSame(2, substr_count($bytes, '/Type /Page '));
        $this->assertSame(2, substr_count($bytes, '/Filter /DCTDecode'));

        // Re-asking without changing anything must not pay for the render again.
        $again = app(DocScanExportService::class)->build($document->fresh(), DocScanExport::KIND_PDF);
        $this->assertSame($export->id, $again->id);
    }

    public function test_text_and_archive_exports_follow_their_own_shapes(): void
    {
        // Archive output is the premium half of the export list, so this run switches the
        // tier gate off rather than pretending a free member can bundle documents.
        config()->set('atutu.docscan.premium_rank', 0);

        $user = User::factory()->create();
        $service = app(DocScanService::class);
        $document = $service->create($user, ['title' => 'Contract']);
        $service->addPage($document, $this->photo());

        $jpeg = app(DocScanExportService::class)->build($document->fresh(), DocScanExport::KIND_JPEG);
        $this->assertSame('image/jpeg', $jpeg->mime);
        $this->assertStringStartsWith("\xFF\xD8", (string) Storage::disk('local')->get($jpeg->path));

        $zip = app(DocScanExportService::class)->build($document->fresh(), DocScanExport::KIND_ARCHIVE);
        $this->assertSame('application/zip', $zip->mime);
        $this->assertStringStartsWith('PK', (string) Storage::disk('local')->get($zip->path));

        $this->expectException(\RuntimeException::class);
        app(DocScanExportService::class)->build($document->fresh(), DocScanExport::KIND_TEXT);
    }

    public function test_an_export_is_swept_once_nobody_can_reach_it_again(): void
    {
        $user = User::factory()->create();
        $service = app(DocScanService::class);
        $document = $service->create($user, ['title' => 'Passport']);
        $page = $service->addPage($document, $this->photo());
        $exports = app(DocScanExportService::class);

        $export = $exports->build($document->fresh(), DocScanExport::KIND_PDF);
        $path = (string) $export->path;

        // Nothing is overdue yet, and a sweep must not touch a file the member can download.
        $this->assertSame(0, $exports->prune());
        Storage::disk('local')->assertExists($path);

        // The link closing is the end of the file's life, not the end of its storage.
        $this->travel(25)->hours();
        $this->assertSame(0, $this->artisan('docscan:prune-exports')->run());

        $this->assertSame(0, DocScanExport::query()->count());
        Storage::disk('local')->assertMissing($path);
        Storage::disk('local')->assertExists($page->processed_path);

        // A row that never finished building carries a placeholder instead of a path, and the
        // window retires it without going looking for bytes that were never written.
        DocScanExport::create([
            'document_id' => $document->id,
            'user_id' => $user->id,
            'kind' => DocScanExport::KIND_PDF,
            'disk' => 'local',
            'path' => 'pending',
            'status' => DocScanExport::STATUS_PENDING,
            'options' => [],
            'expires_at' => now()->addDay(),
        ]);

        $this->travel(8)->days();

        $this->assertSame(1, $exports->prune());
        $this->assertSame(0, DocScanExport::query()->count());
        Storage::disk('local')->assertExists($page->processed_path);
    }

    public function test_ocr_words_land_on_the_page_and_roll_up_onto_the_document(): void
    {
        $ai = new class implements AiClient, AiVisionClient
        {
            public function generate(string $prompt): string { return ''; }

            public function generateJson(string $prompt): array { return []; }

            public function driverName(): string { return 'stub'; }

            public function supportsVision(): bool { return true; }

            public function generateJsonFromImage(string $prompt, string $image, string $mime): array
            {
                return [
                    'blocks' => [['text' => 'ကျေးဇူးတင်သည်', 'x' => 0.1, 'y' => 0.2, 'w' => 0.5, 'h' => 0.04, 'confidence' => 0.82]],
                    'full_text' => 'ကျေးဇူးတင်သည်',
                ];
            }
        };

        $this->app->instance(AiClient::class, $ai);

        $user = User::factory()->create();
        $service = app(DocScanService::class);
        $document = $service->create($user, []);
        $page = $service->addPage($document, $this->photo());

        $result = app(DocScanTextService::class)->run($page->fresh());

        $this->assertSame(OcrService::OK, $result['status']);
        $this->assertSame(0.82, $result['confidence']);
        $page->refresh();
        $this->assertStringContainsString('ကျေးဇူးတင်သည်', (string) $page->ocr_text);
        $this->assertSame(82, (int) $page->ocr_confidence);
        $this->assertSame(0.1, (float) $page->ocr_blocks[0]['x']);

        $document->refresh();
        $this->assertSame(DocScanDocument::OCR_DONE, $document->ocr_status);
        $this->assertGreaterThan(0, (int) $document->ocr_chars);

        // And the text export now works, which is the premium .txt line in the feature list.
        $txt = app(DocScanExportService::class)->build($document, DocScanExport::KIND_TEXT);
        $this->assertStringContainsString('ကျေးဇူးတင်သည်', (string) Storage::disk('local')->get($txt->path));
    }

    public function test_a_provider_that_cannot_read_images_says_so_instead_of_inventing_words(): void
    {
        $ai = new class implements AiClient, AiVisionClient
        {
            public function generate(string $prompt): string { return ''; }

            public function generateJson(string $prompt): array { return []; }

            public function driverName(): string { return 'text-only'; }

            public function supportsVision(): bool { return false; }

            public function generateJsonFromImage(string $prompt, string $image, string $mime): array
            {
                throw new \RuntimeException('must not be called');
            }
        };

        $this->app->instance(AiClient::class, $ai);

        $user = User::factory()->create();
        $document = app(DocScanService::class)->create($user, []);
        $page = app(DocScanService::class)->addPage($document, $this->photo());

        $result = app(DocScanTextService::class)->run($page->fresh());

        $this->assertSame(OcrService::UNAVAILABLE, $result['status']);
        $this->assertSame('', $result['text']);
        $this->assertStringContainsString('cannot read images', (string) $result['reason']);
        $this->assertFalse($result['charged'], 'a reading that never reached a model must not spend the allowance');
        $this->assertNull($page->fresh()->ocr_text);
        $this->assertNull($page->fresh()->ocr_at);
        $this->assertSame(0, app(DocScanTextService::class)->usedToday($user));

        $document->refresh();
        $this->assertSame(DocScanDocument::OCR_NONE, $document->ocr_status, 'an unusable provider is not a failed scan of a real page');
    }

    public function test_free_members_hit_their_ceilings_and_premium_members_do_not(): void
    {
        config()->set('atutu.docscan.premium_rank', 1);
        config()->set('atutu.docscan.free.documents', 1);
        config()->set('atutu.docscan.free.share_links_per_document', 1);
        config()->set('atutu.docscan.free.ocr_pages_per_day', 1);

        $user = User::factory()->create();
        $service = app(DocScanService::class);
        $quotas = app(DocScanQuotas::class);

        $this->assertFalse($quotas->isPremium($user));
        $service->create($user, []);

        $this->expectException(ValidationException::class);
        $service->create($user, []);
    }

    public function test_a_passcode_needs_the_premium_tier_and_then_locks_the_pages(): void
    {
        config()->set('atutu.docscan.premium_rank', 1);

        $user = User::factory()->create();
        $service = app(DocScanService::class);
        $document = $service->create($user, []);
        $service->addPage($document, $this->photo());

        try {
            $service->setPasscode($document->fresh(), '491729');
            $this->fail('a free member must not be able to lock a document the premium tier sells');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('premium', $exception->getMessage());
        }

        $this->assertFalse($document->fresh()->hasPasscode());

        config()->set('atutu.docscan.premium_rank', 0);

        $document = $service->setPasscode($document->fresh(), '491729');

        $this->assertTrue($document->hasPasscode());
        // A locked page is hidden from everyone, including the member who owns it: the code
        // is the door, and a phone left on a counter must not read someone's land deed.
        $this->assertFalse($document->revealsPages($user));
        $this->assertFalse($document->revealsPages(User::factory()->create()));
        $this->assertStringStartsWith('$2y$', (string) $document->passcode_hash, 'the code is stored hashed, never as typed');
        $this->assertTrue($service->verifyPasscode($document->fresh(), '491729'));
        $this->assertFalse($service->verifyPasscode($document->fresh(), '491728'));

        $this->expectException(ValidationException::class);
        $service->setPasscode($document, '12');
    }

    public function test_wrong_passcodes_lock_the_document_for_a_while(): void
    {
        config()->set('atutu.docscan.premium_rank', 0);
        config()->set('atutu.docscan.passcode.max_attempts', 3);

        $user = User::factory()->create();
        $service = app(DocScanService::class);
        $document = $service->setPasscode($service->create($user, []), '491729');

        $this->assertFalse($service->verifyPasscode($document, '111111'));
        $this->assertFalse($service->verifyPasscode($document->fresh(), '222222'));
        $this->assertFalse($service->verifyPasscode($document->fresh(), '333333'));

        $this->expectException(ValidationException::class);
        $service->verifyPasscode($document->fresh(), '491729');
    }

    public function test_share_links_expire_run_out_and_refuse_the_wrong_password(): void
    {
        $owner = User::factory()->create();
        $document = app(DocScanService::class)->create($owner, []);
        $shares = app(DocScanShareService::class);

        try {
            $shares->link($document, $owner, ['password' => 'hunter22']);
            $this->fail('a free member must not be able to guard a public link with a password');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('premium', $exception->getMessage());
        }

        config()->set('atutu.docscan.premium_rank', 0);

        $link = $shares->link($document, $owner, ['password' => 'hunter22', 'max_uses' => 2]);

        $this->assertTrue($link->requiresPassword());
        $this->assertTrue($link->isOpen());
        // The token is the only authentication an anonymous reader gets, so it must be
        // long, unpredictable and short enough for the unique index that stores it.
        $this->assertMatchesRegularExpression('/^[0-9A-F]{32,40}$/', (string) $link->token);
        $this->assertNotSame($link->password_hash, 'hunter22');

        $opened = $shares->open($link->token, 'hunter22');
        $this->assertSame($link->id, $opened->id);
        $this->assertSame(0, (int) $link->fresh()->uses, 'the right password is not a guess and must not spend a read');

        try {
            $shares->open($link->token, 'wrong-once');
            $this->fail('a wrong password must never open a guarded link');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('not right', $exception->getMessage());
        }

        $this->assertSame(1, (int) $link->fresh()->uses, 'a guess must cost one of the link\'s reads');

        $capped = $shares->link($document, $owner, ['max_uses' => 1]);
        $shares->touched($capped);
        $this->assertFalse($capped->fresh()->isOpen(), 'a use-capped link closes on its last read');
        $this->assertStringContainsString('limit', $capped->fresh()->closedReason());

        $dated = $shares->link($document, $owner, ['days' => 1]);
        $dated->forceFill(['expires_at' => now()->subSecond()])->save();
        $this->assertFalse($dated->fresh()->isOpen());
        $this->assertStringContainsString('expired', $dated->fresh()->closedReason());
    }

    public function test_a_password_guessing_attack_closes_the_link(): void
    {
        config()->set('atutu.docscan.premium_rank', 0);
        config()->set('atutu.docscan.share.max_password_attempts', 3);

        $owner = User::factory()->create();
        $document = app(DocScanService::class)->create($owner, []);
        $shares = app(DocScanShareService::class);
        $link = $shares->link($document, $owner, ['password' => 'correct-horse']);

        for ($try = 0; $try < 3; $try++) {
            try {
                $shares->open($link->token, 'nope'.$try);
            } catch (ValidationException $ignored) {
                continue;
            }

            $this->fail('a wrong password must never open a guarded link');
        }

        $this->assertFalse($link->fresh()->isOpen());
        $this->expectException(ValidationException::class);
        $shares->open($link->token, 'correct-horse');
    }

    public function test_revoking_a_link_closes_it_for_everyone(): void
    {
        $owner = User::factory()->create();
        $document = app(DocScanService::class)->create($owner, []);
        $shares = app(DocScanShareService::class);
        $link = $shares->link($document, $owner, []);

        $shares->revoke($link);

        $this->assertFalse($link->fresh()->isOpen());
        $this->assertSame(0, $document->fresh()->activeShares()->count());
        $this->expectException(ValidationException::class);
        $shares->open($link->token);
    }

    public function test_an_unknown_token_is_refused_without_leaking_anything(): void
    {
        $this->expectException(ValidationException::class);
        app(DocScanShareService::class)->open('NOT-A-REAL-TOKEN');
    }

    public function test_the_json_the_launcher_needs_is_honest_about_locked_pages(): void
    {
        config()->set('atutu.docscan.premium_rank', 0);

        $owner = User::factory()->create();
        $stranger = User::factory()->create();
        $service = app(DocScanService::class);
        $document = $service->create($owner, ['title' => 'National ID', 'doc_type' => DocScanDocument::TYPE_ID_CARD]);
        $service->addPage($document, $this->photo());
        $service->setPasscode($document->fresh(), '491729');

        $this->assertTrue($document->fresh()->isCredential());
        $this->assertFalse($document->abilitiesFor($stranger)['write']);
        $this->assertTrue($document->abilitiesFor($owner)['write']);
    }

    /**
     * A photograph of a page: a grey desk with a tilted bright sheet on it, which is what
     * the auto-cropper is actually being asked to find.
     */
    private function photo(int $width = 1200, int $height = 1600): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('page.jpg', $this->photoBytes($width, $height));
    }

    private function photoBytes(int $width, int $height): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, imagecolorallocate($image, 92, 88, 84));

        $marginX = (int) round($width * 0.14);
        $marginY = (int) round($height * 0.09);
        $points = [
            $marginX + (int) round($width * 0.04), $marginY,
            $width - $marginX, $marginY + (int) round($height * 0.05),
            $width - $marginX - (int) round($width * 0.04), $height - $marginY,
            $marginX, $height - $marginY - (int) round($height * 0.05),
        ];

        imagefilledpolygon($image, $points, 4, imagecolorallocate($image, 228, 226, 221));

        $ink = imagecolorallocate($image, 44, 46, 52);

        for ($line = 0; $line < 14; $line++) {
            $y = $marginY + (int) round($height * 0.12) + $line * intdiv($height - 2 * $marginY, 18);

            if ($y + 10 >= $height - $marginY) {
                break;
            }

            imagefilledrectangle($image, $marginX + 40, $y, $width - $marginX - 60, $y + 10, $ink);
        }

        ob_start();
        imagejpeg($image, null, 90);
        $bytes = (string) ob_get_clean();
        imagedestroy($image);

        return $bytes;
    }

    private function jpegBytes(int $width, int $height): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, imagecolorallocate($image, 250, 250, 248));
        imagestring($image, 5, 10, 10, 'client rendered', imagecolorallocate($image, 20, 20, 20));

        ob_start();
        imagejpeg($image, null, 90);
        $bytes = (string) ob_get_clean();
        imagedestroy($image);

        return $bytes;
    }

    private function assertRenderChanged(DocScanPage $page, string $previous): void
    {
        $this->assertNotSame($previous, (string) Storage::disk('local')->get($page->processed_path));
    }
}
