<?php

namespace App\Modules\Shop\Http\Controllers;

use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Shop\Http\Resources\ProductResource;
use App\Modules\Shop\Http\Resources\VendorResource;
use App\Modules\Shop\Models\MusicPlayEvent;
use App\Modules\Shop\Models\Product;
use App\Modules\Shop\Models\ShopFollow;
use App\Modules\Shop\Models\Vendor;
use App\Modules\Shop\Services\MusicPlayService;
use App\Modules\Shop\Services\MusicTipService;
use App\Modules\Shop\Services\ProductAccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class MusicController extends Controller
{
    public function artists(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'genre' => ['nullable', 'string', 'max:60'],
            'sort' => ['nullable', Rule::in(['popular', 'newest', 'name'])],
            'page' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $limit = (int) ($validated['limit'] ?? 20);
        $page = (int) ($validated['page'] ?? 1);

        $query = Vendor::query()
            ->active()
            ->whereHas('products', fn ($query) => $this->musicProducts($query))
            ->withCount([
                'products as tracks_count' => fn ($query) => $this->musicProducts($query),
                'followers',
            ])
            ->withSum(
                ['products as total_plays' => fn ($query) => $this->musicProducts($query)],
                'play_count',
            );

        if (trim((string) ($validated['q'] ?? '')) !== '') {
            $term = '%'.addcslashes(trim($validated['q']), '%_\\').'%';
            $query->where('name', 'like', $term);
        }

        if (trim((string) ($validated['genre'] ?? '')) !== '') {
            $query->where('artist_genre', $validated['genre']);
        }

        match ($validated['sort'] ?? 'popular') {
            'newest' => $query->orderByDesc('id'),
            'name' => $query->orderBy('name'),
            default => $query->orderByDesc('total_plays')->orderByDesc('followers_count')->orderByDesc('id'),
        };

        $artists = $query
            ->offset(($page - 1) * $limit)
            ->limit($limit + 1)
            ->get();

        $hasMore = $artists->count() > $limit;
        $artists = $artists->take($limit);

        $following = $this->followingIds($request, $artists->pluck('id')->all());

        return response()->json([
            'data' => $artists
                ->map(fn (Vendor $artist): array => $this->artistCard($request, $artist, $following))
                ->values()
                ->all(),
            'page' => $page,
            'has_more' => $hasMore,
        ]);
    }

    public function artist(Request $request, Vendor $vendor): JsonResponse
    {
        if (! $vendor->isActive()) {
            abort(404);
        }

        $tracks = Product::query()
            ->where('vendor_id', $vendor->id)
            ->where('product_type', Product::TYPE_MUSIC)
            ->where('is_active', true)
            ->whereNotNull('digital_path')
            ->where('digital_path', '!=', '')
            ->with(['category', 'vendor', 'images'])
            ->get()
            ->sortBy(fn (Product $product): array => [
                strtolower((string) ($product->album_title ?: 'zzzz singles')),
                (int) ($product->track_number ?? 9999),
                -1 * (int) optional($product->release_date)->timestamp,
                $product->id,
            ])
            ->values();

        if ($tracks->isEmpty()) {
            abort(404);
        }

        $vendor->loadCount(['products' => fn ($query) => $this->musicProducts($query), 'followers']);
        $following = $this->followingIds($request, [$vendor->id]);
        $user = $request->user();
        $owned = $user === null
            ? []
            : app(ProductAccessService::class)->ownedProductIds($user, $tracks->pluck('id')->all());

        $trackRows = $tracks
            ->map(function (Product $product) use ($request, $owned): array {
                return (new ProductResource($product))->resolve($request) + [
                    'owned' => in_array($product->id, $owned, true),
                ];
            })
            ->values();

        $albums = $trackRows
            ->groupBy(fn (array $row): string => trim((string) ($row['album_title'] ?? '')) !== ''
                ? (string) $row['album_title']
                : 'Singles')
            ->map(function ($rows, string $title): array {
                $first = $rows->first();

                return [
                    'title' => $title,
                    'cover_url' => $first['images'][0]['url'] ?? ($first['image_url'] ?? null),
                    'release_date' => $rows->pluck('release_date')->filter()->max(),
                    'track_count' => $rows->count(),
                    'tracks' => $rows->values()->all(),
                ];
            })
            ->values()
            ->all();

        $monthlyListeners = (int) MusicPlayEvent::query()
            ->where('vendor_id', $vendor->id)
            ->whereNotNull('user_id')
            ->where('created_at', '>=', now()->subDays(30))
            ->distinct()
            ->count('user_id');

        return response()->json([
            'data' => [
                'artist' => (new VendorResource($vendor))->resolve($request) + [
                    'is_owner' => $request->user() !== null && (int) $vendor->user_id === (int) $request->user()->id,
                    'is_following' => in_array($vendor->id, $following, true),
                    'tracks_count' => (int) ($vendor->products_count ?? $tracks->count()),
                    'followers_count' => (int) ($vendor->followers_count ?? 0),
                    'total_plays' => (int) $tracks->sum('play_count'),
                    'monthly_listeners' => $monthlyListeners,
                    'joined_at' => optional($vendor->created_at)->toIso8601String(),
                ],
                'tracks' => $trackRows->all(),
                'albums' => $albums,
                'support' => [
                    'tips_enabled' => true,
                    'min_amount' => max(0, (int) config('atutu.music.tip_min_amount', 500)),
                    'max_amount' => max(0, (int) config('atutu.music.tip_max_amount', 500000)),
                    'fee_percent' => max(0, min(100, (int) config('atutu.music.tip_fee_percent', 5))),
                    'currency' => (string) config('atutu.shop.currency', 'MMK'),
                ],
            ],
        ]);
    }

    public function preview(Request $request, Product $product, MusicPlayService $plays): JsonResponse
    {
        $this->assertPublicTrack($product);

        $url = $plays->previewUrl($product);

        if ($url === null) {
            abort(404);
        }

        return response()->json([
            'preview_url' => $url,
            'play_count' => (int) $product->play_count,
        ]);
    }

    public function play(Request $request, Product $product, MusicPlayService $plays): JsonResponse
    {
        $validated = $request->validate([
            'kind' => ['required', Rule::in(MusicPlayEvent::KINDS)],
        ]);

        return response()->json(
            $plays->record($request, $product, $validated['kind']),
        );
    }

    public function tip(Request $request, Vendor $vendor, MusicTipService $tips): JsonResponse
    {
        $validated = $request->validate([
            'amount' => ['required', 'integer', 'min:1'],
            'message' => ['nullable', 'string', 'max:255'],
            'anonymous' => ['nullable', 'boolean'],
            'product_id' => ['nullable', 'integer', 'exists:products,id'],
        ]);

        if (! $vendor->publishesMusic()) {
            abort(404);
        }

        $tip = $tips->tip($request->user(), $vendor, $validated);

        return response()->json([
            'data' => [
                'id' => $tip->id,
                'amount' => (int) $tip->amount,
                'fee' => (int) $tip->fee,
                'net_amount' => (int) $tip->net_amount,
                'currency' => $tip->currency,
                'message' => $tip->message,
                'anonymous' => (bool) $tip->anonymous,
                'created_at' => optional($tip->created_at)->toIso8601String(),
            ],
        ], 201);
    }

    private function assertPublicTrack(Product $product): void
    {
        if (! $product->isMusic() || ! $product->is_active || ! $product->hasDigitalFile()) {
            abort(404);
        }

        if ($product->vendor !== null && ! $product->vendor->isActive()) {
            abort(404);
        }
    }

    /**
     * @param  array<int, int>  $ids
     * @return list<int>
     */
    private function followingIds(Request $request, array $ids): array
    {
        $user = $request->user();

        if ($user === null || $ids === []) {
            return [];
        }

        return ShopFollow::query()
            ->where('user_id', $user->id)
            ->whereIn('vendor_id', $ids)
            ->pluck('vendor_id')
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function artistCard(Request $request, Vendor $artist, array $following): array
    {
        return [
            'id' => $artist->id,
            'name' => $artist->name,
            'slug' => $artist->slug,
            'logo_url' => $artist->logo_url,
            'description' => $artist->description,
            'genre' => $artist->artist_genre,
            'city' => $artist->city,
            'is_verified' => (bool) $artist->is_verified,
            'tracks_count' => (int) ($artist->tracks_count ?? 0),
            'followers_count' => (int) ($artist->followers_count ?? 0),
            'total_plays' => (int) ($artist->total_plays ?? 0),
            'is_following' => in_array($artist->id, $following, true),
        ];
    }

    private function musicProducts($query): void
    {
        $query->where('product_type', Product::TYPE_MUSIC)
            ->where('is_active', true)
            ->whereNotNull('digital_path')
            ->where('digital_path', '!=', '');
    }
}
