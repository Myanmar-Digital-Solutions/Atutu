<?php

namespace Database\Seeders;

use App\Modules\Expo\Models\ExpoAnnouncement;
use App\Modules\Expo\Models\ExpoBooth;
use App\Modules\Expo\Models\ExpoEvent;
use App\Modules\Expo\Models\ExpoExhibitor;
use App\Modules\Expo\Models\ExpoHall;
use App\Modules\Users\Models\User;
use Illuminate\Database\Seeder;

/**
 * The 2026 Myanmar-China Investment and Trade Expo, as announced.
 *
 * What is written here comes from the organiser's own announcement: the venue, the
 * 16-20 December window, and the zone list (government departments, the states and
 * regions, consumer goods, industrial raw materials, agricultural machinery and spare
 * parts, construction materials, local products, and the cultural programme).
 *
 * What is deliberately NOT here is a list of company names and a booth allocation,
 * because nobody outside the organising committee has that. The grid of booths is real
 * geometry waiting for the exhibitor sheet, not a mock-up of tenants: an organiser who
 * imports their list gets their own stand numbers on a plan they can recognise, and a
 * fabricated company in a production system is worse than an empty one.
 */
class ExpoSeeder extends Seeder
{
    /**
     * The zones named in the announcement, in the order a visitor walks them: the
     * official half first, then the goods, then the local products.
     *
     * @var list<array{code: string, name: string, name_myanmar: string, sector: string, booths: int}>
     */
    private const ZONES = [
        ['code' => 'G', 'name' => 'Government departments', 'name_myanmar' => 'အစိုးရဌာနများ', 'sector' => 'government', 'booths' => 24],
        ['code' => 'SR', 'name' => 'States and regions', 'name_myanmar' => 'တိုင်းဒေသကြီးနှင့် ပြည်နယ်များ', 'sector' => 'regional_pavilion', 'booths' => 28],
        ['code' => 'CG', 'name' => 'Consumer goods', 'name_myanmar' => 'စားသုံးကုန်ပစ္စည်းများ', 'sector' => 'consumer_goods', 'booths' => 48],
        ['code' => 'IR', 'name' => 'Industrial raw materials', 'name_myanmar' => 'စက်မှုကုန်ကြမ်းပစ္စည်းများ', 'sector' => 'raw_materials', 'booths' => 32],
        ['code' => 'AM', 'name' => 'Agricultural machinery and spare parts', 'name_myanmar' => 'စိုက်ပျိုးရေးစက်ပစ္စည်းနှင့် အစိတ်အပိုင်းများ', 'sector' => 'agri_machinery', 'booths' => 36],
        ['code' => 'CB', 'name' => 'Construction materials', 'name_myanmar' => 'ဆောက်လုပ်ရေးပစ္စည်းများ', 'sector' => 'construction', 'booths' => 32],
        ['code' => 'LP', 'name' => 'Myanmar local products', 'name_myanmar' => 'ပြည်တွင်းထုတ်ကုန်များ', 'sector' => 'local_products', 'booths' => 36],
    ];

    /**
     * The seven states and seven regions, plus the Naypyidaw Council, which the
     * announcement says each get a zone of their own.
     *
     * @var list<array{name: string, name_myanmar: string}>
     */
    private const PAVILIONS = [
        ['name' => 'Kachin State', 'name_myanmar' => 'ကချင်ပြည်နယ်'],
        ['name' => 'Kayah State', 'name_myanmar' => 'ကယားပြည်နယ်'],
        ['name' => 'Kayin State', 'name_myanmar' => 'ကရင်ပြည်နယ်'],
        ['name' => 'Chin State', 'name_myanmar' => 'ချင်းပြည်နယ်'],
        ['name' => 'Mon State', 'name_myanmar' => 'မွန်ပြည်နယ်'],
        ['name' => 'Rakhine State', 'name_myanmar' => 'ရခိုင်ပြည်နယ်'],
        ['name' => 'Shan State', 'name_myanmar' => 'ရှမ်းပြည်နယ်'],
        ['name' => 'Magway Region', 'name_myanmar' => 'မကွေးတိုင်းဒေသကြီး'],
        ['name' => 'Mandalay Region', 'name_myanmar' => 'မန္တလေးတိုင်းဒေသကြီး'],
        ['name' => 'Bago Region', 'name_myanmar' => 'ပဲခူးတိုင်းဒေသကြီး'],
        ['name' => 'Yangon Region', 'name_myanmar' => 'ရန်ကုန်တိုင်းဒေသကြီး'],
        ['name' => 'Ayeyarwady Region', 'name_myanmar' => 'ဧရာဝတီတိုင်းဒေသကြီး'],
        ['name' => 'Sagaing Region', 'name_myanmar' => 'စစ်ကိုင်းတိုင်းဒေသကြီး'],
        ['name' => 'Tanintharyi Region', 'name_myanmar' => 'တနင်္သာရီတိုင်းဒေသကြီး'],
        ['name' => 'Naypyidaw Council', 'name_myanmar' => 'နေပြည်တော်ဦးစီးအဖွဲ့'],
    ];

    public function run(): void
    {
        $event = ExpoEvent::updateOrCreate(['slug' => 'myanmar-china-trade-expo-2026'], [
            'name' => 'Myanmar-China Investment and Trade Expo 2026',
            'name_myanmar' => 'မြန်မာ-တရုတ် ရင်းနှီးမြှုပ်နှံမှုနှင့် ကုန်သွယ်ရေး ပြပွဲ ၂၀၂၆',
            'tagline' => 'Belt and Road cooperation under the China-Myanmar Economic Corridor.',
            'description' => 'A five-day trade exhibition running alongside the investment and business '
                .'networking summit, held on the 13th International Day of the Belt and Road. Consumer goods, '
                .'industrial raw materials, agricultural machinery and spare parts, construction materials and '
                .'distinctive Myanmar products are shown and sold, some at preferential prices, with government '
                .'department booths, state and region zones, and an artistic and cultural programme.',
            'organizer_name' => 'Myanmar Belt and Road Development Co., Ltd.',
            'venue_name' => 'Naypyidaw People’s Square',
            'venue_address' => 'Naypyidaw People’s Square, Nay Pyi Taw',
            'city' => 'Naypyidaw',
            'starts_at' => '2026-12-16 09:00:00',
            'ends_at' => '2026-12-20 18:00:00',
            // Assumed until the organising committee confirms them; the page shows these
            // hours, so a wrong guess is visible rather than silently wrong downstream.
            'daily_open_time' => '09:00',
            'daily_close_time' => '18:00',
            'theme_color' => '#C8102E',
            'entry_note' => 'Open to trade visitors and the public. Check the notices tab for the day’s programme.',
            'highlights' => [
                ['title' => '13th International Day of the Belt and Road', 'body' => 'The expo opens on 16 December, the International Day of the Silk Road, marking thirteen years of the initiative.'],
                ['title' => 'Summit before the floor opens', 'body' => 'An investment and business networking summit runs on 15 December, the day before the exhibition begins.'],
                ['title' => 'China-Myanmar Economic Corridor', 'body' => 'The fair is staged under the CMEC framework, aimed at bilateral trade, investment leads and industrial connectivity.'],
                ['title' => 'Preferential prices', 'body' => 'Some goods are sold at discounted prices during the five exhibition days.'],
            ],
            'status' => ExpoEvent::STATUS_PUBLISHED,
            'is_featured' => true,
            'published_at' => now(),
        ]);

        // A fair no account runs is a fair no one can post notices or move booths. The
        // organiser's own login does not exist until the committee gives one, so the platform
        // admin is attached and can hand the fair to real staff accounts from the desk. Only
        // filled when empty — a re-seed must never take the fair away from its owner.
        if ($event->organizer_user_id === null) {
            $admin = User::query()->where('is_admin', true)->orderBy('id')->value('id');

            if ($admin !== null) {
                $event->forceFill(['organizer_user_id' => $admin])->save();
            }
        }

        $this->seedZones($event);
        $this->seedPavilions($event);
        $this->seedNotices($event);
    }

    private function seedZones(ExpoEvent $event): void
    {
        foreach (self::ZONES as $index => $zone) {
            $hall = ExpoHall::updateOrCreate([
                'expo_event_id' => $event->id,
                'code' => $zone['code'],
            ], [
                'name' => $zone['name'],
                'name_myanmar' => $zone['name_myanmar'],
                'map_width' => 1000,
                'map_height' => 640,
                'position' => $index,
                'is_active' => true,
            ]);

            $this->seedGrid($hall, $zone['booths'], $zone['code']);
        }
    }

    /**
     * Aisles of equal stands, laid out left to right in the hall's own pixel space. Real
     * stand numbers and sizes come from the floor sheet the organiser holds; this is the
     * scaffold that lets them paste it in and see the plan fill up.
     */
    private function seedGrid(ExpoHall $hall, int $count, string $prefix): void
    {
        $columns = 6;
        $width = 140;
        $height = 92;
        $gapX = 24;
        $gapY = 22;
        $offsetX = 40;
        $offsetY = 50;

        for ($n = 1; $n <= $count; $n++) {
            $slot = $n - 1;
            $col = $slot % $columns;
            $row = intdiv($slot, $columns);

            ExpoBooth::updateOrCreate([
                'expo_hall_id' => $hall->id,
                'code' => $prefix.'-'.str_pad((string) $n, 2, '0', STR_PAD_LEFT),
            ], [
                'expo_event_id' => $hall->expo_event_id,
                'kind' => $col === 0 || $col === $columns - 1 ? ExpoBooth::KIND_PREMIUM : ExpoBooth::KIND_STANDARD,
                'size_sqm' => 9 + ($col % 3) * 6,
                'pos_x' => $offsetX + $col * ($width + $gapX),
                'pos_y' => $offsetY + $row * ($height + $gapY),
                'pos_w' => $width,
                'pos_h' => $height,
                'zone' => $hall->name,
                'status' => ExpoBooth::STATUS_AVAILABLE,
                'is_active' => true,
            ]);
        }
    }

    /**
     * One pavilion per state and region in the states-and-regions zone, in hall order.
     * They are announced as zones, not as confirmed tenants, so each one arrives as a
     * reserved stand with nothing but its name against it.
     */
    private function seedPavilions(ExpoEvent $event): void
    {
        $hall = ExpoHall::query()
            ->where('expo_event_id', $event->id)
            ->where('code', 'SR')
            ->first();

        if ($hall === null) {
            return;
        }

        $free = ExpoBooth::query()
            ->where('expo_hall_id', $hall->id)
            ->orderBy('code')
            ->get();

        foreach (self::PAVILIONS as $index => $pavilion) {
            $exhibitor = ExpoExhibitor::updateOrCreate([
                'expo_event_id' => $event->id,
                'code' => 'SR-'.str_pad((string) ($index + 1), 2, '0', STR_PAD_LEFT),
            ], [
                'name' => $pavilion['name'],
                'name_myanmar' => $pavilion['name_myanmar'],
                'country' => 'Myanmar',
                'country_code' => 'MM',
                'sector' => 'regional_pavilion',
                'summary' => 'Regional zone announced by the organiser. Products and stand details are pending confirmation.',
                'status' => ExpoExhibitor::STATUS_PUBLISHED,
            ]);

            $booth = $free->get($index);

            if ($booth !== null) {
                $booth->update([
                    'expo_exhibitor_id' => $exhibitor->id,
                    'label' => $pavilion['name'],
                    'status' => ExpoBooth::STATUS_RESERVED,
                ]);
            }
        }
    }

    /**
     * Two notices, both of which are already public knowledge about the fair. Everything
     * a hall manager would post during the day — gate changes, lost property, a
     * performance time — is written from the desk, not seeded.
     */
    private function seedNotices(ExpoEvent $event): void
    {
        $notes = [
            [
                'title' => 'Five exhibition days, 16 to 20 December',
                'title_myanmar' => 'ပြပွဲငါးရက် — ဒီဇင်ဘာ ၁၆ မှ ၂၀',
                'body' => 'The trade exhibition runs from Tuesday 16 December to Saturday 20 December at Naypyidaw '
                    .'People’s Square. The investment and business networking summit takes place the day before, on 15 December.',
                'body_myanmar' => 'ကုန်ပစ္စည်းပြပွဲကို ဒီဇင်ဘာ ၁၆ ရက်မှ ၂၀ ရက်အထိ နေပြည်တော် ပြည်သူ့ရင်ပြင်တွင် ကျင်းပပါမည်။ '
                    .'ရင်းနှီးမြှုပ်နှံမှုနှင့် လုပ်ငန်းဆိုင်ရာ ဆုံတွေ့ပွဲကို ဒီဇင်ဘာ ၁၅ ရက်တွင် ကျင်းပပါမည်။',
                'kind' => ExpoAnnouncement::KIND_SCHEDULE,
                'is_pinned' => true,
            ],
            [
                'title' => 'Preferential prices during the expo',
                'title_myanmar' => 'ပြပွဲအတွင်း အထူးဈေးနှုန်းများ',
                'body' => 'Some goods across the consumer, industrial raw material, agricultural machinery, construction '
                    .'and local product zones are offered at preferential prices for the duration of the fair.',
                'body_myanmar' => 'စားသုံးကုန်ပစ္စည်း၊ စက်မှုကုန်ကြမ်း၊ စိုက်ပျိုးရေးစက်ပစ္စည်း၊ ဆောက်လုပ်ရေးပစ္စည်းနှင့် '
                    .'ပြည်တွင်းထုတ်ကုန် ဇုန်များရှိ ကုန်ပစ္စည်းအချို့ကို ပြပွဲကာလအတွင်း အထူးဈေးနှုန်းဖြင့် ရောင်းချပါမည်။',
                'kind' => ExpoAnnouncement::KIND_INFO,
                'is_pinned' => false,
            ],
        ];

        foreach ($notes as $index => $note) {
            ExpoAnnouncement::updateOrCreate([
                'expo_event_id' => $event->id,
                'title' => $note['title'],
            ], $note + [
                'kind' => ExpoAnnouncement::KIND_INFO,
                'is_pinned' => false,
                'published_at' => now()->subDays(max(0, 2 - $index)),
            ]);
        }
    }
}
