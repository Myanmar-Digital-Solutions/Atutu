<?php

declare(strict_types=1);

namespace App\Modules\Harvest\Support;

use App\Modules\Bookings\Models\BookingEvent;
use App\Modules\Live\Models\LiveMatch;
use App\Modules\MiniApps\Models\Business;

/*
 * Naming a thing the way this platform's own picklists name it.
 *
 * Every catalogue here is filtered by a fixed set of categories, and a harvested
 * row that says `fast_food` or `live music` would drop out of every filter bar in
 * the app. These mappers read what a source says and answer with a value the
 * target accepts — falling back to `other` rather than inventing a category a
 * member will never see in a list.
 */
final class HarvestCategories
{
    /**
     * OpenStreetMap's tag vocabulary to Atutu's business categories.
     */
    public static function business(?string $tag, ?string $text = null): string
    {
        $needle = trim(mb_strtolower((string) $tag).' '.mb_strtolower((string) $text));

        return self::firstMatch($needle, [
            Business::CATEGORY_RESTAURANT => ['restaurant', 'fast_food', 'food_court', 'pub', 'bar', 'biergarten', 'dining', 'eatery', 'noodle', 'teashop'],
            Business::CATEGORY_CAFE => ['cafe', 'coffee', 'tea_house', 'bakery'],
            Business::CATEGORY_HOTEL => ['hotel', 'hostel', 'guest_house', 'motel', 'resort', 'bed_and_breakfast'],
            Business::CATEGORY_PHARMACY => ['pharmacy', 'chemist', 'clinic', 'dentist', 'doctor', 'hospital', 'veterinary'],
            Business::CATEGORY_BEAUTY => ['beauty', 'hairdresser', 'barber', 'cosmetics', 'massage', 'spa', 'nail'],
            Business::CATEGORY_AUTOMOTIVE => ['car_repair', 'car_parts', 'car_dealer', 'petrol_station', 'fuel', 'parking', 'tyre', 'garage', 'motorcycle'],
            Business::CATEGORY_EDUCATION => ['school', 'college', 'university', 'kindergarten', 'language_school', 'training', 'institute', 'library'],
            Business::CATEGORY_TRAVEL => ['travel_agency', 'tourist_attraction', 'viewpoint', 'museum', 'artwork', 'bus_station', 'airport', 'ticket_booth'],
            Business::CATEGORY_MARKET => ['marketplace', 'market', 'wet_market'],
            Business::CATEGORY_WHOLESALE => ['wholesale', 'warehouse'],
            Business::CATEGORY_ENTERTAINMENT => ['cinema', 'theatre', 'nightclub', 'amusement', 'bowling', 'karaoke', 'stadium', 'sports_centre', 'esports_venue'],
            Business::CATEGORY_RETAIL => ['convenience', 'supermarket', 'grocery', 'clothes', 'electronics', 'mobile_phone', 'books', 'hardware', 'furniture', 'jewelry', 'stationery', 'toy', 'pet_shop', 'florist', 'department_store', 'variety_store', 'kiosk', 'shop', 'retail', 'general'],
            Business::CATEGORY_SERVICE => ['bank', 'atm', 'money_transfer', 'post_office', 'government', 'police', 'fire_station', 'place_of_worship', 'community_centre', 'office', 'lawyer', 'notary', 'insurance', 'tailor', 'laundry', 'copyshop', 'printer', 'repair', 'cleaning', 'nursing_home', 'social_facility'],
        ], Business::CATEGORY_OTHER);
    }

    public static function event(?string $text): string
    {
        $needle = mb_strtolower(trim((string) $text));

        return self::firstMatch($needle, [
            BookingEvent::CATEGORY_MUSIC => ['concert', 'music', 'band', 'gig', 'live show', 'singing', 'yamaha'],
            BookingEvent::CATEGORY_SPORTS => ['football', 'soccer', 'basketball', 'marathon', 'run', 'match', 'tournament', 'boxing', 'lethwei', 'mma', 'cricket', 'golf'],
            BookingEvent::CATEGORY_CONFERENCE => ['conference', 'summit', 'forum', 'seminar', 'symposium', 'expo', 'trade show'],
            BookingEvent::CATEGORY_FESTIVAL => ['festival', 'pwe', 'theingyut', 'thingyan', 'new year', 'feast', 'fair'],
            BookingEvent::CATEGORY_WORKSHOP => ['workshop', 'training', 'class', 'course', 'masterclass', 'bootcamp'],
            BookingEvent::CATEGORY_THEATRE => ['theatre', 'theater', 'drama', 'play', 'puppet', 'zatdaw', 'film', 'cinema'],
            BookingEvent::CATEGORY_COMMUNITY => ['community', 'volunteer', 'charity', 'donation', 'blood drive', 'cleanup', 'meeting'],
            BookingEvent::CATEGORY_ARTS => ['art', 'exhibition', 'gallery', 'photo', 'craft', 'design', 'calligraphy'],
            BookingEvent::CATEGORY_COMEDY => ['comedy', 'stand-up', 'standup', 'improv'],
        ], BookingEvent::CATEGORY_OTHER);
    }

    public static function sport(?string $text): string
    {
        $needle = mb_strtolower(trim((string) $text));

        return self::firstMatch($needle, [
            LiveMatch::SPORT_FOOTBALL => ['football', 'soccer', 'premier league', 'la liga', 'serie a', 'champions league', 'bpl'],
            LiveMatch::SPORT_BASKETBALL => ['basketball', 'nba', 'cba'],
            LiveMatch::SPORT_UFC => ['ufc'],
            LiveMatch::SPORT_MMA => ['mma', 'one championship'],
            LiveMatch::SPORT_BOXING => ['boxing'],
            LiveMatch::SPORT_LETHWEI => ['lethwei', 'circular boxing'],
            LiveMatch::SPORT_ESPORTS => ['esports', 'dota', 'mlbb', 'free fire', 'valorant'],
            LiveMatch::SPORT_TENNIS => ['tennis', 'wimbledon', 'atp', 'wta'],
            LiveMatch::SPORT_CRICKET => ['cricket', 'ipl', 't20'],
        ], LiveMatch::SPORT_OTHER);
    }

    /**
     * A Commons clip or an event page becomes a Shorts topic the feed groups by.
     */
    public static function shortTopic(?string $text): string
    {
        $needle = mb_strtolower(trim((string) $text));

        return self::firstMatch($needle, [
            'food' => ['food', 'cook', 'kitchen', 'street food', 'market', 'eat'],
            'travel' => ['travel', 'temple', 'pagoda', 'beach', 'city', 'street', 'train', 'boat'],
            'sport' => ['sport', 'football', 'boxing', 'gym', 'run', 'match', 'training'],
            'culture' => ['culture', 'dance', 'music', 'festival', 'art', 'craft', 'theatre', 'costume'],
            'nature' => ['nature', 'animal', 'bird', 'river', 'mountain', 'tree', 'garden', 'sea'],
            'daily life' => ['daily', 'life', 'family', 'work', 'school', 'home', 'people'],
        ], 'community');
    }

    /**
     * Dictionary subjects a learner can browse.
     */
    public static function dictionary(?string $text): string
    {
        $needle = mb_strtolower(trim((string) $text));

        return self::firstMatch($needle, [
            'medical' => ['medicine', 'medical', 'anatomy', 'clinical', 'disease'],
            'legal' => ['law', 'legal', 'court', 'judge'],
            'business' => ['business', 'commerce', 'trade', 'market', 'finance'],
            'technology' => ['technology', 'computer', 'software', 'internet', 'machine'],
            'travel' => ['travel', 'journey', 'flight', 'hotel'],
            'food' => ['food', 'cook', 'fruit', 'vegetable', 'meal'],
            'academic' => ['academic', 'science', 'study', 'research', 'university'],
        ], 'everyday');
    }

    /**
     * Which part of speech a source line states, in the words this app uses.
     */
    public static function partOfSpeech(?string $text): ?string
    {
        $needle = mb_strtolower(trim((string) $text));

        return self::firstMatchOrNull($needle, [
            'noun' => ['noun', 'n.'],
            'verb' => ['verb', 'v.', 'vb'],
            'adjective' => ['adjective', 'adj'],
            'adverb' => ['adverb', 'adv'],
            'preposition' => ['preposition', 'prep'],
            'pronoun' => ['pronoun', 'pron'],
            'conjunction' => ['conjunction', 'conj'],
            'interjection' => ['interjection', 'interj'],
        ]);
    }

    /**
     * A broadcaster's page tells us what kind of door it is, which is what decides
     * whether the hub embeds, streams or links out.
     */
    public static function feedKind(?string $url): ?string
    {
        $host = mb_strtolower((string) parse_url((string) $url, PHP_URL_HOST));
        $path = mb_strtolower((string) parse_url((string) $url, PHP_URL_PATH));

        return match (true) {
            $url === null || trim((string) $url) === '' => null,
            str_contains($host, 'youtube.com') || str_contains($host, 'youtu.be') => LiveMatch::FEED_YOUTUBE,
            str_contains($host, 'facebook.com') || str_contains($host, 'fb.watch') => LiveMatch::FEED_FACEBOOK,
            str_ends_with($path, '.m3u8') => LiveMatch::FEED_HLS,
            filter_var($url, FILTER_VALIDATE_URL) !== false => LiveMatch::FEED_EMBED,
            default => null,
        };
    }

    /**
     * @param  array<string, list<string>>  $map
     */
    private static function firstMatch(string $needle, array $map, string $fallback): string
    {
        return self::firstMatchOrNull($needle, $map) ?? $fallback;
    }

    /**
     * Whole-word matching, so "run" does not claim a "running expenses" gala and
     "art" does not turn a "department store" into a gallery.
     *
     * @param  array<string, list<string>>  $map
     */
    private static function firstMatchOrNull(string $needle, array $map): ?string
    {
        if ($needle === '') {
            return null;
        }

        foreach ($map as $value => $needles) {
            foreach ($needles as $term) {
                if ($term === '') {
                    continue;
                }

                if (preg_match('/(?<![\p{L}\p{N}])'.preg_quote($term, '/').'(?![\p{L}])/u', $needle) === 1) {
                    return (string) $value;
                }
            }
        }

        return null;
    }
}
