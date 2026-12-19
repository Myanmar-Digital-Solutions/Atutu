<?php

declare(strict_types=1);

namespace App\Modules\Harvest\Support;

use App\Modules\Bookings\Models\BookingEvent;
use App\Modules\Dictionary\Models\DictionaryEntry;
use App\Modules\Harvest\Contracts\ContentNormalizer;
use App\Modules\Harvest\Contracts\ContentPublisher;
use App\Modules\Harvest\Normalizers\BusinessNormalizer;
use App\Modules\Harvest\Normalizers\BusRouteNormalizer;
use App\Modules\Harvest\Normalizers\DictionaryNormalizer;
use App\Modules\Harvest\Normalizers\EventNormalizer;
use App\Modules\Harvest\Normalizers\LiveMatchNormalizer;
use App\Modules\Harvest\Normalizers\MarketPriceNormalizer;
use App\Modules\Harvest\Normalizers\ShortNormalizer;
use App\Modules\Harvest\Publishers\BusinessPublisher;
use App\Modules\Harvest\Publishers\BusRoutePublisher;
use App\Modules\Harvest\Publishers\DictionaryPublisher;
use App\Modules\Harvest\Publishers\EventPublisher;
use App\Modules\Harvest\Publishers\LiveMatchPublisher;
use App\Modules\Harvest\Publishers\MarketPricePublisher;
use App\Modules\Harvest\Publishers\ShortPublisher;
use App\Modules\Live\Models\LiveMatch;
use App\Modules\MarketPrices\Models\MarketPriceQuote;
use App\Modules\MiniApps\Models\Business;
use App\Modules\MiniApps\Models\BusRoute;
use App\Modules\Shorts\Models\Short;
use InvalidArgumentException;

/*
 * What the harvester can fill, and who fills it.
 *
 * A harvested row is never written straight into a catalogue table. It becomes a
 * `harvest_items` row that an admin approves, and only approval runs the publisher
 * below. Keeping the three jobs — read (connector), shape (normalizer), write
 * (publisher) — separate is what lets a source change its format without a data
 * migration, and what keeps a wrong field from reaching a screen nobody reviewed.
 */
final class HarvestTargets
{
    public const BUSINESS = 'businesses';

    public const BUS_ROUTE = 'bus_routes';

    public const EVENT = 'events';

    public const DICTIONARY = 'dictionary';

    public const MARKET_PRICE = 'market_prices';

    public const LIVE = 'live';

    public const SHORT = 'shorts';

    /**
     * @return array<string, array{
     *     label: string,
     *     icon: string,
     *     model: class-string,
     *     normalizer: class-string,
     *     publisher: class-string,
     *     admin_route: string,
     *     preview: list<string>,
     * }>
     */
    public static function all(): array
    {
        return [
            self::BUSINESS => [
                'label' => 'Businesses',
                'icon' => 'store',
                'model' => Business::class,
                'normalizer' => BusinessNormalizer::class,
                'publisher' => BusinessPublisher::class,
                'admin_route' => 'admin.miniapps.businesses',
                'preview' => ['name', 'category', 'address', 'phone', 'opening_hours'],
            ],
            self::BUS_ROUTE => [
                'label' => 'Bus Guide',
                'icon' => 'car',
                'model' => BusRoute::class,
                'normalizer' => BusRouteNormalizer::class,
                'publisher' => BusRoutePublisher::class,
                'admin_route' => 'admin.miniapps.bus-routes',
                'preview' => ['line_number', 'origin', 'destination', 'fare', 'stops'],
            ],
            self::EVENT => [
                'label' => 'Events',
                'icon' => 'ticket',
                'model' => BookingEvent::class,
                'normalizer' => EventNormalizer::class,
                'publisher' => EventPublisher::class,
                'admin_route' => 'admin.events.index',
                'preview' => ['title', 'category', 'venue_name', 'city', 'starts_at', 'organizer_name'],
            ],
            self::DICTIONARY => [
                'label' => 'Dictionary',
                'icon' => 'translate',
                'model' => DictionaryEntry::class,
                'normalizer' => DictionaryNormalizer::class,
                'publisher' => DictionaryPublisher::class,
                'admin_route' => 'admin.dictionary.entries',
                'preview' => ['word', 'myanmar', 'definition', 'part_of_speech'],
            ],
            self::MARKET_PRICE => [
                'label' => 'Market Prices',
                'icon' => 'tag',
                'model' => MarketPriceQuote::class,
                'normalizer' => MarketPriceNormalizer::class,
                'publisher' => MarketPricePublisher::class,
                'admin_route' => 'admin.prices.quotes',
                'preview' => ['name', 'unit', 'region', 'price', 'sell_price', 'recorded_on'],
            ],
            self::LIVE => [
                'label' => 'Live',
                'icon' => 'live',
                'model' => LiveMatch::class,
                'normalizer' => LiveMatchNormalizer::class,
                'publisher' => LiveMatchPublisher::class,
                'admin_route' => 'admin.live.index',
                'preview' => ['title', 'sport', 'competition', 'starts_at', 'feed_url'],
            ],
            self::SHORT => [
                'label' => 'Shorts',
                'icon' => 'shorts',
                'model' => Short::class,
                'normalizer' => ShortNormalizer::class,
                'publisher' => ShortPublisher::class,
                'admin_route' => 'admin.shorts.index',
                'preview' => ['caption', 'topic', 'duration_seconds', 'license'],
            ],
        ];
    }

    /**
     * @return list<string>
     */
    public static function keys(): array
    {
        return array_keys(self::all());
    }

    /**
     * @return array<string, string>
     */
    public static function labels(): array
    {
        return array_map(static fn (array $target): string => $target['label'], self::all());
    }

    /**
     * @return array<string, mixed>
     */
    public static function get(string $key): array
    {
        $target = self::all()[$key] ?? null;

        if ($target === null) {
            throw new InvalidArgumentException("Unknown harvest target [{$key}].");
        }

        return $target;
    }

    public static function label(string $key): string
    {
        return self::all()[$key]['label'] ?? ucwords(str_replace('_', ' ', $key));
    }

    public static function icon(string $key): string
    {
        return self::all()[$key]['icon'] ?? 'cloud';
    }

    /**
     * Targets the platform is allowed to write to: registered and switched on.
     *
     * @return list<string>
     */
    public static function enabled(): array
    {
        return array_values(array_filter(
            self::keys(),
            static fn (string $key): bool => (bool) config("harvest.targets.{$key}.enabled", true),
        ));
    }

    public static function isEnabled(string $key): bool
    {
        return in_array($key, self::enabled(), true);
    }

    public static function normalizer(string $key): ContentNormalizer
    {
        return app(self::get($key)['normalizer']);
    }

    public static function publisher(string $key): ContentPublisher
    {
        return app(self::get($key)['publisher']);
    }
}
