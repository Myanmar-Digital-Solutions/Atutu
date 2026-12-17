<?php

declare(strict_types=1);

namespace App\Modules\GrabIT\Http\Controllers;

use App\Modules\GrabIT\Exceptions\GrabFailed;
use App\Modules\GrabIT\Models\GrabitGrab;
use App\Modules\GrabIT\Models\GrabitPref;
use App\Modules\GrabIT\Services\GrabitFiles;
use App\Modules\GrabIT\Services\GrabQueue;
use App\Modules\GrabIT\Support\LinkKind;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;

/**
 * The queue: what a member started, how far it got, and what each button does.
 *
 * Nothing here moves bytes. Starting a grab only writes a row the pump claims, and
 * reading one reports what the pump last said — so the API answers in milliseconds
 * even while a 200 MB file is on the wire.
 */
class GrabController extends GrabitController
{
    public function __construct(
        private readonly GrabQueue $queue,
        private readonly GrabitFiles $files,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate($this->listRules());

        $page = $this->queue->paginate(
            $this->user($request),
            $validated,
            (int) ($validated['per_page'] ?? 20),
        );

        return response()->json([
            'data' => array_map(fn (GrabitGrab $grab): array => $this->queue->payload($grab), $page->items()),
            'meta' => $this->meta($page) + ['stats' => $this->queue->stats($this->user($request))],
        ]);
    }

    /**
     * Ask for a file. The row is built from a fresh resolve, because the address a
     * site handed out when the link was pasted has probably expired by now.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'link_id' => ['required', 'integer', 'min:1'],
            'mode' => ['nullable', 'string', Rule::in(['file', 'audio'])],
            'quality' => ['nullable', 'string', Rule::in(GrabitPref::QUALITIES)],
            'slices' => ['nullable', 'integer', 'min:1', 'max:64'],
            'priority' => ['nullable', 'integer', 'min:0', 'max:'.GrabQueue::MAX_PRIORITY],
            'entries' => ['nullable', 'array', 'max:'.max(1, (int) config('grabit.sources.max_playlist_entries', 200))],
            'entries.*' => ['integer', 'min:0'],
        ]);

        $link = $this->link($this->user($request), (int) $validated['link_id']);

        try {
            $grabs = $this->queue->start($this->user($request), $link, $validated);
        } catch (GrabFailed $e) {
            return $this->failure($e, ['link_id' => (int) $link->id]);
        }

        return response()->json([
            'data' => array_map(fn (GrabitGrab $grab): array => $this->queue->payload($grab), $grabs),
        ], 201);
    }

    public function show(Request $request, int $grab): JsonResponse
    {
        $model = $this->grab($this->user($request), $grab);

        return response()->json(['data' => $this->queue->payload($model) + [
            'download_url' => $this->queue->downloadUrl($model),
        ]]);
    }

    public function cancel(Request $request, int $grab): JsonResponse
    {
        $model = $this->grab($this->user($request), $grab);
        $stopped = $this->queue->cancel($model);

        return response()->json([
            'data' => $this->queue->payload($model->refresh()),
            'meta' => ['stopped' => $stopped],
        ]);
    }

    public function retry(Request $request, int $grab): JsonResponse
    {
        $model = $this->grab($this->user($request), $grab);

        try {
            $model = $this->queue->retry($model);
        } catch (GrabFailed $e) {
            return $this->failure($e);
        }

        return response()->json(['data' => $this->queue->payload($model)]);
    }

    /**
     * Delete the copy and keep the record: the history still shows the file was got.
     */
    public function purge(Request $request, int $grab): JsonResponse
    {
        $model = $this->grab($this->user($request), $grab);
        $purged = $this->queue->purge($model);

        return response()->json([
            'data' => $this->queue->payload($model->refresh()),
            'meta' => ['purged' => $purged],
        ]);
    }

    public function destroy(Request $request, int $grab): JsonResponse
    {
        $model = $this->grab($this->user($request), $grab);

        $this->queue->remove($model);

        return response()->json(['data' => ['id' => $grab, 'deleted' => true]]);
    }

    /**
     * The member's own copy, served from a private disk.
     *
     * A cloud disk can hand out its own presigned address, so the browser is pointed
     * there instead of pulling 200 MB through PHP. A local disk has no such URL, and
     * this route is the only door onto it.
     */
    public function file(Request $request, int $grab): Response
    {
        $model = $this->grab($this->user($request), $grab);
        $path = (string) $model->path;

        abort_if($path === '', 404, 'Atutu has no copy of this file.');

        if (! $this->files->exists($path)) {
            abort(410, 'Atutu no longer holds this copy. Start the download again.');
        }

        if (! $this->files->isLocal()) {
            return redirect()->away($this->files->disk()->temporaryUrl($path, now()->addSeconds(
                max(60, (int) config('grabit.download_ttl_seconds', 900)),
            )));
        }

        $name = $this->files->safeName((string) ($model->filename ?: 'download'));

        return response()->file($this->files->workPath($path), [
            'Content-Type' => $this->files->mimeType($name),
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $name),
            'Accept-Ranges' => 'bytes',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function listRules(): array
    {
        return [
            'q' => ['nullable', 'string', 'max:120'],
            'kind' => ['nullable', 'string', Rule::in(LinkKind::keys())],
            'status' => ['nullable', 'string', Rule::in(array_merge(GrabitGrab::STATUSES, ['active', 'finished']))],
            'page' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function meta(LengthAwarePaginator $page): array
    {
        return [
            'current_page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
            'per_page' => $page->perPage(),
            'total' => $page->total(),
            'has_more' => $page->hasMorePages(),
        ];
    }
}
