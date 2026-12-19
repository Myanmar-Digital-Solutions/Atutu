<?php

namespace App\Modules\Meetup\Support;

/**
 * The interest list a group and its events are filed under.
 *
 * Fixed in code rather than a table: browsing, recommendations and the admin
 * screens all need the same short list, and an operator adding a nineteenth
 * bucket would need the seeders and both clients to notice first.
 */
final class MeetupCategories
{
    /**
     * @var array<string, array{name: string, myanmar: string, icon: string}>
     */
    public const LIST = [
        'tech' => ['name' => 'Tech & Building', 'myanmar' => 'နည်းပညာ', 'icon' => 'smartphone'],
        'language' => ['name' => 'Languages', 'myanmar' => 'ဘာသာစကား', 'icon' => 'translate'],
        'sports' => ['name' => 'Sports & Running', 'myanmar' => 'အားကစား', 'icon' => 'sports'],
        'wellness' => ['name' => 'Yoga & Wellness', 'myanmar' => 'ကျန်းမာရေး', 'icon' => 'spa'],
        'arts' => ['name' => 'Art & Photography', 'myanmar' => 'အနုပညာ', 'icon' => 'image'],
        'music' => ['name' => 'Music & Film', 'myanmar' => 'တေးသံနှင့် ရုပ်ရှင်', 'icon' => 'movie'],
        'food' => ['name' => 'Food & Drink', 'myanmar' => 'အစားအသောက်', 'icon' => 'restaurant'],
        'books' => ['name' => 'Books & Writing', 'myanmar' => 'စာပေ', 'icon' => 'menu_book'],
        'business' => ['name' => 'Business & Careers', 'myanmar' => 'လုပ်ငန်းနှင့် အလုပ်အကိုင်', 'icon' => 'business'],
        'learning' => ['name' => 'Learning & Skills', 'myanmar' => 'သင်ယူမှု', 'icon' => 'school'],
        'outdoors' => ['name' => 'Travel & Outdoors', 'myanmar' => 'ခရီးနှင့် သဘာဝ', 'icon' => 'partly_cloudy_day'],
        'gaming' => ['name' => 'Games', 'myanmar' => 'ဂိမ်း', 'icon' => 'games'],
        'community' => ['name' => 'Community & Volunteering', 'myanmar' => 'လူမှုအဖွဲ့နှင့် စေတနာ့ဝန်ထမ်း', 'icon' => 'volunteer_activism'],
        'faith' => ['name' => 'Faith & Reflection', 'myanmar' => 'ယုံကြည်မှု', 'icon' => 'self_improvement'],
        'family' => ['name' => 'Parents & Family', 'myanmar' => 'မိသားစု', 'icon' => 'users'],
    ];

    /**
     * @return list<string>
     */
    public static function keys(): array
    {
        return array_keys(self::LIST);
    }

    public static function has(?string $key): bool
    {
        return $key !== null && isset(self::LIST[$key]);
    }

    /**
     * @return array{name: string, myanmar: string, icon: string}|null
     */
    public static function find(?string $key): ?array
    {
        return self::LIST[$key] ?? null;
    }

    /**
     * The validation rule every category field shares.
     */
    public static function rule(): string
    {
        return 'in:'.implode(',', self::keys());
    }

    /**
     * @return list<array<string, string>>
     */
    public static function payload(): array
    {
        $rows = [];

        foreach (self::LIST as $key => $row) {
            $rows[] = ['key' => $key] + $row;
        }

        return $rows;
    }
}
