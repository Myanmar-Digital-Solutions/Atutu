<?php

namespace App\Modules\MarketPrices\Http\Controllers;

use App\Modules\MarketPrices\Models\MarketPriceItem;
use App\Modules\MarketPrices\Models\MarketPriceQuote;
use App\Modules\MarketPrices\Services\MarketPriceService;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class MarketPriceReportController extends Controller
{
    public function __construct(private readonly MarketPriceService $prices) {}

    public function index(Request $request): JsonResponse
    {
        $quotes = MarketPriceQuote::query()
            ->where('submitted_by', $request->user()->id)
            ->with('item.category')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(100)
            ->withQueryString();

        return response()->json([
            'data' => $quotes->getCollection()->map(fn (MarketPriceQuote $quote) => $this->payload($quote))->all(),
            'meta' => [
                'total' => $quotes->total(),
                'page' => $quotes->currentPage(),
                'limit' => $quotes->perPage(),
                'returned' => $quotes->count(),
                'has_more' => $quotes->hasMorePages(),
            ],
        ]);
    }

    public function store(Request $request, string $item): JsonResponse
    {
        $policy = $this->prices->policy();

        $validated = $request->validate([
            'price' => ['required', 'integer', 'min:'.$policy['report_min'], 'max:'.$policy['report_max']],
            'region' => ['required', 'string', Rule::in(array_map(fn (array $row) => $row['key'], $this->prices->regions()))],
            'shop_name' => ['nullable', 'string', 'max:120'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90', 'required_with:longitude'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180', 'required_with:latitude'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        $model = MarketPriceItem::query()->active()->where('slug', $item)->firstOrFail();
        $quote = $this->prices->submitReport($request->user(), $model, $validated);

        return response()->json([
            'report' => $this->payload($quote),
            'message' => $quote->status === MarketPriceQuote::STATUS_APPROVED
                ? 'Thanks — your price is live.'
                : 'Thanks — your price was sent for review.',
        ], 201);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(MarketPriceQuote $quote): array
    {
        $item = $quote->item;
        $category = $item?->category;

        return [
            'id' => $quote->id,
            'price' => (int) $quote->price,
            'currency' => $this->prices->currency(),
            'region' => $quote->region,
            'shop_name' => $quote->shop_name,
            'latitude' => $quote->latitude === null ? null : (float) $quote->latitude,
            'longitude' => $quote->longitude === null ? null : (float) $quote->longitude,
            'source' => $quote->source,
            'source_label' => $quote->sourceLabel(),
            'status' => $quote->status,
            'note' => $quote->note,
            'rejection_reason' => $quote->rejection_reason,
            'recorded_on' => $quote->recorded_on?->toDateString(),
            'created_at' => $quote->created_at?->toIso8601String(),
            'item' => $item === null ? null : [
                'id' => $item->id,
                'slug' => $item->slug,
                'name' => $item->name,
                'name_mm' => $item->name_myanmar,
                'unit' => $item->unit,
                'unit_mm' => $item->unit_myanmar,
                'image_url' => $item->image_url,
                'category' => $category === null ? null : [
                    'key' => $category->slug,
                    'label' => $category->name,
                    'label_mm' => $category->name_myanmar,
                ],
            ],
        ];
    }
}
