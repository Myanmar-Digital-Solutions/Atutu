<?php

namespace App\Modules\EBooks\Http\Controllers;

use App\Modules\EBooks\Models\EBookAnnotation;
use App\Modules\EBooks\Models\EBookDownload;
use App\Modules\EBooks\Services\EBookReaderService;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Shop\Models\Product;
use App\Modules\Shop\Services\BookLibraryService;
use App\Modules\Users\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * What a reader leaves behind: the page they stopped on, the marks in the margins, where the
 * narration paused, how the page is set, and which files are sitting on their phone.
 *
 * Page position is written through Shop's `BookLibraryService` rather than a table of its own.
 * The Books tile and this one show the same book, and a reader who got to page 88 on one
 * surface must find page 88 on the other — two progress stores is how a book "forgets" itself.
 */
class EBookReaderController extends Controller
{
    public function __construct(
        private readonly EBookReaderService $reader,
        private readonly BookLibraryService $progress,
    ) {}

    public function settings(Request $request): JsonResponse
    {
        $user = $this->user($request);
        $product = $this->product($request);

        return response()->json(['settings' => $this->reader->settings($user, $product)]);
    }

    public function saveSettings(Request $request): JsonResponse
    {
        $user = $this->user($request);
        $product = $this->product($request);

        // No ranges here on purpose: EBookReaderSetting::clamp() is the one place that decides
        // what a slider value means, and a phone that sends 900 wants 44, not an error toast.
        $validated = $request->validate([
            'product_id' => ['nullable', 'integer', 'min:1'],
            'theme' => ['nullable', 'string', 'max:24'],
            'font_family' => ['nullable', 'string', 'max:40'],
            'font_size' => ['nullable', 'integer'],
            'line_height' => ['nullable', 'integer'],
            'margin' => ['nullable', 'integer'],
            'page_turn' => ['nullable', 'string', 'max:24'],
            'show_page_numbers' => ['nullable', 'boolean'],
            'keep_awake' => ['nullable', 'boolean'],
        ]);

        $row = $this->reader->saveSettings($user, $validated, $product);

        return response()->json(['settings' => $row->payload() + [
            'per_title' => $row->product_id !== null,
        ]]);
    }

    public function marks(Request $request, Product $product): JsonResponse
    {
        return response()->json($this->reader->marks($this->user($request), $product));
    }

    public function addMark(Request $request, Product $product): JsonResponse
    {
        $validated = $request->validate([
            'kind' => ['nullable', 'string', 'max:24'],
            'page' => ['nullable', 'integer', 'min:1'],
            'episode_id' => ['nullable', 'integer', 'min:1'],
            'locator' => ['nullable', 'string', 'max:320'],
            'quote' => ['nullable', 'string', 'max:2000'],
            'content' => ['nullable', 'string', 'max:4000'],
            'color' => ['nullable', 'string', 'max:24'],
        ]);

        $row = $this->reader->addMark($this->user($request), $product, $validated);

        return response()->json(['mark' => $row->payload()], 201);
    }

    public function updateMark(Request $request, EBookAnnotation $annotation): JsonResponse
    {
        $validated = $request->validate([
            'page' => ['nullable', 'integer', 'min:1'],
            'locator' => ['nullable', 'string', 'max:320'],
            'quote' => ['nullable', 'string', 'max:4000'],
            'content' => ['nullable', 'string', 'max:4000'],
            'color' => ['nullable', 'string', 'max:24'],
        ]);

        return response()->json([
            'mark' => $this->reader->updateMark($annotation, $this->user($request), $validated)->payload(),
        ]);
    }

    public function deleteMark(Request $request, EBookAnnotation $annotation): JsonResponse
    {
        $this->reader->deleteMark($annotation, $this->user($request));

        return response()->json(['deleted' => true, 'id' => (int) $annotation->getKey()]);
    }

    /**
     * The page a reader stopped on. Written on a timer by some clients, so it is cheap,
     * repeatable, and returns the stored row instead of asking for the shelf again.
     */
    public function progress(Request $request, Product $product): JsonResponse
    {
        $user = $this->user($request);

        return response()->json([
            'progress' => $this->progress->progressFor($user, $product),
            'library' => $this->progress->continueReading($user, 10)
                ->map(fn (array $row): array => [
                    'product_id' => (int) $row['product']->id,
                    'name' => $row['product']->name,
                    'progress' => $row['progress'],
                ])
                ->values()
                ->all(),
        ]);
    }

    public function saveProgress(Request $request, Product $product): JsonResponse
    {
        $validated = $request->validate([
            'page' => ['required', 'integer', 'min:1'],
            'page_count' => ['nullable', 'integer', 'min:1', 'max:20000'],
            'percent' => ['nullable', 'integer', 'min:0', 'max:100'],
        ]);

        $user = $this->user($request);
        $row = $this->progress->saveProgress(
            $user,
            $product,
            (int) $validated['page'],
            isset($validated['page_count']) ? (int) $validated['page_count'] : null,
        );

        return response()->json(['progress' => $row]);
    }

    public function listening(Request $request, Product $product): JsonResponse
    {
        return response()->json([
            'listening' => $this->reader->listening($this->user($request), $product),
        ]);
    }

    public function saveListening(Request $request, Product $product): JsonResponse
    {
        $validated = $request->validate([
            'file_id' => ['nullable', 'integer', 'min:1'],
            'position_seconds' => ['required', 'integer', 'min:0'],
            'duration_seconds' => ['nullable', 'integer', 'min:0'],
            'percent' => ['nullable', 'integer', 'min:0', 'max:100'],
            'completed' => ['nullable', 'boolean'],
        ]);

        $row = $this->reader->saveListening($this->user($request), $product, $validated);

        return response()->json(['listening' => $row->payload()]);
    }

    public function offline(Request $request): JsonResponse
    {
        return response()->json($this->reader->offline($this->user($request)));
    }

    public function recordOffline(Request $request, Product $product): JsonResponse
    {
        $validated = $request->validate([
            'file_id' => ['nullable', 'integer', 'min:1'],
            'kind' => ['nullable', 'string', 'max:16'],
            'bytes' => ['nullable', 'integer', 'min:0'],
            'device_label' => ['nullable', 'string', 'max:80'],
        ]);

        return response()->json(
            $this->reader->recordOffline($this->user($request), $product, $validated),
            201,
        );
    }

    public function forgetOffline(Request $request, EBookDownload $download): JsonResponse
    {
        $this->reader->forgetOffline($download, $this->user($request));

        return response()->json(['deleted' => true, 'id' => (int) $download->getKey()]);
    }

    private function user(Request $request): User
    {
        $user = $request->user();

        abort_if($user === null, 401);

        return $user;
    }

    /**
     * A per-title page set is addressed by query so one pair of endpoints serves both the
     * global preference and the exception a reader makes for a single book.
     */
    private function product(Request $request): ?Product
    {
        $id = (int) $request->input('product_id', 0);

        if ($id <= 0) {
            return null;
        }

        $product = Product::query()->find($id);

        abort_if($product === null || ! $product->isEbook(), 404);

        return $product;
    }
}
