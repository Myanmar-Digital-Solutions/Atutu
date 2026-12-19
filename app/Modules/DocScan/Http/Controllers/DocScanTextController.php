<?php

namespace App\Modules\DocScan\Http\Controllers;

use App\Modules\DocScan\Http\Resources\DocScanDocumentResource;
use App\Modules\DocScan\Http\Resources\DocScanPageResource;
use App\Modules\DocScan\Models\DocScanDocument;
use App\Modules\DocScan\Models\DocScanPage;
use App\Modules\DocScan\Support\DocScanTextService;
use App\Modules\DocScan\Support\OcrService;
use App\Modules\Users\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Text extraction: the difference between a photo of a bill and a searchable bill.
 *
 * Nothing here invents a reading. When no AI gateway is configured, or the member is out of
 * daily extractions, the endpoint says so in `reason` and leaves the stored text alone — a
 * blank transcription passed off as success is worse than no transcription, because the member
 * then trusts a search that will never find the paper.
 */
class DocScanTextController extends DocScanBaseController
{
    public function __construct(
        private readonly DocScanTextService $text,
        private readonly OcrService $ocr,
    ) {}

    /**
     * POST /docscan/documents/{document}/pages/{page}/ocr
     *
     * Named `runPage` rather than `page` because the base class already owns `page()` as the
     * route's ownership check, and an action method with that name would replace it.
     */
    public function runPage(Request $request): JsonResponse
    {
        $viewer = $this->viewer($request);
        $document = $this->document($request, $viewer);
        $page = $this->page($request, $viewer);
        $this->guardWrite($document, $viewer);
        $this->guardReadable($document, $viewer);

        $data = $request->validate([
            'lang' => ['nullable', 'string'],
            'force' => ['nullable', 'boolean'],
        ]);

        $result = $this->text->run($page->fresh(), $data['lang'] ?? null, $request->boolean('force'));

        return response()->json([
            'data' => [
                'page_id' => (int) $page->id,
                'position' => (int) $page->position,
                'status' => $result['status'],
                'text' => $result['text'],
                'chars' => strlen(trim($result['text'])),
                'confidence' => $result['confidence'],
                'reason' => $result['reason'],
                'charged' => $result['charged'],
                'pages_left_today' => $result['remaining'],
                'blocks' => $result['blocks'],
            ],
            'page' => (new DocScanPageResource($page->fresh()))->toArray($request),
            'ocr' => $this->ocr->availability(),
        ], $result['status'] === OcrService::OK || $result['status'] === OcrService::EMPTY ? 200 : 202);
    }

    /**
     * POST /docscan/documents/{document}/ocr
     *
     * Whole-document extraction, which is what "scan the contract and let me search it" means.
     * Pages that already have text are skipped unless `force` is sent, so re-running after
     * adding page five does not bill the member for pages one to four again.
     */
    public function runAll(Request $request): JsonResponse
    {
        $viewer = $this->viewer($request);
        $document = $this->document($request, $viewer);
        $this->guardWrite($document, $viewer);
        $this->guardReadable($document, $viewer);

        $data = $request->validate([
            'lang' => ['nullable', 'string'],
            'force' => ['nullable', 'boolean'],
        ]);

        $summary = $this->text->runDocument($document, $data['lang'] ?? null, $request->boolean('force'));

        // Inside `data`, because the envelope moves a sibling of `data` into `meta` and a
        // map-shaped response reaches the handset as the map alone. The words panel reads this
        // to explain a failed sweep as "no text model here" rather than as bad scanning.
        return response()->json([
            'data' => $summary + [
                'ocr_status' => (string) $document->fresh()->ocr_status,
                'ocr' => $this->ocr->availability(),
            ],
        ], $summary['failed'] > 0 && $summary['read'] + $summary['empty'] === 0 ? 202 : 200);
    }

    /**
     * GET /docscan/documents/{document}/text
     *
     * The reading room's text pane and the `.txt` export use the same shape, so a client never
     * has to re-join pages itself to show what was extracted.
     */
    public function show(Request $request): JsonResponse
    {
        $viewer = $this->viewer($request);
        $document = $this->document($request, $viewer);
        $this->guardReadable($document, $viewer);

        $pages = $document->pages->sortBy('position');

        return response()->json([
            'data' => [
                'document_id' => (int) $document->id,
                'title' => (string) $document->title,
                'number' => (string) $document->number,
                'ocr_status' => (string) $document->ocr_status,
                'ocr_lang' => $document->ocr_lang,
                'chars' => $pages->sum(fn (DocScanPage $page): int => strlen(trim((string) $page->ocr_text))),
                'body' => $this->body($document, $pages),
                'pages' => $pages->map(fn (DocScanPage $page): array => [
                    'id' => (int) $page->id,
                    'position' => (int) $page->position,
                    'chars' => strlen(trim((string) $page->ocr_text)),
                    'extracted_at' => $page->ocr_at?->toIso8601String(),
                    'confidence' => $page->ocr_confidence === null ? null : round(((int) $page->ocr_confidence) / 100, 2),
                    'text' => (string) $page->ocr_text,
                ])->values()->all(),
            ],
            'ocr' => $this->ocr->availability(),
        ]);
    }

    /**
     * PATCH /docscan/documents/{document}/pages/{page}/text
     *
     * The member correcting a misread number. Hand-editing is kept separate from extraction on
     * purpose: `ocr_at` stays where it was so the daily allowance still counts what was billed,
     * and a corrected page is never re-read over the member's own typing without `force`.
     */
    public function update(Request $request): JsonResponse
    {
        $viewer = $this->viewer($request);
        $document = $this->document($request, $viewer);
        $page = $this->page($request, $viewer);
        $this->guardWrite($document, $viewer);
        $this->guardReadable($document, $viewer);

        $data = $request->validate([
            'text' => ['present', 'string', 'max:20000'],
            'lang' => ['nullable', 'string'],
        ]);

        $text = Str::limit((string) $data['text'], 20000, '');

        $page->forceFill([
            'ocr_text' => $text,
            'ocr_blocks' => null,
            'ocr_confidence' => null,
        ])->save();

        if (! empty($data['lang'])) {
            $document->forceFill(['ocr_lang' => strtolower((string) $data['lang'])])->save();
        }

        // Typing the words is a reading as far as the library is concerned: the document is
        // searchable now, whether the model produced the text or the member did.
        $this->text->rollUp($document->fresh(), $text !== '');

        return response()->json([
            'data' => (new DocScanPageResource($page->fresh()))->toArray($request),
            'document' => (new DocScanDocumentResource($document->fresh()->load('pages'), ! $this->maySeePages($document, $viewer), false))->toArray($request),
        ]);
    }

    /**
     * Pages are content, and a passcode exists to keep content off a screen.
     */
    private function guardReadable(DocScanDocument $document, User $viewer): void
    {
        abort_if(! $this->maySeePages($document, $viewer), 403, 'Enter the passcode to read this scan.');
    }

    /**
     * @param  \Illuminate\Support\Collection<int, DocScanPage>  $pages
     */
    private function body(DocScanDocument $document, $pages): string
    {
        $parts = [];

        foreach ($pages as $page) {
            $text = trim((string) $page->ocr_text);

            if ($text !== '') {
                $parts[] = '—— page '.$page->position.' ——'."\n".$text;
            }
        }

        return $parts === [] ? '' : $document->title.' ('.$document->number.")\n\n".implode("\n\n", $parts);
    }
}
