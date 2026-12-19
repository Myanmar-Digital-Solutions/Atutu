<?php

namespace App\Modules\EBooks\Http\Controllers;

use App\Modules\EBooks\Models\EBookEpisode;
use App\Modules\EBooks\Models\EBookSeries;
use App\Modules\EBooks\Services\EBookSeriesService;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Shop\Models\Product;
use App\Modules\Users\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The serial half of the shelf — chapter novels, magazines and cartoons — browsed, opened,
 * followed, and read one part at a time.
 *
 * A run's own product page needs the episode list too, so `forProduct` hands the same payload
 * to a title opened from search rather than making the client discover the series id first.
 *
 * Browsing and reading a free chapter work without a token; following, muting and marking a
 * chapter read belong to a member.
 */
class EBookSeriesController extends Controller
{
    public function __construct(private readonly EBookSeriesService $series) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'kind' => ['nullable', 'string', 'max:16'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:60'],
            'offset' => ['nullable', 'integer', 'min:0'],
        ]);

        $kind = (string) ($validated['kind'] ?? EBookSeries::KIND_SERIES);

        if (! in_array($kind, EBookSeries::KINDS, true)) {
            $kind = EBookSeries::KIND_SERIES;
        }

        return response()->json([
            'kind' => $kind,
            'data' => $this->series->browse(
                $kind,
                (int) ($validated['limit'] ?? 24),
                (int) ($validated['offset'] ?? 0),
            ),
        ]);
    }

    public function show(Request $request, EBookSeries $series): JsonResponse
    {
        return response()->json($this->series->show(
            $series,
            $request->user(),
            (int) $request->input('limit', config('atutu.ebooks.series.episodes_per_page', 30)),
        ));
    }

    public function forProduct(Request $request, Product $product): JsonResponse
    {
        $series = EBookSeries::query()->where('product_id', $product->id)->first();

        abort_if($series === null, 404);

        return response()->json($this->series->show($series, $request->user()));
    }

    public function episode(Request $request, EBookEpisode $episode): JsonResponse
    {
        // A chapter written tonight is not a preview: until its hour arrives it is not on the
        // shelf for anybody, so a leaked or guessed id answers the same way a missing one does.
        abort_unless($episode->isPublished(), 404);

        return response()->json($this->series->episode($episode, $request->user()));
    }

    public function follow(Request $request, EBookSeries $series): JsonResponse
    {
        return response()->json($this->series->follow($series, $this->user($request)));
    }

    public function unfollow(Request $request, EBookSeries $series): JsonResponse
    {
        return response()->json($this->series->unfollow($series, $this->user($request)));
    }

    public function mute(Request $request, EBookSeries $series): JsonResponse
    {
        $request->validate(['muted' => ['nullable', 'boolean']]);

        return response()->json($this->series->mute(
            $series,
            $this->user($request),
            $request->has('muted') ? $request->boolean('muted') : true,
        ));
    }

    /**
     * Opening a chapter counts as reading it, which is why this returns the new position: the
     * client taps once and the badge is already corrected for tomorrow.
     */
    public function read(Request $request, EBookEpisode $episode): JsonResponse
    {
        return response()->json($this->series->read($episode, $this->user($request)));
    }

    public function updates(Request $request): JsonResponse
    {
        $validated = $request->validate(['limit' => ['nullable', 'integer', 'min:1', 'max:60']]);

        return response()->json([
            'data' => $this->series->updates($this->user($request), (int) ($validated['limit'] ?? 30)),
        ]);
    }

    private function user(Request $request): User
    {
        $user = $request->user();

        abort_if($user === null, 401);

        return $user;
    }
}
