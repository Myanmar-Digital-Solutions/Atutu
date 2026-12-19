<?php

namespace App\Modules\EBooks\Http\Controllers;

use App\Modules\EBooks\Models\EBookFile;
use App\Modules\EBooks\Services\EBookAccessService;
use App\Modules\EBooks\Services\EBookLibraryService;
use App\Modules\EBooks\Services\EBookReaderService;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Shop\Models\Product;
use App\Modules\Shop\Services\BookLibraryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The shopfront doors of the e-book shelf: the home rails, search, one title page, the Friday
 * shelf, the author index, and the door a reader walks through to actually open a book.
 *
 * All of these read without a token. A cover is advertising, and a member who has to sign in
 * before they can see what a book costs does not come back — so what a guest is told
 * differently is only what they may open, which `access.can_read` answers per title.
 *
 * One write hides in here: viewing a title is recorded so "continue reading" and the recently
 * viewed strip have something to show. It is a counter, not a transaction, so it is skipped
 * when there is no member to attribute it to.
 */
class EBookStoreController extends Controller
{
    public function __construct(
        private readonly EBookLibraryService $library,
        private readonly BookLibraryService $progress,
        private readonly EBookAccessService $access,
        private readonly EBookReaderService $reader,
    ) {}

    public function home(Request $request): JsonResponse
    {
        return response()->json($this->library->home($request->user()));
    }

    public function browse(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:160'],
            'author' => ['nullable', 'string', 'max:160'],
            'language' => ['nullable', 'string', 'max:16'],
            'category' => ['nullable', 'integer', 'min:1'],
            'format' => ['nullable', 'string', 'max:16'],
            'sort' => ['nullable', 'string', 'max:16'],
            'max_price' => ['nullable', 'numeric', 'min:0'],
            'free' => ['nullable', 'boolean'],
            'page' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:60'],
        ]);

        if (! empty($validated['format']) && ! in_array($validated['format'], EBookFile::KINDS, true)) {
            $validated['format'] = '';
        }

        return response()->json($this->library->browse($request->user(), $validated));
    }

    public function show(Request $request, Product $product): JsonResponse
    {
        abort_unless($product->isEbook() && $product->is_active, 404);

        $user = $request->user();

        if ($user !== null) {
            $this->progress->recordView($user, $product);
        }

        $payload = $this->library->title($product, $user);
        $payload['read'] = $user === null ? null : $this->progress->progressFor($user, $product);

        return response()->json($payload);
    }

    /**
     * Everything the reader needs to draw page one in one call: the signed file, the page set
     * this member chose, where they stopped, and the marks waiting in the margins.
     */
    public function open(Request $request, Product $product): JsonResponse
    {
        abort_unless($product->isEbook(), 404);

        $user = $request->user();
        $access = $this->access->resolve($user, $product);

        // A title taken off the shelf stops pretending to be there for a stranger, but keeps
        // opening for the reader who bought it or still holds it on a loan.
        abort_unless($product->is_active || $access['can_read'], 404);

        $file = $this->access->primaryFile($product, (bool) $access['can_read']);

        if (! $access['can_read'] && ! $this->hasSample($product)) {
            abort(403, 'This title is not open to you yet.');
        }

        if ($user !== null) {
            $this->progress->recordView($user, $product);
        }

        return response()->json([
            'product' => [
                'id' => (int) $product->id,
                'name' => $product->name,
                'author' => $product->authorLine(),
                'pages' => $product->pages === null ? null : (int) $product->pages,
                'language' => $product->language,
                'cover_url' => $product->image_url,
            ],
            'access' => $access,
            'file' => $file,
            'settings' => $user === null ? null : $this->reader->settings($user, $product),
            'progress' => $user === null ? null : $this->progress->progressFor($user, $product),
            'listening' => $user === null ? null : $this->reader->listening($user, $product),
            'marks' => $user === null ? null : $this->reader->marks($user, $product),
        ]);
    }

    /**
     * The member's shelf — bought, borrowed, half-read, downloaded — which is the only screen
     * in this module that needs a token to exist at all.
     */
    public function shelf(Request $request): JsonResponse
    {
        $user = $request->user();

        abort_if($user === null, 401);

        return response()->json($this->library->shelf($user));
    }

    public function freeDay(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'limit' => ['nullable', 'integer', 'min:1', 'max:60'],
        ]);

        return response()->json($this->library->freeDay($request->user(), (int) ($validated['limit'] ?? 20)));
    }

    public function authors(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'limit' => ['nullable', 'integer', 'min:1', 'max:60'],
            'offset' => ['nullable', 'integer', 'min:0'],
            'fresh' => ['nullable', 'boolean'],
        ]);

        return response()->json($this->library->authorIndex(
            (int) ($validated['limit'] ?? 30),
            (int) ($validated['offset'] ?? 0),
            $request->boolean('fresh'),
        ));
    }

    public function author(Request $request, string $author): JsonResponse
    {
        $validated = $request->validate([
            'limit' => ['nullable', 'integer', 'min:1', 'max:60'],
            'offset' => ['nullable', 'integer', 'min:0'],
        ]);

        return response()->json($this->library->byAuthor(
            $request->user(),
            urldecode($author),
            (int) ($validated['limit'] ?? 20),
            (int) ($validated['offset'] ?? 0),
        ));
    }

    private function hasSample(Product $product): bool
    {
        return EBookFile::query()->where('product_id', $product->id)
            ->where('kind', EBookFile::KIND_SAMPLE)
            ->exists() || $product->preview_path !== null;
    }
}
