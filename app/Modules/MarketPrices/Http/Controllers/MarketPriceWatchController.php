<?php

namespace App\Modules\MarketPrices\Http\Controllers;

use App\Modules\MarketPrices\Models\MarketPriceItem;
use App\Modules\MarketPrices\Models\MarketPriceNotifyPref;
use App\Modules\MarketPrices\Models\MarketPriceWatch;
use App\Modules\MarketPrices\Services\MarketPriceService;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The member's own price board: what they pinned, and which movements may shout.
 *
 * Kept off the public cache on purpose. `cache.public:60` stores one response per path
 * without the viewer's identity in the key, so a member's pin list cannot be served from
 * it — one member's watch list would be handed to the next.
 */
class MarketPriceWatchController extends Controller
{
    public function __construct(private readonly MarketPriceService $prices) {}

    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'region' => ['nullable', 'string', Rule::in(array_map(fn (array $row) => $row['key'], $this->prices->regions()))],
        ]);

        return response()->json($this->prices->watchList(
            $request->user(),
            $request->input('region'),
        ));
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'item' => ['required', 'string', 'exists:market_price_items,slug'],
            'notify' => ['nullable', 'boolean'],
        ]);

        $item = $this->item($validated['item']);
        $watch = $this->prices->watch($request->user(), $item, (bool) ($validated['notify'] ?? true));

        return response()->json([
            'watch' => $this->payload($watch),
            'message' => $item->name.' is on your watch list.',
        ], 201);
    }

    public function destroy(Request $request, string $item): JsonResponse
    {
        $model = $this->item($item);
        $removed = $this->prices->unwatch($request->user(), $model);

        return response()->json([
            'removed' => $removed,
            'message' => $removed > 0
                ? $model->name.' is off your watch list.'
                : $model->name.' was not pinned.',
        ]);
    }

    /**
     * Move pins into the order the member wants them.
     *
     * Full order rather than a single move: the client drags a row and sends the whole
     * visible sequence, which is idempotent and survives two devices reordering between
     * the drag and the tap.
     */
    public function order(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*' => ['required', 'string', 'max:96'],
        ]);

        // `whereIn` returns catalogue order, not the order the member just dragged the
        // rows into, so the requested sequence is walked by slug instead.
        $bySlug = MarketPriceItem::query()
            ->whereIn('slug', $validated['items'])
            ->pluck('id', 'slug');

        $updated = $this->prices->reorderWatch(
            $request->user(),
            collect($validated['items'])
                ->map(fn (string $slug) => $bySlug[$slug] ?? null)
                ->filter()
                ->values()
                ->all(),
        );

        return response()->json(['ordered' => $updated]);
    }

    public function notify(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'item' => ['required', 'string', 'exists:market_price_items,slug'],
            'notify' => ['required', 'boolean'],
        ]);

        $watch = $this->prices->setWatchNotify(
            $request->user(),
            MarketPriceItem::query()->where('slug', $validated['item'])->firstOrFail(),
            (bool) $validated['notify'],
        );

        return response()->json(['watch' => $watch === null ? null : $this->payload($watch)]);
    }

    public function prefs(Request $request): JsonResponse
    {
        return response()->json(['notify' => $this->prices->notifyPrefs($request->user())]);
    }

    public function setPrefs(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'global' => ['sometimes', 'boolean'],
            'categories' => ['sometimes', 'array', 'max:64'],
            'categories.*.key' => ['required', 'string', 'max:40', Rule::in($this->categoryKeys())],
            'categories.*.enabled' => ['required', 'boolean'],
        ]);

        if (array_key_exists('global', $validated)) {
            $this->prices->setNotifyPref(
                $request->user(),
                MarketPriceNotifyPref::SCOPE_GLOBAL,
                MarketPriceNotifyPref::GLOBAL_KEY,
                (bool) $validated['global'],
            );
        }

        foreach ($validated['categories'] ?? [] as $row) {
            $this->prices->setNotifyPref(
                $request->user(),
                MarketPriceNotifyPref::SCOPE_CATEGORY,
                (string) $row['key'],
                (bool) $row['enabled'],
            );
        }

        return response()->json(['notify' => $this->prices->notifyPrefs($request->user())]);
    }

    /**
     * @return list<string>
     */
    private function categoryKeys(): array
    {
        return $this->prices->categories()->pluck('slug')->all();
    }

    private function item(string $slug): MarketPriceItem
    {
        return MarketPriceItem::query()->where('slug', $slug)->firstOrFail();
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(mixed $watch): array
    {
        $item = $watch->item;

        return [
            'item_id' => (int) $watch->item_id,
            'notify' => (bool) $watch->notify,
            'position' => (int) $watch->position,
            'slug' => $item?->slug,
            'name' => $item?->name,
            'name_mm' => $item?->name_myanmar,
            'unit' => $item?->unit,
            'currency' => $item?->priceCurrency() ?? $this->prices->currency(),
        ];
    }
}
