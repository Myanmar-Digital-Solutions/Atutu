<?php

namespace Database\Seeders;

use App\Modules\Mate\Models\MateAvatarItem;
use App\Modules\Mate\Models\MateGift;
use Illuminate\Database\Seeder;

/**
 * Mate's two shelves: the gift catalogue and the avatar wardrobe.
 *
 * Both are data an operator owns, because both change with the season and neither should cost a
 * release. A rose can be retired before Valentine's, a winter coat added in December, and a
 * retired gift keeps its row because sends still point at it.
 *
 * The free items are load-bearing, not decoration. Every layer needs one at zero diamonds,
 * because `MateAvatarItem::starterCodes()` is what dresses a new member and an empty avatar is
 * the first thing that reads as a broken app.
 */
class MateSeeder extends Seeder
{
    /**
     * The gift ladder: a handful that costs nothing to send often, then the things a member
     * saves up for. The two VIP-only rows are the membership's visible perk — the same room,
     * one thing a non-member cannot send.
     *
     * @var list<array{code: string, name: string, name_myanmar: string, icon: string, diamonds: int, vip_only: bool, sort: int}>
     */
    private const GIFTS = [
        ['code' => 'rose', 'name' => 'Rose', 'name_myanmar' => 'ဂှုတ်ပွ', 'icon' => 'heart', 'diamonds' => 5, 'vip_only' => false, 'sort' => 10],
        ['code' => 'heart', 'name' => 'Heart', 'name_myanmar' => 'နှလုံးသား', 'icon' => 'heart', 'diamonds' => 10, 'vip_only' => false, 'sort' => 20],
        ['code' => 'tea', 'name' => 'Tea Leaf', 'name_myanmar' => 'လက်ဖက်ရည်', 'icon' => 'spa', 'diamonds' => 15, 'vip_only' => false, 'sort' => 30],
        ['code' => 'lantern', 'name' => 'Lantern', 'name_myanmar' => 'မီးအိမ်', 'icon' => 'stars', 'diamonds' => 30, 'vip_only' => false, 'sort' => 40],
        ['code' => 'thanaka', 'name' => 'Thanaka', 'name_myanmar' => 'သဘိန်ပန်း', 'icon' => 'spa', 'diamonds' => 50, 'vip_only' => false, 'sort' => 50],
        ['code' => 'pwe', 'name' => 'Pwe Festival', 'name_myanmar' => 'ပွဲ', 'icon' => 'campaign', 'diamonds' => 80, 'vip_only' => false, 'sort' => 60],
        ['code' => 'crown', 'name' => 'Crown', 'name_myanmar' => 'ရတနာထမင်း', 'icon' => 'trophy', 'diamonds' => 120, 'vip_only' => true, 'sort' => 70],
        ['code' => 'phoenix', 'name' => 'Phoenix', 'name_myanmar' => 'ဖီနစ်', 'icon' => 'wallet', 'diamonds' => 200, 'vip_only' => true, 'sort' => 80],
    ];

    /**
     * The wardrobe, layer by layer in paint order. `traits` is a drawing recipe rather than a
     * file, so Android, the web shell and a room seat render the same hat from one row.
     *
     * Every layer carries a zero-diamond row: that is the starter kit.
     *
     * @var list<array{code: string, kind: string, name: string, name_myanmar: string, diamonds: int, rarity: string, vip_only: bool, sort: int, traits: array<string, string>}>
     */
    private const AVATAR = [
        // Backgrounds
        ['code' => 'bg-mist', 'kind' => 'background', 'name' => 'Mist', 'name_myanmar' => 'မောခိုး', 'diamonds' => 0, 'rarity' => 'common', 'vip_only' => false, 'sort' => 10, 'traits' => ['colour' => '#F6E9F1', 'pattern' => 'plain']],
        ['code' => 'bg-lake', 'kind' => 'background', 'name' => 'Inle Lake', 'name_myanmar' => 'အင်းလေးကန်', 'diamonds' => 40, 'rarity' => 'common', 'vip_only' => false, 'sort' => 20, 'traits' => ['colour' => '#DCEBF5', 'pattern' => 'ripples']],
        ['code' => 'bg-dusk', 'kind' => 'background', 'name' => 'Bagan Dusk', 'name_myanmar' => 'ပုဂံညနေ', 'diamonds' => 90, 'rarity' => 'rare', 'vip_only' => false, 'sort' => 30, 'traits' => ['colour' => '#F3C98B', 'pattern' => 'sky']],
        ['code' => 'bg-aurora', 'kind' => 'background', 'name' => 'Aurora', 'name_myanmar' => 'ဝေယံရောင်', 'diamonds' => 220, 'rarity' => 'legendary', 'vip_only' => false, 'sort' => 40, 'traits' => ['colour' => '#2B2F6B', 'pattern' => 'aurora']],

        // Faces
        ['code' => 'face-round', 'kind' => 'face', 'name' => 'Round', 'name_myanmar' => 'မွယ်', 'diamonds' => 0, 'rarity' => 'common', 'vip_only' => false, 'sort' => 10, 'traits' => ['shape' => 'round', 'skin' => '#F2C6A0']],
        ['code' => 'face-oval', 'kind' => 'face', 'name' => 'Oval', 'name_myanmar' => 'အုဗယ်', 'diamonds' => 0, 'rarity' => 'common', 'vip_only' => false, 'sort' => 20, 'traits' => ['shape' => 'oval', 'skin' => '#E8B98C']],
        ['code' => 'face-square', 'kind' => 'face', 'name' => 'Square', 'name_myanmar' => 'စတုရန်း', 'diamonds' => 30, 'rarity' => 'common', 'vip_only' => false, 'sort' => 30, 'traits' => ['shape' => 'square', 'skin' => '#D89E6A']],

        // Hair
        ['code' => 'hair-bob', 'kind' => 'hair', 'name' => 'Bob', 'name_myanmar' => 'ဘုဘ်', 'diamonds' => 0, 'rarity' => 'common', 'vip_only' => false, 'sort' => 10, 'traits' => ['style' => 'bob', 'colour' => '#2B2118']],
        ['code' => 'hair-braid', 'kind' => 'hair', 'name' => 'Braid', 'name_myanmar' => 'ကျင်ကွေ့', 'diamonds' => 25, 'rarity' => 'common', 'vip_only' => false, 'sort' => 20, 'traits' => ['style' => 'braid', 'colour' => '#1F1A16']],
        ['code' => 'hair-longyi-knot', 'kind' => 'hair', 'name' => 'Topknot', 'name_myanmar' => 'ထမင်းချည်', 'diamonds' => 60, 'rarity' => 'rare', 'vip_only' => false, 'sort' => 30, 'traits' => ['style' => 'topknot', 'colour' => '#3A2A1E']],
        ['code' => 'hair-mohawk', 'kind' => 'hair', 'name' => 'Swept', 'name_myanmar' => 'ပုံစံမြှင့်', 'diamonds' => 120, 'rarity' => 'epic', 'vip_only' => false, 'sort' => 40, 'traits' => ['style' => 'swept', 'colour' => '#6D3B8C']],

        // Eyes
        ['code' => 'eyes-almond', 'kind' => 'eyes', 'name' => 'Almond', 'name_myanmar' => 'သစ်သီးစေး', 'diamonds' => 0, 'rarity' => 'common', 'vip_only' => false, 'sort' => 10, 'traits' => ['shape' => 'almond', 'colour' => '#3A2A1E']],
        ['code' => 'eyes-smile', 'kind' => 'eyes', 'name' => 'Smiling', 'name_myanmar' => 'ရယ်မော', 'diamonds' => 20, 'rarity' => 'common', 'vip_only' => false, 'sort' => 20, 'traits' => ['shape' => 'smile', 'colour' => '#3A2A1E']],
        ['code' => 'eyes-star', 'kind' => 'eyes', 'name' => 'Starlit', 'name_myanmar' => 'ကြယ်လင်း', 'diamonds' => 150, 'rarity' => 'epic', 'vip_only' => false, 'sort' => 30, 'traits' => ['shape' => 'star', 'colour' => '#7C5CD6']],

        // Outfit
        ['code' => 'outfit-longyi', 'kind' => 'outfit', 'name' => 'Longyi', 'name_myanmar' => 'လုံချည်', 'diamonds' => 0, 'rarity' => 'common', 'vip_only' => false, 'sort' => 10, 'traits' => ['style' => 'longyi', 'colour' => '#F4F1EA']],
        ['code' => 'outfit-htpazin', 'kind' => 'outfit', 'name' => 'HTPazin', 'name_myanmar' => 'သပြင်', 'diamonds' => 45, 'rarity' => 'common', 'vip_only' => false, 'sort' => 20, 'traits' => ['style' => 'htpazin', 'colour' => '#C8552F']],
        ['code' => 'outfit-blast', 'kind' => 'outfit', 'name' => 'Blast Suit', 'name_myanmar' => 'ဝတ်စုံ', 'diamonds' => 110, 'rarity' => 'rare', 'vip_only' => false, 'sort' => 30, 'traits' => ['style' => 'blast', 'colour' => '#2F4858']],
        ['code' => 'outfit-gala', 'kind' => 'outfit', 'name' => 'Gala', 'name_myanmar' => 'လူကြီးဝတ်', 'diamonds' => 260, 'rarity' => 'legendary', 'vip_only' => true, 'sort' => 40, 'traits' => ['style' => 'gala', 'colour' => '#1B1B2F']],

        // Auras
        ['code' => 'aura-none', 'kind' => 'aura', 'name' => 'None', 'name_myanmar' => 'မရှိ', 'diamonds' => 0, 'rarity' => 'common', 'vip_only' => false, 'sort' => 10, 'traits' => ['style' => 'none', 'colour' => '']],
        ['code' => 'aura-warm', 'kind' => 'aura', 'name' => 'Warm Glow', 'name_myanmar' => 'အပူတောက်', 'diamonds' => 70, 'rarity' => 'rare', 'vip_only' => false, 'sort' => 20, 'traits' => ['style' => 'warm', 'colour' => '#FFB86B']],
        ['code' => 'aura-cool', 'kind' => 'aura', 'name' => 'Cool Ring', 'name_myanmar' => 'အေးစက်လှိုင်း', 'diamonds' => 70, 'rarity' => 'rare', 'vip_only' => false, 'sort' => 30, 'traits' => ['style' => 'cool', 'colour' => '#6BC1FF']],

        // Frames
        ['code' => 'frame-none', 'kind' => 'frame', 'name' => 'None', 'name_myanmar' => 'မရှိ', 'diamonds' => 0, 'rarity' => 'common', 'vip_only' => false, 'sort' => 10, 'traits' => ['style' => 'none', 'colour' => '']],
        ['code' => 'frame-ring', 'kind' => 'frame', 'name' => 'Gold Ring', 'name_myanmar' => 'ရွှေကွင်း', 'diamonds' => 55, 'rarity' => 'common', 'vip_only' => false, 'sort' => 20, 'traits' => ['style' => 'ring', 'colour' => '#D4A017']],
        ['code' => 'frame-vip', 'kind' => 'frame', 'name' => 'VIP Frame', 'name_myanmar' => 'VIP ကွက်', 'diamonds' => 180, 'rarity' => 'epic', 'vip_only' => true, 'sort' => 30, 'traits' => ['style' => 'vip', 'colour' => '#FF3E8F']],
    ];

    public function run(): void
    {
        foreach (self::GIFTS as $gift) {
            MateGift::query()->updateOrCreate(
                ['code' => $gift['code']],
                $gift,
            );
        }

        foreach (self::AVATAR as $item) {
            MateAvatarItem::query()->updateOrCreate(
                ['code' => $item['code']],
                $item,
            );
        }
    }
}
