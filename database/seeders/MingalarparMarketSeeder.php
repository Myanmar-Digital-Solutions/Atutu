<?php

namespace Database\Seeders;

use App\Modules\Mingalarpar\Models\MarketCategory;
use App\Modules\Mingalarpar\Models\MarketHour;
use App\Modules\Mingalarpar\Models\MarketLocation;
use App\Modules\Mingalarpar\Models\MarketMerchant;
use App\Modules\Mingalarpar\Models\MarketMerchantUser;
use App\Modules\Mingalarpar\Models\MarketOffer;
use App\Modules\Mingalarpar\Models\MingalarparTier;
use App\Modules\Users\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

class MingalarparMarketSeeder extends Seeder
{
    public function run(): void
    {
        $categories = [
            ['slug' => 'food-dining', 'name' => 'Food & Dining', 'icon' => 'utensils', 'is_featured' => true],
            ['slug' => 'cafes-bakeries', 'name' => 'Cafes & Bakeries', 'icon' => 'coffee', 'is_featured' => true],
            ['slug' => 'beauty-spa', 'name' => 'Beauty & Spa', 'icon' => 'sparkles', 'is_featured' => true],
            ['slug' => 'health-fitness', 'name' => 'Health & Fitness', 'icon' => 'heart-pulse', 'is_featured' => true],
            ['slug' => 'shopping', 'name' => 'Shopping', 'icon' => 'shopping-bag', 'is_featured' => false],
            ['slug' => 'entertainment', 'name' => 'Entertainment', 'icon' => 'ticket', 'is_featured' => false],
            ['slug' => 'travel-hotels', 'name' => 'Travel & Hotels', 'icon' => 'hotel', 'is_featured' => false],
            ['slug' => 'services', 'name' => 'Services', 'icon' => 'wrench', 'is_featured' => false],
            ['slug' => 'education', 'name' => 'Education', 'icon' => 'graduation-cap', 'is_featured' => false],
        ];

        $bySlug = [];
        foreach ($categories as $position => $data) {
            $category = MarketCategory::query()->firstOrCreate(
                ['slug' => $data['slug']],
                [
                    'name' => $data['name'],
                    'icon' => $data['icon'],
                    'is_featured' => $data['is_featured'],
                    'position' => $position,
                    'is_active' => true,
                ],
            );

            $bySlug[$data['slug']] = $category;
        }

        if (! app()->environment('local')) {
            return;
        }

        $owner = User::query()->byPhone('+959100000009')->first();

        if ($owner === null) {
            $owner = new User([
                'phone' => '+959100000009',
                'name' => 'Marketplace Merchant',
            ]);
        }

        // The merchant web portal signs in with email + password, so the demo
        // owner needs credentials in addition to the app's phone identity.
        if ($owner->email === null) {
            $owner->email = 'market.merchant@mingalarpar.test';
        }

        if ($owner->password === null) {
            $owner->password = 'merchant123';
        }

        if ($owner->isDirty()) {
            $owner->save();
        }

        // Demo offers need a merchant, but no business_id: linking one would
        // publish sample discounts in the name of a real Yangon place.
        $samples = [
            [
                'name' => 'Tea House Corner',
                'description' => 'Traditional tea shop with milk tea, mohinga and fresh paratha.',
                'category' => 'food-dining',
                'offer' => [
                    'title' => '20% off breakfast sets',
                    'discount_type' => MarketOffer::DISCOUNT_PERCENT,
                    'discount_value' => 20,
                    'max_discount' => 3000,
                    'min_spend' => 5000,
                    'original_price' => 8000,
                    'discounted_price' => 6400,
                    'per_member_limit' => 2,
                ],
            ],
            [
                'name' => 'Inya Lake Coffee',
                'description' => 'Specialty coffee and pastries with a view over Inya Lake.',
                'category' => 'cafes-bakeries',
                'offer' => [
                    'title' => 'Buy one coffee, get one free',
                    'discount_type' => MarketOffer::DISCOUNT_BOGO,
                    'discount_value' => 0,
                    'max_discount' => 6000,
                    'min_spend' => 0,
                    'original_price' => 6000,
                    'discounted_price' => 3000,
                    'per_member_limit' => 1,
                ],
            ],
            [
                'name' => 'Golden Duck Bistro',
                'description' => 'Modern Myanmar plates, weekend brunch and a garden terrace.',
                'category' => 'food-dining',
                'offer' => [
                    'title' => '5,000 A off dinner for two',
                    'discount_type' => MarketOffer::DISCOUNT_FIXED,
                    'discount_value' => 5000,
                    'max_discount' => 5000,
                    'min_spend' => 25000,
                    'original_price' => 30000,
                    'discounted_price' => 25000,
                    'per_member_limit' => 1,
                ],
            ],
        ];

        $goldRank = (int) (MingalarparTier::query()->where('key', 'gold')->value('rank') ?? 0);

        // Earlier runs linked these demos to businesses that have since been retired.
        MarketMerchant::query()->whereNotNull('business_id')->whereDoesntHave('business')->update(['business_id' => null]);

        foreach ($samples as $sample) {
            $slug = Str::slug($sample['name']);
            $merchant = MarketMerchant::query()->where('slug', $slug)->first();

            if ($merchant === null) {
                $merchant = new MarketMerchant;
                $merchant->forceFill([
                    'public_id' => (string) Str::ulid(),
                    'slug' => $slug,
                    'owner_user_id' => $owner->id,
                    'name' => $sample['name'],
                    'description' => $sample['description'],
                    'status' => MarketMerchant::STATUS_APPROVED,
                    'verification_status' => MarketMerchant::VERIFICATION_VERIFIED,
                    'approved_at' => now(),
                ])->save();
            }

            MarketMerchantUser::query()->firstOrCreate(
                ['merchant_id' => $merchant->id, 'user_id' => $owner->id],
                ['role' => MarketMerchantUser::ROLE_OWNER, 'is_active' => true],
            );

            $location = MarketLocation::query()->firstOrCreate(
                ['merchant_id' => $merchant->id, 'name' => $sample['name'].' — Main'],
                [
                    'city' => 'Yangon',
                    'is_primary' => true,
                    'status' => MarketLocation::STATUS_ACTIVE,
                ],
            );

            for ($day = 0; $day < 7; $day++) {
                MarketHour::query()->firstOrCreate(
                    ['location_id' => $location->id, 'day_of_week' => $day],
                    ['opens_at' => '08:00', 'closes_at' => '21:00', 'is_closed' => false],
                );
            }

            $offer = MarketOffer::query()->firstOrCreate(
                ['slug' => Str::slug($sample['offer']['title'])],
                [
                    'merchant_id' => $merchant->id,
                    'category_id' => $bySlug[$sample['category']]->id,
                    'title' => $sample['offer']['title'],
                    'description' => $sample['description'],
                    'discount_type' => $sample['offer']['discount_type'],
                    'discount_value' => $sample['offer']['discount_value'],
                    'original_price' => $sample['offer']['original_price'],
                    'discounted_price' => $sample['offer']['discounted_price'],
                    'max_discount' => $sample['offer']['max_discount'],
                    'min_spend' => $sample['offer']['min_spend'],
                    'redemption_method' => MarketOffer::METHOD_QR,
                    'per_member_limit' => $sample['offer']['per_member_limit'],
                    'requires_membership' => true,
                    'min_tier_rank' => $goldRank,
                    'status' => MarketOffer::STATUS_PUBLISHED,
                    'is_featured' => $sample === $samples[0],
                    'created_by' => $owner->id,
                    'published_at' => now(),
                    'starts_at' => now()->subDay(),
                    'ends_at' => now()->addMonths(3),
                ],
            );

            $offer->locations()->syncWithoutDetaching([$location->id]);
        }
    }
}
