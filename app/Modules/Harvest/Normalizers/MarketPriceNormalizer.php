<?php

declare(strict_types=1);

namespace App\Modules\Harvest\Normalizers;

use App\Modules\Harvest\Contracts\ContentNormalizer;
use App\Modules\Harvest\Models\HarvestSource;
use App\Modules\Harvest\Support\HarvestDates;
use App\Modules\Harvest\Support\HarvestDraft;
use App\Modules\Harvest\Support\HarvestReader;
use App\Modules\MarketPrices\Models\MarketPriceItem;
use Illuminate\Support\Str;

/*
 * What something costs today, at which market.
 *
 * `market_price_items` are master data — Shop products and Trade products point
 * at them — so a harvested price first has to find the item it belongs to. Only
 * when nothing matches does this propose a new one, and such a row comes with
 * less confidence and a note, because inventing a commodity is a bigger decision
 * than recording that eggs went up.
 *
 * The region has to be one the page can show. `market_prices.regions` is the list
 * the app filters and charts by; a quote for a town that is not in it would be
 * stored, approved and then never seen by anyone, which is worse than refusing it.
 */
final class MarketPriceNormalizer implements ContentNormalizer
{
    public function target(): string
    {
        return 'market_prices';
    }

    /**
     * @param  array<string, mixed>  $row
     */
    public function normalize(array $row, HarvestSource $source): ?HarvestDraft
    {
        $name = HarvestReader::text($row, ['name', 'item', 'product', 'commodity', 'goods', 'title'], 120);
        $price = HarvestReader::number($row, ['price', 'amount', 'cost', 'unit_price', 'value'], 1, 100000000);
        $sell = HarvestReader::number($row, ['sell_price', 'selling_price', 'sell', 'offer_price', 'ask'], 1, 100000000);
        $region = $this->region($row);

        if ($name === null || $price === null || $region === null) {
            return null;
        }

        $item = $this->matchItem($name);
        $recordedOn = HarvestReader::any($row, ['recorded_on', 'date', 'price_date', 'as_of'], 40);

        // A price is only a fact about a day; nothing dated into next month is worth showing.
        $maxAge = (int) config('harvest.targets.market_prices.max_age_days', 45);
        $day = $this->day($recordedOn, $maxAge);

        if ($day === null) {
            return null;
        }

        // A feed that quotes a morning and an afternoon session describes two facts, not
        // one edited twice, so the clock rides along and into the row's identity.
        $clock = $this->clock($row, $day);
        $fields = array_filter([
            'item_id' => $item?->id,
            'item_name' => $item?->name ?? Str::limit($name, 120, ''),
            'item_name_myanmar' => HarvestReader::text($row, ['name_myanmar', 'myanmar', 'mm_name'], 160),
            'item_unit' => $item?->unit ?? HarvestReader::text($row, ['unit', 'measure'], 40),
            'item_unit_myanmar' => HarvestReader::text($row, ['unit_myanmar', 'mm_unit'], 60),
            'category_name' => $item?->category?->name
                ?? HarvestReader::text($row, ['category', 'category_name', 'group'], 80),
            'create_item' => $item === null,
            'region' => $region,
            'price' => $price,
            'sell_price' => $sell,
            'recorded_on' => $day,
            'recorded_at' => $clock,
            'shop_name' => HarvestReader::text($row, ['shop_name', 'shop', 'market', 'vendor', 'seller'], 120),
            'latitude' => HarvestReader::decimal($row, ['latitude', 'lat'], -90, 90),
            'longitude' => HarvestReader::decimal($row, ['longitude', 'lng', 'lon'], -180, 180),
            'note' => HarvestReader::text($row, ['note', 'remark', 'comment'], 255),
        ], static fn (mixed $value): bool => $value !== null && $value !== '');

        $confidence = HarvestReader::completeness([
            'price' => $price,
            'item' => $item?->id ?? null,
            'region' => $region,
            'day' => $day,
            'unit' => $fields['item_unit'] ?? null,
            'shop' => $fields['shop_name'] ?? null,
            'myanmar name' => $fields['item_name_myanmar'] ?? null,
        ], 30, 95);

        // A new commodity row is master data; a reviewer should see it as such.
        if ($item === null) {
            $confidence = max(20, $confidence - 25);
        }

        $sides = $sell === null ? (string) $price : $price.' / '.$sell;

        return HarvestDraft::make(
            externalId: HarvestDraft::id('price', $item?->slug ?? $name, $region, $day, $clock === null ? '' : $clock),
            title: ($item?->name ?? $name).' · '.$sides.' Kyats'.($item?->unit ? '/'.$item->unit : ''),
            fields: $fields,
            raw: HarvestDraft::slice($row, [
                'name', 'item', 'product', 'price', 'amount', 'sell_price', 'sell', 'unit', 'region', 'city',
                'market', 'shop', 'date', 'recorded_on', 'recorded_at', 'time', 'category',
            ]),
        )->with([
            'summary' => ($item === null ? 'New commodity · ' : '').
                $sides.' Kyats'.($fields['item_unit'] ?? '').' at '.$region.', '.$day.($clock === null ? '' : ' '.$clock),
            'source_url' => HarvestReader::url($row, ['url', 'source_url', 'link']) ?? $source->url,
            'license' => null,
            'attribution' => $fields['shop_name'] ?? null,
            'confidence' => $confidence,
        ]);
    }

    /**
     * The reading's own clock, on the market day the draft is filed under.
     *
     * Feeds stamp with their server's zone, which is rarely Myanmar's; the board shows
     * every price on the Yangon clock, so the instant is converted rather than copied. A
     * clock that lands on a different day is dropped — the day column is what the history
     * window is cut by, and having the two disagree makes a row that cannot be found.
     *
     * @param  array<string, mixed>  $row
     */
    private function clock(array $row, string $day): ?string
    {
        $stated = HarvestReader::any($row, ['recorded_at', 'time', 'updated_at', 'published_at', 'timestamp'], 40);

        if ($stated === null) {
            return null;
        }

        try {
            $moment = HarvestDates::parse($stated);
        } catch (\Throwable) {
            return null;
        }

        if ($moment === null) {
            return null;
        }

        $local = $moment->timezone((string) config('market_prices.timezone', 'Asia/Yangon'));

        return $local->toDateString() === $day ? $local->format('Y-m-d H:i') : null;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function region(array $row): ?string
    {
        $stated = HarvestReader::text($row, ['region', 'city', 'town', 'location', 'area'], 60);

        if ($stated === null) {
            return null;
        }

        $want = Str::of($stated)->lower()->trim()->value();

        foreach (config('market_prices.regions', []) as $region) {
            $key = (string) ($region['key'] ?? '');
            $name = (string) ($region['name'] ?? '');

            if ($key !== '' && ($want === $key || mb_strtolower($name) === $want || Str::contains($want, mb_strtolower($name)))) {
                return $key;
            }
        }

        return null;
    }

    /**
     * Items are master data, so they are matched rather than minted. Exact name
     * first, then the Myanmar name, then the slug the source probably used.
     */
    private function matchItem(string $name): ?MarketPriceItem
    {
        $clean = trim($name);
        $slug = Str::slug($clean);

        $byName = MarketPriceItem::query()->where('is_active', true)
            ->where(static function ($query) use ($clean, $slug): void {
                $query->whereRaw('lower(name) = ?', [mb_strtolower($clean)])
                    ->orWhere('slug', '=', $slug);
            })
            ->first();

        if ($byName !== null) {
            return $byName;
        }

        return MarketPriceItem::query()->where('is_active', true)
            ->where('name_myanmar', '=', $clean)
            ->first();
    }

    /**
     * @return string|null a Y-m-d inside the window the app is willing to show
     */
    private function day(?string $value, int $maxAge): ?string
    {
        $parsed = HarvestDates::parse($value);

        if ($parsed !== null) {
            $day = $parsed->toDateString();

            return $parsed->gte(now()->subDays(max(1, $maxAge))) && $parsed->lte(now()->addDay())
                ? $day
                : null;
        }

        // Most feeds publish today's prices without dating them at all.
        return now()->toDateString();
    }
}
