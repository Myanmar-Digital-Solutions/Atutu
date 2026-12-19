<?php

namespace Database\Seeders;

use App\Modules\EBooks\Models\EBookEpisode;
use App\Modules\EBooks\Models\EBookFile;
use App\Modules\EBooks\Models\EBookPrintEdition;
use App\Modules\EBooks\Models\EBookPromotion;
use App\Modules\EBooks\Models\EBookRentalPlan;
use App\Modules\EBooks\Models\EBookSeries;
use App\Modules\Shop\Models\Product;
use App\Modules\Shop\Services\BookLibraryService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * The parts of the e-book shelf that a reader cannot see at all unless something rows them:
 * the borrowing plans, file lists, the Friday schedule, the serials and the paper editions.
 *
 * It deliberately does not invent titles. `BooksLibrarySeeder` already puts three dozen real
 * e-books (with real PDF and EPUB bytes) on the disk, so this seeder rides on those rows and
 * adds the second dimension each one was missing — the same split the live shop has, where a
 * title exists first and its print edition, rental plan and serial run are attached later.
 *
 * The numbers are the published ones, not convenient ones: 37.50 kyats per book per day, a
 * fourteen-day collection window, four titles inside one borrowing. 37.50 x 14 is 525 exactly,
 * which is why the rate is a decimal column while every charge that reaches the wallet is an
 * integer.
 */
class EBooksSeeder extends Seeder
{
    private const DAILY_RATE = 37.50;

    private const PERIOD_DAYS = 14;

    private const CLUB_TITLES = 4;

    /**
     * @return list<array{0: string, 1: string, 2: string, 3: string, 4: string, 5: string}>
     */
    private const CHAPTERS = [
        ['the first lantern', 'ပထမဆုံး မီးပုံး', 'The lantern was lit three days before the festival, which in this family had always meant three days of arguments about the wiring.', 'The bridge keeper noticed it from his own veranda and said nothing, because the family had opinions about the bridge as well.', 'By evening the children had arranged the rules of the game they would play for the next eleven chapters, and none of the adults had agreed to them.', 'Someone cut a corner on the cable, and someone else would find it out later, in public, with the whole street watching.'],
        ['a letter with no name', 'နမ့် မပါသော စာ', 'The letter arrived without a name and with a postmark two towns away, which the family treated as evidence rather than as a curiosity.', 'She read it twice at the door and once more in the kitchen, then put it in the rice tin where nobody looks twice.', 'The tea shop closed early that day, and the reason given was weather, which nobody believed because the evening was dry.', 'What the letter asked for was small. What it would cost if it were granted was not.'],
        ['the second evening', 'ဒုတိယ ညနေ', 'The second evening was hotter, and the lantern was carried to the far end of the bridge so that the children could have the near rail.', 'Two of the men came down to fix what had been cut and discovered that the damage was three years old, not three days.', 'It was on this evening that the keeper finally said the thing he had been holding since the afternoon: the bridge had a paper with a date on it, and the date had passed.', 'Nobody shouted. That was the alarming part.'],
        ['what the river kept', 'မြစ်က ခံထားသည်များ', 'The river keeps better records than the ward office, and gives them back at its own pace.', 'A wooden crate came ashore below the jetty with nothing in it but a tarpaulin and a length of good rope, which the neighbourhood treated as a windfall.', 'She learned that day what her grandmother had never explained: that a family’s history is mostly a list of things it intended to repair.', 'The rope went onto the bridge the same night. It held.'],
        ['the festival, briefly', 'ပွဲတော် အတို', 'The festival arrived the way it always did, one day late and fully formed.', 'For two hours the bridge was nobody’s argument, and the light on the water was enough for everyone standing on the bank.', 'The keeper gave a speech of eleven words, which was later printed in full by a cousin who had not been there.', 'Then the bulbs came down, and the ordinary business of owing each other things resumed.'],
        ['a debt in wiring', 'ကြေးမီးနားတွင် ကျန်တော့သော အကြွေး', 'The bill for the cable was in the drawer under the weights, dated, itemised, and signed by somebody who had moved away.', 'Two households discovered they had each paid half of it in different years, which turned a grudge into an account.', 'The account was settled with a meal, and the meal was serious, and the children were sent to bed early so the adults could be boring in peace.', 'Nothing was forgiven. Something was finished, which the family had long practice in confusing.'],
        ['the last light', 'နောက်ဆုံး မီးအလင်း', 'They lit the lantern one more time in the last week of the month, for no reason the family could agree on afterwards.', 'The keeper’s grandson wound the clock in the wrong direction, and the bridge was, for the length of one evening, an hour early.', 'She wrote the name of every household on the back of the old invoice, and put the paper in the rice tin where the first letter had gone.', 'The next festival is somebody else’s argument. The wire, at least, is new.'],
    ];

    public function run(): void
    {
        $titles = Product::query()
            ->where('product_type', Product::TYPE_EBOOK)
            ->where('is_active', true)
            ->orderBy('id')
            ->get();

        if ($titles->isEmpty()) {
            $this->command?->warn('EBooks: no e-book products on the shelf — run BooksLibrarySeeder first.');

            return;
        }

        $counts = [
            'plans' => $this->plans(),
            'files' => $this->mirrorFiles($titles),
            'audio' => $this->audioTitles($titles),
            'friday' => $this->freeDay($titles),
            'prices' => $this->pricePromotions($titles),
            'series' => $this->serials(),
            'print' => $this->printEditions($titles),
        ];

        Cache::forget('ebooks.authors.my.v1');
        app(BookLibraryService::class)->forgetCaches();

        $this->command?->info('EBooks shelf: '.implode(', ', array_map(
            fn (string $key): string => $key.' '.$counts[$key],
            array_keys($counts),
        )).'.');
    }

    private function plans(): int
    {
        $rows = [
            [
                'slug' => 'borrow-by-day',
                'name' => 'One book, 37.50 a day',
                'name_my' => 'စာအုပ်တစ်အုပ် တစ်ရက် ၃၇.၅ ကျပ်',
                'description' => 'Borrow a single title and pay for the days you hold it, up front. A full fortnight is 525 kyats (37.50 x 14). Give it back early and the unused days come back to your wallet.',
                'description_my' => 'စာအုပ်တစ်အုပ်ကို ငှားပြီး ကိုင်ဆောင်ထားသော ရက်စွဲအလိုက် ကြိုတင်းပေးရန်။ လေးပတ်ပြည့်လျှင် ၅၂၅ ကျပ် (၃၇.၅ x ၁၄)။ စောပြန်လည်ပြီးပါက ကျန်ရက်များကို ပြန်အမ်းမည်။',
                'kind' => EBookRentalPlan::KIND_PER_TITLE,
                'title_limit' => 1,
                'price' => (int) round(self::DAILY_RATE * self::PERIOD_DAYS),
                'position' => 0,
            ],
            [
                'slug' => 'four-books-fortnight',
                'name' => 'Four books, collected fortnightly',
                'name_my' => 'လေးအုပ်၊ နှစ်ပတ်တစ်ကြိမ် ကောက်ခံ',
                'description' => 'Keep up to four titles on one shelf. Nothing is charged when you take them: at the end of each fourteen-day window you pay 37.50 for every day each title was actually held, in one collection (four books for a whole cycle is 2,100 kyats).',
                'description_my' => 'စာအုပ် လေးအုပ်ကို တစ်ပြိုင်နက် ထားရှိနိုင်သည်။ ယူသည့်အခါ ဘာမှ မကောက်ခံရ—၁၄ ရက်ပြည့်တိုင်း စာအုပ်တစ်အုပ်ချင်း ကိုင်ဆောင်ခဲ့သော ရက်အလိုက် ၃၇.၅ ကျပ်နှုန်းဖြင့် တစ်ကြိမ်တည်း ကောက်ခံသည် (လေးအုပ် အပြည့်အဝဆို ၂,၁၀၀ ကျပ်)။',
                'kind' => EBookRentalPlan::KIND_CLUB,
                'title_limit' => self::CLUB_TITLES,
                'price' => 0,
                'position' => 1,
            ],
        ];

        foreach ($rows as $row) {
            EBookRentalPlan::query()->updateOrCreate(
                ['slug' => $row['slug']],
                $row + [
                    'daily_rate' => self::DAILY_RATE,
                    'period_days' => self::PERIOD_DAYS,
                    'currency' => (string) config('atutu.ebooks.currency', 'MMK'),
                    'is_active' => true,
                ],
            );
        }

        return count($rows);
    }

    /**
     * Titles that predate this module keep their file in `products.digital_path`. Mirroring it
     * into `ebook_files` gives the shelf a real file list (format badges, sizes, a sample row)
     * without moving a byte, and the access service keeps its fallback for anything missed.
     *
     * @param  Collection<int, Product>  $titles
     */
    private function mirrorFiles(Collection $titles): int
    {
        $digital = Storage::disk((string) config('atutu.shop.digital_disk', 'local'));
        $written = 0;

        foreach ($titles as $product) {
            if (! $product->hasDigitalFile()) {
                continue;
            }

            $mime = (string) ($product->digital_mime ?: 'application/pdf');
            $kind = $product->digitalMimeIsEpub() ? EBookFile::KIND_EPUB
                : (str_starts_with($mime, 'audio/') ? EBookFile::KIND_AUDIO : EBookFile::KIND_PDF);

            EBookFile::query()->updateOrCreate(
                ['product_id' => $product->id, 'kind' => $kind, 'path' => (string) $product->digital_path],
                [
                    'file_name' => $product->digital_file_name ?: $product->name.'.pdf',
                    'mime' => $mime,
                    'size_kb' => (int) ceil(max(0, (int) $product->digital_size) / 1024),
                    'pages' => $product->pages === null ? null : (int) $product->pages,
                    'label' => $kind === EBookFile::KIND_EPUB ? 'E-pub reader' : 'Full book',
                    'language' => $product->language,
                    'position' => 0,
                    'is_primary' => true,
                ],
            );
            $written++;

            if ($product->preview_path !== null && $digital->exists($product->preview_path)) {
                EBookFile::query()->updateOrCreate(
                    ['product_id' => $product->id, 'kind' => EBookFile::KIND_SAMPLE, 'path' => $product->preview_path],
                    [
                        'file_name' => 'sample-'.$product->id.'.pdf',
                        'mime' => $product->preview_mime ?: 'application/pdf',
                        'size_kb' => (int) ceil(max(0, (int) $digital->size($product->preview_path)) / 1024),
                        'pages' => (int) config('atutu.ebooks.sample_pages', 10),
                        'label' => 'Read the first pages',
                        'language' => $product->language,
                        'position' => 9,
                        'is_primary' => false,
                    ],
                );
                $written++;
            }
        }

        return $written;
    }

    /**
     * Audiobooks need bytes that actually play, and the demo shelf has none. Rather than point a
     * row at a missing file, this writes a short synthesised tone to the private digital disk.
     * It is a demo asset in exactly the spirit of the generated covers: honest, tiny, and
     * obviously not a narration somebody recorded.
     *
     * @param  Collection<int, Product>  $titles
     */
    private function audioTitles(Collection $titles, int $count = 3): int
    {
        $digital = Storage::disk((string) config('atutu.shop.digital_disk', 'local'));
        $picked = $titles->take($count);
        $written = 0;

        foreach ($picked as $index => $product) {
            $seconds = 6 + $index * 3;
            $path = 'ebook-audio/'.$product->id.'/chapter-01.wav';

            if (! $digital->exists($path)) {
                $digital->put($path, $this->tone($seconds, 196 + $index * 24));
            }

            EBookFile::query()->updateOrCreate(
                ['product_id' => $product->id, 'kind' => EBookFile::KIND_AUDIO, 'path' => $path],
                [
                    'file_name' => 'chapter-01.wav',
                    'mime' => 'audio/wav',
                    'size_kb' => (int) ceil(((int) $digital->size($path)) / 1024),
                    'duration_seconds' => $seconds,
                    'label' => 'Chapter one (demo narration)',
                    'language' => $product->language,
                    'position' => 1,
                    'is_primary' => false,
                ],
            );
            $written++;
        }

        return $written;
    }

    /**
     * @param  Collection<int, Product>  $titles
     */
    private function freeDay(Collection $titles): int
    {
        $weekday = (int) config('atutu.ebooks.free_day.weekday', 5);

        // Friday opens paid titles; a free price needs no schedule to be free.
        $picked = $titles->where('price', '>', 0)->take(8)->values();
        $written = 0;

        foreach ($picked as $position => $product) {
            EBookPromotion::query()->updateOrCreate(
                ['kind' => EBookPromotion::KIND_FREE_DAY, 'product_id' => $product->id],
                [
                    'weekday' => $weekday,
                    'title' => 'Free on '.EBookPromotion::freeDayLabel(),
                    'title_my' => 'သောကြာနေ့ အခမဲ့',
                    'position' => $position,
                    'is_active' => true,
                ],
            );
            $written++;
        }

        return $written;
    }

    /**
     * @param  Collection<int, Product>  $titles
     */
    private function pricePromotions(Collection $titles): int
    {
        $written = 0;
        $position = 0;

        foreach ($titles->where('price', '>=', 3000)->take(2) as $product) {
            $listed = (int) $product->effectivePrice();

            EBookPromotion::query()->updateOrCreate(
                ['kind' => EBookPromotion::KIND_PRICE, 'product_id' => $product->id],
                [
                    'price' => max(50, (int) round($listed * 0.6)),
                    'title' => 'Shelf launch price',
                    'title_my' => 'ထုတ်ယူမှု ဈေးနှုန်း',
                    'starts_at' => now()->subDay(),
                    'ends_at' => now()->addDays(10),
                    'position' => $position++,
                    'is_active' => true,
                ],
            );
            $written++;
        }

        return $written;
    }

    /**
     * Three runs, because the store advertises three shapes: a chapter novel that arrives daily,
     * a magazine on a month, and a cartoon in parts. Each run is an ordinary e-book product so it
     * is priced and searchable like any title, and the episodes are the thing a reader opens.
     */
    private function serials(): int
    {
        $runs = [
            [
                'slug' => 'sky-over-the-city-serial',
                'name' => 'Sky Over the City (serial) / ကောင်းကင်အောက် ရန်ကုန်',
                'kind' => EBookSeries::KIND_SERIES,
                'cadence' => EBookSeries::CADENCE_DAILY,
                'price' => 3000,
                'free_episodes' => 3,
                'summary' => 'A family, a bridge and one lantern, a chapter a day.',
                'summary_my' => 'မိသားစုတစ်စု၊ တံတားတစ်စင်းနှင့် မီးပုံးတစ်လုံး—နေ့တိုင်း အခန်းဆက်။',
                'episodes' => array_map(fn (array $chapter): array => [
                    'title' => $chapter[2],
                    'title_my' => $chapter[1],
                    'body' => $chapter[2].' '.$chapter[3].' '.$chapter[4].' '.$chapter[5],
                    'free' => true,
                ], self::CHAPTERS),
            ],
            [
                'slug' => 'yangon-notebook-magazine',
                'name' => 'Yangon Notebook / ရန်ကုန် နယ်ပယ်',
                'kind' => EBookSeries::KIND_MAGAZINE,
                'cadence' => EBookSeries::CADENCE_MONTHLY,
                'price' => 1500,
                'free_episodes' => 1,
                'summary' => 'Cities, shops and the people who keep them open.',
                'summary_my' => 'မြို့၊ ဆိုင်နှင့် ဆိုင်ဖွင့်ထားသူများအကြောင်း။',
                'episodes' => [
                    ['title' => 'The market rebuilds', 'title_my' => 'ဈေး ပြန်ဆောက်သည်', 'body' => 'The market rebuilt itself around the same counter twice in sixty years. Each time the stalls moved eleven feet and each time the coffee was worse before it was better.', 'issue' => 'Vol. 1 No. 4', 'free' => true],
                    ['title' => 'Who owns a route?', 'title_my' => 'လမ်းကြောင်း ဘယ်သူ့ဟ?', 'body' => 'A bus route is a promise made in 1968 and renewed by habit. This issue walks four of them and asks the conductors what they would keep.', 'issue' => 'Vol. 1 No. 5', 'free' => false],
                    ['title' => 'The quiet teashop', 'title_my' => 'တိတ်ဆိတ်သော လက်ဖက်ရည်ဆိုင်', 'body' => 'On the corner of a street nobody can agree the name of, a teashop has survived three owners by refusing to serve anything new.', 'issue' => 'Vol. 1 No. 6', 'free' => false],
                    ['title' => 'Monsoon accounts', 'title_my' => 'မိုးရာသီ စာရင်း', 'body' => 'Every shopkeeper in the ward keeps a monsoon ledger: what the rain took, what it delayed, and what it was worth afterwards.', 'issue' => 'Vol. 2 No. 1', 'free' => false],
                ],
            ],
            [
                'slug' => 'zawgyi-island-cartoon',
                'name' => 'Zawgyi’s Island / ဇော်ဂျီ၏ ကျွန်း',
                'kind' => EBookSeries::KIND_COMIC,
                'cadence' => EBookSeries::CADENCE_WEEKLY,
                'price' => 900,
                'free_episodes' => 2,
                'summary' => 'A boatman, a goat and an island with one mango tree.',
                'summary_my' => 'လှေသည်တစ်ယောက်၊ ဆိတ်ငယ်တစ်ကောင်နှင့် သရက်ပင်တစ်ပင်ရှိသော ကျွန်းငယ်အကြောင်း။',
                'episodes' => [
                    ['title' => 'The last crossing', 'title_my' => 'နောက်ဆုံးကူးမြှင့်', 'body' => 'Six panels. The boat has one oar, the goat has one opinion, and the island is not where the map says it is.', 'free' => true],
                    ['title' => 'A map drawn by a goat', 'title_my' => 'ဆိတ်ငယ်ဆွဲထားသော မြေပုံ', 'body' => 'The map is wrong in a way that turns out to be useful, which is the highest praise a map can receive.', 'free' => true],
                    ['title' => 'Mango season', 'title_my' => 'သရက်သီးရသီ', 'body' => 'The tree produces four mangoes. There are eleven characters. The panels do the arithmetic honestly.', 'free' => false],
                    ['title' => 'The boat comes back', 'title_my' => 'လှေပြန်လာသည်', 'body' => 'Somebody returns with the second oar, three seasons late, and refuses to explain the paint.', 'free' => false],
                ],
            ],
        ];

        $written = 0;

        foreach ($runs as $run) {
            $product = Product::query()->updateOrCreate(
                ['slug' => $run['slug']],
                [
                    'name' => $run['name'],
                    'product_type' => Product::TYPE_EBOOK,
                    'description' => $run['summary']."\n\n".$run['summary_my'],
                    'author_name' => 'Atutu Books Desk',
                    'pages' => 120,
                    'language' => 'my',
                    'sku' => 'SER-'.Str::upper(Str::limit($run['slug'], 18, '')),
                    'price' => $run['price'],
                    'currency' => (string) config('atutu.shop.currency', 'MMK'),
                    'tags' => [$run['kind'], 'serial', 'demo'],
                    'is_active' => true,
                ],
            );

            $series = EBookSeries::query()->updateOrCreate(
                ['slug' => $run['slug']],
                [
                    'product_id' => $product->id,
                    'kind' => $run['kind'],
                    'cadence' => $run['cadence'],
                    'summary' => $run['summary'],
                    'summary_my' => $run['summary_my'],
                    'cover_path' => $product->image_url,
                    'free_episodes' => $run['free_episodes'],
                    'is_active' => true,
                ],
            );

            $number = count($run['episodes']);

            foreach ($run['episodes'] as $index => $episode) {
                // Newest first, which is how a reader meets a serial: the run's last chapter is
                // number one, and the archive grows backwards from there.
                $publishedAt = match ($run['cadence']) {
                    EBookSeries::CADENCE_DAILY => now()->subDays($number - $index),
                    EBookSeries::CADENCE_WEEKLY => now()->subWeeks($number - $index),
                    default => now()->subMonths($number - $index),
                };

                EBookEpisode::query()->updateOrCreate(
                    ['series_id' => $series->id, 'number' => $index + 1],
                    [
                        'title' => $episode['title'],
                        'title_my' => $episode['title_my'] ?? null,
                        'issue_label' => $episode['issue'] ?? null,
                        'format' => EBookEpisode::FORMAT_TEXT,
                        'body' => $episode['body'],
                        'word_count' => str_word_count($episode['body']),
                        'pages' => 4,
                        'status' => EBookEpisode::STATUS_PUBLISHED,
                        'published_at' => $publishedAt,
                        'is_free' => (bool) ($episode['free'] ?? false),
                    ],
                );
                $written++;
            }

            // One chapter waiting on the clock, so the scheduler has something to release and a
            // reader sees the promise of a next part rather than an empty slot.
            EBookEpisode::query()->updateOrCreate(
                ['series_id' => $series->id, 'number' => $number + 1],
                [
                    'title' => 'Next '.str_replace('lar', 'lar', $run['kind']),
                    'title_my' => 'နောက်အခန်း',
                    'issue_label' => 'Coming',
                    'format' => EBookEpisode::FORMAT_TEXT,
                    'body' => 'Written and typeset; waiting on its hour.',
                    'word_count' => 6,
                    'status' => EBookEpisode::STATUS_SCHEDULED,
                    'published_at' => match ($run['cadence']) {
                        EBookSeries::CADENCE_DAILY => now()->addHours(6),
                        EBookSeries::CADENCE_WEEKLY => now()->addWeeks(1)->addHours(6),
                        default => now()->addMonth()->addHours(6),
                    },
                    'is_free' => false,
                ],
            );
            $written++;
        }

        return $written;
    }

    /**
     * "Wun Zinn to Home": a print edition is a pointer from a digital title to an ordinary
     * physical product, so the shop's stock, delivery and refund machinery needs no new branch.
     *
     * @param  Collection<int, Product>  $titles
     */
    private function printEditions(Collection $titles): int
    {
        $written = 0;
        $picked = $titles->where('price', '>=', 2500)->take(3)->values();

        foreach ($picked as $index => $digital) {
            $paperback = $index !== 2;
            $slug = Str::slug($digital->slug).'-'.($paperback ? 'paperback' : 'hardcover');
            $listed = (int) $digital->effectivePrice();

            $physical = Product::query()->updateOrCreate(
                ['slug' => $slug],
                [
                    'name' => $digital->name.' — '.($paperback ? 'Paperback' : 'Hardcover'),
                    'product_type' => Product::TYPE_PHYSICAL,
                    'description' => 'The paper copy of a title on the Atutu e-book shelf, printed and delivered by the same seller.',
                    'author_name' => $digital->author_name,
                    'pages' => $digital->pages,
                    'language' => $digital->language,
                    'sku' => 'PRT-'.Str::upper(Str::limit($slug, 18, '')),
                    'price' => max(1000, $listed + 2500),
                    'currency' => (string) config('atutu.shop.currency', 'MMK'),
                    'stock_quantity' => $paperback ? 60 : 12,
                    'track_stock' => true,
                    'image_url' => $digital->image_url,
                    'tags' => ['print', 'ebook-print', 'demo'],
                    'is_active' => true,
                ],
            );

            EBookPrintEdition::query()->updateOrCreate(
                ['product_id' => $digital->id],
                [
                    'physical_product_id' => $physical->id,
                    'note' => $paperback
                        ? 'Delivered to your door at no charge — the same promise the shop makes on the app.'
                        : 'A bound copy for the shelf at home. Delivery is charged at the ordinary rate.',
                    'note_my' => $paperback
                        ? 'အိမ်အရောက်ပို့၊ ပို့ဆောင်ခ မကောက်ပါ။'
                        : 'စာအုပ်စင်ပေါ်ထားရန် ထူထဲစွာချုပ်နှောင်ထားသည်။ ပို့ဆောင်ခ ရှိသည်။',
                    'delivery_fee' => $paperback ? 0 : 800,
                    'free_delivery' => $paperback,
                    'is_available' => true,
                ],
            );
            $written++;
        }

        return $written;
    }

    /**
     * A PCM WAV of one decaying tone, written by hand because the demo needs a file that any
     * player accepts and the box has no encoder to lean on.
     */
    private function tone(int $seconds, float $frequency): string
    {
        $rate = 8000;
        $frames = $seconds * $rate;
        $samples = '';

        for ($i = 0; $i < $frames; $i++) {
            $envelope = exp(-3 * ($i / $frames));
            $value = (int) round(110 * $envelope * sin(2 * M_PI * $frequency * ($i / $rate)));
            $samples .= chr($value & 0xff);
        }

        $bytesPerSecond = $rate;
        $dataSize = strlen($samples);

        return 'RIFF'.pack('V', 36 + $dataSize).'WAVE'
            .'fmt '.pack('VvvVVvv', 16, 1, 1, $bytesPerSecond, $bytesPerSecond, 1, 8)
            .'data'.pack('V', $dataSize).$samples;
    }
}
