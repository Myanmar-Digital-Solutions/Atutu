<?php

declare(strict_types=1);

namespace App\Modules\MarketPrices\Console\Commands;

use App\Modules\Harvest\Models\HarvestSource;
use App\Modules\Harvest\Services\HarvestRunner;
use App\Modules\Harvest\Support\HarvestTargets;
use Illuminate\Console\Command;

/*
 * An outside price feed, read through the door the platform already has.
 *
 * This command deliberately owns no fetching and no deciding. The configured URL is
 * registered as an ordinary harvest source, so the feed runs under the same host
 * allowlist, the same row normalizer, and — most importantly — the same approval desk as
 * every other source. A price that arrives from somewhere else becomes a proposal a
 * person reads, not a number that lands on the board because a socket opened.
 *
 * With no URL set, the command says so and leaves. Atutu's price board is meant to work
 * from admin entries and community reports alone.
 */
class PricesPullFeed extends Command
{
    private const SLUG = 'market-price-feed';

    protected $signature = 'prices:feed
        {--dry-run : Report what the feed offers without queueing it for review.}';

    protected $description = 'Read the configured external price feed into the harvest review queue';

    public function handle(HarvestRunner $runner): int
    {
        $feed = (array) config('market_prices.feed');
        $url = trim((string) ($feed['url'] ?? ''));

        if (! ($feed['enabled'] ?? false) || $url === '') {
            $this->components->info(
                'No external price feed is configured. The board runs on admin entries and community reports.',
            );

            return self::SUCCESS;
        }

        $host = (string) parse_url($url, PHP_URL_HOST);

        // One allowlist governs every socket the platform opens, so a feed nobody named
        // is never fetched — even by a command that was pointed at it.
        if ($host === '' || ! in_array($host, array_map('strval', (array) config('harvest.hosts', [])), true)) {
            $this->components->error($host === ''
                ? 'ATUTU_MARKET_PRICES_FEED_URL is not a URL this command can read.'
                : $host.' is not an allowed harvest host. Add it to ATUTU_HARVEST_HOSTS first.');

            return self::FAILURE;
        }

        $source = $this->source($url, $host, trim((string) ($feed['key'] ?? '')));
        $run = $runner->run($source, (bool) $this->option('dry-run'));
        $counts = (array) $run->counts;

        $this->line(sprintf(
            'Feed read: %s rows offered, %s queued for review, %s already there, %s unusable.',
            number_format((int) ($counts['fetched'] ?? 0)),
            number_format((int) ($counts['queued'] ?? 0)),
            number_format((int) ($counts['unchanged'] ?? 0)),
            number_format((int) ($counts['unreadable'] ?? 0)),
        ));

        if (! $run->succeeded() && filled($run->error)) {
            $this->components->error((string) $run->error);
        }

        return $run->succeeded() ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Register the feed as a source, keeping whatever an operator already set on it.
     *
     * Only the coordinates the environment names are written: review policy and per-run
     * budget belong to the source, so a desk that tuned them keeps them across runs.
     */
    private function source(string $url, string $host, string $key): HarvestSource
    {
        $existing = HarvestSource::query()->where('slug', self::SLUG)->first();

        return HarvestSource::query()->updateOrCreate(
            ['slug' => self::SLUG],
            array_filter([
                'name' => $existing?->name ?? 'Market price feed',
                'target' => HarvestTargets::MARKET_PRICE,
                'kind' => HarvestSource::KIND_JSON,
                'url' => $url,
                'hosts' => [$host],
                'params' => array_filter([
                    'query' => $key === '' ? null : [$this->keyParam($url) => $key],
                    'path' => $existing?->params['path'] ?? null,
                    'id' => $existing?->params['id'] ?? null,
                ]),
                'on_change' => $existing?->on_change ?? HarvestSource::ON_CHANGE_APPROVE,
                'review_required' => $existing?->review_required
                    ?? (bool) config('harvest.review_required', true),
                'max_items' => $existing?->max_items ?? (int) config('harvest.max_items_per_run', 120),
                'schedule' => $existing?->schedule ?? HarvestSource::SCHEDULE_HOURLY,
                'enabled' => $existing?->enabled ?? true,
            ], static fn (mixed $value): bool => $value !== null && $value !== []),
        );
    }

    /**
     * The parameter a keyed feed expects, read off its own query string when it shows one.
     */
    private function keyParam(string $url): string
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        foreach ($query as $name => $value) {
            if ($value === '' && in_array(strtolower((string) $name), ['apikey', 'api_key', 'key', 'token'], true)) {
                return (string) $name;
            }
        }

        return 'apikey';
    }
}
