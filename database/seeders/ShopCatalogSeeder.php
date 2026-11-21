<?php

namespace Database\Seeders;

use App\Modules\Shop\Models\Product;
use App\Modules\Shop\Models\ShopCategory;
use Illuminate\Database\Seeder;

class ShopCatalogSeeder extends Seeder
{
    public function run(): void
    {
        $categories = [
            'music' => ['name' => 'Music', 'description' => 'MP3 tracks you can stream'],
            'ebooks' => ['name' => 'Books', 'description' => 'PDF and EPUB ebooks to download'],
            'fashion' => ['name' => 'Fashion', 'description' => 'Clothing, bags and shoes'],
            'electronics' => ['name' => 'Electronics', 'description' => 'Gadgets and accessories'],
            'home-living' => ['name' => 'Home & Living', 'description' => 'Comforts for your home'],
            'beauty' => ['name' => 'Beauty', 'description' => 'Skin and personal care'],
        ];

        $position = 0;

        foreach ($categories as $slug => $category) {
            ShopCategory::query()->updateOrCreate(
                ['slug' => $slug],
                [
                    'name' => $category['name'],
                    'description' => $category['description'],
                    'position' => $position++,
                    'is_active' => true,
                ],
            );
        }

        $products = [
            ['Cotton T-Shirt', 'fashion', 15000, 80, 'Everyday crew-neck tee in soft combed cotton.'],
            ['Denim Jacket', 'fashion', 45000, 30, 'Classic mid-wash denim jacket with a relaxed fit.'],
            ['Canvas Tote', 'fashion', 12000, 60, 'Sturdy canvas tote for work, market runs and weekends.'],
            ['Running Shoes', 'fashion', 38000, 24, 'Lightweight trainers with breathable mesh upper.'],
            ['Wireless Earbuds', 'electronics', 55000, 40, 'Compact earbuds with charging case and touch controls.'],
            ['Smart Watch', 'electronics', 120000, 18, 'Fitness tracking, notifications and a bright AMOLED display.'],
            ['Power Bank 20,000mAh', 'electronics', 25000, 55, 'Fast-charging power bank with dual USB output.'],
            ['Bluetooth Speaker', 'electronics', 42000, 26, 'Portable speaker with deep bass and 12-hour battery.'],
            ['Ceramic Mug Set', 'home-living', 18000, 70, 'Set of four handmade-glaze mugs for tea and coffee.'],
            ['Cotton Bedsheet Set', 'home-living', 35000, 35, 'Breathable cotton bedsheet with two pillow covers.'],
            ['Table Lamp', 'home-living', 22000, 42, 'Warm LED table lamp with an adjustable neck.'],
            ['Face Serum', 'beauty', 28000, 50, 'Hydrating serum with vitamin C and hyaluronic acid.'],
            ['Lip Balm', 'beauty', 6000, 120, 'Shea butter lip balm for all-day moisture.'],
            ['Shampoo Bar', 'beauty', 9000, 90, 'Plastic-free shampoo bar with lemongrass oil.'],
        ];

        foreach ($products as [$name, $categorySlug, $price, $stock, $description]) {
            $category = ShopCategory::query()->where('slug', $categorySlug)->first();

            Product::query()->updateOrCreate(
                ['slug' => str($name)->slug()->value()],
                [
                    'shop_category_id' => $category?->id,
                    'name' => $name,
                    'description' => $description,
                    'sku' => 'AT-'.strtoupper(str($name)->slug()->replace('-', '')->substr(0, 8)->value()),
                    'price' => $price,
                    'currency' => 'MMK',
                    'stock_quantity' => $stock,
                    'is_active' => true,
                ],
            );
        }
    }
}
