<?php

namespace App\Modules\MarketPrices\Services;

use App\Modules\Integrations\Ai\Contracts\AiClient;
use App\Modules\Integrations\Ai\Contracts\AiVisionClient;
use App\Modules\MarketPrices\Models\MarketPriceItem;
use App\Modules\MarketPrices\Support\ItemBarcode;
use App\Modules\Shared\Support\SearchText;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * What a camera scan means as a price.
 *
 * The photograph is only ever a way of naming a thing: the model is asked what is
 * in the picture, its answer is matched against the item master, and every number
 * in the reply comes from the quote feed. A model that invents a price cannot reach
 * the member, because it is never asked for one and none of its words are read as
 * money.
 *
 * A printed barcode skips the model entirely — it is matched against the catalogue
 * column of the same digits, which is the strongest evidence this service has.
 */
class PriceScannerService
{
    /** Below this, a reading is too unsure to show anyone a price for. */
    private const MIN_SCORE = 0.45;

    private const MAX_RESULTS = 6;

    private const MAX_OBJECTS = 5;

    public function __construct(
        private readonly AiClient $ai,
        private readonly MarketPriceService $prices,
        private readonly RelatedContentService $related,
    ) {}

    /**
     * @param  array{image?: string|null, mime?: string|null, q?: string|null, barcode?: string|null, prefer?: string|null, region?: string|null, latitude?: float|string|null, longitude?: float|string|null}  $input
     * @return array<string, mixed>
     */
    public function scan(array $input): array
    {
        $region = $this->prices->resolveRegion($input['region'] ?? null);
        $query = trim((string) ($input['q'] ?? ''));
        $image = (string) ($input['image'] ?? '');
        $code = trim((string) ($input['barcode'] ?? ''));

        if ($code !== '') {
            return $this->fromBarcode($code, $region, $input);
        }

        if ($query === '' && $image === '') {
            throw ValidationException::withMessages([
                'image' => 'Take a photo of the item, scan its barcode, or type its name.',
            ]);
        }

        $vision = $this->vision();
        // The camera aimed at the bars because this browser cannot decode them itself,
        // so the printed digits are worth asking for in the same look at the photo.
        $askCode = ($input['prefer'] ?? null) === 'barcode' && $image !== '' && $vision !== null;
        $terms = [];
        $note = null;
        $reason = null;
        $engine = 'text';

        if ($query !== '') {
            $terms[$query] = 1.0;
        } elseif ($vision === null) {
            $engine = 'unavailable';
            $reason = (bool) config('market_prices.scan_enabled', true)
                ? 'The AI provider in Settings > Integrations cannot read photos, so the picture was not examined. Type the item name instead.'
                : 'Camera price scanning is switched off in this deployment. Type the item name instead.';
        } else {
            $engine = 'vision';
            [$terms, $note, $reason, $printed] = $this->readPhoto($image, (string) ($input['mime'] ?? 'image/jpeg'), $vision, $askCode);

            // A code the catalogue carries is stronger evidence than any name the same
            // photo yields, so it answers directly. The digits only ever reach here
            // through the check-digit rule: a misread is refused, not approximated.
            if ($printed !== null) {
                $coded = $this->fromBarcode($printed, $region, $input);
                if ($coded['results'] !== []) {
                    return $coded;
                }
                $note = $coded['reason'];
            } elseif ($askCode) {
                $note = 'No printed code could be read from that photo, so the price is from the item itself.';
            }
        }

        $items = MarketPriceItem::query()->active()->with('category')->get();
        $matches = $this->matchItems($terms, $items);
        $cards = $this->prices->cardsFor($matches->pluck('item')->all(), $region);

        $results = $matches->values()->map(function (array $match, int $index) use ($cards, $input): array {
            return $cards[$index] + [
                // The priced card carries no prose, and a member who scanned a
                // thing they cannot name is exactly who needs the catalogue note.
                'description' => $match['item']->description,
                'confidence' => $match['score'],
                'matched_by' => $match['term'],
                'where_to_buy' => $index === 0 ? $this->whereToBuy($match['item'], $cards[$index], $input) : null,
            ];
        })->all();

        return [
            'engine' => $engine,
            'vision_ready' => $vision !== null,
            'terms' => array_keys($terms),
            'note' => $note,
            'reason' => $reason,
            'currency' => $this->prices->currency(),
            'region' => $this->prices->region($region),
            'results' => $results,
            'suggestions' => $results === [] ? $this->suggestions($items, $region) : [],
            'policy' => $this->prices->policy(),
        ];
    }

    /**
     * A printed code, read as the catalogue's own column rather than as a guess.
     *
     * No model is consulted: the digits are normalised to one GTIN form and matched
     * against `barcode` on the item master, so a hit is the same row an admin typed
     * the code into and every number on the card still comes from the quote feed.
     *
     * @param  array{region?: string|null, latitude?: float|string|null, longitude?: float|string|null}  $input
     * @return array<string, mixed>
     */
    private function fromBarcode(string $code, string $region, array $input): array
    {
        $canonical = ItemBarcode::normalize($code);
        $item = $canonical === null
            ? null
            : MarketPriceItem::query()->active()->with('category')->where('barcode', $canonical)->first();
        $cards = $item === null ? [] : $this->prices->cardsFor([$item], $region);
        $results = $item === null || $cards === [] ? [] : [$cards[0] + [
            'description' => $item->description,
            'confidence' => 1.0,
            'matched_by' => 'barcode',
            'where_to_buy' => $this->whereToBuy($item, $cards[0], $input),
        ]];

        return [
            'engine' => 'barcode',
            'vision_ready' => $this->vision() !== null,
            'terms' => $canonical === null ? [] : [$canonical],
            'note' => null,
            'reason' => $results === [] ? $this->barcodeMiss($canonical) : null,
            'currency' => $this->prices->currency(),
            'region' => $this->prices->region($region),
            'results' => $results,
            'suggestions' => $results === [] ? $this->suggestions(MarketPriceItem::query()->active()->get(), $region) : [],
            'policy' => $this->prices->policy(),
        ];
    }

    /**
     * Why a code earns no price — said differently for the three different failures,
     * because a shop-keeper who is told "not in the catalogue" about a row they can
     * see in admin will stop trusting the scan.
     */
    private function barcodeMiss(?string $canonical): string
    {
        if ($canonical === null) {
            return 'That code is not a shop barcode. A printed product code is 8, 12, 13 or 14 digits with a check digit that agrees, and this one does not. Photo the item or type its name instead.';
        }

        return MarketPriceItem::query()->where('barcode', $canonical)->exists()
            ? 'The item with that code has no published price yet, so there is nothing to show. Photo the item or search its name below.'
            : 'No price-listed item carries that code yet. Search by name below, or ask the shop to add it to the catalogue.';
    }

    /**
     * The provider able to answer about a photo, and nothing when it cannot.
     */
    private function vision(): ?AiVisionClient
    {
        if (! (bool) config('market_prices.scan_enabled', true)) {
            return null;
        }

        return $this->ai instanceof AiVisionClient && $this->ai->supportsVision()
            ? $this->ai
            : null;
    }

    /**
     * What the model saw, as names worth looking a catalogue up by — and, when the
     * member aimed at the bars, the printed code it found there.
     *
     * @return array{0: array<string, float>, 1: string|null, 2: string|null, 3: string|null}
     */
    private function readPhoto(string $image, string $mime, AiVisionClient $vision, bool $askCode = false): array
    {
        try {
            $answer = $vision->generateJsonFromImage($askCode ? $this->codePrompt() : $this->prompt(), $image, $mime);
        } catch (Throwable $error) {
            Log::warning('Price scan could not read the photo', ['driver' => $this->ai->driverName(), 'error' => $error->getMessage()]);

            return [[], null, 'The photo could not be read just now. Try again in a moment, or type the item name.', null];
        }

        $terms = [];

        foreach (array_slice((array) ($answer['objects'] ?? []), 0, self::MAX_OBJECTS) as $object) {
            if (! is_array($object)) {
                continue;
            }

            $confidence = round(min(1.0, max(0.0, (float) ($object['confidence'] ?? 0.6))), 2);

            foreach (['name', 'myanmar'] as $key) {
                $term = trim((string) ($object[$key] ?? ''));

                if ($term !== '') {
                    $terms[$term] = max($terms[$term] ?? 0.0, $confidence);
                }
            }
        }

        $note = trim((string) ($answer['note'] ?? ''));
        // Nothing the model says about a code is taken on trust: normalize() wants the
        // printed length and a check digit that agrees, and answers null otherwise.
        $printed = $askCode ? ItemBarcode::normalize((string) ($answer['barcode'] ?? '')) : null;

        return [$terms, $note === '' ? null : $note, null, $printed];
    }

    /**
     * @param  array<string, mixed>  $card
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function whereToBuy(MarketPriceItem $item, array $card, array $input): array
    {
        $latitude = isset($input['latitude']) && is_numeric($input['latitude']) ? (float) $input['latitude'] : null;
        $longitude = isset($input['longitude']) && is_numeric($input['longitude']) ? (float) $input['longitude'] : null;

        return $this->related->forItem($item, $card['price'] === null ? null : (int) $card['price'], $latitude, $longitude);
    }

    /**
     * The strongest catalogue item for each name the scan produced.
     *
     * @param  array<string, float>  $terms
     * @param  Collection<int, MarketPriceItem>  $items
     * @return Collection<int, array{item: MarketPriceItem, term: string, score: float}>
     */
    private function matchItems(array $terms, Collection $items): Collection
    {
        $best = [];

        foreach ($terms as $term => $confidence) {
            foreach ($items as $item) {
                $score = round($this->strength((string) $term, $item) * min(1.0, max(0.4, (float) $confidence)), 2);

                if ($score < self::MIN_SCORE) {
                    continue;
                }

                $key = (int) $item->id;

                if (($best[$key]['score'] ?? 0.0) >= $score) {
                    continue;
                }

                $best[$key] = ['item' => $item, 'term' => (string) $term, 'score' => $score];
            }
        }

        uasort($best, static fn (array $a, array $b): int => $b['score'] <=> $a['score']);

        return collect(array_slice($best, 0, self::MAX_RESULTS, true))->values();
    }

    /**
     * How closely a name from the photo is the catalogue's own name for an item.
     *
     * A phrase matches on the set of words in it, so "green bananas" finds Banana,
     * "Banana" finds it exactly, and a Myanmar spelling finds the row through both
     * the Unicode and the Zawgyi form of what was written.
     */
    private function strength(string $term, MarketPriceItem $item): float
    {
        $needles = $this->tokenSets($this->spellings($term));

        $aliasSpellings = [];

        foreach ($this->aliases($item) as $alias) {
            $aliasSpellings = array_merge($aliasSpellings, $this->spellings($alias));
        }

        $aliases = $this->tokenSets($aliasSpellings);

        $best = 0.0;

        foreach ($needles as $needle) {
            foreach ($aliases as $alias) {
                $score = match (true) {
                    $needle === $alias => 1.0,
                    array_diff(explode(' ', $needle), explode(' ', $alias)) === []
                        || array_diff(explode(' ', $alias), explode(' ', $needle)) === [] => 0.75,
                    array_intersect(explode(' ', $needle), explode(' ', $alias)) !== [] => 0.5,
                    default => 0.0,
                };

                $best = max($best, $score);

                if ($best === 1.0) {
                    return 1.0;
                }
            }
        }

        return $best;
    }

    /**
     * Everything the catalogue itself calls this item, so a match is a fact about
     * the table rather than a word the model happened to like.
     *
     * @return list<string>
     */
    private function aliases(MarketPriceItem $item): array
    {
        $keywords = preg_split('/[\s,،]+/u', (string) $item->keywords, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_merge(
            array_filter([(string) $item->name, (string) $item->name_myanmar, str_replace('-', ' ', (string) $item->slug)]),
            $keywords,
        );
    }

    /**
     * Every spelling worth comparing, in both Myanmar encodings, lower-cased.
     *
     * @return list<string>
     */
    private function spellings(string $value): array
    {
        return array_values(array_filter(array_map(
            static fn (string $variant): string => mb_strtolower(SearchText::normalize($variant)),
            SearchText::variants($value),
        ), static fn (string $variant): bool => $variant !== ''));
    }

    /**
     * The sorted stems of each spelling — the shape two names are compared on.
     *
     * Combining marks stay inside the word: in Myanmar script they are most of the
     * letters, and a tokenizer that treats them as separators shreds 'ငှက်ပျောသီး'
     * into fragments that then appear to match every other Myanmar name.
     *
     * @param  list<string>  $values
     * @return list<string>
     */
    private function tokenSets(array $values): array
    {
        $sets = [];

        foreach ($values as $value) {
            $tokens = preg_split('/[^\p{L}\p{M}\p{N}]+/u', $value, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $stems = array_values(array_filter(array_map([$this, 'stem'], $tokens)));

            if ($stems !== []) {
                sort($stems);
                $sets[] = implode(' ', $stems);
            }
        }

        return $sets;
    }

    private function stem(string $token): string
    {
        return mb_strlen($token) > 3 && str_ends_with($token, 's') && ! str_ends_with($token, 'ss')
            ? substr($token, 0, -1)
            : $token;
    }

    /**
     * Rows to tap when the photo could not be named: the popular items, priced.
     *
     * @param  Collection<int, MarketPriceItem>  $items
     * @return list<array<string, mixed>>
     */
    private function suggestions(Collection $items, string $region): array
    {
        return $this->prices->cardsFor($items->where('is_featured', true)->take(8)->all(), $region);
    }

    private function prompt(): string
    {
        return implode("\n", [
            'You are reading a photo taken with a phone camera in a Myanmar shop or market. Name the goods for sale in it so the app can look up today\'s price.',
            'Reply with JSON only, in exactly this shape:',
            '{"objects":[{"name":"Banana","myanmar":"ငှက်ပျောသီး","confidence":0.9}],"note":"A bunch of bananas on a market stall"}',
            '- name: the everyday English name a Myanmar shopper would use. Keep the brand only when the brand is the product, as in "Red Ruby cigarettes".',
            '- myanmar: the same thing in Burmese.',
            '- confidence: how sure you are that this is what the picture shows, from 0 to 1. Use a low number rather than guessing.',
            '- List at most 5 distinct goods, clearest first. Ignore people, money, receipts, packaging and shelves.',
            '- If you cannot identify anything, return an empty objects list and say why in note.',
            '- Never write a price, a number of kyat, or a currency symbol. The app reads prices from its own records, and a number you invent would be shown to a member as fact.',
        ]);
    }

    /**
     * The same look at the photo, asked for the digits under the bars as well.
     *
     * Used when the member aimed at a product code and the browser cannot decode bars
     * itself. The digits are the only part of the answer treated as a fact, and only
     * once the check digit agrees — so asking for a code cannot invent a product.
     */
    private function codePrompt(): string
    {
        return $this->prompt()."\n".implode("\n", [
            'Also read the product code printed under the bars, when the picture shows one.',
            'Reply with JSON in this shape instead:',
            '{"objects":[{"name":"Toothpaste","myanmar":"သွားတိုက်ဆေး","confidence":0.7}],"barcode":"5901234123457","note":"A tube of toothpaste on a shop shelf"}',
            '- barcode: the digits exactly as printed, digits only, no spaces or dashes. Use "" when no code is visible or you cannot read every digit.',
            '- Never fill in, correct or complete a digit you cannot see. The app checks the last digit against the rest and rejects a code that does not agree.',
            '- A number that is not a product code — a price, a shelf label, a batch, a phone number — is not a barcode. Leave it out.',
        ]);
    }
}
