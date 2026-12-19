<?php

namespace App\Modules\DocScan\Http\Controllers;

use App\Modules\DocScan\Models\DocScanExport;
use App\Modules\DocScan\Models\DocScanPage;
use App\Modules\DocScan\Models\DocScanShare;
use App\Modules\DocScan\Support\DocScanExportService;
use App\Modules\DocScan\Support\DocScanQuotas;
use App\Modules\DocScan\Support\DocScanShareService;
use App\Modules\DocScan\Support\DocScanStorage;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Users\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The other side of a share link: a stranger with a URL and no account.
 *
 * Nothing here is authenticated, so the token is the whole credential. That is why a read is
 * counted once per page-load rather than once per image — a twelve-page contract would otherwise
 * spend a five-use link on the first screen — and why a document locked with a passcode refuses
 * to be readable through a link even if the link still exists: the passcode is the member's
 * statement about the content, and it outlives the link they made before it.
 */
class DocScanLinkController extends Controller
{
    public function __construct(
        private readonly DocScanShareService $shares,
        private readonly DocScanStorage $storage,
        private readonly DocScanExportService $exports,
        private readonly DocScanQuotas $quotas,
    ) {}

    /**
     * GET /docscan/links/{token}
     *
     * The viewer payload: what the document is, how many pages it has, and the doors it may
     * still walk through. A wrong password answers 422 and costs one of the link's uses, so
     * guessing against a public URL dies on the cap.
     *
     * This is the only door that counts a read. Images and files do not, because a twelve-page
     * contract would otherwise spend a five-use link on the first screen the member opened.
     */
    public function show(Request $request, string $token): JsonResponse
    {
        $share = $this->open($request, $token);
        $document = $share->document;

        $this->shares->touched($share);

        return response()->json([
            'data' => [
                'share' => $share->publicArray(),
                'document' => [
                    'title' => (string) $document->title,
                    'number' => (string) $document->number,
                    'doc_type' => (string) $document->doc_type,
                    'page_count' => (int) $document->page_count,
                    'ocr_status' => (string) $document->ocr_status,
                    'updated_at' => $document->updated_at?->toIso8601String(),
                    // A name and nothing else: a quotation from a shop is more believable than
                    // an anonymous file, and a phone number is not needed for that.
                    'shared_by' => (string) ($document->owner?->name ?? 'An Atutu member'),
                ],
                'pages' => $document->pages->sortBy('position')
                    ->map(fn (DocScanPage $page): array => [
                        'position' => (int) $page->position,
                        'width' => (int) $page->width,
                        'height' => (int) $page->height,
                        'image_path' => 'docscan/links/'.$token.'/pages/'.$page->id.'/image',
                    ])->values()->all(),
                'can_comment' => (bool) $share->allow_comment,
                'sign_in_to_comment' => $request->user('sanctum') === null,
            ],
        ]);
    }

    /**
     * GET /docscan/links/{token}/pages/{page}/image
     *
     * Pixels for one page, or `?thumb=1` for the library cover. Each image is paid for by the
     * view that listed it, so a member's use count says how many people read the scan rather
     * than how many times a browser asked for its thumbnails.
     */
    public function image(Request $request, string $token, DocScanPage $page): Response
    {
        $share = $this->open($request, $token);

        abort_if((int) $page->document_id !== (int) $share->document_id, 404, 'That page is not in this share.');

        $thumb = $request->query('thumb') === '1';
        $path = $thumb ? (string) $share->document->thumb_path : $page->displayPath();
        $bytes = $path !== '' ? $this->storage->get($path) : null;

        abort_if($bytes === null, 404, 'That page has no image yet.');

        return response($bytes, 200, [
            'Content-Type' => $thumb ? 'image/jpeg' : $page->displayMime(),
            'Content-Disposition' => 'inline; filename="page-'.$page->position.'.jpg"',
            // A token URL is a credential, so it must not sit in a shared proxy's cache where
            // the next reader could be handed somebody else's document.
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /**
     * GET /docscan/links/{token}/download?kind=pdf
     *
     * The file door, which only exists when the owner checked "allow download". The export row
     * belongs to the document's owner, so a stranger's download reuses the member's last build
     * rather than minting an unowned file.
     */
    public function download(Request $request, string $token): Response
    {
        $share = $this->open($request, $token);

        abort_if(! $share->allow_download, 403, 'The owner did not allow downloading this scan.');

        $data = $request->validate([
            'kind' => ['nullable', 'string', 'in:'.implode(',', DocScanExport::KINDS)],
        ]);

        $kind = (string) ($data['kind'] ?? DocScanExport::KIND_PDF);

        // A zip of every page is the bulk door, and the bulk door belongs to the premium
        // scanner even when the person asking has a link. The service refuses it for the
        // owner's rank; the reader is told plainly rather than served a thinner file.
        if ($kind === DocScanExport::KIND_ARCHIVE) {
            abort_if(! $this->quotas->limits($share->document->owner)['batch_export'], 403,
                'The owner’s plan does not include bulk archives for this scan.');
        }

        $export = $this->exports->build($share->document, $kind);
        $bytes = $this->storage->get((string) $export->path);

        abort_if($bytes === null, 500, 'The file could not be assembled on this server.');

        return response($bytes, 200, [
            'Content-Type' => (string) $export->mime,
            'Content-Disposition' => 'attachment; filename="'.$this->safeName((string) $export->filename).'"',
            'Content-Length' => (string) strlen($bytes),
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /**
     * POST /docscan/links/{token}/comments
     *
     * `allow_comment` on a link means "a member reading this may leave a note", not "anybody may
     * leave an anonymous one". Notes are tied to an account so the owner knows who wrote them,
     * and an anonymous scribble on a stranger's land deed is not something worth storing.
     */
    public function comment(Request $request, string $token): JsonResponse
    {
        $share = $this->open($request, $token);

        abort_if(! $share->allow_comment, 403, 'The owner did not allow comments on this link.');

        $author = $request->user('sanctum');

        abort_if(! $author instanceof User, 401, 'Sign in to Atutu to leave a note on this scan.');

        $data = $request->validate([
            'body' => ['required', 'string', 'max:2000'],
            'page_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $page = isset($data['page_id']) && $data['page_id']
            ? $share->document->pages->firstWhere('id', (int) $data['page_id'])
            : null;

        abort_if(isset($data['page_id']) && $data['page_id'] && $page === null, 404, 'That page is not in this share.');

        $comment = $this->shares->comment($share->document, $author, [
            'body' => $data['body'],
            'page_id' => $page?->id,
            'anchor' => null,
        ]);

        return response()->json(['data' => ['id' => (int) $comment->id, 'body' => (string) $comment->body]], 201);
    }

    /**
     * The share, opened, with the lock and the passcode both checked.
     *
     * The password is read from the header when there is one and from the query only as a
     * fallback, because a browser cannot put a header on an <img> tag and this door serves
     * images. A query string can outlive the request in an access log, which is the trade the
     * anonymous viewer makes in exchange for needing no session of its own.
     */
    private function open(Request $request, string $token): DocScanShare
    {
        $password = $request->header('X-Share-Password') ?: $request->input('password');
        $share = $this->shares->open($token, is_string($password) ? $password : null);

        abort_if($share->document === null, 404, 'The scan behind this link is gone.');

        // The passcode is the member's statement about the content, so it outranks a link made
        // before they set it: locking a scan has to actually lock it.
        abort_if($share->document->hasPasscode(), 403, 'The owner locked this scan with a passcode.');

        return $share;
    }

    private function safeName(string $filename): string
    {
        $clean = preg_replace('/[^\w.\-]+/u', '-', $filename) ?? 'scan';

        return trim($clean, '-') ?: 'scan.pdf';
    }
}
