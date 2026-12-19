<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Modules\Rewards\Models\RewardGift;
use App\Modules\Rewards\Models\RewardMerchant;
use App\Modules\Rewards\Models\RewardOutlet;
use App\Modules\Rewards\Models\RewardTelcoOperator;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

/**
 * The City Rewards catalogue: the brand families a member earns at, their outlets,
 * the telco operators the top-up lane offers and the City Gift shelf.
 *
 * Earn rates are left null so every brand inherits `atutu.loyalty.earn_amount` and
 * `atutu.loyalty.points_per_amount`; a brand that pays differently gets its own
 * override in the admin, not a line here. Outlet addresses are placeholders for the
 * seeded catalogue and carry no phone numbers, since none are published here.
 */
class RewardsProgramSeeder extends Seeder
{
    use WithoutModelEvents;

    public function run(): void
    {
        $merchants = [];

        foreach ($this->brands() as $brand) {
            $merchants[$brand['slug']] = RewardMerchant::query()->firstOrCreate(
                ['slug' => $brand['slug']],
                $brand + ['is_active' => true],
            );
        }

        $position = 0;

        foreach ($this->outlets() as $slug => $stores) {
            $merchant = $merchants[$slug] ?? null;

            if ($merchant === null) {
                continue;
            }

            foreach ($stores as $store) {
                $position++;

                RewardOutlet::query()->firstOrCreate(
                    ['merchant_id' => $merchant->id, 'name' => $store['name']],
                    $store + [
                        'is_active' => true,
                        'position' => $position,
                    ],
                );
            }
        }

        $position = 0;

        foreach ($this->operators() as $operator) {
            $position++;

            RewardTelcoOperator::query()->firstOrCreate(
                ['slug' => $operator['slug']],
                $operator + ['is_active' => true, 'position' => $position],
            );
        }

        $position = 0;

        foreach ($this->gifts() as $gift) {
            $position++;

            RewardGift::query()->firstOrCreate(
                ['slug' => $gift['slug']],
                $gift + ['is_active' => true, 'position' => $position],
            );
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function brands(): array
    {
        return [
            [
                'slug' => 'city-mart',
                'name' => 'City Mart Supermarkets',
                'name_my' => 'စီးတီးမတ် စူပါမားကတ်များ',
                'kind' => RewardMerchant::KIND_SUPERMARKET,
                'summary' => 'Groceries, fresh food and household goods across the City Mart supermarket chain.',
                'summary_my' => 'စီးတီးမတ် စူပါမားကတ် ကွန်ရက်တစ်လျှောက် စားကုန်၊ ဟင်းလျာနှင့် အိမ်သုံးပစ္စည်းများ',
                'position' => 1,
            ],
            [
                'slug' => 'marketplace-city-mart',
                'name' => 'Marketplace by City Mart',
                'name_my' => 'စီးတီးမတ် မားကတ်ပလေ့စ်',
                'kind' => RewardMerchant::KIND_MARKETPLACE,
                'summary' => 'The City Mart online marketplace: order from home and collect points on the basket.',
                'summary_my' => 'စီးတီးမတ် အွန်လိုင်း မားကတ်ပလေ့စ်',
                'position' => 2,
            ],
            [
                'slug' => 'ocean',
                'name' => 'Ocean Supercenters',
                'name_my' => 'ဩရှင် ဆူပါဆင်တာများ',
                'kind' => RewardMerchant::KIND_HYPERMARKET,
                'summary' => 'Hypermarket shopping: groceries, electronics, clothing and home goods in one store.',
                'summary_my' => 'ဟိုင်ပါမားကတ် လက်ဝယ်ရှာဖွေမှု',
                'position' => 3,
            ],
            [
                'slug' => 'city-care',
                'name' => 'City Care Health & Beauty',
                'name_my' => 'စီးတီးကဲ အရပ်အသွင်နှင့် အလှကုန်',
                'kind' => RewardMerchant::KIND_HEALTH_BEAUTY,
                'summary' => 'Health, beauty and personal care counters.',
                'summary_my' => 'ကျန်းမာရေး၊ အလှကုန်နှင့် ကိုယ်ရေးအလှပြင်ပစ္စည်းများ',
                'position' => 4,
            ],
            [
                'slug' => 'seasons',
                'name' => 'Seasons Bakery & Café',
                'name_my' => 'ဆီဆင် ဘေကတ်ရီနှင့် ကဖေး',
                'kind' => RewardMerchant::KIND_BAKERY_CAFE,
                'summary' => 'Bakery, cakes and café counters.',
                'summary_my' => 'ပေါင်မုန့်၊ ကိတ်မုန့်နှင့် ကဖေး',
                'position' => 5,
            ],
            [
                'slug' => 'city-books-music',
                'name' => 'City Books & Music',
                'name_my' => 'စီးတီး ဝတ္ထုနှင့် တေးဂီတ',
                'kind' => RewardMerchant::KIND_BOOKS_MUSIC,
                'summary' => 'Books, stationery, instruments and music.',
                'summary_my' => 'စာအုပ်၊ စာရေးပစ္စည်းနှင့် တေးဂီတ',
                'position' => 6,
            ],
            [
                'slug' => 'safari-bookstores',
                'name' => 'Safari Bookstores',
                'name_my' => 'ဆဖာရီ စာအုပ်ဆိုင်များ',
                'kind' => RewardMerchant::KIND_BOOKS_MUSIC,
                'summary' => 'The Safari bookstore chain.',
                'summary_my' => 'ဆဖာရီ စာအုပ်ဆိုင် ကွန်ရက်',
                'position' => 7,
            ],
            [
                'slug' => 'city-baby-club',
                'name' => 'City Baby Club',
                'name_my' => 'စီးတီး ဘေဘီ ကလပ်',
                'kind' => RewardMerchant::KIND_BABY_CLUB,
                'summary' => 'Baby and child care products, and the members club that goes with them.',
                'summary_my' => 'ကလေးကြည့်ရှုစောင့်ရှောက်မှု ပစ္စည်းများနှင့် အသင်းဝင် ကလပ်',
                'position' => 8,
            ],
        ];
    }

    /**
     * @return array<string, list<array<string, mixed>>>
     */
    private function outlets(): array
    {
        return [
            'city-mart' => [
                ['name' => 'City Mart Bahan', 'city' => 'Yangon', 'address' => 'Bahan Township, Yangon'],
                ['name' => 'City Mart Kamayut', 'city' => 'Yangon', 'address' => 'Kamayut Township, Yangon'],
                ['name' => 'City Mart Mandalay', 'city' => 'Mandalay', 'address' => 'Chan Aye Tharzan Township, Mandalay'],
            ],
            'marketplace-city-mart' => [
                ['name' => 'City Mart Marketplace (online)', 'city' => 'Nationwide', 'address' => 'Delivered from City Mart stores'],
            ],
            'ocean' => [
                ['name' => 'Ocean Supercenter Yangon', 'city' => 'Yangon', 'address' => 'Yangon'],
                ['name' => 'Ocean Supercenter Mandalay', 'city' => 'Mandalay', 'address' => 'Mandalay'],
            ],
            'city-care' => [
                ['name' => 'City Care Bahan', 'city' => 'Yangon', 'address' => 'Bahan Township, Yangon'],
                ['name' => 'City Care Downtown', 'city' => 'Yangon', 'address' => 'Downtown Township, Yangon'],
            ],
            'seasons' => [
                ['name' => 'Seasons Bakery & Café Bahan', 'city' => 'Yangon', 'address' => 'Bahan Township, Yangon'],
                ['name' => 'Seasons Bakery & Café Mandalay', 'city' => 'Mandalay', 'address' => 'Mandalay'],
            ],
            'city-books-music' => [
                ['name' => 'City Books & Music Yangon', 'city' => 'Yangon', 'address' => 'Yangon'],
            ],
            'safari-bookstores' => [
                ['name' => 'Safari Bookstore Yangon', 'city' => 'Yangon', 'address' => 'Yangon'],
                ['name' => 'Safari Bookstore Mandalay', 'city' => 'Mandalay', 'address' => 'Mandalay'],
            ],
            'city-baby-club' => [
                ['name' => 'City Baby Club Yangon', 'city' => 'Yangon', 'address' => 'Yangon'],
            ],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function operators(): array
    {
        $denominations = [1000, 2000, 3000, 5000, 10000];

        return [
            ['slug' => 'mpt', 'name' => 'MPT', 'name_my' => 'အမ်ပီတီ', 'denominations' => $denominations],
            ['slug' => 'ooredoo', 'name' => 'Ooredoo', 'name_my' => 'ဦရီဒူ', 'denominations' => $denominations],
            ['slug' => 'atom', 'name' => 'Telenor (ATOM)', 'name_my' => 'တီလီနော် (အတောမ်)', 'denominations' => $denominations],
            ['slug' => 'mytel', 'name' => 'Mytel', 'name_my' => 'မယ်တဲလ်', 'denominations' => $denominations],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function gifts(): array
    {
        return [
            [
                'slug' => 'city-mart-gift-card',
                'name' => 'City Mart gift card',
                'name_my' => 'စီးတီးမတ် လက်ဆောင်ကတ်',
                'kind' => RewardGift::KIND_GIFT_CARD,
                'description' => 'A gift card a member can spend at City Mart supermarkets.',
                'description_my' => 'စီးတီးမတ် စူပါမားကတ်တွင် သုံးနိုင်သော လက်ဆောင်ကတ်',
                'price_amount' => 10000,
            ],
            [
                'slug' => 'ocean-gift-card',
                'name' => 'Ocean gift card',
                'name_my' => 'ဩရှင် လက်ဆောင်ကတ်',
                'kind' => RewardGift::KIND_GIFT_CARD,
                'description' => 'A gift card a member can spend at Ocean supercenters.',
                'description_my' => 'ဩရှင် ဆူပါဆင်တာတွင် သုံးနိုင်သော လက်ဆောင်ကတ်',
                'price_amount' => 20000,
            ],
            [
                'slug' => 'seasons-cake-voucher',
                'name' => 'Seasons cake voucher',
                'name_my' => 'ဆီဆင် ကိတ်မုန့် ဗေါ်ချာ',
                'kind' => RewardGift::KIND_VOUCHER,
                'description' => 'One-time voucher for a cake or pastry at Seasons Bakery & Café.',
                'description_my' => 'ဆီဆင် ဘေကတ်ရီတွင် တစ်ကြိမ်သာ သုံးနိုင်သော ဗေါ်ချာ',
                'price_amount' => 15000,
                'min_amount' => 15000,
            ],
            [
                'slug' => 'city-care-welcome-pack',
                'name' => 'City Care welcome pack',
                'name_my' => 'စီးတီးကဲ ကြိုဆိုပက်ကေ့ချ်',
                'kind' => RewardGift::KIND_VOUCHER,
                'description' => 'One-time voucher for health and beauty products at City Care.',
                'description_my' => 'စီးတီးကဲတွင် သုံးနိုင်သော တစ်ကြိမ်ဗေါ်ချာ',
                'price_points' => 2000,
            ],
            [
                'slug' => 'donation-to-city-care',
                'name' => 'Donate to City Care',
                'name_my' => 'စီးတီးကဲအတွက် ပြန်လည်လှူဒါန်းရန်',
                'kind' => RewardGift::KIND_DONATION,
                'description' => 'Turn points into a donation instead of a purchase.',
                'description_my' => 'ဝယ်ယူမည့်အစား အမှတ်များကို လှူဒါန်းရန်',
                'price_points' => 500,
            ],
        ];
    }
}