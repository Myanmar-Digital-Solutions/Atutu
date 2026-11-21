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
            ['fuel', 'Fuel', 'လောင်စာဆီ', 'bolt', '#0284c7'],
            ['gold', 'Gold', 'ရွှေ', 'star', '#b45309'],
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

    private function seedItems(): void
    {
        $items = [
            // Category, slug, name, Myanmar, unit, unit Myanmar, base price, featured, keywords
            ['fruits', 'banana', 'Banana', 'ငှက်ပျောသီး', 'bunch', 'ဖီး', 3500, true, 'banana fruit ငှက်ပျော'],
            ['fruits', 'mango', 'Mango', 'သရက်သီး', 'viss', 'ပိဿာ', 6500, false, 'mango fruit သရက်'],
            ['fruits', 'apple', 'Apple', 'ပန်းသီး', 'kg', 'ကီလို', 8500, false, 'apple fruit ပန်းသီး'],
            ['fruits', 'onion', 'Onion', 'ကြက်သွန်နီ', 'viss', 'ပိဿာ', 5200, false, 'onion vegetable ကြက်သွန်'],
            ['fruits', 'potato', 'Potato', 'အာလူး', 'viss', 'ပိဿာ', 3800, false, 'potato vegetable အာလူး'],
            ['fruits', 'tomato', 'Tomato', 'ခရမ်းချဉ်သီး', 'viss', 'ပိဿာ', 4300, false, 'tomato vegetable ခရမ်းချဉ်'],
            ['fruits', 'chili', 'Green chili', 'ငရုတ်သီးစိမ်း', 'viss', 'ပိဿာ', 14500, false, 'chili pepper ငရုတ်'],
            ['fruits', 'garlic', 'Garlic', 'ကြက်သွန်ဖြူ', 'viss', 'ပိဿာ', 12500, false, 'garlic ကြက်သွန်ဖြူ'],
            ['fruits', 'lime', 'Lime', 'သံပရာသီး', '10 pieces', 'ဆယ်လုံး', 2500, false, 'lime citrus သံပရာ'],
            ['fruits', 'carrot', 'Carrot', 'မုန်လာဥနီ', 'viss', 'ပိဿာ', 4800, false, 'carrot vegetable မုန်လာဥ'],

            ['staples', 'paw-san-rice', 'Paw San rice', 'ပေါ်ဆန်းဆန်', 'bag', 'အိတ်', 95000, true, 'rice paw san ဆန် ပေါ်ဆန်း'],
            ['staples', 'emata-rice', 'Emata rice', 'ဧမတဆန်', 'bag', 'အိတ်', 62000, false, 'rice emata ဆန် ဧမတ'],
            ['staples', 'cooking-oil', 'Cooking oil', 'စားသုံးဆီ', 'viss', 'ပိဿာ', 13500, true, 'oil cooking ဆီ'],
            ['staples', 'sugar', 'Sugar', 'သကြား', 'viss', 'ပိဿာ', 4800, false, 'sugar သကြား'],
            ['staples', 'salt', 'Salt', 'ဆား', 'viss', 'ပိဿာ', 1200, false, 'salt ဆား'],
            ['staples', 'eggs', 'Eggs', 'ကြက်ဥ', 'tray', 'ဗန်း', 12500, false, 'egg eggs ကြက်ဥ'],

            ['meat', 'chicken', 'Chicken', 'ကြက်သား', 'viss', 'ပိဿာ', 18500, true, 'chicken meat ကြက်'],
            ['meat', 'pork', 'Pork', 'ဝက်သား', 'viss', 'ပိဿာ', 32000, false, 'pork meat ဝက်'],
            ['meat', 'beef', 'Beef', 'အမဲသား', 'viss', 'ပိဿာ', 28000, false, 'beef meat အမဲ'],
            ['meat', 'fish', 'Fish (Nga Gyi)', 'ငါးကြီး', 'viss', 'ပိဿာ', 22000, false, 'fish nga gyi ငါး'],
            ['meat', 'prawns', 'Prawns', 'ပုဇွန်', 'viss', 'ပိဿာ', 38000, false, 'prawn shrimp ပုဇွန်'],

            ['snacks', 'potato-chips', 'Potato chips', 'အာလူးကြော်', 'pack', 'ထုပ်', 1800, false, 'snack chips crisp မုန့် အာလူးကြော်'],
            ['snacks', 'chocolate', 'Chocolate bar', 'ချောကလက်', 'bar', 'တုံး', 2500, false, 'chocolate snack ချောကလက်'],
            ['snacks', 'biscuits', 'Biscuits', 'ဘီစကွတ်', 'pack', 'ထုပ်', 1200, false, 'biscuit cookie snack ဘီစကွတ်'],
            ['snacks', 'instant-noodles', 'Instant noodles', 'ခေါက်ဆွဲခြောက်', 'pack', 'ထုပ်', 1300, false, 'noodle instant snack ခေါက်ဆွဲ'],
            ['snacks', 'soft-drink', 'Soft drink', 'အချိုရည်', 'bottle', 'ပုလင်း', 1200, false, 'soft drink cola soda အချိုရည်'],
            ['snacks', 'bottled-water', 'Bottled water', 'သောက်ရေသန့်', 'bottle', 'ပုလင်း', 500, false, 'water bottle ရေ'],

            ['cigarettes', 'red-ruby', 'Red Ruby cigarettes', 'ရတနာပုံ ဆေးလိပ်', 'pack', 'ထုပ်', 3500, true, 'cigarette tobacco red ruby ဆေးလိပ်'],
            ['cigarettes', 'shwe-wah', 'Shwe Wah cigarettes', 'ရွှေဝါ ဆေးလိပ်', 'pack', 'ထုပ်', 3000, false, 'cigarette tobacco shwe wah ဆေးလိပ်'],
            ['cigarettes', 'premium-gold', 'Premium Gold cigarettes', 'ပရီမီယံဂိုးလ် ဆေးလိပ်', 'pack', 'ထုပ်', 4500, false, 'cigarette tobacco premium gold ဆေးလိပ်'],
            ['cigarettes', 'marlboro', 'Marlboro cigarettes', 'မာလ်ဘိုရို ဆေးလိပ်', 'pack', 'ထုပ်', 8000, false, 'cigarette tobacco marlboro ဆေးလိပ်'],

            ['fuel', 'octane-92', 'Octane 92', 'အောက်တိန်း ၉၂', 'litre', 'လီတာ', 2700, true, 'fuel petrol octane 92 ဆီ'],
            ['fuel', 'octane-95', 'Octane 95', 'အောက်တိန်း ၉၅', 'litre', 'လီတာ', 3100, false, 'fuel petrol octane 95 ဆီ'],
            ['fuel', 'diesel', 'Diesel', 'ဒီဇယ်', 'litre', 'လီတာ', 2900, false, 'fuel diesel ဒီဇယ် ဆီ'],
            ['fuel', 'premium-diesel', 'Premium diesel', 'ပရီမီယံဒီဇယ်', 'litre', 'လီတာ', 3300, false, 'fuel premium diesel ဆီ'],

            ['gold', 'gold-24k', '24K gold', 'အကယ်ဒမီ ၂၄ ကာရက်', 'tical', 'ကျပ်သား', 8450000, true, 'gold 24k academy ရွှေ'],
            ['gold', 'gold-22k', '22K gold', '၂၂ ကာရက်', 'tical', 'ကျပ်သား', 7780000, false, 'gold 22k ရွှေ'],
            ['gold', 'gold-18k', '18K gold', '၁၈ ကာရက်', 'tical', 'ကျပ်သား', 6420000, false, 'gold 18k ရွှေ'],

            ['household', 'detergent', 'Laundry detergent', 'အဝတ်လျှော်ဆပ်', 'pack', 'ထုပ်', 4500, false, 'detergent laundry ဆပ်'],
            ['household', 'toothpaste', 'Toothpaste', 'သွားတိုက်ဆေး', 'tube', 'ပြွန်', 2500, false, 'toothpaste dental သွားတိုက်'],
            ['household', 'soap', 'Soap', 'ဆပ်ပြာ', 'bar', 'တုံး', 1200, false, 'soap ဆပ်ပြာ'],

            ['restaurants', 'mohinga', 'Mohinga', 'မုန့်ဟင်းခါး', 'bowl', 'ပန်းကန်', 2500, true, 'mohinga noodle breakfast မုန့်ဟင်းခါး'],
            ['restaurants', 'shan-noodles', 'Shan noodles', 'ရှမ်းခေါက်ဆွဲ', 'bowl', 'ပန်းကန်', 2500, false, 'shan noodle ရှမ်းခေါက်ဆွဲ'],
            ['restaurants', 'tea-leaf-salad', 'Tea leaf salad', 'လက်ဖက်သုပ်', 'plate', 'ပန်းကန်', 3000, false, 'laphet thoke salad လက်ဖက်သုပ်'],
            ['restaurants', 'fried-rice', 'Fried rice', 'ထမင်းကြော်', 'plate', 'ပန်းကန်', 3500, false, 'fried rice ထမင်းကြော်'],
            ['restaurants', 'milk-tea', 'Milk tea', 'လက်ဖက်ရည်', 'cup', 'ခွက်', 1200, false, 'milk tea laphet yay လက်ဖက်ရည်'],
            ['restaurants', 'paratha', 'Paratha', 'ပလာတာ', 'piece', 'ခု', 1000, false, 'paratha roti ပလာတာ'],

            ['digital', 'song-download', 'Song download', 'သီချင်း ဒေါင်းလုဒ်', 'track', 'သီချင်း', 1000, true, 'song music download သီချင်း'],
            ['digital', 'music-album', 'Music album', 'အယ်လ်ဘမ်', 'album', 'အယ်လ်ဘမ်', 9500, false, 'album music အယ်လ်ဘမ်'],
            ['digital', 'ebook', 'Ebook', 'အီးဘွတ်ခ်', 'ebook', 'အုပ်', 5000, true, 'ebook book read စာအုပ်'],
            ['digital', 'audiobook', 'Audiobook', 'အသံစာအုပ်', 'audiobook', 'အုပ်', 8000, false, 'audiobook book listen စာအုပ်'],

            ['transport', 'ybs-fare', 'YBS bus fare (cash)', 'YBS ဘတ်စ်ကားခ (ငွေသား)', 'trip', 'ခရီး', 400, true, 'ybs bus fare cash ဘတ်စ်ကား ငွေသား'],
            ['transport', 'ybs-fare-yps-card', 'YBS fare with YPS card', 'YPS ကာဒ်ဖြင့် YBS ခရီးခ', 'trip', 'ခရီး', 350, false, 'ybs fare yps card ဘတ်စ်ကား ကာဒ်'],
            ['transport', 'taxi-base-fare', 'Taxi base fare', 'တက္ကစီ စတင်ခ', 'trip', 'ခရီး', 1500, false, 'taxi fare တက္ကစီ'],
            ['transport', 'taxi-per-km', 'Taxi per km', 'တက္ကစီ တစ်ကီလိုခ', 'km', 'ကီလို', 500, false, 'taxi km fare တက္ကစီ'],
            ['transport', 'yangon-mandalay-bus', 'Yangon–Mandalay bus', 'ရန်ကုန်–မန္တလေး အမြန်ကား', 'ticket', 'လက်မှတ်', 25000, false, 'highway bus ticket express အမြန်ကား'],
        ];

        $categoryIds = MarketPriceCategory::query()->pluck('id', 'slug');

        foreach ($items as $position => $row) {
            [$category, $slug, $name, $myanmar, $unit, $unitMyanmar, $base, $featured, $keywords] = $row;

            MarketPriceItem::query()->updateOrCreate(
                ['slug' => $slug],
                [
                    'category_id' => $categoryIds[$category],
                    'name' => $name,
                    'name_myanmar' => $myanmar,
                    'unit' => $unit,
                    'unit_myanmar' => $unitMyanmar,
                    'keywords' => $keywords,
                    'is_featured' => $featured,
                    'is_active' => true,
                    'position' => $position,
                ],
            );
        }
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

                    $rows[] = $this->quoteRow(
                        $item->id,
                        $regionKey,
                        $this->dailyPrice($item->slug, $regionKey, $date, $this->basePrice($item->slug)),
                        $shop,
                        $latitude,
                        $longitude,
                        $date,
                        $businessIds[$shop] ?? null,
                    );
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
                    $price = (int) round(($this->dailyPrice($item->slug, 'yangon', $date, $this->basePrice($item->slug)) * $multiplier) / 10) * 10;

                    $rows[] = $this->quoteRow(
                        $item->id,
                        'yangon',
                        max(50, $price),
                        $shop,
                        $latitude,
                        $longitude,
                        $date,
                        $businessIds[$shop] ?? null,
                    );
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
     * @return array<string, mixed>
     */
    private function quoteRow(
        int $itemId,
        string $region,
        int $price,
        string $shop,
        float $latitude,
        float $longitude,
        CarbonImmutable $date,
        ?int $businessId = null,
    ): array {
        $now = now();

        return [
            'item_id' => $itemId,
            'business_id' => $businessId,
            'region' => $region,
            'price' => $price,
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
            'created_at' => $now,
            'updated_at' => $now,
        ];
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

        return max(50, (int) round($price / $step) * $step);
    }

    private function basePrice(string $slug): int
    {
        return match ($slug) {
            'banana' => 3500,
            'mango' => 6500,
            'apple' => 8500,
            'onion' => 5200,
            'potato' => 3800,
            'tomato' => 4300,
            'chili' => 14500,
            'garlic' => 12500,
            'lime' => 2500,
            'carrot' => 4800,
            'paw-san-rice' => 95000,
            'emata-rice' => 62000,
            'cooking-oil' => 13500,
            'sugar' => 4800,
            'salt' => 1200,
            'eggs' => 12500,
            'chicken' => 18500,
            'pork' => 32000,
            'beef' => 28000,
            'fish' => 22000,
            'prawns' => 38000,
            'potato-chips' => 1800,
            'chocolate' => 2500,
            'biscuits' => 1200,
            'instant-noodles' => 1300,
            'soft-drink' => 1200,
            'bottled-water' => 500,
            'red-ruby' => 3500,
            'shwe-wah' => 3000,
            'premium-gold' => 4500,
            'marlboro' => 8000,
            'octane-92' => 2700,
            'octane-95' => 3100,
            'diesel' => 2900,
            'premium-diesel' => 3300,
            'gold-24k' => 8450000,
            'gold-22k' => 7780000,
            'gold-18k' => 6420000,
            'detergent' => 4500,
            'toothpaste' => 2500,
            'soap' => 1200,
            'mohinga' => 2500,
            'shan-noodles' => 2500,
            'tea-leaf-salad' => 3000,
            'fried-rice' => 3500,
            'milk-tea' => 1200,
            'paratha' => 1000,
            'song-download' => 1000,
            'music-album' => 9500,
            'ebook' => 5000,
            'audiobook' => 8000,
            'ybs-fare' => 400,
            'ybs-fare-yps-card' => 350,
            'taxi-base-fare' => 1500,
            'taxi-per-km' => 500,
            'yangon-mandalay-bus' => 25000,
            default => 1000,
        };
    }
}
