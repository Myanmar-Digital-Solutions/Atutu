<?php

namespace Database\Seeders;

use App\Modules\Shared\Models\City;
use App\Modules\Shared\Models\Country;
use Illuminate\Database\Seeder;

class MarketsSeeder extends Seeder
{
    public function run(): void
    {
        foreach ($this->countries() as $definition) {
            $cities = $definition['cities'];
            unset($definition['cities']);

            $country = Country::query()->updateOrCreate(
                ['code' => $definition['code']],
                $definition + ['is_active' => true],
            );

            foreach ($cities as $position => $city) {
                City::query()->updateOrCreate(
                    ['country_code' => $country->code, 'slug' => $city['slug']],
                    $city + ['is_active' => true, 'position' => $position],
                );
            }
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function countries(): array
    {
        return [
            [
                'code' => 'MM',
                'name' => 'Myanmar',
                'native_name' => 'မြန်မာ',
                'dial_code' => '95',
                'currency_code' => 'MMK',
                'timezone' => 'Asia/Yangon',
                'default_locale' => 'my',
                'locales' => ['my', 'en'],
                'position' => 0,
                'cities' => [
                    ['slug' => 'yangon', 'name' => 'Yangon', 'native_name' => 'ရန်ကုန်', 'latitude' => 16.8409, 'longitude' => 96.1735],
                    ['slug' => 'mandalay', 'name' => 'Mandalay', 'native_name' => 'မန္တလေး', 'latitude' => 21.9588, 'longitude' => 96.0891],
                    ['slug' => 'naypyidaw', 'name' => 'Naypyidaw', 'native_name' => 'နေပြည်တော်', 'latitude' => 19.7633, 'longitude' => 96.0785],
                    ['slug' => 'bago', 'name' => 'Bago', 'native_name' => 'ပဲခူး', 'latitude' => 17.3221, 'longitude' => 96.4663],
                    ['slug' => 'mawlamyine', 'name' => 'Mawlamyine', 'native_name' => 'မော်လမြိုင်', 'latitude' => 16.4905, 'longitude' => 97.6283],
                    ['slug' => 'pathein', 'name' => 'Pathein', 'native_name' => 'ပုသိမ်', 'latitude' => 16.7792, 'longitude' => 94.7321],
                    ['slug' => 'monywa', 'name' => 'Monywa', 'native_name' => 'မုံရွာ', 'latitude' => 22.1086, 'longitude' => 95.1358],
                    ['slug' => 'taunggyi', 'name' => 'Taunggyi', 'native_name' => 'တောင်ကြီး', 'latitude' => 20.7892, 'longitude' => 97.0378],
                    ['slug' => 'myitkyina', 'name' => 'Myitkyina', 'native_name' => 'မြစ်ကြီးနား', 'latitude' => 25.3833, 'longitude' => 97.3964],
                    ['slug' => 'sittwe', 'name' => 'Sittwe', 'native_name' => 'စစ်တွေ', 'latitude' => 20.1500, 'longitude' => 92.9000],
                    ['slug' => 'hpa-an', 'name' => 'Hpa-An', 'native_name' => 'ဘားအံ', 'latitude' => 16.8895, 'longitude' => 97.6343],
                    ['slug' => 'dawei', 'name' => 'Dawei', 'native_name' => 'ထားဝယ်', 'latitude' => 14.0823, 'longitude' => 98.1915],
                    ['slug' => 'myeik', 'name' => 'Myeik', 'native_name' => 'မြိတ်', 'latitude' => 12.4397, 'longitude' => 98.6003],
                    ['slug' => 'magway', 'name' => 'Magway', 'native_name' => 'မကွေး', 'latitude' => 20.1496, 'longitude' => 94.9320],
                    ['slug' => 'sagaing', 'name' => 'Sagaing', 'native_name' => 'စစ်ကိုင်း', 'latitude' => 21.8787, 'longitude' => 95.9797],
                    ['slug' => 'pyin-oo-lwin', 'name' => 'Pyin Oo Lwin', 'native_name' => 'ပြင်ဦးလွင်', 'latitude' => 22.0350, 'longitude' => 96.4568],
                ],
            ],
            [
                'code' => 'TH',
                'name' => 'Thailand',
                'native_name' => 'ประเทศไทย',
                'dial_code' => '66',
                'currency_code' => 'THB',
                'timezone' => 'Asia/Bangkok',
                'default_locale' => 'th',
                'locales' => ['th', 'en'],
                'position' => 1,
                'cities' => [
                    ['slug' => 'bangkok', 'name' => 'Bangkok', 'native_name' => 'กรุงเทพมหานคร', 'latitude' => 13.7563, 'longitude' => 100.5018],
                    ['slug' => 'chiang-mai', 'name' => 'Chiang Mai', 'native_name' => 'เชียงใหม่', 'latitude' => 18.7883, 'longitude' => 98.9853],
                    ['slug' => 'phuket', 'name' => 'Phuket', 'native_name' => 'ภูเก็ต', 'latitude' => 7.8804, 'longitude' => 98.3923],
                    ['slug' => 'pattaya', 'name' => 'Pattaya', 'native_name' => 'พัทยา', 'latitude' => 12.9236, 'longitude' => 100.8825],
                    ['slug' => 'hat-yai', 'name' => 'Hat Yai', 'native_name' => 'หาดใหญ่', 'latitude' => 7.0084, 'longitude' => 100.4767],
                    ['slug' => 'mae-sot', 'name' => 'Mae Sot', 'native_name' => 'แม่สอด', 'latitude' => 16.7100, 'longitude' => 98.5700],
                ],
            ],
            [
                'code' => 'SG',
                'name' => 'Singapore',
                'native_name' => 'Singapore',
                'dial_code' => '65',
                'currency_code' => 'SGD',
                'timezone' => 'Asia/Singapore',
                'default_locale' => 'en',
                'locales' => ['en', 'zh', 'ms', 'ta'],
                'position' => 2,
                'cities' => [
                    ['slug' => 'singapore', 'name' => 'Singapore', 'native_name' => 'Singapore', 'latitude' => 1.3521, 'longitude' => 103.8198],
                ],
            ],
            [
                'code' => 'MY',
                'name' => 'Malaysia',
                'native_name' => 'Malaysia',
                'dial_code' => '60',
                'currency_code' => 'MYR',
                'timezone' => 'Asia/Kuala_Lumpur',
                'default_locale' => 'ms',
                'locales' => ['ms', 'en', 'zh', 'ta'],
                'position' => 3,
                'cities' => [
                    ['slug' => 'kuala-lumpur', 'name' => 'Kuala Lumpur', 'native_name' => 'Kuala Lumpur', 'latitude' => 3.1390, 'longitude' => 101.6869],
                    ['slug' => 'george-town', 'name' => 'George Town', 'native_name' => 'George Town', 'latitude' => 5.4141, 'longitude' => 100.3288],
                    ['slug' => 'johor-bahru', 'name' => 'Johor Bahru', 'native_name' => 'Johor Bahru', 'latitude' => 1.4927, 'longitude' => 103.7414],
                    ['slug' => 'ipoh', 'name' => 'Ipoh', 'native_name' => 'Ipoh', 'latitude' => 4.5975, 'longitude' => 101.0901],
                    ['slug' => 'kota-kinabalu', 'name' => 'Kota Kinabalu', 'native_name' => 'Kota Kinabalu', 'latitude' => 5.9804, 'longitude' => 116.0735],
                    ['slug' => 'kuching', 'name' => 'Kuching', 'native_name' => 'Kuching', 'latitude' => 1.5533, 'longitude' => 110.3592],
                ],
            ],
        ];
    }
}
