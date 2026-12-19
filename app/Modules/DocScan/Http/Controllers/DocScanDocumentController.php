<?php

namespace App\Modules\DocScan\Http\Controllers;

use App\Modules\DocScan\Http\Resources\DocScanDocumentResource;
use App\Modules\DocScan\Models\DocScanDocument;
use App\Modules\DocScan\Models\DocScanFolder;
use App\Modules\DocScan\Models\DocScanReview;
use App\Modules\DocScan\Support\DocScanQuotas;
use App\Modules\DocScan\Support\DocScanService;
use App\Modules\DocScan\Support\DocScanStorage;
use App\Modules\DocScan\Support\OcrService;
use App\Modules\Users\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The library: the documents a member owns, and the ones they were invited into.
 *
 * `?scope=review` is a separate query rather than a merged list on purpose. A folder that
 * mixes the member's own papers with somebody else's gives no way to tell which rows may be
 * edited, and the whole point of the review role is that it is borrowed, not owned.
 */
class DocScanDocumentController extends DocScanBaseController
{
    public function __construct(
        private readonly DocScanService $service,
        private readonly DocScanQuotas $quotas,
        private readonly DocScanStorage $storage,
    ) {}

    /**
     * GET /docscan/documents
     */
    public function index(Request $request): JsonResponse
    {
        $viewer = $this->viewer($request);
        $page = max(1, (int) $request->query('page', 1));
        $limit = min(100, max(1, (int) $request->query('per_page', 40)));
        $scope = $request->query('scope') === 'review' ? 'review' : 'mine';
        $search = trim((string) $request->query('q', ''));
        $folder = $request->query('folder');

        $query = $scope === 'review'
            ? DocScanDocument::query()
                ->whereHas('reviews', fn ($inner) => $inner->where('reviewer_id', $viewer->id)
                    ->where('state', DocScanReview::STATE_ACCEPTED))
            : DocScanDocument::query()->for($viewer);

        if (($status = (string) $request->query('status', '')) !== '' && in_array($status, DocScanDocument::STATUSES, true)) {
            $query->where('status', $status);
        } elseif ($scope === 'mine') {
            // The archive is a drawer, not a filter a member has to remember to ask for.
            $query->where('status', '!=', DocScanDocument::STATUS_ARCHIVED);
        }

        if (($type = (string) $request->query('type', '')) !== '' && in_array($type, DocScanDocument::TYPES, true)) {
            $query->where('doc_type', $type);
        }

        if ($request->boolean('favorite')) {
            $query->favorite();
        }

        if ($folder === 'none') {
            $query->whereNull('folder_id');
        } elseif (is_numeric($folder)) {
            $query->where('folder_id', (int) $folder);
        }

        if ($search !== '') {
            $query->where(function ($inner) use ($search): void {
                $inner->where('title', 'like', '%'.$search.'%')
                    ->orWhere('number', 'like', '%'.$search.'%')
                    // The reason OCR exists: "find the electricity bill from March", where the
                    // member never typed a title for it.
                    ->orWhereHas('pages', fn ($pages) => $pages->where('ocr_text', 'like', '%'.$search.'%'));
            });
        }

        $total = (clone $query)->count();
        $rows = $query->with(['folder', 'pages:id,document_id,position', 'reviews', 'owner'])
            ->orderByDesc('updated_at')
            ->forPage($page, $limit)
            ->get();

        return response()->json([
            'data' => $rows->map(fn (DocScanDocument $document): array => (new DocScanDocumentResource(
                $document,
                // The eager list cannot pay for a cache read per row, so the lock is decided
                // from the columns: a passcode means the thumbnails are withheld until asked.
                $document->hasPasscode() || $document->is_locked,
                false,
            ))->toArray($request))->values()->all(),
            'scope' => $scope,
            'page' => $page,
            'total' => $total,
            'has_more' => $page * $limit < $total,
        ]);
    }

    /**
     * POST /docscan/documents
     */
    public function store(Request $request): JsonResponse
    {
        $viewer = $this->viewer($request);
        $data = $request->validate([
            'title' => ['nullable', 'string', 'max:180'],
            'doc_type' => ['nullable', 'string'],
            'source' => ['nullable', 'string'],
            'folder_id' => ['nullable', 'integer'],
            'tags' => ['nullable', 'array', 'max:12'],
            'tags.*' => ['string', 'max:40'],
            'ocr_lang' => ['nullable', 'string'],
            'keep_days' => ['nullable', 'integer', 'min:1', 'max:3650'],
        ]);

        $document = $this->service->create($viewer, $data);

        return response()->json([
            'data' => (new DocScanDocumentResource($document->load('pages'), false, false))->toArray($request),
        ], 201);
    }

    /**
     * GET /docscan/documents/{document}
     */
    public function show(Request $request): JsonResponse
    {
        $viewer = $this->viewer($request);
        $document = $this->document($request, $viewer);
        $locked = ! $this->maySeePages($document, $viewer);

        return response()->json([
            'data' => (new DocScanDocumentResource($document, $locked))->toArray($request),
            'pages_left_today' => $this->pagesLeft($viewer),
            'ocr' => app(OcrService::class)->availability(),
        ]);
    }

    /**
     * PATCH /docscan/documents/{document}
     *
     * Renaming, filing, tagging and archiving. Geometry belongs to a page; this row is only
     * the label on the folder.
     */
    public function update(Request $request): JsonResponse
    {
        $viewer = $this->viewer($request);
        $document = $this->document($request, $viewer);
        $this->guardWrite($document, $viewer);

        $data = $request->validate([
            'title' => ['nullable', 'string', 'max:180'],
            'doc_type' => ['nullable', 'string'],
            'status' => ['nullable', 'string'],
            'folder_id' => ['nullable', 'integer'],
            'tags' => ['nullable', 'array', 'max:12'],
            'tags.*' => ['string', 'max:40'],
            'is_favorite' => ['nullable', 'boolean'],
            'ocr_lang' => ['nullable', 'string'],
            'keep_days' => ['nullable', 'integer', 'min:1', 'max:3650'],
        ]);

        $dirty = [];

        if (array_key_exists('title', $data)) {
            $title = trim((string) $data['title']);

            if ($title !== '') {
                $dirty['title'] = $title;
            }
        }

        if (isset($data['doc_type']) && in_array($data['doc_type'], DocScanDocument::TYPES, true)) {
            $dirty['doc_type'] = $data['doc_type'];
        }

        if (isset($data['status']) && in_array($data['status'], DocScanDocument::STATUSES, true)) {
            $dirty['status'] = $data['status'];
        }

        if (array_key_exists('folder_id', $data)) {
            $dirty['folder_id'] = $this->folderId($viewer, $data['folder_id']);
        }

        if (array_key_exists('is_favorite', $data)) {
            $dirty['is_favorite'] = (bool) $data['is_favorite'];
        }

        if (isset($data['ocr_lang']) && in_array(strtolower((string) $data['ocr_lang']), OcrService::languageKeys(), true)) {
            $dirty['ocr_lang'] = strtolower((string) $data['ocr_lang']);
        }

        if (array_key_exists('tags', $data)) {
            $tags = array_values(array_filter(array_map(
                static fn ($tag): string => trim((string) $tag),
                (array) $data['tags'],
            )));

            $dirty['tags'] = $tags === [] ? null : $tags;
        }

        if (array_key_exists('keep_days', $data)) {
            $days = (int) $data['keep_days'];
            $dirty['expires_at'] = $days > 0 ? now()->addDays($days) : null;
        }

        if ($dirty !== []) {
            $document->forceFill($dirty)->save();
            $this->service->syncCounts($document);
        }

        return response()->json([
            'data' => (new DocScanDocumentResource(
                $document->load(['pages', 'folder']),
                ! $this->maySeePages($document, $viewer),
            ))->toArray($request),
        ]);
    }

    /**
     * DELETE /docscan/documents/{document}
     *
     * Bytes go too. A soft-deleted identity document still sitting on the disk is the failure
     * mode a member cannot see and a breach review can.
     */
    public function destroy(Request $request): JsonResponse
    {
        $viewer = $this->viewer($request);
        $document = $this->document($request, $viewer);
        $this->guardOwner($document, $viewer);

        $id = (int) $document->id;
        $this->service->destroy($document);
        $this->forgetUnlock($document, $viewer);

        return response()->json(['deleted' => true, 'id' => $id]);
    }

    /**
     * GET /docscan/documents/{document}/cover
     *
     * The library thumbnail: a stored copy rather than a pointer, so a list of fifty scans
     * reads one row and one file each.
     */
    public function cover(Request $request)
    {
        $viewer = $this->viewer($request);
        $document = $this->document($request, $viewer);

        abort_if(! $this->maySeePages($document, $viewer), 403, 'Enter the passcode to see this scan.');

        $bytes = $document->thumb_path ? $this->storage->get((string) $document->thumb_path) : null;

        return response($bytes ?? $this->blankCover(), 200, [
            'Content-Type' => 'image/jpeg',
            'Content-Disposition' => 'inline; filename="cover-'.$document->id.'.jpg"',
            'Cache-Control' => 'private, max-age=300',
        ]);
    }

    /**
     * POST /docscan/documents/{document}/passcode
     *
     * Owner-only: a code is the member's statement about who may read their paper, so an
     * invited editor can neither raise one over the owner's head nor take it away.
     */
    public function setPasscode(Request $request): JsonResponse
    {
        $viewer = $this->viewer($request);
        $document = $this->document($request, $viewer);
        $this->guardOwner($document, $viewer);

        $data = $request->validate(['code' => ['required', 'string', 'min:4', 'max:12']]);

        $document = $this->service->setPasscode($document, $data['code']);
        // Typing it once is the moment they proved they own it, so the window opens now
        // rather than making them type it again to read what they just locked.
        $this->rememberUnlock($document, $viewer);

        return response()->json(['locked' => true, 'set_at' => $document->passcode_set_at?->toIso8601String()]);
    }

    /**
     * DELETE /docscan/documents/{document}/passcode
     */
    public function clearPasscode(Request $request): JsonResponse
    {
        $viewer = $this->viewer($request);
        $document = $this->document($request, $viewer);
        $this->guardOwner($document, $viewer);

        $this->service->clearPasscode($document);
        $this->forgetUnlock($document, $viewer);

        return response()->json(['locked' => false]);
    }

    /**
     * POST /docscan/documents/{document}/unlock
     *
     * Typing the code once keeps the pages readable for a short window instead of asking on
     * every page of a twelve-page contract.
     */
    public function unlock(Request $request): JsonResponse
    {
        $viewer = $this->viewer($request);
        $document = $this->document($request, $viewer);

        $data = $request->validate(['code' => ['required', 'string', 'min:4', 'max:12']]);

        // A wrong code costs an attempt and the fifth one closes the door for a while; the
        // service throws rather than returning a lie about what it just did.
        if (! $this->service->verifyPasscode($document, $data['code'])) {
            return response()->json(['message' => 'That passcode is not right.'], 422);
        }

        $this->rememberUnlock($document, $viewer);

        return response()->json([
            'unlocked' => true,
            'minutes' => max(1, (int) config('atutu.docscan.passcode.unlock_minutes', 10)),
        ]);
    }

    /**
     * POST /docscan/documents/{document}/lock
     *
     * Closes the window without removing the code, which is what leaving a phone on a counter
     * needs: the next read asks again.
     */
    public function lock(Request $request): JsonResponse
    {
        $viewer = $this->viewer($request);
        $document = $this->document($request, $viewer);
        $this->forgetUnlock($document, $viewer);

        return response()->json(['locked' => $document->hasPasscode()]);
    }

    /**
     * GET /docscan/plan
     *
     * The ceilings plus what has been used against them, which is the only honest version of
     * a quota screen: a bar with no numerator is decoration. No prices appear here — plans
     * are sold elsewhere on Atutu, and the scanner only asks for a rank.
     */
    public function plan(Request $request): JsonResponse
    {
        $viewer = $this->viewer($request);
        $used = $this->service->usage($viewer);

        // The two extras ride inside `data` rather than beside it: `/api/v1`'s envelope turns
        // everything next to `data` into `meta`, and a client reading a map-shaped response gets
        // the map alone. A quota screen that cannot see whether text reading exists would answer
        // "not configured" on a server that has it.
        return response()->json([
            'data' => $this->quotas->plan($viewer, [
                'documents' => $used['documents'],
                'pages' => $used['pages'],
                'storage_mb' => round($used['storage_bytes'] / 1048576, 1),
                'ocr_today' => $used['ocr_today'],
                'links' => $used['links'],
                'collaborators' => $used['collaborators'],
            ]) + [
                'ocr' => app(OcrService::class)->availability(),
                'pages_left_today' => $this->pagesLeft($viewer),
            ],
        ]);
    }

    /**
     * A folder the caller owns, or none. Theirs must not be filed into a stranger's shelf.
     */
    private function folderId(User $viewer, mixed $id): ?int
    {
        if ($id === null || $id === 0 || $id === '') {
            return null;
        }

        return (int) DocScanFolder::query()->for($viewer)->findOrFail((int) $id)->id;
    }

    private function pagesLeft(User $user): ?int
    {
        $ceiling = (int) ($this->quotas->limits($user)['ocr_pages_per_day'] ?: 0);

        return $ceiling > 0 ? max(0, $ceiling - $this->service->usage($user)['ocr_today']) : null;
    }

    private function blankCover(): string
    {
        $image = imagecreatetruecolor(320, 420);
        imagefill($image, 0, 0, imagecolorallocate($image, 238, 240, 244));
        imagefilledrectangle($image, 40, 60, 280, 360, imagecolorallocate($image, 210, 214, 222));

        ob_start();
        imagejpeg($image, null, 80);
        $bytes = (string) ob_get_clean();
        imagedestroy($image);

        return $bytes;
    }
}
