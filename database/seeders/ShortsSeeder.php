<?php

namespace Database\Seeders;

use App\Modules\Shorts\Models\Short;
use App\Modules\Shorts\Models\ShortComment;
use App\Modules\Shorts\Models\ShortFollow;
use App\Modules\Shorts\Models\ShortLike;
use App\Modules\Shorts\Models\ShortTip;
use App\Modules\Shorts\Models\ShortViewEvent;
use App\Modules\Shorts\Services\ShortBonuses;
use App\Modules\Shorts\Services\ShortTips;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\Wallet;
use App\Modules\Wallet\Services\WalletService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;

/**
 * A feed worth opening: clips from a handful of creators, the follows between them, and
 * likes, comments and views counted honestly from their rows.
 *
 * The videos are copies of sample files already on this install's private disk, because
 * a demo must not fabricate footage nobody shot. Where no sample exists the seeder still
 * writes the clip row with a placeholder file — the feed, the counters and the
 * visibility rules are what a reviewer needs to click through, not the pixels.
 */
class ShortsSeeder extends Seeder
{
    public function run(): void
    {
        $creators = $this->creators();

        if ($creators->isEmpty()) {
            return;
        }

        $disk = (string) config('atutu.shorts.media_disk', 'local');
        $samples = $this->samples();

        foreach ($this->clips($creators) as $index => $clip) {
            $creator = $clip['creator'];
            $path = 'shorts/'.$creator->id.'/demo-'.($index + 1).'.mp4';

            $this->putVideo($disk, $path, $samples[$index % max(1, count($samples))] ?? null);

            $short = Short::query()->updateOrCreate(['video_path' => $path], [
                'user_id' => $creator->id,
                'caption' => $clip['caption'],
                'topic' => $clip['topic'],
                'tags' => Short::extractTags($clip['caption']),
                'video_mime' => 'video/mp4',
                'video_size' => Storage::disk($disk)->size($path),
                'duration_seconds' => $clip['duration'],
                'width' => 720,
                'height' => 1280,
                'visibility' => $clip['visibility'],
                'allow_comments' => $clip['comments'],
                'is_featured' => $clip['featured'],
            ]);

            $this->follows($creator, $creators);

            if ((int) $short->likes_count === 0 && (int) $short->views_count === 0) {
                $this->engagement($short, $creators, $creator);
            }

            $this->recount($short);
        }

        $this->earnings($creators);
    }

    /**
     * What the clips made.
     *
     * A tip is a fan's own money moved through the wallet service, so a fan without a
     * balance is passed over rather than conjured one — a demo that mints ATT teaches
     * everybody the wrong lesson about the ledger. Play bonuses are accrued from the
     * view rows the feed already wrote and stay pending when platform revenue cannot
     * cover them, which is what they do in production.
     *
     * @param  Collection<int, User>  $creators
     */
    private function earnings(Collection $creators): void
    {
        if (! ShortTips::enabled() || ! config('atutu.shorts.enabled', true)) {
            return;
        }

        $reserve = app(WalletService::class)->minimumBalance();
        $fans = Wallet::query()
            ->where('balance', '>', $reserve + 2000)
            ->with('user')
            ->orderByDesc('balance')
            ->limit(12)
            ->get()
            ->map(fn (Wallet $wallet): ?User => $wallet->user !== null && $wallet->user->banned_at === null ? $wallet->user : null)
            ->filter()
            ->values();

        if ($fans->isEmpty()) {
            $this->command?->info('Shorts: nobody has a spendable balance, so no demo tips were written.');

            return;
        }

        $messages = [
            'Filmed this in my street — thank you.',
            'My mother sent me this link, she says the tea is right.',
            'The sound on this one is the whole clip.',
            'Came for the recipe, stayed for the eleven second cut.',
        ];

        $clips = Short::query()
            ->where('visibility', Short::VISIBILITY_PUBLIC)
            ->orderBy('id')
            ->limit(4)
            ->get();

        foreach ($clips as $seat => $short) {
            $fan = $fans->first(fn (User $user): bool => (int) $user->id !== (int) $short->user_id);

            if ($fan === null) {
                continue;
            }

            if (! ShortTip::query()->where('short_id', $short->id)->where('fan_id', $fan->id)->exists()) {
                try {
                    app(ShortTips::class)->tip($fan, $short, [
                        'amount' => 1500,
                        'message' => $messages[$seat % count($messages)],
                    ]);
                } catch (\Throwable) {
                    // A wallet that fell below the reserve since the list was read is
                    // not a demo worth forcing.
                    continue;
                }
            }

            $this->bonuses($short);
        }
    }

    /**
     * Attention the feed already recorded, priced the way the platform prices it.
     */
    private function bonuses(Short $short): void
    {
        $bonuses = app(ShortBonuses::class);

        ShortViewEvent::query()
            ->where('short_id', $short->id)
            ->where('completed', true)
            ->whereNotNull('user_id')
            ->limit(3)
            ->get()
            ->each(fn (ShortViewEvent $event): int => $bonuses->accrue($short, $event, $event->user) ? 1 : 0);
    }

    /**
     * @return Collection<int, User>
     */
    private function creators(): Collection
    {
        return User::query()
            ->where('is_admin', false)
            ->whereNull('banned_at')
            ->orderBy('id')
            ->limit(6)
            ->get();
    }

    /**
     * @param  Collection<int, User>  $creators
     * @return list<array<string, mixed>>
     */
    private function clips(Collection $creators): array
    {
        $who = fn (int $slot): User => $creators[$slot % $creators->count()];

        return [
            [
                'creator' => $who(0),
                'caption' => 'ဆယ်နာအိုး ထုတ်တဲ့မိနစ် — the tea shop pulls a latte at 5am before the office crowd arrives. #လက်ဖက်ရည် #yangonmornings',
                'topic' => 'လက်ဖက်ရည်',
                'duration' => 27,
                'visibility' => Short::VISIBILITY_PUBLIC,
                'comments' => true,
                'featured' => true,
            ],
            [
                'creator' => $who(1),
                'caption' => 'Mohinga for twelve people from one pot. The shop opens when the fish boils. #မုန့်ဟင်းခါး #streetfood',
                'topic' => 'မုန့်ဟင်းခါး',
                'duration' => 41,
                'visibility' => Short::VISIBILITY_PUBLIC,
                'comments' => true,
                'featured' => false,
            ],
            [
                'creator' => $who(2),
                'caption' => 'Rode the whole YBS-30 line to work and back so you do not have to guess the fare. #YBS #buslife',
                'topic' => 'YBS',
                'duration' => 58,
                'visibility' => Short::VISIBILITY_PUBLIC,
                'comments' => true,
                'featured' => false,
            ],
            [
                'creator' => $who(3),
                'caption' => 'A thanaka circle in four seconds — my grandmother taught it to me with a spoon. #သနပ်ခါး #handmade',
                'topic' => 'သနပ်ခါး',
                'duration' => 15,
                'visibility' => Short::VISIBILITY_PUBLIC,
                'comments' => true,
                'featured' => true,
            ],
            [
                'creator' => $who(4),
                'caption' => 'Shan noodles, one hand, no recipe card. Ask me in the comments. #ရှမ်းခေါက်ဆွဲ #cooking',
                'topic' => 'ရှမ်းခေါက်ဆွဲ',
                'duration' => 52,
                'visibility' => Short::VISIBILITY_FOLLOWERS,
                'comments' => true,
                'featured' => false,
            ],
            [
                'creator' => $who(5),
                'caption' => 'Tailor shop diary, day 40: the couple came back for the wedding size. #အထည်ချုပ် #mandalay',
                'topic' => 'အထည်ချုပ်',
                'duration' => 34,
                'visibility' => Short::VISIBILITY_PUBLIC,
                'comments' => false,
                'featured' => false,
            ],
            [
                'creator' => $who(0),
                'caption' => 'Rain on In Lake at dawn, filmed from a boat that costs less than a taxi ride. #Inle #travel',
                'topic' => 'Inle',
                'duration' => 22,
                'visibility' => Short::VISIBILITY_PUBLIC,
                'comments' => true,
                'featured' => false,
            ],
            [
                'creator' => $who(1),
                'caption' => 'Lethwei watch night — the whole street stopped for round three. #လက်ဝှေ့ #watchparty',
                'topic' => 'လက်ဝှေ့',
                'duration' => 46,
                'visibility' => Short::VISIBILITY_PUBLIC,
                'comments' => true,
                'featured' => true,
            ],
            [
                'creator' => $who(2),
                'caption' => 'Unboxing a marketplace order that arrived in two hours. Link is in my profile. #Marketplace #unboxing',
                'topic' => 'Marketplace',
                'duration' => 31,
                'visibility' => Short::VISIBILITY_PRIVATE,
                'comments' => true,
                'featured' => false,
            ],
            [
                'creator' => $who(3),
                'caption' => 'Dhamma walk, six in the morning: the street is quiet enough to hear yourself think. #Mindfulness #dhamma',
                'topic' => 'Mindfulness',
                'duration' => 63,
                'visibility' => Short::VISIBILITY_PUBLIC,
                'comments' => true,
                'featured' => false,
            ],
        ];
    }

    /**
     * A Following rail is only testable if somebody follows somebody.
     *
     * @param  Collection<int, User>  $creators
     */
    private function follows(User $creator, Collection $creators): void
    {
        foreach ($creators->values() as $index => $other) {
            // The slot, not the primary key: MySQL burns auto-increment values that a
            // rolled-back test transaction never used, so `id % 3` could leave a lane
            // run with nobody following anybody.
            if ((int) $other->id === (int) $creator->id || $index % 3 === 0) {
                continue;
            }

            ShortFollow::query()->firstOrCreate([
                'follower_id' => $other->id,
                'followed_id' => $creator->id,
            ]);
        }
    }

    /**
     * @param  Collection<int, User>  $creators
     */
    private function engagement(Short $short, Collection $creators, User $owner): void
    {
        $now = Carbon::now();
        $audience = $creators->reject(fn (User $user): bool => (int) $user->id === (int) $owner->id)->values();

        if ($audience->isEmpty()) {
            return;
        }

        foreach ($audience as $seat => $viewer) {
            if ($seat % 4 !== 0 && $short->id % 2 === 0) {
                continue;
            }

            ShortLike::query()->firstOrCreate([
                'short_id' => $short->id,
                'user_id' => $viewer->id,
            ]);

            ShortViewEvent::query()->forceCreate([
                'short_id' => $short->id,
                'user_id' => $viewer->id,
                'ip_hash' => $this->ipHash('103.5.'.((17 + $seat * 13) % 200).'.'.((91 + $seat * 3) % 200)),
                'completed' => $seat % 3 !== 2,
                'created_at' => $now->copy()->subHours($seat * 3 + 1),
            ]);
        }

        if (! $short->allow_comments) {
            return;
        }

        $notes = [
            'ဒီနေ့ သွားကြည့်မယ်။ Where exactly?',
            'Sound on is the whole clip.',
            'My aunt makes this and refuses to share the recipe.',
            'How long did this take you?',
        ];

        $commenter = $audience[$short->id % $audience->count()];

        ShortComment::query()->firstOrCreate([
            'short_id' => $short->id,
            'user_id' => $commenter->id,
            'body' => $notes[$short->id % count($notes)],
        ]);
    }

    /**
     * Denormalised counters are derived from the rows here, so a demo feed cannot show a
     * number its own ledger disagrees with.
     */
    private function recount(Short $short): void
    {
        $short->forceFill([
            'likes_count' => ShortLike::query()->where('short_id', $short->id)->count(),
            'comments_count' => ShortComment::query()->where('short_id', $short->id)->count(),
            'views_count' => ShortViewEvent::query()->where('short_id', $short->id)->count(),
        ])->save();
    }

    /**
     * @return list<string>
     */
    private function samples(): array
    {
        $found = glob(storage_path('app/private/chat/*/*.mp4')) ?: [];

        return array_values($found);
    }

    private function putVideo(string $disk, string $path, ?string $source): void
    {
        if (Storage::disk($disk)->exists($path)) {
            return;
        }

        $bytes = $source !== null && is_readable($source)
            ? (string) file_get_contents($source)
            : pack('N', 24)."\x00\x00\x00\x18ftypmp42\x00\x00\x00\x00mp42isom".str_repeat("\0", 512);

        Storage::disk($disk)->put($path, $bytes);
    }

    private function ipHash(string $ip): string
    {
        return hash('sha256', $ip.'|'.(string) config('app.key'));
    }
}
