<?php

declare(strict_types=1);

namespace App\Modules\GrabIT\Http\Controllers;

use App\Modules\GrabIT\Exceptions\GrabFailed;
use App\Modules\GrabIT\Models\GrabitLink;
use App\Modules\GrabIT\Services\GrabQueue;
use App\Modules\GrabIT\Services\LinkResolver;
use App\Modules\GrabIT\Support\Uris;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Validation\Rule;

/**
 * The paste box and the history under it.
 *
 * Pasting is the one place the API is allowed to be slow: reading a page takes
 * seconds, and the client shows a spinner rather than learning the difference
 * between a link that failed and a link nobody asked about. Everything else here
 * reads rows the resolver already wrote.
 */
class LinkController extends GrabitController
{
    public function __construct(
        private readonly LinkResolver $links,
        private readonly GrabQueue $queue,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'host' => ['nullable', 'string', 'max:120'],
            'status' => ['nullable', 'string', Rule::in(GrabitLink::STATUSES)],
            'page' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $page = $this->links->paginate(
            $this->user($request),
            $validated,
            (int) ($validated['per_page'] ?? 20),
        );

        return response()->json([
            'data' => array_map(fn (GrabitLink $link): array => $this->links->payload($link), $page->items()),
            'meta' => $this->meta($page),
        ]);
    }

    /**
     * Record a paste and read the page behind it.
     *
     * A link that the site refuses is still a successful request: the row exists,
     * carries the reason, and the card can offer a retry. Only text that could
     * never be an address comes back as an error.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'url' => ['required', 'string', 'max:'.Uris::MAX_LENGTH],
            'source' => ['nullable', 'string', Rule::in([GrabitLink::SOURCE_MANUAL, GrabitLink::SOURCE_SEARCH, GrabitLink::SOURCE_CHAT])],
        ]);

        try {
            $link = $this->links->resolve(
                $this->user($request),
                (string) $validated['url'],
                (string) ($validated['source'] ?? GrabitLink::SOURCE_MANUAL),
            );
        } catch (GrabFailed $e) {
            return $this->failure($e);
        }

        return response()->json(
            ['data' => $this->links->payload($link)],
            $link->wasRecentlyCreated ? 201 : 200,
        );
    }

    public function show(Request $request, int $link): JsonResponse
    {
        $model = $this->link($this->user($request), $link);

        return response()->json([
            'data' => $this->links->payload($model) + [
                'grabs' => array_map(
                    fn ($grab): array => $this->queue->payload($grab),
                    $model->grabs()->latest('id')->limit(50)->get()->all(),
                ),
            ],
        ]);
    }

    public function retry(Request $request, int $link): JsonResponse
    {
        $model = $this->link($this->user($request), $link);

        try {
            $model = $this->links->retry($model);
        } catch (GrabFailed $e) {
            return $this->failure($e);
        }

        return response()->json(['data' => $this->links->payload($model)]);
    }

    public function destroy(Request $request, int $link): JsonResponse
    {
        $model = $this->link($this->user($request), $link);

        $this->queue->discardLink($model);

        return response()->json(['data' => ['id' => $link, 'deleted' => true]]);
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
