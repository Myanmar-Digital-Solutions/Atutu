<?php

namespace Database\Seeders;

use App\Modules\MarketPrices\Models\MarketPriceCategory;
use App\Modules\MarketPrices\Models\MarketPriceItem;
use App\Modules\MiniApps\Models\Business;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class MarketPricesSeeder extends Seeder
{
    /**
     * Dealer pairs that are quoted in a foreign currency rather than kyat.
     *
     * The world gold spot is only ever published in dollars per troy ounce; writing it
     * into a kyat column would be the one number on the board that lies about itself.
     */
    private const FOREIGN_CURRENCY = ['gold-spot-usd' => 'USD'];

    /**
     * Catalogue is reference data and seeds in every environment. The daily
     * quote history is demo data for local and test runs only.
     */
    public function run(): void
    {
        $this->seedCategories();
        $this->seedItems();

        if (! app()->environment(['local', 'testing'])) {
            return;
        }

        $this->seedHistory();
    }

    private function seedCategories(): void
    {
        $categories = [
            ['fruits', 'Fruits & vegetables', 'သစ်သီးနှင့် ဟင်းသီးဟင်းရွက်', 'restaurant', '#16a34a'],
            ['staples', 'Rice & cooking', 'ဆန်နှင့် စားသောက်ကုန်', 'bag', '#ca8a04'],
            ['meat', 'Meat & fish', 'အသားနှင့် ငါး', 'restaurant', '#dc2626'],
            ['snacks', 'Snacks & drinks', 'မုန့်နှင့် အချိုရည်', 'coffee', '#ea580c'],
            ['cigarettes', 'Cigarettes', 'ဆေးလိပ်', 'tag', '#78716c'],
            ['gold', 'Gold', 'ရွှေ', 'star', '#b45309'],
            ['currency', 'Currency', 'ငွေလဲနှုန်း', 'currency_exchange', '#0ea5e9'],
            ['fuel', 'Fuel', 'လောင်စာဆီ', 'bolt', '#0284c7'],
            ['household', 'Household', 'အိမ်သုံးပစ္စည်း', 'storefront', '#7c3aed'],
            ['restaurants', 'Restaurant menu', 'စားသောက်ဆိုင် မီနူး', 'restaurant', '#f97316'],
            ['digital', 'Music & books', 'ဂီတနှင့် စာအုပ်များ', 'music_note', '#e11d48'],
            ['transport', 'Transport & fares', 'သယ်ယူပို့ဆောင်ခ', 'bus', '#2d9cdb'],
        ];

        foreach ($categories as $position => [$slug, $name, $myanmar, $icon, $color]) {
            MarketPriceCategory::query()->updateOrCreate(
                ['slug' => $slug],
                [
                    'name' => $name,
                    'name_myanmar' => $myanmar,
                    'icon' => $icon,
                    'color' => $color,
                    'position' => $position,
                    'is_active' => true,
                ],
            );
        }
    }

    /**
     * The catalogue, one row per priced thing the board knows about.
     *
     * Buy and sell are both here because a dealer publishes a pair and a member reads
     * the spread: gold and foreign currency are quoted as "we buy at / we sell at",
     * while a bowl of mohinga has one price and leaves `sell` null.
     *
     * @return list<array{0: string, 1: string, 2: string, 3: string, 4: string, 5: string, 6: int, 7: int|null, 8: bool, 9: string}>
     */
    private function catalogue(): array
    {
        return [
            // Category, slug, name, Myanmar, unit, unit Myanmar, buy, sell, featured, keywords
            ['fruits', 'banana', 'Banana', 'ငှက်ပျောသီး', 'bunch', 'ဖီး', 3500, null, true, 'banana fruit ငှက်ပျော'],
            ['fruits', 'mango', 'Mango', 'သရက်သီး', 'viss', 'ပိဿာ', 6500, null, false, 'mango fruit သရက်'],
            ['fruits', 'apple', 'Apple', 'ပန်းသီး', 'kg', 'ကီလို', 8500, null, false, 'apple fruit ပန်းသီး'],
            ['fruits', 'onion', 'Onion', 'ကြက်သွန်နီ', 'viss', 'ပိဿာ', 5200, null, false, 'onion vegetable ကြက်သွန်'],
            ['fruits', 'potato', 'Potato', 'အာလူး', 'viss', 'ပိဿာ', 3800, null, false, 'potato vegetable အာလူး'],
            ['fruits', 'tomato', 'Tomato', 'ခရမ်းချဉ်သီး', 'viss', 'ပိဿာ', 4300, null, false, 'tomato vegetable ခရမ်းချဉ်'],
            ['fruits', 'chili', 'Green chili', 'ငရုတ်သီးစိမ်း', 'viss', 'ပိဿာ', 14500, null, false, 'chili pepper ငရုတ်'],
            ['fruits', 'garlic', 'Garlic', 'ကြက်သွန်ဖြူ', 'viss', 'ပိဿာ', 12500, null, false, 'garlic ကြက်သွန်ဖြူ'],
            ['fruits', 'lime', 'Lime', 'သံပရာသီး', '10 pieces', 'ဆယ်လုံး', 2500, null, false, 'lime citrus သံပရာ'],
            ['fruits', 'carrot', 'Carrot', 'မုန်လာဥနီ', 'viss', 'ပိဿာ', 4800, null, false, 'carrot vegetable မုန်လာဥ'],

            ['staples', 'paw-san-rice', 'Paw San rice', 'ပေါ်ဆန်းဆန်', 'bag', 'အိတ်', 95000, null, true, 'rice paw san ဆန် ပေါ်ဆန်း'],
            ['staples', 'emata-rice', 'Emata rice', 'ဧမတဆန်', 'bag', 'အိတ်', 62000, null, false, 'rice emata ဆန် ဧမတ'],
            ['staples', 'cooking-oil', 'Cooking oil', 'စားသုံးဆီ', 'viss', 'ပိဿာ', 13500, null, true, 'oil cooking ဆီ'],
            ['staples', 'sugar', 'Sugar', 'သကြား', 'viss', 'ပိဿာ', 4800, null, false, 'sugar သကြား'],
            ['staples', 'salt', 'Salt', 'ဆား', 'viss', 'ပိဿာ', 1200, null, false, 'salt ဆား'],
            ['staples', 'eggs', 'Eggs', 'ကြက်ဥ', 'tray', 'ဗန်း', 12500, null, false, 'egg eggs ကြက်ဥ'],

            ['meat', 'chicken', 'Chicken', 'ကြက်သား', 'viss', 'ပိဿာ', 18500, null, true, 'chicken meat ကြက်'],
            ['meat', 'pork', 'Pork', 'ဝက်သား', 'viss', 'ပိဿာ', 32000, null, false, 'pork meat ဝက်'],
            ['meat', 'beef', 'Beef', 'အမဲသား', 'viss', 'ပိဿာ', 28000, null, false, 'beef meat အမဲ'],
            ['meat', 'fish', 'Fish (Nga Gyi)', 'ငါးကြီး', 'viss', 'ပိဿာ', 22000, null, false, 'fish nga gyi ငါး'],
            ['meat', 'prawns', 'Prawns', 'ပုဇွန်', 'viss', 'ပိဿာ', 38000, null, false, 'prawn shrimp ပုဇွန်'],

            ['snacks', 'potato-chips', 'Potato chips', 'အာလူးကြော်', 'pack', 'ထုပ်', 1800, null, false, 'snack chips crisp မုန့် အာလူးကြော်'],
            ['snacks', 'chocolate', 'Chocolate bar', 'ချောကလက်', 'bar', 'တုံး', 2500, null, false, 'chocolate snack ချောကလက်'],
            ['snacks', 'biscuits', 'Biscuits', 'ဘီစကွတ်', 'pack', 'ထုပ်', 1200, null, false, 'biscuit cookie snack ဘီစကွတ်'],
            ['snacks', 'instant-noodles', 'Instant noodles', 'ခေါက်ဆွဲခြောက်', 'pack', 'ထုပ်', 1300, null, false, 'noodle instant snack ခေါက်ဆွဲ'],
            ['snacks', 'soft-drink', 'Soft drink', 'အချိုရည်', 'bottle', 'ပုလင်း', 1200, null, false, 'soft drink cola soda အချိုရည်'],
            ['snacks', 'bottled-water', 'Bottled water', 'သောက်ရေသန့်', 'bottle', 'ပုလင်း', 500, null, false, 'water bottle ရေ'],

            ['cigarettes', 'red-ruby', 'Red Ruby cigarettes', 'ရတနာပုံ ဆေးလိပ်', 'pack', 'ထုပ်', 3500, null, true, 'cigarette tobacco red ruby ဆေးလိပ်'],
            ['cigarettes', 'shwe-wah', 'Shwe Wah cigarettes', 'ရွှေဝါ ဆေးလိပ်', 'pack', 'ထုပ်', 3000, null, false, 'cigarette tobacco shwe wah ဆေးလိပ်'],
            ['cigarettes', 'premium-gold', 'Premium Gold cigarettes', 'ပရီမီယံဂိုးလ် ဆေးလိပ်', 'pack', 'ထုပ်', 4500, null, false, 'cigarette tobacco premium gold ဆေးလိပ်'],
            ['cigarettes', 'marlboro', 'Marlboro cigarettes', 'မာလ်ဘိုရို ဆေးလိပ်', 'pack', 'ထုပ်', 8000, null, false, 'cigarette tobacco marlboro ဆေးလိပ်'],

            /*
             * The grades a Yangon jeweller actually quotes. `ပြည်` (pe) is the Myanmar
             * fineness scale, so 16 pe is the nearly-fine bar and 15 pe the standard
             * jewellery bullion; the "new" pair is what the exchange prints when the two
             * are quoted together. Karat grades stay because that is how imported
             * jewellery is sold.
             */
            ['gold', 'gold-16-pe', 'Myanmar gold 16 Pe Ye', 'မြန်မာရွှေ ၁၆ ပြည်', 'kyattha', 'ကျပ်သား', 8500000, 8650000, true, 'gold 16 pe mye မြန်မာရွှေ ၁၆ ပြည် ရွှေ'],
            ['gold', 'gold-15-pe', 'Myanmar gold 15 Pe Ye', 'မြန်မာရွှေ ၁၅ ပြည်', 'kyattha', 'ကျပ်သား', 8000000, 8150000, true, 'gold 15 pe mye မြန်မာရွှေ ၁၅ ပြည် ရွှေ'],
            ['gold', 'gold-16-15-new', 'Myanmar gold 16/15 Pe Ye (new)', 'မြန်မာရွှေ ၁၆/၁၅ ပြည် (အသစ်)', 'kyattha', 'ကျပ်သား', 7650000, 7900000, false, 'gold 16 15 pe new မြန်မာရွှေ အသစ် ရွှေ'],
            ['gold', 'gold-24k', '24K gold (Akyaung)', 'အကယ်ဒမီ ၂၄ ကာရက်', 'kyattha', 'ကျပ်သား', 8450000, 8600000, true, 'gold 24k academy karat ရွှေ'],
            ['gold', 'gold-22k', '22K gold', '၂၂ ကာရက်', 'kyattha', 'ကျပ်သား', 7780000, 7950000, false, 'gold 22k karat ရွှေ'],
            ['gold', 'gold-18k', '18K gold', '၁၈ ကာရက်', 'kyattha', 'ကျပ်သား', 6420000, 6650000, false, 'gold 18k karat ရွှေ'],
            ['gold', 'gold-thai', 'Thai gold', 'ထိုင်းရွှေ', 'baht', 'ဘတ်', 7450000, 7650000, true, 'thai gold baht ရွှေ ထိုင်း'],
            ['gold', 'gold-shwe-gyin-yar', 'Shwe Gyin Yar jewellery gold', 'ရွှေပြည်ရတနာ ရွှေလက်ဝတ်', 'viss', 'ပိဿာ', 4520000, 4690000, false, 'shwe gyin yar jewellery ရွှေလက်ဝတ်'],
            ['gold', 'gold-spot-usd', 'World gold spot', 'ကမ္ဘာ့ရွှေ ဈေး (အွန်စ)', 'troy ounce', 'အွန်စ', 2750, null, false, 'gold spot world ounce xau နိုင်ငံတကာ ရွှေ'],
            /*
             * These three are not reported by anyone. `prices:derive` writes them from
             * the spot ounce and the dollar rate, which is why they are in the catalogue
             * with a placeholder base: the number that shows is computed, and the seeded
             * history below only fills the rows the derivation has not reached yet.
             */
            ['gold', 'gold-world-ounce', 'World gold (per ounce)', 'ကမ္ဘာ့ရွှေ (တစ်အွန်စ)', 'troy ounce', 'အွန်စ', 12550000, null, true, 'world gold ounce kyat ရွှေ'],
            ['gold', 'gold-world-gram', 'World gold (per gram)', 'ကမ္ဘာ့ရွှေ (တစ်ဂရမ်)', 'gram', 'ဂရမ်', 404000, null, false, 'world gold gram kyat ရွှေ'],
            ['gold', 'gold-world-kyattha', 'World gold (per kyattha)', 'ကမ္ဘာ့ရွှေ (တစ်ကျပ်သား)', 'kyattha', 'ကျပ်သား', 6595000, null, true, 'world gold kyattha kyat ရွှေ'],

            /*
             * Currencies are priced in kyat per unit, and a unit big enough that the
             * number is whole kyat: the yen and the won are quoted per hundred and per
             * thousand for that reason. Buy is what a change counter pays you, sell is
             * what it charges you, and the gap is the service.
             */
            ['currency', 'usd', 'US dollar', 'အမေရိကန်ဒေါ်လာ', 'USD', 'ဒေါ်လာ', 4450, 4620, true, 'dollar usd us dollar america ဒေါ်လာ'],
            ['currency', 'euro', 'Euro', 'ယူရို', 'EUR', 'ယူရို', 5150, 5380, true, 'euro eu ယူရို'],
            ['currency', 'pound', 'British pound', '英 ပေါင်စတားလင်း', 'GBP', 'ပေါင်', 6050, 6320, false, 'pound sterling gbp uk ပေါင်'],
            ['currency', 'sgd', 'Singapore dollar', 'စင်ကာပူ ဒေါ်လာ', 'SGD', 'ဒေါ်လာ', 3320, 3470, false, 'singapore dollar sgd စင်ကာပူ'],
            ['currency', 'baht', 'Thai baht', 'ထိုင်းဘတ်', 'THB', 'ဘတ်', 128, 138, true, 'thailand baht thb ထိုင်း ဘတ်'],
            ['currency', 'yuan', 'Chinese yuan', 'တရုတ်ယွန်း', 'CNY', 'ယွန်း', 615, 645, false, 'china yuan renminbi cny တရုတ် ယွန်း'],
            ['currency', 'yen', 'Japanese yen (per 100)', 'ဂျပန်ယန်း (တစ်ရာ)', '100 JPY', 'ယန်း ၁၀၀', 2950, 3120, false, 'japan yen jpy 100 ဂျပန် ယန်း'],
            ['currency', 'won', 'Korean won (per 1,000)', 'ကိုရီးယားဝမ် (တစ်ထောင်)', '1000 KRW', 'ဝမ် ၁၀၀၀', 3150, 3300, false, 'korea won krw 1000 ကိုရီးယား ဝမ်'],
            ['currency', 'ringgit', 'Malaysian ringgit', 'မလေးရှား ရစ်ဂစ်', 'MYR', 'ရစ်ဂစ်', 940, 985, false, 'malaysia ringgit myr မလေးရှား'],
            ['currency', 'riyal', 'Saudi riyal', 'ဆော်ဒီ ရီယယ်', 'SAR', 'ရီယယ်', 1185, 1240, false, 'saudi riyal sar ဆော်ဒီ'],
            ['currency', 'indian-rupee', 'Indian rupee (per 10)', 'အိန္ဒိယ ရုပီး (တစ်ဆယ်)', '10 INR', 'ရုပီး ၁၀', 520, 552, false, 'india rupee inr အိန္ဒိယ ရုပီး'],

            ['fuel', 'octane-92', '92 RON petrol', 'အောက်တိန်း ၉၂', 'litre', 'လီတာ', 2700, null, true, 'fuel petrol octane 92 ron 92 ဆီ'],
            ['fuel', 'octane-95', '95 RON petrol', 'အောက်တိန်း ၉၅', 'litre', 'လီတာ', 3100, null, false, 'fuel petrol octane 95 ron 95 ဆီ'],
            ['fuel', 'diesel', 'Diesel', 'ဒီဇယ်', 'litre', 'လီတာ', 2900, null, true, 'fuel diesel ဒီဇယ် ဆီ'],
            ['fuel', 'premium-diesel', 'Premium diesel', 'ပရီမီယံဒီဇယ်', 'litre', 'လီတာ', 3300, null, false, 'fuel premium diesel ဒီဇယ် ဆီ'],

            ['household', 'detergent', 'Laundry detergent', 'အဝတ်လျှော်ဆပ်', 'pack', 'ထုပ်', 4500, null, false, 'detergent laundry ဆပ်'],
            ['household', 'toothpaste', 'Toothpaste', 'သွားတိုက်ဆေး', 'tube', 'ပြွန်', 2500, null, false, 'toothpaste dental သွားတိုက်'],
            ['household', 'soap', 'Soap', 'ဆပ်ပြာ', 'bar', 'တုံး', 1200, null, false, 'soap ဆပ်ပြာ'],

            ['restaurants', 'mohinga', 'Mohinga', 'မုန့်ဟင်းခါး', 'bowl', 'ပန်းကန်', 2500, null, true, 'mohinga noodle breakfast မုန့်ဟင်းခါး'],
            ['restaurants', 'shan-noodles', 'Shan noodles', 'ရှမ်းခေါက်ဆွဲ', 'bowl', 'ပန်းကန်', 2500, null, false, 'shan noodle ရှမ်းခေါက်ဆွဲ'],
            ['restaurants', 'tea-leaf-salad', 'Tea leaf salad', 'လက်ဖက်သုပ်', 'plate', 'ပန်းကန်', 3000, null, false, 'laphet thoke salad လက်ဖက်သုပ်'],
            ['restaurants', 'fried-rice', 'Fried rice', 'ထမင်းကြော်', 'plate', 'ပန်းကန်', 3500, null, false, 'fried rice ထမင်းကြော်'],
            ['restaurants', 'milk-tea', 'Milk tea', 'လက်ဖက်ရည်', 'cup', 'ခွက်', 1200, null, false, 'milk tea laphet yay လက်ဖက်ရည်'],
            ['restaurants', 'paratha', 'Paratha', 'ပလာတာ', 'piece', 'ခု', 1000, null, false, 'paratha roti ပလာတာ'],

            ['digital', 'song-download', 'Song download', 'သီချင်း ဒေါင်းလုဒ်', 'track', 'သီချင်း', 1000, null, true, 'song music download သီချင်း'],
            ['digital', 'music-album', 'Music album', 'အယ်လ်ဘမ်', 'album', 'အယ်လ်ဘမ်', 9500, null, false, 'album music အယ်လ်ဘမ်'],
            ['digital', 'ebook', 'Ebook', 'အီးဘွတ်ခ်', 'ebook', 'အုပ်', 5000, null, true, 'ebook book read စာအုပ်'],
            ['digital', 'audiobook', 'Audiobook', 'အသံစာအုပ်', 'audiobook', 'အုပ်', 8000, null, false, 'audiobook book listen စာအုပ်'],

            ['transport', 'ybs-fare', 'YBS bus fare (cash)', 'YBS ဘတ်စ်ကားခ (ငွေသား)', 'trip', 'ခရီး', 400, null, true, 'ybs bus fare cash ဘတ်စ်ကား ငွေသား'],
            ['transport', 'ybs-fare-yps-card', 'YBS fare with YPS card', 'YPS ကာဒ်ဖြင့် YBS ခရီးခ', 'trip', 'ခရီး', 350, null, false, 'ybs fare yps card ဘတ်စ်ကား ကာဒ်'],
            ['transport', 'taxi-base-fare', 'Taxi base fare', 'တက္ကစီ စတင်ခ', 'trip', 'ခရီး', 1500, null, false, 'taxi fare တက္ကစီ'],
            ['transport', 'taxi-per-km', 'Taxi per km', 'တက္ကစီ တစ်ကီလိုခ', 'km', 'ကီလို', 500, null, false, 'taxi km fare တက္ကစီ'],
            ['transport', 'yangon-mandalay-bus', 'Yangon–Mandalay bus', 'ရန်ကုန်–မန္တလေး အမြန်ကား', 'ticket', 'လက်မှတ်', 25000, null, false, 'highway bus ticket express အမြန်ကား'],
        ];
    }

    private function seedItems(): void
    {
        $categoryIds = MarketPriceCategory::query()->pluck('id', 'slug');
        $derived = array_keys((array) config('market_prices.derivation.targets', []));

        foreach ($this->catalogue() as $position => $row) {
            [$category, $slug, $name, $myanmar, $unit, $unitMyanmar, $buy, $sell, $featured, $keywords] = $row;

            MarketPriceItem::query()->updateOrCreate(
                ['slug' => $slug],
                [
                    'category_id' => $categoryIds[$category],
                    'name' => $name,
                    'name_myanmar' => $myanmar,
                    'unit' => $unit,
                    'unit_myanmar' => $unitMyanmar,
                    'keywords' => $keywords,
                    'price_currency' => self::FOREIGN_CURRENCY[$slug] ?? config('market_prices.currency', 'MMK'),
                    'has_sell_price' => $sell !== null,
                    // A derived row is written by the platform, so a member reporting a
                    // number for it would only fight the arithmetic.
                    'is_featured' => $featured && ! in_array($slug, $derived, true),
                    'is_active' => true,
                    'position' => $position,
                ],
            );
        }
    }

    /**
     * @return array{0: int, 1: int|null}  the catalogue's buy and sell base for a slug
     */
    private function basePrices(string $slug): array
    {
        static $map = null;

        $map ??= collect($this->catalogue())
            ->mapWithKeys(fn (array $row) => [$row[1] => [(int) $row[6], $row[7] === null ? null : (int) $row[7]]])
            ->all();

        return $map[$slug] ?? [1000, null];
    }

    private function seedHistory(): void
    {
        $items = MarketPriceItem::query()
            ->with('category')
            ->get();
        $markets = [
            ['yangon', 'Bogyoke Market', 16.7806, 96.1553],
            ['mandalay', 'Zegyo Market', 21.9769, 96.0836],
            ['naypyidaw', 'Thiri Mingalar Market', 19.7633, 96.0785],
            ['mawlamyine', 'Zeya Market', 16.4905, 97.6283],
            ['taunggyi', 'Myoma Market', 20.7892, 97.0378],
            ['pathein', 'Myoma Market', 16.7792, 94.7333],
        ];
        $extraShops = [
            ['Theingyi Market', 16.7746, 96.1616],
            ['Sanchaung Market', 16.8075, 96.1386],
            ['Hledan Market', 16.8246, 96.1318],
        ];
        $start = CarbonImmutable::today()->subDays(29);
        $businessIds = Business::query()
            ->whereIn('name', array_merge(array_column($markets, 1), array_column($extraShops, 0)))
            ->pluck('id', 'name');
        // Demo rows written before readings carried a clock would otherwise outlive the
        // shape that explains them: the board can show "since the previous update" for
        // them, but only from tomorrow, and a member testing the feature today would see
        // a board that never moves. Narrowly scoped to seeded rows inside the demo window.
        DB::table('market_price_quotes')
            ->where('source', 'seed')
            ->whereNull('recorded_at')
            ->where('recorded_on', '>=', $start->toDateString())
            ->delete();
        $existing = DB::table('market_price_quotes')
            ->where('source', 'seed')
            ->where('recorded_on', '>=', $start->toDateString())
            ->get(['item_id', 'region', 'recorded_on', 'shop_name'])
            ->mapWithKeys(fn ($row) => [
                $row->item_id.'|'.$row->region.'|'.substr((string) $row->recorded_on, 0, 10).'|'.$row->shop_name => true,
            ]);
        $rows = [];

        foreach ($items as $item) {
            foreach ($markets as [$regionKey, $shop, $latitude, $longitude]) {
                for ($offset = 0; $offset < 30; $offset++) {
                    $date = $start->addDays($offset);
                    $key = $item->id.'|'.$regionKey.'|'.$date->toDateString().'|'.$shop;

                    if ($existing->has($key)) {
                        continue;
                    }

                    $base = $this->basePrices($item->slug);
                    $buy = $this->dailyPrice($item->slug, $regionKey, $date, $base[0]);

                    $rows = array_merge($rows, $this->quoteRows($item->id, $regionKey, $buy, $this->sellSide($base, $buy), $shop, $latitude, $longitude, $date, $businessIds[$shop] ?? null));
                }
            }
        }

        $featured = $items->where('is_featured', true);

        foreach ($featured as $item) {
            foreach ($extraShops as [$shop, $latitude, $longitude]) {
                for ($offset = 23; $offset < 30; $offset++) {
                    $date = $start->addDays($offset);
                    $key = $item->id.'|yangon|'.$date->toDateString().'|'.$shop;

                    if ($existing->has($key)) {
                        continue;
                    }

                    $multiplier = match ($shop) {
                        'Theingyi Market' => 0.98,
                        'Sanchaung Market' => 1.02,
                        default => 1.01,
                    };
                    $base = $this->basePrices($item->slug);
                    $price = (int) round(($this->dailyPrice($item->slug, 'yangon', $date, $base[0]) * $multiplier) / 10) * 10;

                    $rows = array_merge($rows, $this->quoteRows($item->id, 'yangon', max(50, $price), $this->sellSide($base, max(50, $price)), $shop, $latitude, $longitude, $date, $businessIds[$shop] ?? null));
                }
            }
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('market_price_quotes')->insert($chunk);
        }

        foreach ($businessIds as $name => $businessId) {
            DB::table('market_price_quotes')
                ->where('shop_name', $name)
                ->whereNull('business_id')
                ->update(['business_id' => $businessId, 'updated_at' => now()]);
        }
    }

    /**
     * A demo reading, stamped with the clock the market published it at.
     *
     * A retail counter quotes once a morning. A dealer's gold and currency pair is
     * re-quoted in the afternoon too, and that second reading is what makes the board's
     * "change since the previous update" mean something before tomorrow: without it,
     * every two-sided item on a fresh seed would compare against yesterday.
     *
     * @return list<array<string, mixed>>
     */
    /**
     * The dealer's sell rate for a day's buy rate.
     *
     * Scaled from the buy side rather than walked independently, because a spread is a
     * relation: two separate random series cross, and a board that shows the dollar
     * buying for more than it sells for is a broken demo, not a market.
     */
    private function sellSide(array $base, int $buy): ?int
    {
        if ($base[1] === null || $base[0] <= 0) {
            return null;
        }

        return max($buy, (int) round($buy * ($base[1] / $base[0])));
    }

    private function quoteRows(
        int $itemId,
        string $region,
        int $price,
        ?int $sellPrice,
        string $shop,
        float $latitude,
        float $longitude,
        CarbonImmutable $date,
        ?int $businessId = null,
    ): array {
        $morning = $this->quoteRow($itemId, $region, $price, $sellPrice, $shop, $latitude, $longitude, $date, $businessId, 9, 30);

        if ($sellPrice === null) {
            return [$morning];
        }

        // Both sides drift up a little by the afternoon quote, the sell side slightly
        // more, so the spread that opens the board and the one it closes with differ.
        $buy = $price + (int) round($price * 0.003);
        $sell = $sellPrice + (int) round($sellPrice * 0.004);

        return [
            $morning,
            $this->quoteRow($itemId, $region, $buy, max($buy, $sell), $shop, $latitude, $longitude, $date, $businessId, 15, 30),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function quoteRow(
        int $itemId,
        string $region,
        int $price,
        ?int $sellPrice,
        string $shop,
        float $latitude,
        float $longitude,
        CarbonImmutable $date,
        ?int $businessId,
        int $hour,
        int $minute,
    ): array {
        $now = now();

        return [
            'item_id' => $itemId,
            'business_id' => $businessId,
            'region' => $region,
            'price' => $price,
            'sell_price' => $sellPrice,
            'shop_name' => $shop,
            'latitude' => $latitude,
            'longitude' => $longitude,
            'source' => 'seed',
            'status' => 'approved',
            'submitted_by' => null,
            'reviewed_by' => null,
            'reviewed_at' => null,
            'rejection_reason' => null,
            'note' => null,
            'recorded_on' => $date->toDateString(),
            'recorded_at' => $this->utcStamp($date, $hour, $minute),
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }

    /**
     * A reading taken at a Yangon wall-clock time, as the instant the columns store.
     *
     * The day in `recorded_on` is a market day, so the clock on the same reading has to
     * be read in the market's timezone too; using the server's would shift every seeded
     * price by six and a half hours and make the board's times unsightly.
     */
    private function utcStamp(CarbonImmutable $date, int $hour, int $minute): string
    {
        return CarbonImmutable::parse($date->toDateString().' '.sprintf('%02d:%02d', $hour, $minute), 'Asia/Yangon')
            ->timezone(config('app.timezone', 'UTC'))
            ->toDateTimeString();
    }

    private function dailyPrice(string $slug, string $region, CarbonImmutable $date, int $base): int
    {
        $seed = abs(crc32($slug.'|'.$region));
        $wave = sin((($date->dayOfYear + $seed % 37) / 7) * 1.3) * 0.04;
        $noise = cos((($date->dayOfYear * 2 + $seed % 13) / 3)) * 0.015;
        $regionMultiplier = match ($region) {
            'mandalay' => 0.985,
            'naypyidaw' => 1.02,
            'mawlamyine' => 1.01,
            'taunggyi' => 1.03,
            'pathein' => 1.015,
            default => 1.0,
        };
        $price = $base * (1 + $wave + $noise) * $regionMultiplier;
        $step = $base >= 1000000 ? 10000 : ($base >= 100000 ? 500 : ($base >= 10000 ? 100 : 50));

        return max(1, (int) round($price / $step) * $step);
    }
}
