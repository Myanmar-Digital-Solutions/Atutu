<?php

namespace Database\Seeders;

use App\Modules\Harvest\Models\HarvestSource;
use Illuminate\Database\Seeder;

/**
 * The sources the platform can read without anybody typing.
 *
 * These are the open datasets that already publish what Atutu needs: OpenStreetMap
 * for a shop's address and phone, Wiktionary for a gloss, Wikimedia Commons for a
 * licensed clip. Each row is a description of a fetch an operator can read, pause
 * or delete in the admin console — seeding one is a suggestion about where to look,
 * never a decision about what a member sees, because nothing here is public until an
 * approval writes it.
 *
 * A source that already exists is left exactly as it is: an operator's edits to a
 * query or a host list are the more recent fact, and a re-seed must not overwrite
 * them.
 */
class HarvestSourceSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            return;
        }

        foreach ($this->sources() as $source) {
            if (HarvestSource::query()->where('slug', $source['slug'])->exists()) {
                continue;
            }

            HarvestSource::create($source);
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function sources(): array
    {
        $myanmar = 'area["ISO3166-1"="MM"][admin_level=2]->.country;';

        return [
            [
                'slug' => 'osm-yangon-shops-and-services',
                'name' => 'OpenStreetMap · Yangon shops and services',
                'target' => 'businesses',
                'kind' => HarvestSource::KIND_OVERPASS,
                'query' => '[out:json][timeout:60];'."\n"
                    .$myanmar."\n"
                    .'area["name:en"="Yangon Region"](area.country)->.city;'."\n"
                    .'('."\n"
                    .'  nwr["amenity"~"^(restaurant|cafe|pharmacy|clinic|bank|fuel)$"]["name"](area.city);'."\n"
                    .'  nwr["shop"~"^(supermarket|convenience|bakery|hardware|beauty)$"]["name"](area.city);'."\n"
                    .');'."\n"
                    .'out center 120;',
                'on_change' => HarvestSource::ON_CHANGE_APPROVE,
                'review_required' => true,
                'max_items' => 100,
                'schedule' => HarvestSource::SCHEDULE_WEEKLY,
                'enabled' => true,
                'notes' => 'OpenStreetMap data is licensed ODbL; an approved row keeps the osm.org link and that credit.',
            ],
            [
                'slug' => 'osm-mandalay-shops-and-services',
                'name' => 'OpenStreetMap · Mandalay shops and services',
                'target' => 'businesses',
                'kind' => HarvestSource::KIND_OVERPASS,
                'query' => '[out:json][timeout:60];'."\n"
                    .$myanmar."\n"
                    .'area["name:en"="Mandalay Region"](area.country)->.city;'."\n"
                    .'('."\n"
                    .'  nwr["amenity"~"^(restaurant|cafe|pharmacy|clinic|bank)$"]["name"](area.city);'."\n"
                    .'  nwr["shop"~"^(supermarket|convenience|bakery)$"]["name"](area.city);'."\n"
                    .');'."\n"
                    .'out center 100;',
                'on_change' => HarvestSource::ON_CHANGE_APPROVE,
                'review_required' => true,
                'max_items' => 80,
                'schedule' => HarvestSource::SCHEDULE_WEEKLY,
                'enabled' => true,
                'notes' => 'Same shape as the Yangon source; a second city is configuration, not code.',
            ],
            [
                'slug' => 'osm-yangon-bus-routes',
                'name' => 'OpenStreetMap · bus routes around Yangon',
                'target' => 'bus_routes',
                'kind' => HarvestSource::KIND_OVERPASS,
                'query' => '[out:json][timeout:60];'."\n"
                    .$myanmar."\n"
                    .'area["name:en"="Yangon Region"](area.country)->.city;'."\n"
                    .'relation["route"="bus"](area.city);'."\n"
                    .'out center 100;',
                'on_change' => HarvestSource::ON_CHANGE_APPROVE,
                'review_required' => true,
                'max_items' => 80,
                'schedule' => HarvestSource::SCHEDULE_WEEKLY,
                'enabled' => true,
                'notes' => 'Route relations give ref, from and to. A fare is never in OSM, so the YBS fare table still comes from the Bus Guide screens.',
            ],
            [
                'slug' => 'wiktionary-myanmar-words',
                'name' => 'Wiktionary · Myanmar-derived English words',
                'target' => 'dictionary',
                'kind' => HarvestSource::KIND_WIKTIONARY,
                'params' => [
                    'words' => ['thanaka', 'longyi', 'mohinga', 'laputan', 'sayadaw', 'hti'],
                    'limit' => 12,
                ],
                'on_change' => HarvestSource::ON_CHANGE_APPROVE,
                'review_required' => true,
                'max_items' => 12,
                'schedule' => HarvestSource::SCHEDULE_WEEKLY,
                'enabled' => true,
                'notes' => 'CC BY-SA 4.0. The Myanmar gloss is the part a dictionary feed does not supply, so the assistant shapes it and the row is flagged for a closer look.',
            ],
            [
                'slug' => 'commons-myanmar-landscape-video',
                'name' => 'Wikimedia Commons · licensed clips of Myanmar',
                'target' => 'shorts',
                'kind' => HarvestSource::KIND_COMMONS,
                'params' => ['search' => 'Inle Lake boat video', 'limit' => 8],
                'on_change' => HarvestSource::ON_CHANGE_IGNORE,
                'review_required' => true,
                'max_items' => 8,
                'schedule' => HarvestSource::SCHEDULE_WEEKLY,
                // Only worth enabling once a curator owns the clips: `shorts.user_id`
                // is not nullable, and a clip has no author without one.
                'enabled' => false,
                'notes' => 'Set harvest.curator_user_id (or the harvest settings page) before enabling. Files are copied only when their licence permits it and the clip is under the size cap.',
            ],
            [
                'slug' => 'sample-market-price-table',
                'name' => 'Sample · market price table read from a file',
                'target' => 'market_prices',
                'kind' => HarvestSource::KIND_FILE,
                'query' => 'storage/app/harvest/market-prices-sample.json',
                'on_change' => HarvestSource::ON_CHANGE_APPROVE,
                'review_required' => true,
                'max_items' => 20,
                'schedule' => HarvestSource::SCHEDULE_WEEKLY,
                'enabled' => false,
                'notes' => 'An example of the file shape: a partner export or a typed fare table enters the same queue as a live feed. Delete it once a real price source is registered.',
            ],
        ];
    }
}
