<?php

namespace App\Modules\DocScan\Platform;

use App\Modules\DocScan\Models\DocScanDocument;
use App\Modules\DocScan\Models\DocScanPage;
use App\Modules\MiniApps\Platform\CapabilityRequest;
use App\Modules\MiniApps\Platform\CapabilityResult;
use App\Modules\MiniApps\Platform\Contracts\CapabilityHandler;
use App\Modules\Users\Models\User;

/**
 * The words off one of the member's own scans, for whichever app needs them.
 *
 * A bill app wants the total and a jobs app wants the certificate number; neither of them
 * should have to know that pages are rows. What they must know is the passcode rule: a member
 * who locked a scan told Atutu they do not want its content on a screen, and a capability call
 * is a screen — so this refuses instead of quietly reading over their shoulder.
 */
final class ReadScanText implements CapabilityHandler
{
    public function capability(): string
    {
        return 'doc-scanner.text';
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'document_id' => ['required', 'integer', 'min:1'],
        ];
    }

    public function handle(CapabilityRequest $request): CapabilityResult
    {
        $actor = $request->actor;

        if (! $actor instanceof User) {
            return CapabilityResult::denied('A signed-in member is needed to read a scan.');
        }

        $document = DocScanDocument::query()
            ->with('pages')
            ->where('user_id', $actor->id)
            ->find((int) $request->required('document_id'));

        if ($document === null) {
            return CapabilityResult::failed('That scan is not in your library.', 404);
        }

        if ($document->hasPasscode()) {
            return CapabilityResult::denied('This scan is locked with a passcode. Open it in the scanner first.');
        }

        $pages = $document->pages->sortBy(fn (DocScanPage $page): int => (int) $page->position);

        return CapabilityResult::ok([
            'document_id' => (int) $document->id,
            'number' => (string) $document->number,
            'title' => (string) $document->title,
            'doc_type' => (string) $document->doc_type,
            'ocr_status' => (string) $document->ocr_status,
            'ocr_lang' => (string) $document->ocr_lang,
            'chars' => (int) $document->ocr_chars,
            'body' => $pages->map(fn (DocScanPage $page): string => trim((string) $page->ocr_text))
                ->filter(fn (string $text): bool => $text !== '')
                ->implode("\n\n"),
            'pages' => $pages->map(fn (DocScanPage $page): array => [
                'position' => (int) $page->position,
                'chars' => strlen(trim((string) $page->ocr_text)),
                'text' => (string) $page->ocr_text,
            ])->values()->all(),
        ], $document->ocr_chars > 0 ? 'Text read from the scan.' : 'This scan has no extracted text yet.');
    }
}
