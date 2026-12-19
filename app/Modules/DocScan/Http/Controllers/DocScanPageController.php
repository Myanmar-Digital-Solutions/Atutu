<?php

namespace App\Modules\DocScan\Http\Controllers;

use App\Modules\DocScan\Http\Resources\DocScanDocumentResource;
use App\Modules\DocScan\Http\Resources\DocScanPageResource;
use App\Modules\DocScan\Models\DocScanDocument;
use App\Modules\DocScan\Models\DocScanPage;
use App\Modules\DocScan\Support\DocScanService;
use App\Modules\DocScan\Support\DocScanStorage;
use App\Modules\Users\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Pages: the shutter, the editor, and the pixels in between.
 *
 * Two ways a page becomes an image, and the order between them is the design. A phone that
 * already warped and filtered the shot sends those bytes with the untouched photo: the member
 * saw the page live and agreed to that frame, so the server stores it without a second guess.
 * A phone that sends only the photo gets the server's own pipeline. Either way the original is
 * kept, because a re-crop a month later is worth more than the megabytes it costs.
 */
class DocScanPageController extends DocScanBaseController
{
    public function __construct(
        private readonly DocScanService $service,
        private readonly DocScanStorage $storage,
    ) {}

    /**
     * POST /docscan/documents/{document}/pages
     */
    public function store(Request $request): JsonResponse
    {
        $viewer = $this->viewer($request);
        $document = $this->document($request, $viewer);
        $this->guardWrite($document, $viewer);
        $this->guardUnlocked($document, $viewer);

        $data = $request->validate([
            'photo' => ['required', 'file', 'image', 'max:'.$this->maxKb()],
            'render' => ['nullable', 'file', 'image', 'max:'.$this->maxKb()],
            'quad' => ['nullable'],
            'rotation' => ['nullable', 'integer'],
            'filter' => ['nullable', 'string'],
            'enhance' => ['nullable'],
            'auto_crop' => ['nullable', 'boolean'],
        ]);

        $page = $this->service->addPage($document, $data['photo'], [
            'quad' => $this->list($request, 'quad'),
            'rotation' => (int) ($data['rotation'] ?? 0),
            'filter' => $data['filter'] ?? null,
            'enhance' => $this->map($request, 'enhance'),
            'auto_crop' => $request->boolean('auto_crop', true),
            'processed' => isset($data['render']) ? (string) $data['render']->get() : null,
        ]);

        return response()->json([
            'data' => (new DocScanPageResource($page))->toArray($request),
            'document' => (new DocScanDocumentResource($document->fresh()->load('pages'), false, false))->toArray($request),
        ], 201);
    }

    /**
     * PATCH /docscan/documents/{document}/pages/{page}
     *
     * The editor's save. Geometry is re-applied to the untouched photo every time, which is
     * why five filter changes still look sharp — no edit is ever applied to another edit's
     * output.
     */
    public function update(Request $request): JsonResponse
    {
        $viewer = $this->viewer($request);
        $document = $this->document($request, $viewer);
        $page = $this->page($request, $viewer);
        $this->guardWrite($document, $viewer);
        $this->guardUnlocked($document, $viewer);

        $data = $request->validate([
            'render' => ['nullable', 'file', 'image', 'max:'.max(1024, (int) (config('atutu.docscan.max_upload_bytes', 12582912) / 1024))],
            'watermark_tile' => ['nullable', 'file', 'image', 'mimes:png', 'max:2048'],
            'quad' => ['nullable'],
            'rotation' => ['nullable', 'integer'],
            'filter' => ['nullable', 'string'],
            'enhance' => ['nullable'],
            'watermark' => ['nullable'],
            'annotations' => ['nullable'],
            'signature_id' => ['nullable', 'integer'],
        ]);

        $marks = $this->list($request, 'annotations');

        // Marks are drawn on the handset, in a text engine this server does not have for
        // Burmese. A page that carries them must therefore arrive with its pixels; storing the
        // geometry and re-rendering from the original would silently erase what they drew.
        if (is_array($marks) && $marks !== [] && ! isset($data['render'])) {
            return response()->json([
                'message' => 'Send the annotated page image with the marks, or the server would redraw the page without them.',
            ], 422);
        }

        $changes = [];

        foreach (['quad' => 'list', 'enhance' => 'map', 'watermark' => 'map', 'annotations' => 'list'] as $key => $shape) {
            if ($request->has($key)) {
                $changes[$key] = $shape === 'list' ? $this->list($request, $key) : $this->map($request, $key);
            }
        }

        foreach (['rotation', 'filter', 'signature_id'] as $key) {
            if (array_key_exists($key, $data)) {
                $changes[$key] = $data[$key];
            }
        }

        if (isset($data['render'])) {
            $changes['rendered'] = (string) $data['render']->get();
        }

        // An explicit empty value clears the stored tile; the key being absent leaves it alone.
        if (array_key_exists('watermark_tile', $data)) {
            $changes['watermark_tile'] = isset($data['watermark_tile'])
                ? (string) $data['watermark_tile']->get()
                : '';
        }

        $saved = $this->service->updatePage($page, $changes);

        return response()->json([
            'data' => (new DocScanPageResource($saved, ! $this->maySeePages($document, $viewer)))->toArray($request),
        ]);
    }

    /**
     * POST /docscan/documents/{document}/pages/order
     */
    public function reorder(Request $request): JsonResponse
    {
        $viewer = $this->viewer($request);
        $document = $this->document($request, $viewer);
        $this->guardWrite($document, $viewer);

        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:200'],
            'ids.*' => ['integer', 'min:1'],
        ]);

        $this->service->reorder($document, $data['ids']);

        return response()->json([
            'data' => $document->fresh()->load('pages')
                ->pages->sortBy('position')
                ->map(fn (DocScanPage $page): array => (new DocScanPageResource($page))->toArray($request))
                ->values()
                ->all(),
        ]);
    }

    /**
     * GET /docscan/documents/{document}/pages/{page}
     *
     * One page, re-read after an edit or an extraction, so the client does not have to pull the
     * whole document and its covers to refresh a single row.
     */
    public function show(Request $request): JsonResponse
    {
        $viewer = $this->viewer($request);
        $document = $this->document($request, $viewer);
        $page = $this->page($request, $viewer);
        abort_if(! $this->maySeePages($document, $viewer), 403, 'Enter the passcode to read this page.');

        return response()->json([
            'data' => (new DocScanPageResource($page))->toArray($request),
        ]);
    }

    /**
     * DELETE /docscan/documents/{document}/pages/{page}
     */
    public function destroy(Request $request): JsonResponse
    {
        $viewer = $this->viewer($request);
        $document = $this->document($request, $viewer);
        $page = $this->page($request, $viewer);
        $this->guardWrite($document, $viewer);

        $id = (int) $page->id;
        $this->service->removePage($page);

        return response()->json(['deleted' => true, 'id' => $id, 'page_count' => (int) $document->fresh()->page_count]);
    }

    /**
     * GET /docscan/documents/{document}/pages/{page}/image
     *
     * Pixels are only ever served through here. A stored filesystem path would be a link
     * around both the visibility rules and the passcode, and this is a scanner full of
     * identity documents.
     */
    public function image(Request $request)
    {
        $viewer = $this->viewer($request);
        $document = $this->document($request, $viewer);
        $page = $this->page($request, $viewer);

        abort_if(! $this->maySeePages($document, $viewer), 403, 'Enter the passcode to read this page.');

        $path = $request->query('thumb') === '1' ? (string) $document->thumb_path : $page->displayPath();
        $bytes = $path !== '' ? $this->storage->get($path) : null;

        abort_if($bytes === null, 404, 'That page has no image yet.');

        return response($bytes, 200, [
            'Content-Type' => $request->query('thumb') === '1' ? 'image/jpeg' : $page->displayMime(),
            'Content-Disposition' => 'inline; filename="page-'.$page->position.'.jpg"',
            'Cache-Control' => 'private, max-age=600',
        ]);
    }

    /**
     * A locked document cannot be written into either: an editor that cannot see what it is
     * changing changes nothing.
     */
    private function guardUnlocked(DocScanDocument $document, $viewer): void
    {
        abort_if(! $this->maySeePages($document, $viewer), 403, 'Enter the passcode before editing this scan.');
    }

    /**
     * The upload ceiling, in the kilobytes Laravel's `max` rule counts in.
     */
    private function maxKb(): int
    {
        return max(1024, (int) (config('atutu.docscan.max_upload_bytes', 12582912) / 1024));
    }

    /**
     * A JSON array arriving in a multipart form.
     *
     * @return list<mixed>|null
     */
    private function list(Request $request, string $key): ?array
    {
        $value = $request->input($key);

        if (is_string($value)) {
            $value = json_decode($value, true);
        }

        return is_array($value) ? array_values($value) : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function map(Request $request, string $key): ?array
    {
        $value = $request->input($key);

        if (is_string($value)) {
            $value = json_decode($value, true);
        }

        return is_array($value) ? $value : null;
    }
}
