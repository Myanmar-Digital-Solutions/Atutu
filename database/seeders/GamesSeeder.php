<?php

namespace Database\Seeders;

use App\Modules\Games\Models\Game;
use App\Modules\Games\Models\GameScore;
use App\Modules\Games\Models\GameSession;
use App\Modules\Users\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;

/**
 * The opening shelf: two Myanmar-made browser games that really run, and two games
 * that have been played in Myanmar for centuries and are not going to run anywhere.
 *
 * Atutu hosts none of the bytes. Both makers say so in their own terms — OpenTaxi
 * forbids copying the game or putting it up on another site or app, and Mingalar Town
 * keeps its art and worlds to itself — so these rows carry the address of the door,
 * the credit line, and nothing that belongs to the maker.
 *
 * Scores are seeded as claims in the queue, not as results: a verified row here shows
 * a number a reviewer has read, and reward_points stays at zero because no human
 * actually sat at the desk. Anyone who wants the ATT leg runs the review screen.
 */
class GamesSeeder extends Seeder
{
    public function run(): void
    {
        $producer = User::query()->where('is_admin', true)->orderBy('id')->value('id');
        $now = Carbon::now();

        foreach ($this->shelf() as $game) {
            Game::query()->updateOrCreate(
                ['slug' => $game['slug']],
                $game + ['created_by' => $producer],
            );
        }

        $this->plays($now);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function shelf(): array
    {
        return [
            [
                'slug' => 'opentaxi',
                'name' => 'OpenTaxi',
                'name_myanmar' => 'တက္ကစီ',
                'tagline' => 'Drive a Yangon taxi past Sule, then take the moat road in Mandalay.',
                'tagline_myanmar' => 'ရန်ကုန်တက္ကစီ မောင်းပြီး မန္တလေးလမ်းတွေမှာ သွားပါ',
                'description' => 'A taxi driver sim that runs in the browser and installs nothing. Pick up fares around Sule Pagoda and the Strand, take the Circular Line, float a lantern on Inya Lake, or drive Mandalay\'s moat road at sunset. Taxi or motorbike, fare work or a joyride — switch with Y while stopped. The city keeps its traffic, its pedestrians, its red lights and their fines, and the hour and the weather are yours to set. There is a garage, a wardrobe and a running tally of every kilometre driven.',
                'publisher' => 'Nyein Chan Ko Ko',
                'publisher_url' => 'https://myanmar.opentaxi.world/opentaxi/',
                'attribution' => 'OpenTaxi © 2026 OpenTaxi, Nyein Chan Ko Ko. Streets, buildings and lakes are OpenStreetMap contributors under the ODbL; the models, fonts, icons and public-domain scores keep their own licences. Atutu links out and re-hosts nothing.',
                'terms_url' => 'https://myanmar.opentaxi.world/opentaxi/terms.html',
                'kind' => Game::KIND_PLAYABLE,
                'genre' => Game::GENRE_DRIVING,
                'play_url' => 'https://myanmar.opentaxi.world/opentaxi/',
                'android_url' => 'https://play.google.com/store/apps/details?id=world.opentaxi.app',
                'platforms' => ['web', 'android'],
                'languages' => ['my', 'en'],
                'controls' => 'W A S D or the arrow keys to drive, the mouse to look around, Y to change vehicle while stopped, Esc to close a menu.',
                'origin_country' => 'MM',
                'is_multiplayer' => false,
                'score_metric' => 'km',
                'score_label' => 'Distance driven',
                'score_unit' => 'km',
                'higher_is_better' => true,
                'min_play_seconds' => 120,
                'status' => Game::STATUS_PUBLISHED,
                'is_featured' => true,
                'sort_order' => 1,
            ],
            [
                'slug' => 'mingalar-town',
                'name' => 'Mingalar Town',
                'name_myanmar' => 'မင်္ဂလာမြို့',
                'tagline' => 'Walk into a Burmese town with your friends and stay a while.',
                'tagline_myanmar' => 'မိတ်ဆွေတွေနဲ့ မင်္ဂလာမြို့ထဲ ဝင်ပြီး ကြာကြာနေပါ',
                'description' => 'A shared Burmese town you walk around in a browser. Four worlds — Yangon · Sule, Mandalay Palace, Hpa-An and Bagan — with a chat that carries the whole town in your language, a wardrobe, postcards to send, a bicycle of your own, friends, and a timed quiz in the middle of the square. Level up and the unlocks come to you. Choose a character, drag or tap where you want to go, and one hand is enough.',
                'publisher' => 'Mingalar Town',
                'publisher_url' => 'https://mingalartown.com/',
                'attribution' => 'Mingalar Town runs on three.js. Its art, worlds and code are the maker\'s own and stay on the maker\'s site — Atutu links out and re-hosts nothing.',
                'terms_url' => 'https://mingalartown.com/terms.html',
                'kind' => Game::KIND_PLAYABLE,
                'genre' => Game::GENRE_MMO,
                'play_url' => 'https://mingalartown.com/',
                'platforms' => ['web'],
                'languages' => ['en', 'my'],
                'controls' => 'One-handed: drag the stick or tap where you want to go, W A S D on a keyboard, pinch on touch or scroll the wheel to zoom.',
                'origin_country' => 'MM',
                'is_multiplayer' => true,
                'score_metric' => 'xp',
                'score_label' => 'Experience earned',
                'score_unit' => 'XP',
                'higher_is_better' => true,
                'min_play_seconds' => 180,
                'status' => Game::STATUS_PUBLISHED,
                'is_featured' => true,
                'sort_order' => 2,
            ],
            [
                'slug' => 'chinlone',
                'name' => 'Chinlone',
                'name_myanmar' => 'ခြင်းလုံး',
                'tagline' => 'The cane-ball circle: keep it airborne, never with your hands.',
                'tagline_myanmar' => 'ခြင်းလုံး — လက်မသုံးဘဲ လုံးမကျအောင် ကစားပါ',
                'description' => 'Played in Myanmar for about 1,500 years, first as a performance for royalty, which is why it looks like dance and moves like martial arts. The ball is hand-woven rattan and sounds like a basket when it is struck. Six kickers walk in a circle with one in the centre, passing without hands — feet, knees, chest, head. Nobody is trying to beat anybody: the point is to keep the ball off the ground as long and as beautifully as the circle can. The solo form is called tapandaing. A rulebook was written in 1953 and the first official competition was held in Yangon that year; the game has been contested at the SEA Games, and its cousins are Vietnamese da cau, Laotian kator and sepak raga.',
                'publisher' => 'Myanmar tradition',
                'attribution' => 'Rules summary after the standard accounts of chinlone. No play address — it happens on a real lawn, with a woven ball.',
                'kind' => Game::KIND_PHYSICAL,
                'genre' => Game::GENRE_TRADITIONAL,
                'platforms' => ['offline'],
                'languages' => ['my', 'en'],
                'controls' => 'Six kickers in a circle, one in the centre; any body part except the hands.',
                'origin_country' => 'MM',
                'is_multiplayer' => true,
                'status' => Game::STATUS_PUBLISHED,
                'is_featured' => false,
                'sort_order' => 3,
            ],
            [
                'slug' => 'sittuyin',
                'name' => 'Sittuyin',
                'name_myanmar' => 'စစ်တုရင်',
                'tagline' => 'Burmese chess: an army you place yourself, on a board cut by generals\' lines.',
                'tagline_myanmar' => 'မြန်မာ့စစ်တုရင် — ကိုယ့်တပ်ကို ကိုယ်စီစဉ်ရသော ပွဲ',
                'description' => 'A direct offspring of chaturanga, in Myanmar since about the 8th century; the name means the four arms of the army — chariot, elephant, cavalry, infantry. The board is eight by eight with no alternating colours and two diagonals drawn corner to corner, the sit-ke-myin, the generals\' lines. Only the eight feudal lords (nè) start on the board, and each player then spends eight moves placing the rest anywhere on their own half — in tournament play a curtain stands down the middle so neither side sees the other\'s deployment. The king is the min-gyi, one step in any direction; the general is the sit-ke, one step diagonally only; the elephant is the sin, one step diagonally or one step forward; the horse moves as in chess; the chariot moves as a rook. A feudal lord promotes to general only on the marked diagonals, and only if its own general has already been captured — pass that square and the chance is gone. Checkmate wins; stalemate is not allowed. The pieces are red and black, usually carved wood.',
                'publisher' => 'Myanmar tradition',
                'attribution' => 'Rules summary after the standard accounts of sittuyin. No play address — the board is carved wood, red and black.',
                'kind' => Game::KIND_PHYSICAL,
                'genre' => Game::GENRE_BOARD,
                'platforms' => ['offline'],
                'languages' => ['my', 'en'],
                'controls' => 'Two players; deploy on your own half, then move. King, general, elephant, horse, chariot, eight feudal lords.',
                'origin_country' => 'MM',
                'is_multiplayer' => true,
                'status' => Game::STATUS_PUBLISHED,
                'is_featured' => false,
                'sort_order' => 4,
            ],
        ];
    }

    /**
     * Heads on the shelf and claims in the queue. Openings are stamped inside the
     * playing window so a board shows somebody driving right now, and older ones stay
     * as history for the resume rail.
     */
    private function plays(Carbon $now): void
    {
        $members = User::query()->where('is_admin', false)->orderBy('id')->limit(10)->pluck('id')->all();

        if ($members === []) {
            return;
        }

        $gates = [
            'opentaxi' => ['km', [148.5, 96.2, 61.75], [22.3, 7.8]],
            'mingalar-town' => ['xp', [9450, 5120, 2380], [1340]],
        ];

        foreach ($gates as $slug => [$metric, $verified, $pending]) {
            $game = Game::query()->where('slug', $slug)->first();

            if ($game === null) {
                continue;
            }

            GameScore::query()->where('game_id', $game->id)->delete();
            GameSession::query()->where('game_id', $game->id)->delete();

            $opens = [];

            // Three openings inside the playing window so the shelf shows heads, and a
            // few older ones behind them so the resume rail has a past.
            foreach ([1, 0, 4, 27, 61] as $index => $minutesAgo) {
                $opens[] = $this->open($game->id, $members[$index % count($members)], 17 + $index * 9, $now->copy()->subMinutes($minutesAgo), $index === 3
                    ? GameSession::SOURCE_ANDROID
                    : GameSession::SOURCE_WEB);
            }

            foreach ([1, 3, 6] as $index => $daysAgo) {
                $opens[] = $this->open($game->id, $members[($index + 4) % count($members)], 88 + $index * 13, $now->copy()->subDays($daysAgo), GameSession::SOURCE_WEB);
            }

            $game->forceFill(['plays_count' => count($opens)])->save();

            // No reviewer ran, so a verified row here carries no points: ATT is minted
            // at the desk, and a seeder that minted it would be a wallet leak.
            foreach ($verified as $index => $value) {
                GameScore::query()->forceCreate([
                    'game_id' => $game->id,
                    'user_id' => $members[$index % count($members)],
                    'game_session_id' => $opens[count($opens) - 1 - $index],
                    'metric' => $metric,
                    'value' => $value,
                    'display' => $this->display($metric, $value),
                    'status' => GameScore::STATUS_VERIFIED,
                    'reviewed_at' => $now->copy()->subHours(2 + $index),
                    'reward_points' => 0,
                    'created_at' => $now->copy()->subDays(1 + $index),
                ]);
            }

            foreach ($pending as $index => $value) {
                GameScore::query()->forceCreate([
                    'game_id' => $game->id,
                    'user_id' => $members[(count($verified) + $index) % count($members)],
                    'game_session_id' => $opens[$index],
                    'metric' => $metric,
                    'value' => $value,
                    'display' => $this->display($metric, $value),
                    'note' => $metric === 'km'
                        ? 'Sunday drive, no red lights.'
                        : 'Quiz night in Sule square.',
                    'status' => GameScore::STATUS_PENDING,
                    'created_at' => $now->copy()->subMinutes(9 + $index * 4),
                ]);
            }
        }
    }

    private function open(int $gameId, int $memberId, int $octet, Carbon $at, string $source): int
    {
        return GameSession::query()->forceCreate([
            'game_id' => $gameId,
            'user_id' => $memberId,
            'ip_hash' => $this->ipHash('203.114.108.'.$octet),
            'source' => $source,
            'created_at' => $at,
        ])->id;
    }

    private function display(string $metric, float $value): string
    {
        return $metric === 'xp'
            ? number_format($value).' XP'
            : number_format($value, 2).' km';
    }

    private function ipHash(string $ip): string
    {
        return hash('sha256', $ip.'|'.(string) config('app.key'));
    }
}
