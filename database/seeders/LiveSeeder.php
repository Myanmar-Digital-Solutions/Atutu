<?php

namespace Database\Seeders;

use App\Modules\Live\Models\LiveMatch;
use App\Modules\Live\Models\LiveViewEvent;
use App\Modules\Users\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;

/**
 * A broadcast week for the Live hub: a football match on air right now, a Lethwei card
 * behind the membership door, fixtures still counting down, a finished fight whose
 * result was typed in, and one match only the replay of which is left.
 *
 * The names, scorelines and channels are invented. The feed addresses are dead demo
 * links on purpose — Atutu embeds whatever the broadcaster publishes, so a seeder must
 * not point a demo install at somebody's real stream.
 */
class LiveSeeder extends Seeder
{
    public function run(): void
    {
        $producer = User::query()->where('is_admin', true)->orderBy('id')->value('id');
        $now = Carbon::now();

        foreach ($this->schedule($now) as $fixture) {
            LiveMatch::query()->updateOrCreate(
                ['slug' => $fixture['slug']],
                $fixture + ['created_by' => $producer],
            );
        }

        $this->audience($now);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function schedule(Carbon $now): array
    {
        return [
            [
                'slug' => 'm2-elite-yangon-united-vs-shan-united',
                'title' => 'Yangon United vs Shan United',
                'title_myanmar' => 'ရန်ကုန် ယူနိုက်တက် နှင့် ရှန် ယူနိုက်တက်',
                'sport' => LiveMatch::SPORT_FOOTBALL,
                'competition' => 'M2 Elite Therapeutics League 2026',
                'stage' => 'Matchday 12',
                'contestant_a' => 'Yangon United',
                'contestant_b' => 'Shan United',
                'score_a' => 1,
                'score_b' => 0,
                'venue' => 'Thuwunna Stadium',
                'city' => 'Yangon',
                'timezone' => 'Asia/Yangon',
                'starts_at' => $now->copy()->subMinutes(42),
                'ends_at' => $now->copy()->addMinutes(63),
                'feed_url' => 'https://www.youtube.com/watch?v=atutu-demo-football',
                'feed_kind' => LiveMatch::FEED_YOUTUBE,
                'broadcaster_name' => 'SKY NET Free to Air',
                'access' => LiveMatch::ACCESS_FREE,
                'status' => LiveMatch::STATUS_PUBLISHED,
                'is_featured' => true,
            ],
            [
                'slug' => 'lethwei-all-star-brawl-card',
                'title' => 'Lethwei All-Star Brawl Card',
                'title_myanmar' => 'လက်ဝှေ့ အားစတား ပွဲတော်',
                'sport' => LiveMatch::SPORT_LETHWEI,
                'competition' => 'All-Star Brawl Series',
                'stage' => 'Main card · 5-round headbutt bout',
                'contestant_a' => 'Dan Myint Kyaing',
                'contestant_b' => 'Hnin Wai La',
                'score_a' => 2,
                'score_b' => 1,
                'result_note' => 'Round 3 of 5 · headbutt allowed',
                'venue' => 'Yangon Convention Centre Hall 2',
                'city' => 'Yangon',
                'timezone' => 'Asia/Yangon',
                'starts_at' => $now->copy()->subHours(2),
                'ends_at' => $now->copy()->addHours(2),
                'feed_url' => 'https://www.facebook.com/watch/live/?ref=watch_permalink&v=atutu-demo-lethwei',
                'feed_kind' => LiveMatch::FEED_FACEBOOK,
                'broadcaster_name' => 'Atutu Sports Members Channel',
                'access' => LiveMatch::ACCESS_MEMBERS,
                'status' => LiveMatch::STATUS_PUBLISHED,
                'is_featured' => false,
            ],
            [
                'slug' => 'ufc-fight-night-main-card',
                'title' => 'UFC Fight Night — Main Card',
                'title_myanmar' => 'UFC ပွဲတော် အဓိက card',
                'sport' => LiveMatch::SPORT_UFC,
                'competition' => 'UFC Fight Night',
                'stage' => 'Main card begins after the prelims',
                'contestant_a' => 'Champion corner',
                'contestant_b' => 'Challenger corner',
                'city' => 'Abu Dhabi',
                'timezone' => 'Asia/Yangon',
                'starts_at' => $now->copy()->addDays(2)->setTime(9, 0),
                'ends_at' => $now->copy()->addDays(2)->setTime(13, 0),
                'feed_url' => 'https://www.youtube.com/watch?v=atutu-demo-ufc',
                'feed_kind' => LiveMatch::FEED_YOUTUBE,
                'broadcaster_name' => 'Atutu Sports Members Channel',
                'access' => LiveMatch::ACCESS_MEMBERS,
                'status' => LiveMatch::STATUS_PUBLISHED,
                'is_featured' => true,
            ],
            [
                'slug' => 'ypl-mandalay-derby-countdown',
                'title' => 'Mandalay Derby — YDL vs HSLL',
                'title_myanmar' => 'မန္တလေး ဒါဘီ ပွဲတော်',
                'sport' => LiveMatch::SPORT_FOOTBALL,
                'competition' => 'YPL Mandalay Division',
                'stage' => 'Final day',
                'contestant_a' => 'Yardamanyan United',
                'contestant_b' => 'Hsihsat United',
                'venue' => 'Mandalay Traders Stadium',
                'city' => 'Mandalay',
                'timezone' => 'Asia/Yangon',
                'starts_at' => $now->copy()->addHours(5),
                'ends_at' => $now->copy()->addHours(7),
                // No feed yet: the hub must show the countdown without inventing a channel.
                'feed_kind' => LiveMatch::FEED_EMBED,
                'broadcaster_name' => 'To be announced',
                'access' => LiveMatch::ACCESS_FREE,
                'status' => LiveMatch::STATUS_PUBLISHED,
                'is_featured' => false,
            ],
            [
                'slug' => 'mma-one-return-replay',
                'title' => 'ONE Return — Full Fight Replay',
                'title_myanmar' => 'ONE ပြန်ပွဲ အားလုံး ကြည့်ရှုနိုင်',
                'sport' => LiveMatch::SPORT_MMA,
                'competition' => 'ONE Championship',
                'stage' => 'Heavyweight grand prix semi-final',
                'contestant_a' => 'Aung Ko Ko',
                'contestant_b' => 'Rinor Lika',
                'score_a' => 1,
                'score_b' => 0,
                'result_note' => 'Submission, round 2 · advanced to the final',
                'city' => 'Kallang',
                'timezone' => 'Asia/Yangon',
                'starts_at' => $now->copy()->subDays(3)->setTime(20, 0),
                'ends_at' => $now->copy()->subDays(3)->setTime(23, 30),
                'feed_url' => 'https://www.youtube.com/watch?v=atutu-demo-mma',
                'feed_kind' => LiveMatch::FEED_YOUTUBE,
                'replay_url' => 'https://www.youtube.com/watch?v=atutu-demo-mma-replay',
                'broadcaster_name' => 'Atutu Sports Members Channel',
                'access' => LiveMatch::ACCESS_MEMBERS,
                'status' => LiveMatch::STATUS_PUBLISHED,
                'is_featured' => false,
            ],
            [
                'slug' => 'boxing-national-gloves-result',
                'title' => 'National Gloves — Light Flyweight Final',
                'title_myanmar' => 'အမျိုးသား လက်ဝှေ့ပွဲ ဗိုလ်လုပွဲ',
                'sport' => LiveMatch::SPORT_BOXING,
                'competition' => 'National Gloves Championship',
                'stage' => 'Final · Light flyweight',
                'contestant_a' => 'Zaw Zaw Linn',
                'contestant_b' => 'Min Min Thu',
                'score_a' => 3,
                'score_b' => 2,
                'result_note' => 'Split decision · national title retained',
                'venue' => 'Gannigk Aung Stadium',
                'city' => 'Naypyidaw',
                'timezone' => 'Asia/Yangon',
                'starts_at' => $now->copy()->subHours(20),
                'ends_at' => $now->copy()->subHours(17),
                'feed_url' => 'https://www.youtube.com/watch?v=atutu-demo-boxing',
                'feed_kind' => LiveMatch::FEED_YOUTUBE,
                'broadcaster_name' => 'SKY NET Free to Air',
                'access' => LiveMatch::ACCESS_FREE,
                'status' => LiveMatch::STATUS_PUBLISHED,
                'is_featured' => false,
            ],
            [
                'slug' => 'basketball-pro-am-rehearsal',
                'title' => 'Pro-Am Basketball All-Star (rehearsal)',
                'sport' => LiveMatch::SPORT_BASKETBALL,
                'competition' => 'Myanmar Pro-Am',
                'contestant_a' => 'Team Red',
                'contestant_b' => 'Team Blue',
                'city' => 'Yangon',
                'timezone' => 'Asia/Yangon',
                'starts_at' => $now->copy()->addDays(6)->setTime(18, 0),
                'feed_url' => 'https://www.youtube.com/watch?v=atutu-demo-private-run',
                'feed_kind' => LiveMatch::FEED_YOUTUBE,
                'broadcaster_name' => 'Internal rehearsal feed',
                'access' => LiveMatch::ACCESS_MEMBERS,
                'status' => LiveMatch::STATUS_DRAFT,
                'is_featured' => false,
            ],
        ];
    }

    /**
     * Heads in the room come from the ledger, not from a number typed into a column, so
     * the demo rows are written first and the counter is read back from them. Watches
     * are stamped inside the watching window so the hub shows somebody in the stadium.
     */
    private function audience(Carbon $now): void
    {
        $members = User::query()->where('is_admin', false)->orderBy('id')->limit(12)->pluck('id');

        if ($members->isEmpty()) {
            return;
        }

        $gates = [
            'm2-elite-yangon-united-vs-shan-united' => 9,
            'lethwei-all-star-brawl-card' => 5,
            'mma-one-return-replay' => 2,
            'boxing-national-gloves-result' => 4,
        ];

        foreach ($gates as $slug => $seats) {
            $match = LiveMatch::query()->where('slug', $slug)->first();

            if ($match === null) {
                continue;
            }

            LiveViewEvent::query()->where('live_match_id', $match->id)->delete();

            $replay = $match->state($now) === LiveMatch::STATE_REPLAY;

            for ($seat = 0; $seat < $seats; $seat++) {
                LiveViewEvent::query()->forceCreate([
                    'live_match_id' => $match->id,
                    'user_id' => $seat % 3 === 2 ? null : $members[$seat % $members->count()],
                    'ip_hash' => $this->ipHash('203.114.108.'.((17 + $seat * 7) % 200)),
                    'kind' => $replay ? LiveViewEvent::KIND_REPLAY : LiveViewEvent::KIND_WATCH,
                    'created_at' => $replay
                        ? $now->copy()->subHours(20 + $seat)
                        : $now->copy()->subMinutes($seat % 4),
                ]);
            }

            $match->forceFill(['views_count' => LiveViewEvent::query()->where('live_match_id', $match->id)->count()])->save();
        }
    }

    private function ipHash(string $ip): string
    {
        return hash('sha256', $ip.'|'.(string) config('app.key'));
    }
}
