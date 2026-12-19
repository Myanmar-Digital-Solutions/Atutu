<?php

namespace App\Modules\DocScan\Support;

use App\Modules\DocScan\Models\DocScanDocument;
use App\Modules\DocScan\Models\DocScanPage;
use App\Modules\Users\Models\User;
use Illuminate\Support\Facades\Log;

/**
 * Turns a page's pixels into stored, searchable words.
 *
 * The reading itself is `OcrService`'s problem; this is where the consequences live: the
 * daily ceiling, what happens to a page that came back empty, and how a document decides it
 * is fully extracted. Split that way so the quota rules are in one file a reviewer can read
 * and the provider plumbing is in one file that knows nothing about members.
 *
 * Text is stored per page and mirrored into the search index by the module's search
 * provider, which is what makes "find the electricity bill from March" work — the member
 * never typed a title for it.
 */
class DocScanTextService
{
    public function __construct(
        private readonly OcrService $ocr,
        private readonly DocScanStorage $storage,
        private readonly ScanEnhancer $enhancer,
        private readonly DocScanQuotas $quotas,
    ) {}

    /**
     * Extract one page, charging the member a unit of their daily allowance.
     *
     * @return array{status: string, text: string, blocks: list<array<string, mixed>>, confidence: float|null, reason: string|null, charged: bool, remaining: int|null}
     */
    public function run(DocScanPage $page, ?string $lang = null, bool $force = false): array
    {
        $document = $page->document;
        $limits = $this->quotas->limits($document->owner);
        $ceiling = (int) ($limits['ocr_pages_per_day'] ?: 0);

        if (! $force && $ceiling > 0 && $this->usedToday($document->owner) >= $ceiling) {
            return [
                'status' => OcrService::UNAVAILABLE,
                'text' => (string) $page->ocr_text,
                'blocks' => (array) $page->ocr_blocks,
                'confidence' => $page->ocr_confidence === null ? null : round(((int) $page->ocr_confidence) / 100, 2),
                'reason' => 'You have used all '.$ceiling.' text extractions today. Come back tomorrow, or upgrade for more.',
                'charged' => false,
                'remaining' => 0,
            ];
        }

        [$bytes, $mime] = $this->subject($page);
        $width = (int) ($page->width ?: $page->original_width);
        $height = (int) ($page->height ?: $page->original_height);

        $result = $this->ocr->read($bytes, $mime, $lang ?: $document->ocr_lang, $width ?: null, $height ?: null);

        $this->store($page, $result);
        $this->rollUp($document, $this->counted($result['status']));

        $used = $this->usedToday($document->owner);

        return [
            'status' => $result['status'],
            'text' => $result['text'],
            'blocks' => $result['blocks'],
            'confidence' => $result['confidence'],
            'reason' => $result['reason'],
            'charged' => $this->counted($result['status']),
            'remaining' => $ceiling > 0 ? max(0, $ceiling - $used) : null,
        ];
    }

    /**
     * Extract every page that has no text yet.
     *
     * Stops at the ceiling rather than failing halfway, so a member who asked for twelve
     * pages and has three left gets three readings and an honest account of the rest.
     *
     * @return array{read: int, empty: int, failed: int, remaining: int|null, pages: list<array{position: int, status: string, chars: int}>}
     */
    public function runDocument(DocScanDocument $document, ?string $lang = null, bool $force = false): array
    {
        $limits = $this->quotas->limits($document->owner);
        $ceiling = (int) ($limits['ocr_pages_per_day'] ?: 0);
        $summary = ['read' => 0, 'empty' => 0, 'failed' => 0, 'remaining' => null, 'pages' => []];

        foreach ($document->pages()->orderBy('position')->get() as $page) {
            if (! $force && $page->isOcred()) {
                continue;
            }

            if (! $force && $ceiling > 0 && $this->usedToday($document->owner) >= $ceiling) {
                $summary['remaining'] = 0;

                break;
            }

            $one = $this->run($page, $lang, $force);

            $summary['pages'][] = [
                'position' => (int) $page->position,
                'status' => $one['status'],
                'chars' => strlen($one['text']),
            ];

            $summary['read'] += $one['status'] === OcrService::OK ? 1 : 0;
            $summary['empty'] += $one['status'] === OcrService::EMPTY ? 1 : 0;
            $summary['failed'] += in_array($one['status'], [OcrService::FAILED, OcrService::UNAVAILABLE], true) ? 1 : 0;
        }

        $this->rollUp($document, $summary['read'] + $summary['empty'] > 0);
        $summary['remaining'] = $ceiling > 0 ? max(0, $ceiling - $this->usedToday($document->owner)) : null;

        return $summary;
    }

    /**
     * Pages this member had extracted today, which is the unit the ceiling counts in.
     */
    public function usedToday(User $user): int
    {
        return DocScanPage::query()
            ->whereHas('document', fn ($q) => $q->where('user_id', (int) $user->id))
            ->where('ocr_at', '>=', now()->startOfDay())
            ->count();
    }

    /**
     * The page the model should look at: the processed render when there is one, and a
     * capped copy either way, because the provider is billed by area and the stored file
     * must not be traded for a cheaper request.
     *
     * @return array{0: string, 1: string}
     */
    private function subject(DocScanPage $page): array
    {
        $path = $page->displayPath();
        $bytes = $this->storage->get($path) ?? (string) $this->storage->get($page->original_path);
        $edge = (int) config('atutu.docscan.ocr_max_edge', 1400);
        $small = $bytes !== '' ? $this->enhancer->fitBytes($bytes, $edge) : null;

        return [$small ?? $bytes, 'image/jpeg'];
    }

    /**
     * Whether a page's worth of the daily allowance was spent.
     *
     * A reading that never reached the provider — no key, provider switched off — is not a
     * service the member consumed, so it must not eat their allowance or mark the page as
     * done. Only a page the model actually looked at counts, including one it found blank.
     */
    private function counted(string $status): bool
    {
        return $status === OcrService::OK || $status === OcrService::EMPTY;
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function store(DocScanPage $page, array $result): void
    {
        $ok = $result['status'] === OcrService::OK;
        $read = $this->counted($result['status']);

        $page->forceFill([
            'ocr_text' => $ok ? (string) $result['text'] : $page->ocr_text,
            'ocr_blocks' => $ok && $result['blocks'] !== [] ? $result['blocks'] : $page->ocr_blocks,
            // Stored as a whole percent: the column is a smallint, and a viewer showing
            // "78% sure" should not be dividing floats.
            'ocr_confidence' => $result['confidence'] === null ? $page->ocr_confidence : (int) round(((float) $result['confidence']) * 100),
            'ocr_at' => $read ? now() : $page->ocr_at,
        ])->save();

        if (! $read) {
            Log::info('DocScan extraction did not produce text', [
                'page' => $page->id,
                'status' => $result['status'],
                'reason' => $result['reason'],
            ]);
        }
    }

    /**
     * The document's own OCR row: done when every page has words, partial when only some
     * do, failed when a reading was taken and nothing came back at all.
     *
     * Public because a member correcting a misread number changes the same roll-up, and the
     * rule for what "partial" means belongs in one place.
     */
    public function rollUp(DocScanDocument $document, bool $readHappened = false): void
    {
        $pages = $document->pages()->get();
        $withText = $pages->filter(fn (DocScanPage $page): bool => trim((string) $page->ocr_text) !== '')->count();
        $attempted = $pages->whereNotNull('ocr_at')->count() > 0 || $readHappened;

        $status = match (true) {
            $pages->isEmpty() || ! $attempted => DocScanDocument::OCR_NONE,
            $withText === 0 => DocScanDocument::OCR_FAILED,
            $withText < $pages->count() => DocScanDocument::OCR_PARTIAL,
            default => DocScanDocument::OCR_DONE,
        };

        $document->forceFill([
            'ocr_status' => $status,
            'ocr_chars' => (int) $pages->sum(fn (DocScanPage $page): int => strlen((string) $page->ocr_text)),
            'ocr_at' => $attempted ? now() : null,
            'ocr_lang' => (string) $document->ocr_lang,
        ])->save();
    }
}
