<?php

namespace App\Modules\MarketPrices\Platform;

use App\Modules\MarketPrices\Models\MarketPriceItem;
use App\Modules\MarketPrices\Models\MarketPriceQuote;
use App\Modules\MarketPrices\Services\MarketPriceService;
use App\Modules\MiniApps\Platform\CapabilityRequest;
use App\Modules\MiniApps\Platform\CapabilityResult;
use App\Modules\MiniApps\Platform\Contracts\CapabilityHandler;

/**
 * Prices one market item, the way the crowd has been reporting it.
 *
 * Shops, promotions and delivery all need "what does this cost around here" without
 * learning the quote table; the region is resolved by the service so a caller can
 * pass nothing and still get the member's own market.
 */
final class QuoteMarketPrice implements CapabilityHandler
{
    public function __construct(private readonly MarketPriceService $prices) {}

    public function capability(): string
    {
        return 'market-prices.quote';
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'item_id' => ['required_without:slug', 'nullable', 'integer', 'min:1'],
            'slug' => ['required_without:item_id', 'nullable', 'string', 'max:120'],
            'region' => ['nullable', 'string', 'max:60'],
        ];
    }

    public function handle(CapabilityRequest $request): CapabilityResult
    {
        $items = MarketPriceItem::query();

        $item = $request->has('item_id')
            ? (clone $items)->find((int) $request->required('item_id'))
            : $items->where('slug', $request->required('slug'))->first();

        if ($item === null) {
            return CapabilityResult::failed('No such market item.', 404);
        }

        $region = $this->prices->resolveRegion($request->string('region'));

        $quotes = MarketPriceQuote::query()
            ->where('item_id', $item->id)
            ->where('region', $region)
            ->where('status', MarketPriceQuote::STATUS_APPROVED)
            ->latest('recorded_on')
            ->limit(5)
            ->get();

        if ($quotes->isEmpty()) {
            return CapabilityResult::ok([
                'item_id' => $item->id,
                'name' => $item->name,
                'region' => $region,
                'price' => null,
                'samples' => 0,
            ], 'No approved quotes in this region yet.');
        }

        $prices = $quotes->map(fn (MarketPriceQuote $quote): int => (int) $quote->price);

        return CapabilityResult::ok([
            'item_id' => $item->id,
            'name' => $item->name,
            'unit' => $item->unit ?? null,
            'region' => $region,
            'currency' => $this->prices->currency(),
            'price' => (int) round($prices->avg()),
            'lowest' => (int) $prices->min(),
            'highest' => (int) $prices->max(),
            'samples' => $quotes->count(),
            'recorded_on' => $quotes->first()->recorded_on,
        ], 'Market price quoted.');
    }
}
