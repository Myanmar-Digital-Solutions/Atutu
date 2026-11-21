<?php

namespace Database\Seeders;

use App\Modules\Awards\Models\AwardCategory;
use App\Modules\Awards\Models\AwardEdition;
use App\Modules\Awards\Models\AwardJuryScore;
use App\Modules\Awards\Models\AwardNominee;
use App\Modules\Awards\Models\AwardRound;
use App\Modules\Awards\Models\AwardVote;
use App\Modules\Awards\Services\ResultService;
use App\Modules\Bookings\Models\BookingEvent;
use App\Modules\Bookings\Models\BookingTicketType;
use App\Modules\Users\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The demo ceremony: a national music award caught at three moments at once.
 *
 * This season is mid-vote with a ballot that pays, next season is open for the crowd's
 * own suggestions, and last season is counted, sealed and opened — so the archive, the
 * envelope wall, a winner's page and the supporters board all have something to render
 * on a fresh install instead of an empty state.
 *
 * Everything here is invented. The artists, songs and tallies are placeholders so a
 * ballot can be clicked through, and the broadcast address is a dead demo link rather
 * than someone's real stream.
 */
class AwardsSeeder extends Seeder
{
    public function run(): void
    {
        $night = $this->ceremony();

        $voting = $this->edition(
            slug: 'mdma-2026',
            title: 'Myanmar Digital Music Awards 2026',
            titleMyanmar: 'မြန်မာ့ဒစ်ဂျစ်တယ်ဂီတဆုပေးပွဲ ၂၀၂၆',
            year: 2026,
            status: AwardEdition::STATUS_VOTING,
            event: $night,
        );

        $this->categories($voting, $this->shortlist());
        $this->voteRound($voting);
        $this->ballots($voting);

        $nominating = $this->edition(
            slug: 'mdma-2027',
            title: 'Myanmar Digital Music Awards 2027',
            titleMyanmar: 'မြန်မာ့ဒစ်ဂျစ်တယ်ဂီတဆုပေးပွဲ ၂၀၂၇',
            year: 2027,
            status: AwardEdition::STATUS_NOMINATING,
            event: null,
        );

        // The nomination form asks a member to aim their suggestion at an award, so the
        // ceremony in its nomination phase needs at least a published category.
        $this->categories($nominating, [[
            'slug' => 'song-of-the-year',
            'name' => 'Song of the Year',
            'name_myanmar' => 'နှစ်၏ အကောင်းဆုံး သီချင်းဆု',
            'icon' => 'music_note',
            'judging_mode' => AwardCategory::JUDGE_FAN,
            'nominees' => [],
        ]]);

        // Suggestions the crowd itself raised, so the nomination feed has a ranking to show.
        $this->crowdNominations($nominating);

        // And last year, already opened: the archive, the wall and a winner's page need a
        // ceremony that has actually finished.
        $this->archive();
    }

    /**
     * The award night itself: one published event carrying the simulcast, so the ballot
     * and the second screen open from the same date, venue and ticket sales.
     */
    private function ceremony(): BookingEvent
    {
        $onAir = $this->ceremonyNight();

        // Settlement pays the boosted-vote take to the organizer wallet, so the demo show
        // needs one — whoever this install already has, not a name invented here.
        $organizer = User::query()->where('is_admin', true)->orderBy('id')->value('id');

        $event = BookingEvent::query()->updateOrCreate(
            ['slug' => 'mdma-2026-awards-night'],
            [
                'title' => 'MDMA 2026 Awards Night',
                'description' => 'The live ceremony from the Yangon stage, simulcast free-to-air with the pre-show performances and artist interviews.',
                'category' => BookingEvent::CATEGORY_MUSIC,
                'venue_name' => 'Wizara Theatre',
                'address' => 'Kabar Aye Pagoda Road, Yangon',
                'city' => 'Yangon',
                'organizer_user_id' => $organizer,
                'starts_at' => $onAir,
                'ends_at' => $onAir->copy()->addHours(3)->addMinutes(30),
                'doors_open_at' => $onAir->copy()->subHour(),
                'organizer_name' => 'MDMA Committee',
                'is_featured' => true,
                'age_limit' => 0,
                'status' => BookingEvent::STATUS_PUBLISHED,
                'currency' => (string) config('atutu.awards.currency', 'ATT'),
                'timezone' => 'Asia/Yangon',
                'broadcaster_name' => 'YTV Free to Air Channel',
                'live_stream_kind' => BookingEvent::STREAM_YOUTUBE,
                // An operator pastes the broadcaster's real address here. This one is
                // deliberately not an 11-character YouTube id, so it can never resolve
                // to somebody's actual video while still exercising the embed path.
                'live_stream_url' => 'https://www.youtube.com/watch?v=ATUTU_DEMO_LIVE',
                'live_replay_url' => 'https://www.youtube.com/watch?v=ATUTU_DEMO_REPLAY',
                'live_access' => BookingEvent::LIVE_ACCESS_FREE,
                'live_chat_enabled' => true,
                'live_starts_at' => $onAir,
                'live_ends_at' => $onAir->copy()->addHours(3)->addMinutes(30),
            ],
        );

        // The hall sells seats even though the broadcast is free — that is the whole
        // deal: the room is paid for, the simulcast is how the rest of the country watches.
        foreach ([
            ['name' => 'Tier One Seat', 'price' => 30000, 'quantity_total' => 300, 'section' => 'Stalls'],
            ['name' => 'Round Table', 'price' => 75000, 'quantity_total' => 60, 'section' => 'Floor'],
        ] as $position => $ticket) {
            BookingTicketType::query()->updateOrCreate(
                ['booking_event_id' => $event->id, 'name' => $ticket['name']],
                $ticket + [
                    'is_active' => true,
                    'position' => $position,
                    'min_per_order' => 1,
                    'max_per_order' => 6,
                ],
            );
        }

        return $event;
    }

    /**
     * Soon enough that a countdown reads as a real upcoming show, late enough that the
     * vote window has days left to click through.
     */
    private function ceremonyNight(): Carbon
    {
        return Carbon::today()->addDays(2)->setTime(19, 0);
    }

    private function edition(
        string $slug,
        string $title,
        string $titleMyanmar,
        int $year,
        string $status,
        ?BookingEvent $event,
    ): AwardEdition {
        $nominating = $status === AwardEdition::STATUS_NOMINATING;
        // The ballot closes on ceremony afternoon and the envelope opens that evening,
        // so the award timings are read off the event rather than reinvented here.
        $night = $event?->starts_at;

        return AwardEdition::query()->updateOrCreate(
            ['slug' => $slug],
            [
                'title' => $title,
                'title_myanmar' => $titleMyanmar,
                'description' => 'Fans shortlist the artists, then vote through the ballot window. The winners stay sealed until the host opens the envelope on the night.',
                'year' => $year,
                'edition_of' => 'MDMA',
                'booking_event_id' => $event?->id,
                'host_name' => 'YTV',
                'broadcaster_name' => 'YTV Free to Air Channel',
                'city' => 'Yangon',
                'timezone' => 'Asia/Yangon',
                'status' => $status,
                'nomination_starts_at' => Carbon::today()->subDays(30),
                'nomination_ends_at' => $nominating ? Carbon::today()->addDays(30) : Carbon::today()->subDays(14),
                'voting_starts_at' => $nominating ? null : Carbon::now()->subHours(6),
                'voting_ends_at' => $nominating ? null : $night?->copy()->subHours(6) ?? Carbon::today()->addDays(7)->setTime(23, 59),
                'reveal_at' => $nominating ? null : $night?->copy()->addMinutes(90),
                'rules' => 'One free ballot per artist every day. Extra votes are bought from your Atutu wallet and are capped per member, so no single fan club can carry a category.',
                'allow_member_nominations' => $nominating,
                'max_nominations_per_member' => 10,
            ],
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function shortlist(): array
    {
        return [
            [
                'slug' => 'song-of-the-year',
                'name' => 'Song of the Year',
                'name_myanmar' => 'နှစ်၏ အကောင်းဆုံး သီချင်းဆု',
                'icon' => 'music_note',
                'judging_mode' => AwardCategory::JUDGE_FAN,
                'nominees' => [
                    ['Shwe Waing', 'ရွှေဝိုင်', 'Monsoon Letters'],
                    ['Thiri May', 'သိရီမေ', 'Two Buses Home'],
                    ['Bay Putar', 'ပုလဲပင်လယ်', 'Salt and Static'],
                    ['Ninn Wai', 'နင်ဝိုင်', 'Htele Night'],
                    ['Zeen Kyal', 'ဇဲန်ကြယ်', 'Paper Boats'],
                ],
            ],
            [
                'slug' => 'best-female-artist',
                'name' => 'Best Female Artist',
                'name_myanmar' => 'အကောင်းဆုံး အမျိုးသမီး ဆု',
                'icon' => 'mic',
                'judging_mode' => AwardCategory::JUDGE_FAN,
                'nominees' => [
                    ['Thiri May', 'သိရီမေ', 'Two Buses Home'],
                    ['Mya Nandar Line', 'မယာနန္ဒာလိုင်း', 'Low Signal'],
                    ['Eaint Sar', 'အိန္တစာ', 'Kite Season'],
                ],
            ],
            [
                'slug' => 'best-male-artist',
                'name' => 'Best Male Artist',
                'name_myanmar' => 'အကောင်းဆုံး အမျိုးသား ဆု',
                'icon' => 'mic',
                'judging_mode' => AwardCategory::JUDGE_FAN,
                'nominees' => [
                    ['Shwe Waing', 'ရွှေဝိုင်', 'Monsoon Letters'],
                    ['Ko Pyae Zone', 'ကိုပြည်ဇုံ', 'Third Floor'],
                    ['Hlaing Bay', 'လိၼ်ပုလဲ', 'Riverside Tape'],
                ],
            ],
            [
                'slug' => 'best-new-artist',
                'name' => 'Best New Artist',
                'name_myanmar' => 'အကောင်းဆုံး ပွဲဦးထွက် ဆု',
                'icon' => 'eco',
                'judging_mode' => AwardCategory::JUDGE_MIXED,
                'jury_weight_bps' => 3000,
                'nominees' => [
                    ['Ninn Wai', 'နင်ဝိုင်', 'Htele Night'],
                    ['Zeen Kyal', 'ဇဲန်ကြယ်', 'Paper Boats'],
                    ['Sagaing Static', 'စကိုင်စတက်တစ်', 'Amp Room'],
                ],
            ],
            [
                // A jury category proves the ballot renders "the fans do not decide this".
                'slug' => 'best-album',
                'name' => 'Best Album',
                'name_myanmar' => 'အကောင်းဆုံး အယ်လ်ဘမ်ဆု',
                'icon' => 'library_music',
                'judging_mode' => AwardCategory::JUDGE_JURY,
                'nominees' => [
                    ['Bay Putar', 'ပုလဲပင်လယ်', 'Salt and Static'],
                    ['Thiri May', 'သိရီမေ', 'Two Buses Home'],
                    ['Hlaing Bay', 'လိၼ်ပုလဲ', 'Riverside Tape'],
                ],
            ],
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $definitions
     */
    private function categories(AwardEdition $edition, array $definitions): void
    {
        foreach ($definitions as $position => $definition) {
            $category = AwardCategory::query()->updateOrCreate(
                ['award_edition_id' => $edition->id, 'slug' => $definition['slug']],
                [
                    'name' => $definition['name'],
                    'name_myanmar' => $definition['name_myanmar'],
                    'icon' => $definition['icon'],
                    'position' => $position,
                    'max_nominees' => 10,
                    'judging_mode' => $definition['judging_mode'],
                    'jury_weight_bps' => $definition['jury_weight_bps'] ?? 0,
                    'status' => AwardCategory::STATUS_PUBLISHED,
                ],
            );

            foreach ($definition['nominees'] as $index => [$name, $myanmar, $work]) {
                AwardNominee::query()->updateOrCreate(
                    ['award_category_id' => $category->id, 'name' => $name],
                    [
                        'name_myanmar' => $myanmar,
                        'work_title' => $work,
                        'representative_name' => 'Independent release',
                        'position' => $index,
                        'status' => AwardNominee::STATUS_SHORTLISTED,
                    ],
                );
            }
        }
    }

    /**
     * One poll window for the whole ceremony: the ballot falls back to the edition's
     * round whenever a category does not run one of its own.
     */
    private function voteRound(AwardEdition $edition): AwardRound
    {
        return AwardRound::query()->updateOrCreate(
            ['award_edition_id' => $edition->id, 'award_category_id' => null, 'name' => 'Fan vote week one'],
            [
                'kind' => AwardRound::KIND_VOTE,
                'starts_at' => $edition->voting_starts_at ?? Carbon::now()->subHours(6),
                'ends_at' => $edition->voting_ends_at ?? Carbon::today()->addDays(7)->setTime(23, 59),
                'free_votes_per_member' => 3,
                'free_votes_per_day' => 1,
                'boost_allowed' => true,
                'max_boost_per_member' => 200,
                'votes_per_att' => 2,
                'weight_multiplier' => 1,
                'status' => AwardRound::STATUS_OPEN,
            ],
        );
    }

    /**
     * A short opening tally so the standings bars, the "My votes" list and the wallet
     * history have something real to render.
     */
    private function ballots(AwardEdition $edition): void
    {
        $round = AwardRound::query()
            ->where('award_edition_id', $edition->id)
            ->where('kind', AwardRound::KIND_VOTE)
            ->first();

        $nominees = AwardNominee::query()
            ->whereHas('category', fn ($query) => $query->where('award_edition_id', $edition->id))
            ->orderBy('award_category_id')
            ->orderBy('position')
            ->orderBy('id')
            ->get();

        // Whoever the dev database already has: a demo tally needs voters, not names.
        // A handful of them, because a supporters board with one row on it is not a board.
        $members = User::query()->orderBy('id')->limit(5)->get();

        if ($round === null || $nominees->isEmpty() || $members->isEmpty()) {
            return;
        }

        // The first few artists of every award, so each category on the rail has a bar
        // to draw rather than only the one that happens to sort first.
        $field = $nominees
            ->groupBy('award_category_id')
            ->flatMap(fn (Collection $group) => $group->take(3))
            ->values();

        foreach ($members as $index => $member) {
            foreach ($field as $nominee) {
                $this->recordVote($round, $nominee, $member, AwardVote::SOURCE_FREE, 1, 0);
            }

            // The paid path: each member backs one artist, the first backing hardest, so
            // the standings, the board and the wallet history all have an order to show.
            $favourite = $field[$index % $field->count()];
            $push = 40 - 8 * $index;

            $this->recordVote(
                $round,
                $favourite,
                $member,
                AwardVote::SOURCE_BOOST,
                $push,
                (int) ceil($push / max(1, (int) $round->votes_per_att)),
            );
        }

        $this->retally($nominees);
    }

    private function recordVote(AwardRound $round, AwardNominee $nominee, User $member, string $source, int $weight, int $paid, ?Carbon $day = null): void
    {
        // The column is a date. Handing MySQL a midnight-to-dusk Carbon makes the lookup
        // below miss the row the insert then collides with, so the day is flattened first.
        $day = ($day ?? ($source === AwardVote::SOURCE_FREE ? Carbon::today() : null))?->toDateString();

        $already = AwardVote::query()
            ->where('award_round_id', $round->id)
            ->where('award_nominee_id', $nominee->id)
            ->where('user_id', $member->id)
            ->where('source', $source)
            ->when($day !== null, fn ($query) => $query->whereDate('vote_day', $day))
            ->when($day === null, fn ($query) => $query->whereNull('vote_day'))
            ->first();

        if ($already !== null) {
            // A seeded ballot belongs to this file, so when a demo number changes the
            // install ends up with the new one instead of keeping the old forever. A vote
            // a real member cast carries its own device label and is never rewritten.
            if ($already->device_label === 'seeded-demo'
                && ((int) $already->weight !== $weight || (int) $already->amount_paid !== $paid)) {
                $already->forceFill(['weight' => $weight, 'amount_paid' => $paid])->save();
            }

            return;
        }

        AwardVote::query()->create([
            'award_round_id' => $round->id,
            'award_nominee_id' => $nominee->id,
            'user_id' => $member->id,
            'source' => $source,
            'weight' => $weight,
            'amount_paid' => $paid,
            'vote_day' => $day,
            // Seeded evidence is marked as such so a reviewer never reads it as traffic.
            'device_label' => 'seeded-demo',
        ]);
    }

    /**
     * @param  Collection<int, AwardNominee>  $nominees
     */
    private function retally(Collection $nominees): void
    {
        $totals = AwardVote::query()
            ->whereIn('award_nominee_id', $nominees->pluck('id'))
            ->groupBy('award_nominee_id')
            ->selectRaw('award_nominee_id, SUM(weight) as votes')
            ->pluck('votes', 'award_nominee_id');

        $nominees->each(fn (AwardNominee $nominee) => $nominee->forceFill([
            'votes_count' => (int) ($totals[$nominee->id] ?? 0),
        ])->save());
    }

    /**
     * Suggestions the crowd itself raised, so the nomination feed ranks real support
     * rather than opening empty, and one of the rows belongs to whoever signs in first.
     */
    private function crowdNominations(AwardEdition $edition): void
    {
        $category = $edition->categories()->orderBy('position')->orderBy('id')->first();
        $members = User::query()->orderBy('id')->limit(2)->get();

        if ($category === null || $members->isEmpty()) {
            return;
        }

        foreach ($this->suggestions() as $index => [$name, $myanmar, $work, $reason, $mentions]) {
            AwardNominee::query()->updateOrCreate(
                ['award_category_id' => $category->id, 'name' => $name],
                [
                    'name_myanmar' => $myanmar,
                    'work_title' => $work,
                    'bio' => $reason,
                    // Two of the rows carry a member's name so the feed can mark them as
                    // mine; the rest are the crowd's, counted but not owned.
                    'user_id' => $index < $members->count() ? $members[$index]->id : null,
                    'status' => AwardNominee::STATUS_NOMINATED,
                    'nominations_count' => $mentions,
                    // Proposals sort by how many fans asked, so the rank only keeps a
                    // stable reading order inside the tiny integer the column is.
                    'position' => $index + 1,
                ],
            );
        }
    }

    /**
     * @return list<array{0: string, 1: string, 2: string, 3: string, 4: int}>
     */
    private function suggestions(): array
    {
        return [
            ['Ye Lin Aung', 'ဧလင်းအောင်', 'Slow Dance', 'He recorded the whole record on a phone in a Mandalar Montho bedroom and it still sounds bigger than the radio.', 7],
            ['Hnin Si', 'နှင်းဆီ', 'Cassette Sun', 'The only artist this year who put a folk melody over a synth and made it sound inevitable.', 5],
            ['Mandalay Static', 'မန္တလေးစတက်တစ်', 'Night Bus Sessions', 'A live tape that circulated on shared drives all spring before anyone signed it.', 3],
            ['Thant Zin', 'သန်းဇင်', 'Third Signal', 'Wrote the most quoted hook of the year and gave it away for free.', 2],
            ['May Myat Noe Trio', 'မေမြတ်နိုးသုံးယောက်', 'River Rehearsal', 'Three sisters, one microphone, no label.', 1],
        ];
    }

    /**
     * Last year's ceremony, counted and opened.
     *
     * The archive, the envelope wall and a winner's page have nothing to show until a
     * season has finished, so the demo carries one that has — sealed and revealed through
     * the same service an operator uses on the night, rather than hand-written result rows.
     */
    private function archive(): void
    {
        $operator = $this->operator();

        if ($operator === null) {
            return;
        }

        $night = Carbon::today()->subYear()->setTime(19, 30);

        $edition = AwardEdition::query()->updateOrCreate(
            ['slug' => 'mdma-2025'],
            [
                'title' => 'Myanmar Digital Music Awards 2025',
                'title_myanmar' => 'မြန်မာ့ဒစ်ဂျစ်တယ်ဂီတဆုပေးပွဲ ၂၀၂၅',
                'description' => 'The first season the fans decided end to end, opened by the host on stage and archived here.',
                'year' => 2025,
                'edition_of' => 'MDMA',
                'host_name' => 'YTV',
                'broadcaster_name' => 'YTV Free to Air Channel',
                'city' => 'Yangon',
                'timezone' => 'Asia/Yangon',
                'status' => AwardEdition::STATUS_VOTING,
                'nomination_starts_at' => $night->copy()->subMonths(3),
                'nomination_ends_at' => $night->copy()->subMonths(2),
                'voting_starts_at' => $night->copy()->subWeek(),
                'voting_ends_at' => $night->copy()->subHours(6),
                'reveal_at' => $night->copy()->addMinutes(90),
                'rules' => 'One free ballot per artist every day, with bought votes on top. The album award stayed with the jury panel.',
                'allow_member_nominations' => true,
                'max_nominations_per_member' => 10,
            ],
        );

        $this->categories($edition, $this->previousShortlist());

        // How loud each award's crowd was on the night, per fan who paid.
        $pushes = [
            'song-of-the-year' => 88,
            'best-female-artist' => 46,
            'best-male-artist' => 62,
            'best-album' => 24,
        ];

        $results = app(ResultService::class);

        foreach ($edition->categories()->orderBy('position')->orderBy('id')->get() as $category) {
            $round = AwardRound::query()->updateOrCreate(
                ['award_edition_id' => $edition->id, 'award_category_id' => $category->id, 'name' => 'Fan vote'],
                [
                    'kind' => AwardRound::KIND_VOTE,
                    'starts_at' => $night->copy()->subWeek(),
                    'ends_at' => $night->copy()->subHours(6),
                    'free_votes_per_member' => 3,
                    'free_votes_per_day' => 1,
                    'boost_allowed' => true,
                    'max_boost_per_member' => 200,
                    'votes_per_att' => 2,
                    'weight_multiplier' => 1,
                    'status' => AwardRound::STATUS_CLOSED,
                ],
            );

            $this->archiveBallots($category, $round, $night, $pushes[$category->slug] ?? 40);
            $this->juryBallots($category, $round, $night);

            $results->seal($category, $round, $operator);
        }

        $results->revealEdition($edition->refresh(), $operator);
    }

    /**
     * A finished poll has a shape: the winner carried the bought votes, the runners-up
     * had their day in the standings and nobody was invisible.
     *
     * `$head` is how hard one fan pushed the favourite, which is what makes one award's
     * night louder than another's. The headline Song of the Year ran away with it; the
     * jury-weighted album stayed quiet because nobody could buy their way onto it.
     */
    private function archiveBallots(AwardCategory $category, AwardRound $round, Carbon $night, int $head = 88): void
    {
        $members = User::query()->orderBy('id')->limit(5)->get();

        if ($members->isEmpty()) {
            return;
        }

        $ladder = [
            $head,
            max(1, (int) round($head * 0.69)),
            max(1, (int) round($head * 0.39)),
            max(3, (int) round($head * 0.14)),
        ];

        foreach ($category->nominees()->orderBy('position')->orderBy('id')->get()->values() as $index => $nominee) {
            $push = $ladder[$index] ?? 6;

            foreach ($members as $seat => $member) {
                // Only the fans who cared enough paid, and the deeper the support the
                // fewer of them there were.
                if ($seat < max(1, intdiv($push, 24))) {
                    $this->recordVote(
                        $round,
                        $nominee,
                        $member,
                        AwardVote::SOURCE_BOOST,
                        $push,
                        (int) ceil($push / max(1, (int) $round->votes_per_att)),
                    );
                }

                $this->recordVote($round, $nominee, $member, AwardVote::SOURCE_FREE, 1, 0, $night);
            }
        }

        // Backdate the whole ballot to the night itself: a 2025 ceremony whose evidence
        // says today would make the archive read like a live poll.
        AwardVote::query()->where('award_round_id', $round->id)->update(['created_at' => $night]);
    }

    /**
     * A three-seat panel for the categories the fans do not decide alone, so a mixed
     * award on the wall can honestly show its jury score.
     */
    private function juryBallots(AwardCategory $category, AwardRound $round, Carbon $night): void
    {
        if ($category->juryWeight() <= 0) {
            return;
        }

        $jurors = User::query()->orderBy('id')->limit(3)->get();

        if ($jurors->isEmpty()) {
            return;
        }

        foreach ($jurors->values() as $seat => $juror) {
            foreach ($category->nominees()->orderBy('position')->orderBy('id')->get()->values() as $index => $nominee) {
                AwardJuryScore::query()->updateOrCreate(
                    [
                        'award_round_id' => $round->id,
                        'award_nominee_id' => $nominee->id,
                        'juror_id' => $juror->id,
                    ],
                    [
                        // The panel agrees on the shortlist order and only mildly on
                        // everything below it, which is how a real score sheet reads.
                        'score' => round(max(5.0, 9.4 - 0.2 * $seat - 0.9 * $index), 2),
                    ],
                );
            }
        }

        AwardJuryScore::query()->where('award_round_id', $round->id)->update(['created_at' => $night]);
    }

    /**
     * The 2025 shortlist: mostly the same artists a year earlier, with one jury-only
     * award so the archive proves the show was not purely a popularity contest.
     *
     * @return list<array<string, mixed>>
     */
    private function previousShortlist(): array
    {
        return [
            [
                'slug' => 'song-of-the-year',
                'name' => 'Song of the Year',
                'name_myanmar' => 'နှစ်၏ အကောင်းဆုံး သီချင်းဆု',
                'icon' => 'music_note',
                'judging_mode' => AwardCategory::JUDGE_FAN,
                'nominees' => [
                    ['Thiri May', 'သိရီမေ', 'Yellow Cab'],
                    ['Shwe Waing', 'ရွှေဝိုင်', 'Last Train'],
                    ['Eaint Sar', 'အိန္တစာ', 'Paper Lanterns'],
                    ['Ko Pyae Zone', 'ကိုပြည်ဇုံ', 'Anthem for Nobody'],
                ],
            ],
            [
                'slug' => 'best-female-artist',
                'name' => 'Best Female Artist',
                'name_myanmar' => 'အကောင်းဆုံး အမျိုးသမီး ဆု',
                'icon' => 'mic',
                'judging_mode' => AwardCategory::JUDGE_FAN,
                'nominees' => [
                    ['Thiri May', 'သိရီမေ', 'Yellow Cab'],
                    ['Mya Nandar Line', 'မယာနန္ဒာလိုင်း', 'Off The Record'],
                    ['Zeen Kyal', 'ဇဲန်ကြယ်', 'Monsoon Radio'],
                ],
            ],
            [
                'slug' => 'best-male-artist',
                'name' => 'Best Male Artist',
                'name_myanmar' => 'အကောင်းဆုံး အမျိုးသား ဆု',
                'icon' => 'mic',
                'judging_mode' => AwardCategory::JUDGE_FAN,
                'nominees' => [
                    ['Shwe Waing', 'ရွှေဝိုင်', 'Last Train'],
                    ['Bay Putar', 'ပုလဲပင်လယ်', 'Harbour Light'],
                    ['Hlaing Bay', 'လိၼ်ပုလဲ', 'Tape Hiss'],
                ],
            ],
            [
                'slug' => 'best-album',
                'name' => 'Best Album',
                'name_myanmar' => 'အကောင်းဆုံး အယ်လ်ဘမ်ဆု',
                'icon' => 'library_music',
                'judging_mode' => AwardCategory::JUDGE_MIXED,
                'jury_weight_bps' => 5000,
                'nominees' => [
                    ['Bay Putar', 'ပုလဲပင်လယ်', 'Salt Roads'],
                    ['Shwe Waing', 'ရွှေဝိုင်', 'Last Train'],
                    ['Ninn Wai', 'နင်ဝိုင်', 'Small Rooms'],
                ],
            ],
        ];
    }

    /**
     * Whoever this install already trusts to run a show — the demo never invents an
     * operator account of its own.
     */
    private function operator(): ?User
    {
        return User::query()->orderByDesc('is_admin')->orderBy('id')->first();
    }
}
