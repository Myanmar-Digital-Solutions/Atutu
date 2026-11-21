<?php

namespace App\Modules\Trade\Http\Controllers;

use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Trade\Http\Resources\TradeListingResource;
use App\Modules\Trade\Models\TradeInquiry;
use App\Modules\Trade\Models\TradeListing;
use App\Modules\Trade\Models\TradeListingImage;
use App\Modules\Trade\Services\TradeService;
use App\Modules\Trade\Support\TradeImageStorage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class TradeController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'trade_type' => ['nullable', Rule::in(TradeListing::TRADE_TYPES)],
            'intent' => ['nullable', Rule::in(TradeListing::INTENTS)],
            'category' => ['nullable', Rule::in(TradeListing::CATEGORIES)],
            'location' => ['nullable', 'string', 'max:120'],
            'min_price' => ['nullable', 'integer', 'min:0'],
            'max_price' => ['nullable', 'integer', 'min:0'],
            'featured' => ['nullable', 'boolean'],
            'sort' => ['nullable', Rule::in(['newest', 'price_low', 'price_high', 'ending', 'popular'])],
            'before_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = TradeListing::query()
            ->visible()
            ->with(['seller', 'images'])
            ->withCount('inquiries');

        if (isset($validated['q']) && trim($validated['q']) !== '') {
            $term = '%'.addcslashes(trim($validated['q']), '%_\\').'%';
            $query->where(function (Builder $query) use ($term): void {
                $query->where('title', 'like', $term)
                    ->orWhere('description', 'like', $term)
                    ->orWhere('location', 'like', $term);
            });
        }

        if (isset($validated['trade_type'])) {
            $query->where('trade_type', $validated['trade_type']);
        }

        if (isset($validated['intent'])) {
            $query->where('intent', $validated['intent']);
        }

        if (isset($validated['category'])) {
            $query->where('category', $validated['category']);
        }

        if (isset($validated['location']) && trim($validated['location']) !== '') {
            $query->where('location', 'like', '%'.addcslashes(trim($validated['location']), '%_\\').'%');
        }

        if (isset($validated['min_price'])) {
            $query->where('price', '>=', (int) $validated['min_price']);
        }

        if (isset($validated['max_price'])) {
            $query->where('price', '<=', (int) $validated['max_price']);
        }

        if (array_key_exists('featured', $validated)) {
            $query->where('is_featured', filter_var($validated['featured'], FILTER_VALIDATE_BOOLEAN));
        }

        if (isset($validated['before_id'])) {
            $query->where('id', '<', (int) $validated['before_id']);
        }

        $limit = (int) ($validated['limit'] ?? config('atutu.trades.list_limit', 30));

        $query->orderByDesc('is_featured');

        match ($validated['sort'] ?? 'newest') {
            'price_low' => $query->reorder()->orderByRaw('price IS NULL')->orderBy('price')->latest('id'),
            'price_high' => $query->reorder()->orderByRaw('price IS NULL')->orderByDesc('price')->latest('id'),
            'ending' => $query->reorder()->orderByRaw('expires_at IS NULL')->orderBy('expires_at'),
            'popular' => $query->orderByDesc('views_count')->latest('id'),
            default => $query->latest('id'),
        };

        $listings = $query->limit($limit + 1)->get();
        $hasMore = $listings->count() > $limit;

        return response()->json([
            'data' => $listings
                ->take($limit)
                ->map(fn (TradeListing $listing) => (new TradeListingResource($listing))->resolve($request))
                ->values()
                ->all(),
            'has_more' => $hasMore,
        ]);
    }

    public function meta(TradeService $service): JsonResponse
    {
        return response()->json([
            'data' => [
                'currency' => $service->currency(),
                'default_expiry_days' => $service->defaultExpiryDays(),
                'max_expiry_days' => $service->maxExpiryDays(),
                'max_images' => $service->maxImages(),
                'image_max_kb' => $service->imageMaxKb(),
                'trade_types' => array_map(
                    fn (string $type) => ['value' => $type, 'label' => Str::headline($type)],
                    TradeListing::TRADE_TYPES,
                ),
                'intents' => array_map(
                    fn (string $intent) => ['value' => $intent, 'label' => Str::headline($intent)],
                    TradeListing::INTENTS,
                ),
                'categories' => array_map(
                    fn (string $category) => ['value' => $category, 'label' => Str::headline($category)],
                    TradeListing::CATEGORIES,
                ),
                'statuses' => TradeListing::STATUSES,
                'inquiry_statuses' => TradeInquiry::STATUSES,
            ],
        ]);
    }

    public function mine(Request $request): JsonResponse
    {
        $listings = TradeListing::query()
            ->where('user_id', $request->user()->id)
            ->with(['seller', 'images'])
            ->withCount('inquiries')
            ->latest('id')
            ->get();

        return response()->json([
            'data' => $listings
                ->map(fn (TradeListing $listing) => (new TradeListingResource($listing))->resolve($request))
                ->all(),
        ]);
    }

    public function show(Request $request, TradeListing $trade, TradeService $service): JsonResponse
    {
        $viewer = $request->user();

        abort_if(! $trade->isOpen() && ! $trade->isOwnedBy($viewer), 404);

        $service->touchViews($trade, $viewer);

        $trade->load([
            'seller',
            'images',
            'inquiries' => fn ($query) => $query->where('user_id', $viewer->id),
        ])->loadCount('inquiries');

        return response()->json([
            'data' => (new TradeListingResource($trade))->resolve($request),
        ]);
    }

    public function store(Request $request, TradeService $service): JsonResponse
    {
        $validated = $request->validate($this->rules($service));

        $listing = $service->create($request->user(), $validated);
        $listing->load('images');

        return response()->json([
            'data' => (new TradeListingResource($listing))->resolve($request),
        ], 201);
    }

    public function update(Request $request, TradeListing $trade, TradeService $service): JsonResponse
    {
        $this->assertOwner($request, $trade);

        $validated = $request->validate($this->rules($service, $trade, partial: true));

        $listing = $service->update($trade, $validated);
        $listing->load('images');

        return response()->json([
            'data' => (new TradeListingResource($listing))->resolve($request),
        ]);
    }

    public function close(Request $request, TradeListing $trade, TradeService $service): JsonResponse
    {
        $this->assertOwner($request, $trade);

        $listing = $service->close($trade);
        $listing->load('images');

        return response()->json([
            'data' => (new TradeListingResource($listing))->resolve($request),
        ]);
    }

    public function destroy(
        Request $request,
        TradeListing $trade,
        TradeImageStorage $storage,
    ): JsonResponse {
        $this->assertOwner($request, $trade);

        foreach ($trade->images()->get() as $image) {
            $storage->delete($image->path);
        }

        $trade->delete();

        return response()->json(null, 204);
    }

    public function uploadImages(
        Request $request,
        TradeListing $trade,
        TradeService $service,
        TradeImageStorage $storage,
    ): JsonResponse {
        $this->assertOwner($request, $trade);

        $existing = $trade->images()->count();
        $remaining = $service->maxImages() - $existing;

        if ($remaining <= 0) {
            throw ValidationException::withMessages([
                'images' => ['This listing already has the maximum number of photos.'],
            ]);
        }

        $request->validate([
            'images' => ['required', 'array', 'min:1', 'max:'.$remaining],
            'images.*' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:'.$service->imageMaxKb()],
        ]);

        $position = (int) $trade->images()->max('position');

        foreach ($request->file('images', []) as $file) {
            $position++;
            $path = $storage->store($file, $trade);

            TradeListingImage::query()->create([
                'trade_listing_id' => $trade->id,
                'path' => $path,
                'position' => $position,
            ]);
        }

        $trade->refresh()->load(['seller', 'images']);

        return response()->json([
            'data' => (new TradeListingResource($trade))->resolve($request),
        ]);
    }

    public function destroyImage(
        Request $request,
        TradeListing $trade,
        int $image,
        TradeImageStorage $storage,
    ): JsonResponse {
        $this->assertOwner($request, $trade);

        $record = TradeListingImage::query()
            ->where('trade_listing_id', $trade->id)
            ->findOrFail($image);

        $storage->delete($record->path);
        $record->delete();

        return response()->json(null, 204);
    }

    private function assertOwner(Request $request, TradeListing $trade): void
    {
        abort_unless($trade->isOwnedBy($request->user()), 403);
    }

    /**
     * @return array<string, list<mixed>>
     */
    private function rules(TradeService $service, ?TradeListing $listing = null, bool $partial = false): array
    {
        $required = $partial ? 'sometimes' : 'required';

        return [
            'title' => [$required, 'string', 'max:180'],
            'trade_type' => [$required, Rule::in(TradeListing::TRADE_TYPES)],
            'intent' => [$required, Rule::in(TradeListing::INTENTS)],
            'category' => [$required, Rule::in(TradeListing::CATEGORIES)],
            'description' => ['nullable', 'string', 'max:10000'],
            'quantity' => ['nullable', 'integer', 'min:1', 'max:1000000000'],
            'unit' => ['nullable', 'string', 'max:30'],
            'price' => ['nullable', 'integer', 'min:0', 'max:1000000000000'],
            'currency' => ['nullable', 'string', 'size:3'],
            'min_order' => ['nullable', 'integer', 'min:1', 'max:1000000000'],
            'location' => ['nullable', 'string', 'max:120'],
            'contact_phone' => ['nullable', 'string', 'max:40'],
            'contact_email' => ['nullable', 'email', 'max:160'],
            'image_url' => ['nullable', 'url', 'max:500'],
            'expires_in_days' => ['nullable', 'integer', 'min:1', 'max:'.$service->maxExpiryDays()],
        ] + ($partial ? [
            'status' => ['sometimes', Rule::in([TradeListing::STATUS_ACTIVE, TradeListing::STATUS_PAUSED])],
        ] : []);
    }
}
