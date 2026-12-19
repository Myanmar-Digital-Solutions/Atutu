<?php

declare(strict_types=1);

namespace App\Modules\MarketPrices\Console\Commands;

use App\Modules\MarketPrices\Models\MarketPriceItem;
use App\Modules\MarketPrices\Models\MarketPriceQuote;
use App\Modules\MarketPrices\Services\MarketPriceService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/*
 * World gold, computed instead of reported.
 *
 * Nobody in Yangon quotes the London spot; they quote what gold costs in kyat, and what
 * it costs in kyat is the world price in dollars times the dollar price in kyat, cut to a
 * weight a jeweller uses. Doing that multiplication on the server rather than in each
 * client is the whole point: the chart, the alert fan-out and the offline copy of the
 * board all read one row, so a phone and the admin desk cannot disagree about gold.
 *
 * The derivation is keyed to the readings it used. Re-running the command after a feed
 * that has not published anything new changes nothing, and when the spot or the dollar
 * does move, a second row for the same day appears — which is exactly what makes the
 * board's "since the previous update" meaningful at four in the afternoon.
 */
class PricesDeriveGold extends Command
{
    protected $signature = 'prices:derive
        {--region= : The region to write the derived rows for; defaults to the configured market region.}
        {--dry-run : Report what would be written without writing it.}';

    protected $description = 'Compute the world gold rows from the spot ounce and the dollar rate';

    public function handle(MarketPriceService $prices): int
    {
        $config = (array) config('market_prices.derivation', []);

        if (! ($config['enabled'] ?? true)) {
            $this->components->warn('Gold derivation is switched off (ATUTU_MARKET_PRICES_DERIVE_GOLD).');

            return self::SUCCESS;
        }

        $region = $prices->resolveRegion($this->option('region'));
        $weights = $prices->weights();
        $ounce = (float) ($weights['gram_per_troy_ounce'] ?? 31.1034768);
        $spot = $this->reading((string) ($config['spot_item'] ?? 'gold-spot-usd'), $region);
        $dollar = $this->reading((string) ($config['usd_item'] ?? 'usd'), $region);

        if ($spot === null || $dollar === null) {
            $this->components->error(sprintf(
                'Cannot derive gold: %s.',
                trim(implode(' and ', array_filter([
                    $spot === null ? 'no approved reading for '.($config['spot_item'] ?? 'gold-spot-usd') : null,
                    $dollar === null ? 'no approved reading for '.($config['usd_item'] ?? 'usd') : null,
                ]))),
            ));

            return self::FAILURE;
        }

        // A dealer sells dollars dearer than it buys them, and a jeweller's kyat price
        // follows the rate they would actually pay, so the sell side wins when it exists.
        $rate = (float) ($dollar['quote']->sell_price ?: $dollar['quote']->price);

        if ($rate <= 0) {
            $this->components->error('The dollar reading is zero, which would derive a gold price of zero.');

            return self::FAILURE;
        }

        $spotUsd = (float) $spot['quote']->price;
        $dryRun = (bool) $this->option('dry-run');
        $written = 0;

        foreach ((array) ($config['targets'] ?? []) as $slug => $target) {
            $item = MarketPriceItem::query()->where('slug', $slug)->first();

            if ($item === null) {
                $this->components->warn("Derived item '{$slug}' is not in the catalogue; skipping.");

                continue;
            }

            $grams = is_string($target['grams'] ?? null)
                ? (float) ($weights[$target['grams']] ?? 0)
                : (float) ($target['grams'] ?? 0);

            if ($grams <= 0) {
                $this->components->warn("Derived item '{$slug}' has no usable weight; skipping.");

                continue;
            }

            $value = (int) round($spotUsd * $rate * $grams / $ounce);
            $origin = 'spot:'.$spot['quote']->id.' usd:'.$dollar['quote']->id;

            if ($this->alreadyDerived($item, $region, $origin)) {
                $this->components->info("{$slug}: {$value} unchanged.");

                continue;
            }

            $this->line(sprintf(
                '%s: %s = %s USD/oz x %s MMK/USD x %s g / %s g',
                $slug,
                number_format($value),
                number_format($spotUsd, 2),
                number_format($rate, 2),
                rtrim(rtrim(number_format($grams, 4, '.', ''), '0'), '.'),
                rtrim(rtrim(number_format($ounce, 4, '.', ''), '0'), '.'),
            ));

            if ($dryRun) {
                continue;
            }

            $prices->recordQuote([
                'item_id' => $item->id,
                'region' => $region,
                'price' => $value,
                'source' => MarketPriceQuote::SOURCE_DERIVED,
                'note' => $origin,
                'recorded_at' => CarbonImmutable::now($prices->timezone()),
            ]);

            $written++;
        }

        if ($dryRun) {
            $this->components->info('Dry run: nothing was written.');

            return self::SUCCESS;
        }

        $this->components->info($written === 0
            ? 'World gold was already up to date.'
            : 'Wrote '.$written.' derived '.Str::plural('row', $written).'.');

        return self::SUCCESS;
    }

    /**
     * The newest reading of an item, with the row kept so its id can be cited.
     *
     * @return array{item: MarketPriceItem, quote: MarketPriceQuote}|null
     */
    private function reading(string $slug, string $region): ?array
    {
        $item = MarketPriceItem::query()->where('slug', $slug)->first();

        if ($item === null) {
            return null;
        }

        $quote = MarketPriceQuote::query()
            ->approved()
            ->where('item_id', $item->id)
            ->where('region', $region)
            ->orderByRaw('coalesce(recorded_at, recorded_on) desc')
            ->orderByDesc('id')
            ->first();

        return $quote === null ? null : ['item' => $item, 'quote' => $quote];
    }

    private function alreadyDerived(MarketPriceItem $item, string $region, string $origin): bool
    {
        return MarketPriceQuote::query()
            ->where('item_id', $item->id)
            ->where('region', $region)
            ->where('source', MarketPriceQuote::SOURCE_DERIVED)
            ->where('note', $origin)
            ->whereDate('recorded_on', CarbonImmutable::today($this->timezone()))
            ->exists();
    }

    private function timezone(): string
    {
        return (string) config('market_prices.timezone', 'Asia/Yangon');
    }
}
