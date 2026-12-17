<?php

namespace Database\Seeders;

use App\Modules\Shop\Models\BookShelf;
use App\Modules\Shop\Models\Product;
use App\Modules\Shop\Models\Publisher;
use App\Modules\Shop\Models\ShopCategory;
use App\Modules\Shop\Services\BookLibraryService;
use App\Modules\Shop\Services\BookShelfService;
use App\Modules\Users\Models\User;
use Database\Seeders\Support\DemoBookCover;
use Database\Seeders\Support\DemoBookEpub;
use Database\Seeders\Support\DemoBookPdf;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * The shelf the Books mini-app is demonstrated with.
 *
 * A bookshop is only as good as its stock, so this seeds original demo titles — invented
 * names, invented covers, prose written for this file — rather than pointing at somebody
 * else's editions. Every row is a real `product` with `product_type = ebook` and a real
 * file on the private disk, so the storefront, the detail page, the reader, the free claim
 * and the wallet purchase path all run against the same code a live title would.
 *
 * Three things are deliberate. Titles are stored Myanmar-first with the English beside
 * them, because that is how a Burmese reader scans a shelf; bylines are romanised because
 * they group the author directory and set the printed author line, and core PDF fonts
 * cannot shape Myanmar script. The file on disk is a short typeset excerpt while `pages`
 * carries the extent the listing claims, which is the same split a real sample chapter
 * has. And a slice of the shelf is free so "claim into library" has something to claim.
 */
class BooksLibrarySeeder extends Seeder
{
    private const EXCERPT_LINES_PER_PAGE = 32;

    /**
     * @var array<string, array{name: string, my: string, blurb: string, palette: list<string>, publisher: string, filler: list<string>}>
     */
    private const GENRES = [
        'fiction' => [
            'name' => 'Fiction',
            'my' => 'ဝတ္ထု',
            'blurb' => 'Novels and short stories from Atutu sellers.',
            'palette' => ['#9a3412', '#f59e0b'],
            'publisher' => 'Pannsa Myo Press',
            'filler' => [
                'The city kept its own time. Trains arrived when they arrived, the tea shops opened when the shutters came up, and the river did not hurry for anyone standing on the bank. That was the first thing she had to learn, and it took her two monsoons.',
                'He wrote the letter twice and posted neither. Some things are only true while they are being written, he decided, and folded the paper back into his pocket where the corners would go soft and the words would blur enough to forgive him.',
                'The street vendors knew the office staff by their footsteps. At ten past five the hurried ones came past the banana-fritter cart, and after six the slower ones stopped to ask the price of things they had no intention of buying.',
            ],
        ],
        'romance' => [
            'name' => 'Romance',
            'my' => 'အချစ်ရေး',
            'blurb' => 'Love stories, second chances and slow winters.',
            'palette' => ['#be185d', '#fb7185'],
            'publisher' => 'Shwe Nan Tint Books',
            'filler' => [
                'He remembered the order of things: the umbrella she never opened in a light shower, the way she checked the clock twice before admitting she was early, and her habit of laughing a second after everyone else, as if confirming the joke was allowed.',
                'They spoke in the small register people save for waiting rooms and delayed trains. It was not passion. It was the comfortable feeling of being understood by someone who could not possibly know you, and would forget you by the next station.',
                'The shop assistant wrapped the parcel slowly, and neither of them mentioned why. When it was done, he handed over the money, she took the bag, and the bell over the door rang once for both of them.',
            ],
        ],
        'crime' => [
            'name' => 'Crime & Thriller',
            'my' => 'ရာဇဝင်',
            'blurb' => 'Investigations, heists and cold nights.',
            'palette' => ['#1e293b', '#64748b'],
            'publisher' => 'Zeya Lin Publishers',
            'filler' => [
                'The report was three pages long and wrong on all three. Somebody had written the times in the order they would have been convenient rather than the order they happened, and a fourth page was missing from the folder before it reached the desk.',
                'Nobody in the building had heard anything, which was itself a kind of testimony. The corridor had a tile floor that carried sound, a lift that groaned two floors away, and a caretaker who slept with one ear turned toward the stairwell.',
                'He had learned to distrust a tidy confession. People who had done a thing once described it in detail; people who had planned it described it in sequence, and the sequence was always smoother than the truth.',
            ],
        ],
        'poetry' => [
            'name' => 'Poetry',
            'my' => 'ကဗျာ',
            'blurb' => 'Verses, ghazals and prose poems.',
            'palette' => ['#0f766e', '#5eead4'],
            'publisher' => 'Pannsa Myo Press',
            'filler' => [
                'Say it once and it is weather. Say it twice and it is a rumour. The third time, standing at the same window, it is memory, which is only news that has finished travelling.',
                'A lamp is a small agreement between a room and the dark. Someone fills the glass, someone trims the wick, and the wall agrees to hold the shape of whoever is sitting there.',
                'The boatman counted coins he would not keep. The passengers counted minutes they would not spend. The river, who was doing all the work, declined to count at all.',
            ],
        ],
        'dhamma' => [
            'name' => 'Dhamma',
            'my' => 'ဓမ္မ',
            'blurb' => 'Practice, meditation and teachings for laypeople.',
            'palette' => ['#b45309', '#fbbf24'],
            'publisher' => 'Pannsa Myo Press',
            'filler' => [
                'Attention is not a scarce thing; it is an untrained one. It goes wherever it is pulled. The practice is not to hoard it but to notice, several hundred times a day, that it has already left.',
                'The alms round begins before dawn, and the monastery is quietest at the moment the first bowl is filled. Nothing about the food has changed. Everything about the receiving has.',
                'Anger arrives with a reason attached, which is why it is difficult to catch. What can be caught is the posture: the jaw, the hands, the sudden usefulness of a sentence you have never wanted to say before.',
            ],
        ],
        'self-development' => [
            'name' => 'Self-development',
            'my' => 'ဘဝဖွံ့ဖြိုးရေး',
            'blurb' => 'Habits, work and practical thinking.',
            'palette' => ['#4338ca', '#818cf8'],
            'publisher' => 'Aung Myay Business Media',
            'filler' => [
                'Most plans fail at the second week, not the first day. The first day has adrenaline; the second week has Tuesday. Anything you cannot do on an ordinary Tuesday is a plan for somebody else.',
                'Write down what you finished before writing down what you meant to. The second list is fiction, and reading it every evening teaches you to be fluent in your own excuses.',
                'A decision that can be reversed cheaply should be made quickly. The cost of waiting is paid by the people downstream of you, who do not know a decision is still open.',
            ],
        ],
        'business' => [
            'name' => 'Business',
            'my' => 'စီးပွားရေး',
            'blurb' => 'Small business, trade and money discipline.',
            'palette' => ['#166534', '#4ade80'],
            'publisher' => 'Aung Myay Business Media',
            'filler' => [
                'The shop that survives is not the one with the best margin on one item; it is the one that knows which items pay for the others. Somebody always buys the thing you keep in stock to look complete.',
                'Cash flow is a habit of dates rather than a quantity of money. A business that collects on the fifteenth can plan; a business that collects whenever the customer remembers cannot, at any balance.',
                'Every supplier conversation is about the same three things: when, how much and what happens if it goes wrong. Most arguments are about the third question, dressed as a negotiation about the second.',
            ],
        ],
        'children' => [
            'name' => 'Children',
            'my' => 'ကလေးစာပေ',
            'blurb' => 'Picture stories, fables and first readers.',
            'palette' => ['#0369a1', '#f97316'],
            'publisher' => 'Hnin Si Youth House',
            'filler' => [
                'The kitten found one sock on Monday and two by Thursday, and had begun to think of herself as a collector. It was the washing line, of course. The washing line was always generous.',
                'Grandfather measured the mango tree every year with a piece of string, and every year said the same thing: the tree is not growing, you are shrinking. Nobody in the family believed him for eleven years.',
                'The schoolbag had a hole in one pocket, which is where the biscuits went. By now the whole class knew this, and the owner had stopped pretending otherwise.',
            ],
        ],
        'history' => [
            'name' => 'History',
            'my' => 'သမိုင်း',
            'blurb' => 'Chronicles, memoir and places.',
            'palette' => ['#7c2d12', '#d6a656'],
            'publisher' => 'Zeya Lin Publishers',
            'filler' => [
                'The customs registers of the port survive better than the buildings they describe. Names of ships, weights of cargo and the fees paid on them outlast the warehouses, and are frequently the only evidence that a trade was ever steady.',
                'A boundary drawn by a surveyor in one season is argued about by four generations who never met him. This is the ordinary life of paperwork: it becomes landscape.',
                'Photographs of the old market always show the same three things: the teashop corner, the cart lane, and a crowd arranged as though it had been asked to stand still.',
            ],
        ],
    ];

    /**
     * @var array<string, array{name: string, my: string, blurb: string}>
     */
    private const SHELVES = [
        'newest' => [
            'name' => 'Newest arrivals',
            'my' => 'နောက်ဆုံးထွက် စာအုပ်များ',
            'blurb' => 'Fresh off the Atutu presses.',
        ],
        'free' => [
            'name' => 'Free to read',
            'my' => 'အခမဲ့ ဖတ်နိုင်သော စာအုပ်များ',
            'blurb' => 'Claim a copy and it stays in your library.',
        ],
        'popular' => [
            'name' => 'What readers open most',
            'my' => 'အဖတ်အများဆုံး စာအုပ်များ',
            'blurb' => 'Ordered by how many readers come back to a title.',
        ],
        'picks' => [
            'name' => 'Editor’s picks',
            'my' => 'တည်းဖြတ်သူများ ရွေးချယ်ထားသော စာအုပ်များ',
            'blurb' => 'The titles the Atutu Books desk would hand to a friend.',
        ],
        'thiri-maynandi' => [
            'name' => 'A Thiri Maynandi run',
            'my' => 'သီရိမယန္ဒီ ရေးသားချက်များ',
            'blurb' => 'Her novel, her essays on anger, and the free parable before them.',
        ],
        'tin-ko' => [
            'name' => 'Everything by Tin Ko',
            'my' => 'တင်ကို ရေးသားချက် အားလုံး',
            'blurb' => 'Highlands letters, office romances and a ledger.',
        ],
        'fiction' => [
            'name' => 'Fiction',
            'my' => 'ဝတ္ထု',
            'blurb' => 'Novels and short story cycles.',
        ],
        'dhamma' => [
            'name' => 'Dhamma',
            'my' => 'ဓမ္မ',
            'blurb' => 'Practice for people with jobs.',
        ],
        'business' => [
            'name' => 'Business',
            'my' => 'စီးပွားရေး',
            'blurb' => 'Trade, margins and money habits.',
        ],
        'children' => [
            'name' => 'Children',
            'my' => 'ကလေးစာပေ',
            'blurb' => 'Short reads for the first shelf at home.',
        ],
    ];

    /**
     * Each row is: genre, Myanmar title, English title, pen name, price in kyat, pages the
     * listing claims, file format, a tag, the Myanmar blurb, the English blurb and the
     * book’s own opening passages.
     *
     * @var list<array{0: string, 1: string, 2: string, 3: string, 4: int, 5: int, 6: string, 7: string, 8: string, 9: string, 10: list<string>}>
     */
    private const BOOKS = [
        ['fiction', 'မီးပုံးတံတား', 'The Lantern Bridge', 'Thiri Maynandi', 4500, 214, 'pdf', 'yangon',
            'မီးအလင်းအောက်မှာ ဆုံခဲ့ကြတဲ့ မိသားစုသုံးမျိုးဆက် ဝတ္ထုကြီး။',
            'Three generations of a family who meet, every year, under the same lamp at the far end of the bridge.',
            ['The bridge was lit for the festival and for the ferry schedule, which were not the same reason but shared a bulb. Her grandmother had opinions about both.',
                'By the time the lights were strung, half the family had already agreed not to mention the shop. It survived the evening the way such things do: quoted once, then talked around.']],
        ['fiction', 'မိုးကုတ်ဒေသမှ စာတစ်စောင်', 'A Letter from the Highlands', 'Tin Ko', 3500, 168, 'pdf', 'travel',
            'တောင်ပေါ်ဒေသကနေ မြို့ပြကို ပြန်ရေးတဲ့ စာတန်းများ။',
            'Postcards, letters and one unsent page, written from a town above the clouds.',
            ['The postal worker in the highlands kept a list of houses whose letters came back. He read none of them, but he knew which families had moved and which had simply stopped being written to.',
                'Up here the rain arrives as fog and leaves as a wet stone. She wrote that down because it sounded true, and then crossed it out because it was the sort of thing people write home about.']],
        ['fiction', 'ဆိပ်ကမ်း၏ နောက်ဆုံးအလုပ်သမား', 'The Last Porter of the Jetty', 'Wunna Thinza', 5000, 246, 'epub', 'labour',
            'ဆိပ်ကမ်းမှာ နေ့တိုင်း ကုန်စည်ဆွဲခံရတဲ့ လူတစ်ယောက်ရဲ့ ဘဝ။',
            'A working life measured in crates, and the morning the crates stopped coming.',
            ['He could tell a full rice sack from an empty one by the sound it made against his shoulder blade, and he had not thought of that skill as a gift in eleven years.',
                'The jetty had a hierarchy nobody wrote down: the crane operators, the clerks, the men with ropes, and the men with nothing but a back. He had been in three of the four.']],
        ['fiction', 'ညနေခင်း တရားရုံး', 'Afternoon Court', 'Htet Myet Mon', 4200, 192, 'pdf', 'law',
            'တရားရုံးခန်းငယ်တစ်ခုမှာ ဖြတ်သန်းသွားတဲ့ တစ်ပတ်ရဲ့ ဇာတ်ကြောင်းများ။',
            'One week in a small claims courtroom, told from the bench, the gallery and the clerk’s desk.',
            ['The clerk knew the litigants by their filing habits: the careful ones came with copies, the certain ones came with a story, and the frightened ones came with a relative.',
                'Adjournments were not delays here. They were the instrument. A case adjourned twice had already begun to cost more than it claimed.']],
        ['fiction', 'ပန်းသီးတစ်လုံး၏ ကျွန်း', 'The Island of One Apple', 'Myitta Shin', 0, 96, 'pdf', 'parable',
            'ကျွန်းငယ်တစ်ကျွန်းမှာ ပန်းပင်တစ်ပင် စိုက်ခဲ့တဲ့ မိန်းကလေးဇာတ်လမ်း (အခမဲ့)။',
            'A novella about a girl who plants a single apple seed on an island that has never had one. Free to read.',
            ['The seed came in a biscuit tin with no label, wrapped in a page torn from an almanac. She planted it because keeping it had become a kind of waiting.',
                'Everyone agreed it would not fruit. The agreement was warm and practical, and she heard it so often that she began to water in the early morning, when nobody was on the path.']],
        ['romance', 'ရေအိုင်ဆုံမှတ်', 'The Lake Junction', 'Nandar Ye Linn', 4000, 232, 'pdf', 'second-chance',
            'ကောလိပ်ပြီး နှစ်ဆယ်အကြာ ပြန်ဆုံတဲ့ ချစ်သူနှစ်ဦး။',
            'Ten years after the last bus left, two people meet at the same stop with different lives and the same timetable.',
            ['He was not waiting for her. He was waiting for a bus that was forty minutes late, and he had learned to stand where the light was good, which happened to be where she could see him.',
                'They had one shared memory and disagreed about it. The disagreement turned out to be more useful than agreement, because it gave them something to do besides be polite.']],
        ['romance', 'ရုံးချိန်ပြီး ဇာတ်လမ်း', 'After Office Hours', 'Aye Myitta Han', 3200, 154, 'pdf', 'workplace',
            'ရုံးမီးများ ပျောက်တဲ့အခါ စပြီးပြောကြတဲ့ စကားများ။',
            'The slow, careful, entirely professional regard between two people who share a floor and a kettle.',
            ['The lift was the only place they stood still together, and both of them treated that as a fact about the building rather than a fact about themselves.',
                'He noticed she covered the keyboard when she stood up, which is the smallest possible way of saying: this is mine, and you have no right.']],
        ['romance', 'ဇာတ်မတိုင်မီ', 'Before the Curtain', 'Shwe Yin Mar', 0, 120, 'epub', 'theatre',
            'ဇာတ်စီစဉ်သူမလေးနဲ့ တီးဝိုင်းသားလေးရဲ့ လုပ်ငန်းခွင် အချစ်ရေး (အခမဲ့)။',
            'A stage manager and a musician build a production and, against all professional advice, something else. Free to read.',
            ['Rehearsal was the only honest hour of her day, because everyone in the room was bad at something in public and had to keep going anyway.',
                'He played the underscoring four bars too slow on purpose, to see whether she would conduct him or follow him. She did neither; she waited, which was worse and better.']],
        ['crime', 'မိုးသည်းထန်စွာ', 'Under Heavy Rain', 'Kyasaw Ngwe Yin', 4800, 288, 'pdf', 'procedural',
            'မိုးရာသီမှာ ပျောက်သွားတဲ့ ကောင်မလေးတစ်ယောက်အကြောင်း စုံစမ်းရေး။',
            'A disappearance during the monsoon, and an investigator who cannot get the river to give anything back.',
            ['The river took the footpath, the sign for the footpath and then the testimony of the only witness, in that order and within a week.',
                'Nobody had seen her go. Everybody had seen somebody, and the work of the department was to find out which of those somebodies was a person of interest and which was a man with an umbrella.']],
        ['crime', 'ဘဏ်စာအုပ်', 'The Ledger', 'Bo Aung Myint', 5200, 310, 'pdf', 'heist',
            'စာရင်းထဲက ကိန်းဂဏန်းတစ်ခု ပျောက်အောင် လုပ်ခဲ့ကြပုံ။',
            'A quiet accountant, a loud audit and the four hundred pages that prove somebody was careful.',
            ['The forgery was not clever, which was the first clue. A clever forgery would have been small, spread out and deniable. This one was a single confident number that dared anyone to check.',
                'He kept the copies in the order he received them, and the order they were received in was the order of somebody else’s week. That was the whole case, in the end.']],
        ['crime', 'အံသွားသံတစ်ချက် မကြားတဲ့ ည', 'The Night Without a Shot', 'Ninn Gyi Phyu', 3900, 204, 'epub', 'whodunit',
            'တစ်ညလုံး အံသွားသံပဲ ကျန်ခဲ့တဲ့ ဇာတ်လမ်းတို ခုနစ်ပုဒ်။',
            'Six locked rooms, five unreliable neighbours and one very quiet weapon.',
            ['The neighbours heard a door. A door is a much more specific sound than a scream and considerably harder to explain afterwards.',
                'She was the only person in the building who owned a key to a flat nobody had entered since March, and she had used it that morning for the post.']],
        ['poetry', 'ဆီလွှာနှင့် မိုးတိမ်', 'Oilskin and Cloud', 'Sithu Yadanar', 3000, 88, 'pdf', 'verse',
            'မိုးရာသီအကြောင်း ကဗျာ ၄၀ ပုဒ်။',
            'Forty short poems about rain gear, delayed ferries and the months that smell of wet lime.',
            ['We are all of us holding something over our heads and calling it a plan.',
                'The ferryman sells an umbrella he does not need to a passenger who will leave it on the deck.']],
        ['poetry', 'မီးဖိုချောင် သီချင်း', 'Kitchen Songs', 'Letpan Malar', 2500, 76, 'pdf', 'domestic',
            'မီးဖိုချောင်ထဲက အသံတွေကို ကဗျာပြန်ရေးထားတာ။',
            'Poems written at the height of a gas flame, in the voice of whoever is cooking.',
            ['Nothing in this house is more honest than the pot at four in the morning, reheating what the evening refused.',
                'She measures by hand now, which is what people mean when they say a recipe is finished.']],
        ['poetry', 'မြို့တော်၏ အရိပ်', 'Shadows of the Capital', 'Pann Kae Saing', 0, 104, 'pdf', 'city',
            'မြို့ကြီးကို ညအချိန် လမ်းလျှောက်သူ့ ကဗျာများ (အခမဲ့)။',
            'A long walking sequence, one poem per street, assembled over two years of the same route. Free to read.',
            ['The streetlights are the city’s only honest employees: they do not explain the dark, they simply reduce it.',
                'I have memorised this route the way you memorise a phone number you will never call again.']],
        ['poetry', 'ပေါက်ကွဲမှု မရှိသော နွေ', 'A Spring With No Explosion', 'Hnin Si Tu', 2800, 82, 'epub', 'season',
            'သဘာဝနဲ့ တိတ်ဆိတ်မှုအကြောင်း ကဗျာစုစည်းမှု။',
            'Quiet poems for a loud season, written in the ten days before the festival.',
            ['Something is always about to happen in a garden, and the correct response is to sit down anyway.',
                'The bamboo puts out a shoot overnight and expects no credit in the morning.']],
        ['dhamma', 'တရားထိုင် ဘယ်လိုစမလဲ', 'How to Sit', 'Sayar U Thit Sar', 0, 128, 'pdf', 'meditation',
            'အသစ်စတင်သူတွေအတွက် လက်တွေ့ တရားထိုင်နည်း (အခမဲ့)။',
            'A plain-language introduction to sitting practice for people with jobs, families and noisy houses. Free to read.',
            ['Sit down, and the first thing you discover is that you have been running at walking speed all day. The cushion does not create the restlessness; it simply stops providing transport.',
                'Do not begin with an hour. Begin with ten honest minutes and let the ambition come later, where it belongs: in the returning, not in the sitting.']],
        ['dhamma', 'ပို့စကတ်နဲ့ ပြန်တမ်း', 'Alms and Returns', 'Ashin Nanda Wesa', 2200, 146, 'pdf', 'lay-practice',
            'အိမ်တော်သား တရားအလုပ်သမားတွေ့တွေ့အကြောင်း။',
            'Give, keep and reflect: a layperson’s account of practice that has to survive contact with a household budget.',
            ['The alms round is a technology for reducing a life to what fits in a bowl. Try it for a season and the rest of your inventory looks like a rummage sale.',
                'Generosity that costs nothing is a mood. The teaching is not interested in your moods, and neither, eventually, are you.']],
        ['dhamma', 'ဒေါသ၏ သင်္ချာ', 'The Arithmetic of Anger', 'Thiri Maynandi', 2600, 132, 'pdf', 'mind',
            'ဒေါသကို ကိန်းဂဏန်းလို တွက်ချက်ကြည့်တဲ့ စာတမ်းတိုများ။',
            'Short essays that treat irritation as a sum: what is added, what is carried and who is paying.',
            ['Add a comment to a tired evening and the total is disproportionate. The teaching never blames the comment; it asks what was already on the page.',
                'You are allowed to be wrong at a rate. What exhausts people is not your anger but its repetition, which turns a weather pattern into a climate.']],
        ['dhamma', 'သတိပဋ္ဆာန် လမ်းတစ်ခု', 'One Way of Attending', 'U Kayum Thiha', 3200, 198, 'epub', 'practice',
            'ရွေးလေ့ကျင့်နိုင်တဲ့ တရားစနစ် လမ်းညွှန်။',
            'A comparative guide to the ordinary methods, written by someone who has tried four of them and stayed with one.',
            ['Four traditions, four instructions about the breath, and one body that will only do what it is told on Tuesdays. The differences are useful precisely because they do not all work on the same person.',
                'Every method eventually becomes boring, and that is the seam where practice either deepens or is abandoned. Nobody warns you that boredom is progress.']],
        ['self-development', 'တစ်နာရီစာ', 'The Hour Contract', 'Moe Moe Theint', 3800, 174, 'pdf', 'habits',
            'နေ့တိုင်း တစ်နာရီပဲ ပေးပြီး အလုပ်တစ်ခု ပြီးအောင် လုပ်နည်း။',
            'One hour, one thing, daily: a working method for finishing projects that are not urgent.',
            ['An hour is too small to matter and large enough to start. The trick is not discipline but scope: pick something an hour can genuinely damage.',
                'Track the days you did it, not the minutes. A calendar full of marks is a self-image, and self-images outperform intentions.']],
        ['self-development', 'ရှင်းရှင်း ပြောတတ်ဖို့', 'Say It Properly', 'Tin Ko', 3500, 158, 'pdf', 'communication',
            'အလုပ်မှာ စကားရှင်းရှင်း ပြောတတ်အောင် လမ်းညွှန်။',
            'On being clear at work: requests, refusals, updates and the four sentences people avoid.',
            ['A request with a deadline and an owner is a sentence. Everything else is a wish, and wishes do not survive a busy week.',
                'You can refuse a task without refusing a person, but only if the refusal arrives early and names the constraint rather than the mood.']],
        ['self-development', 'ကိုယ့်ငွေ စာရင်း', 'A Personal Balance Sheet', 'Aung Ka Phe', 4200, 208, 'epub', 'money',
            'ကိုယ့်ငွေကြေးကို စာရင်းဇယားလို မြင်အောင် ပြုလုပ်နည်း။',
            'Run your household like a small, honest business: assets, leaks and a reserve you can name.',
            ['Most people know their income and none of their leaks. The fix is unglamorous: write down everything for forty days, then decide what you want to still be buying.',
                'A reserve is not an investment. It is the thing that lets you say no to a bad offer on a Tuesday, which is when bad offers arrive.']],
        ['self-development', 'နေရာလွတ်', 'Room to Move', 'Nandar Ye Linn', 0, 92, 'pdf', 'rest',
            'အနားယူတာကို အပြစ်တင်ခံရတဲ့ ယဉ်ကျေးမှုအကြောင်း (အခမဲ့)။',
            'Why rest keeps failing as a reward and works as a structure. Free to read.',
            ['Rest scheduled after the work is finished never happens, because the work is never finished. Rest scheduled before the work is a different activity entirely.',
                'The guilt does not mean you have earned nothing. It means you have adopted a measurement you cannot read.']],
        ['business', 'စတိုးဆိုင်ငယ်၏ စာရင်း', 'The Small Shop’s Books', 'Aye Myitta Myint', 5500, 264, 'pdf', 'retail',
            'စတိုးဖွင့်တဲ့သူတွေ သိထားသင့်တဲ့ စာရင်းအင်းများ။',
            'Stock, shrinkage, supplier terms and the four numbers a shopkeeper should know by heart.',
            ['Know your four numbers: gross margin, stock cover, cash cycle and what you lose if the best-selling line vanishes next month. Everything else is commentary.',
                'Theft is rarely dramatic. It is a slow leak in a process nobody owns, which is why the fix is a rota rather than a lock.']],
        ['business', 'နယ်စပ်ကုန်သွယ်ရေး', 'Trade Routes Near Home', 'Zin Mar Hlaing', 6000, 296, 'pdf', 'trade',
            'နယ်စပ်ကုန်သွယ်ရေးရဲ့ လက်တွေ့ သဘောတရားများ။',
            'Border trade as it is actually run: credit, seasons, brokers and the cost of a closed road.',
            ['A trade route is a set of relationships with a tariff attached. Move the goods and the relationships move with them, which is why new roads take a decade to change anything.',
                'Every broker adds reliability and takes margin. Knowing which of the two you are buying is the entire skill.']],
        ['business', 'ပထမဝန်ထမ်း', 'The First Hire', 'Tin Ko', 4600, 188, 'epub', 'management',
            'ဝန်ထမ်း ပထမဦးချင်း ခန့်ထားတဲ့အခါ သိထားသင့်သည်များ။',
            'A short, unromantic guide to the moment a business stops being one person.',
            ['Your first hire is not help. It is a decision about which part of the business you are willing to do badly while somebody learns to do it your way.',
                'Write the job down before you advertise it. Half of all bad hires are an honest description of a person rather than of a role.']],
        ['business', 'အွန်လိုင်းရောင်းချခြင်း', 'Selling Online in Yangon', 'Ei Ei Khin', 5200, 232, 'pdf', 'ecommerce',
            'လူမှုမီဒီယာကနေ စတင်ရောင်းချသူတွေအတွက် လက်တွေ့ လမ်းညွှန်။',
            'Listings, delivery, returns and payment habits for a market that buys over chat and expects same-week delivery.',
            ['A catalogue on a feed is not a shop. The shop is what happens after the order: the packing, the promise and the message you send when the promise slips.',
                'Delivery failures are remembered three times more vividly than successes, so budget for the exceptions rather than the average.']],
        ['children', 'လျှို့ဝှက်ဘတ်စ်ကား', 'The Secret Bus', 'Hnin Si Thu', 2400, 48, 'pdf', 'picture',
            'ကျောင်းဘတ်စ်ကားထဲက သဲပုံးတစ်လုံးအကြောင်း ကလေးဇာတ်လမ်း။',
            'A picture story about a bus, a lost lunchbox and the child who organises the search.',
            ['The lunchbox had a monkey on the lid and nobody had claimed the monkey, which is how the whole class became investigators.',
                'The driver kept one eye on the mirror and one ear on the back seat, and by the third stop he knew exactly who had eaten what.']],
        ['children', 'ဆိတ်ငယ်နဲ့ လရိပ်', 'The Little Goat and the Moon', 'Zwe Mann Thin', 2200, 40, 'pdf', 'fable',
            'လိုချင်မှုနဲ့ လိုအပ်မှုကို ခွဲပြတဲ့ ပုံပြင်။',
            'A fable about wanting something so badly you mistake the reflection for the thing.',
            ['The goat was certain the moon had fallen into the pond and had the decency to leave it there overnight.',
                'The old turtle, who had seen this before, said nothing at all, which is the kindest answer to a question that has to be discovered.']],
        ['children', 'ငါးပိမွှေးတဲ့ မနက်', 'The Morning the Fish Paste Smelled Good', 'Myitta Shin', 0, 36, 'pdf', 'family',
            'အိမ်ထဲက မနက်ခင်းတစ်ခုအကြောင်း ကလေးစာ (အခမဲ့)။',
            'One ordinary, gloriously smelly morning at home, told by the smallest person in the kitchen. Free to read.',
            ['The neighbours did not complain, because the smell meant the big pot was out, and the big pot meant visitors, and visitors meant dessert twice.',
                'She was told to stay out of the smoke and given a spoon, which is how every cook in the family had started.']],
        ['children', 'ကျောင်းသွားတဲ့ ပထမနေ့', 'First Day of School', 'Letpan Malar', 2000, 32, 'epub', 'first-read',
            'ကျောင်းသွားတဲ့ ပထမနေ့ကို ကြောက်နေတဲ့ သူငယ်ချင်းအကြောင်း။',
            'For the child who is not ready, from a book that knows they will be by ten o’clock.',
            ['The gate was wider than it looked from the pavement, and everybody else seemed to have already been through it once.',
                'By break time there were two friends and one disagreement about a ball, which is a complete first day.']],
        ['history', 'မြို့ဟောင်း မြစ်ကမ်း', 'The Old City Bank', 'Dr Thein Maung Myo', 5800, 342, 'pdf', 'urban',
            'မြစ်ကမ်းပါးပျက်တဲ့ မြို့ဟောင်းတစ်မြို့ရဲ့ နောက်ဆုံး အမြင်များ။',
            'A survey of a riverbank town that has lost a street a decade for two centuries, with the maps to prove it.',
            ['The town records its floods the way other places record elections: by name, by year and by which ward lost the granary.',
                'Every map of this place is a photograph of a moment when somebody thought the river had finished moving.']],
        ['history', 'ဗိလတ်တိုင်း စာတမ်း', 'Letters from the District', 'U Aung Tin Myint', 4800, 268, 'pdf', 'archive',
            'ကိုယ်ပိုင်အုပ်ချုပ်ရေးခေတ် ကာယကံရှင်တွေရဲ့ စာတမ်းများ။',
            'Correspondence, memorials and complaints from one administrative district, annotated across forty years.',
            ['The file is dull in the specific way only real administration is dull, and it is the only surviving evidence of three market fires and one road.',
                'What the letters do not say, in the order they say it, is the argument of this book.']],
        ['history', 'ရထားလမ်း၏ အစ', 'Where the Line Began', 'U Aung Tin Myint', 0, 224, 'pdf', 'railway',
            'မြန်မာ့ရထားလမ်း ပထမအပိုင်းအကြောင်း အခမဲ့ စာတမ်း။',
            'A short history of the first section of line: the survey, the companies and the villages the route skipped. Free to read.',
            ['The survey chose the gradient, and the gradient chose which market towns would still exist in eighty years. Nobody voted on either.',
                'Timetables were posted in English and Burmese, and the two copies disagreed by four minutes, which caused a small scandal and a lasting joke.']],
        ['history', 'ဈေးကြီး ဒေါ်စု', 'Daw Su of the Big Market', 'Zin Mar Hlaing', 4500, 246, 'epub', 'memoir',
            'ဈေးကြီးမှာ အမြွှာဆိုင်ဖွင့်ခဲ့တဲ့ အမျိုးသမီးတစ်ဦး အမှတ်တရ။',
            'A merchant’s memoir of sixty years behind the same counter, through three currencies and two rebuilds.',
            ['She kept change under the scale because the scale was honest and the customers were not always, and because the tin of betel was heavier than it looked.',
                'The market rebuilt itself around her stall twice. She moved each time without argument and refused to move more than eleven feet.']],
    ];

    public function run(): void
    {
        $ownerId = User::query()->orderBy('id')->value('id');
        $digital = Storage::disk((string) config('atutu.shop.digital_disk', 'local'));
        $public = Storage::disk('public');

        $categories = $this->categories();
        $publishers = $this->publishers($ownerId);
        $viewers = User::query()->orderBy('id')->limit(24)->pluck('id')->all();

        $picked = [];

        foreach (self::BOOKS as $position => $row) {
            [$genre, $titleMy, $titleEn, $author, $price, $extent, $format, $tag, $aboutMy, $aboutEn, $opening] = $row;

            $shelf = self::GENRES[$genre];
            $slug = Str::slug($titleEn);
            $body = $this->body($opening, $shelf['filler']);

            $product = Product::query()->updateOrCreate(
                ['slug' => $slug],
                [
                    'shop_category_id' => $categories[$genre]->id,
                    'publisher_id' => $publishers[$shelf['publisher']]->id,
                    'name' => $titleMy.' / '.$titleEn,
                    'product_type' => Product::TYPE_EBOOK,
                    'description' => $aboutMy."\n\n".$aboutEn,
                    'author_name' => $author,
                    'pages' => $extent,
                    'language' => 'my',
                    'sku' => 'BK-'.Str::upper(Str::limit($slug, 20, '')),
                    'price' => $price,
                    'currency' => (string) config('atutu.shop.currency', 'MMK'),
                    'tags' => [$genre, $tag, 'demo'],
                    'release_date' => now()->subDays(120 + $position * 7)->toDateString(),
                    'is_active' => true,
                    'is_featured' => $position % 6 === 0,
                ],
            );

            $extension = $format === 'epub' ? 'epub' : 'pdf';
            $bookPath = 'shop-digital/platform/'.$product->id.'/'.$slug.'.'.$extension;
            $samplePath = 'shop-previews/platform/'.$product->id.'/'.$slug.'-sample.pdf';
            $coverPath = 'books/covers/'.$slug.'.svg';

            $bytes = $format === 'epub'
                ? DemoBookEpub::build($titleEn, $author, $body, $slug)
                : DemoBookPdf::build($titleEn, $author, $body, $this->pagesFor($body));

            $digital->put($bookPath, $bytes);
            $digital->put($samplePath, DemoBookPdf::build($titleEn, $author, $body, 2));
            $public->put($coverPath, DemoBookCover::build(
                $titleMy,
                $titleEn,
                $author,
                $shelf['name'],
                $shelf['palette'],
                (int) $price === 0,
            ));

            $product->forceFill([
                'digital_path' => $bookPath,
                'digital_file_name' => $titleEn.'.'.$extension,
                'digital_mime' => $format === 'epub' ? 'application/epub+zip' : 'application/pdf',
                'digital_size' => strlen($bytes),
                'preview_path' => $samplePath,
                'preview_mime' => 'application/pdf',
                'preview_size' => (int) $digital->size($samplePath),
                'image_url' => '/storage/'.$coverPath,
            ])->save();

            $this->seedViews($product, $viewers, max(3, 26 - $position));

            if ($position % 4 === 1) {
                $picked[] = $product->id;
            }
        }

        $this->shelves($picked);

        app(BookShelfService::class)->forgetCache();
        app(BookLibraryService::class)->forgetCaches();

        $this->command?->info('Books demo shelf: '.count(self::BOOKS).' titles across '.count($categories).' genres.');
    }

    /**
     * @return array<string, ShopCategory>
     */
    private function categories(): array
    {
        $position = 40;
        $rows = [];

        foreach (self::GENRES as $slug => $genre) {
            $rows[$slug] = ShopCategory::query()->updateOrCreate(
                ['slug' => $slug],
                [
                    'name' => $genre['name'],
                    'description' => $genre['blurb'],
                    'position' => $position++,
                    'is_active' => true,
                ],
            );
        }

        return $rows;
    }

    /**
     * @return array<string, Publisher>
     */
    private function publishers(?int $ownerId): array
    {
        $rows = [];

        foreach (array_unique(array_column(self::GENRES, 'publisher')) as $name) {
            $rows[$name] = Publisher::query()->updateOrCreate(
                ['slug' => Str::slug($name)],
                [
                    'user_id' => $ownerId,
                    'name' => $name,
                    'description' => 'An Atutu publishing house on the demo bookshelf.',
                    'status' => Publisher::STATUS_ACTIVE,
                ],
            );
        }

        return $rows;
    }

    /**
     * The excerpt alternates the book’s own passages with its genre’s filler, so a page of
     * the demo never reads like a loop and a short book still prints several pages.
     *
     * @param  list<string>  $opening
     * @param  list<string>  $filler
     * @return list<string>
     */
    private function body(array $opening, array $filler): array
    {
        $paragraphs = [];

        foreach ($opening as $index => $passage) {
            $paragraphs[] = $passage;
            $paragraphs[] = $filler[($index + 1) % count($filler)];
        }

        foreach ($filler as $passage) {
            $paragraphs[] = $passage;
        }

        return $paragraphs;
    }

    /**
     * @param  list<string>  $paragraphs
     */
    private function pagesFor(array $paragraphs): int
    {
        $lines = 0;

        foreach ($paragraphs as $paragraph) {
            $lines += count(explode("\n", wordwrap($paragraph, 78, "\n", true))) + 1;
        }

        return max(2, (int) ceil($lines / self::EXCERPT_LINES_PER_PAGE));
    }

    /**
     * The "what readers open most" rail ranks by distinct readers, so the demo needs real
     * view rows rather than an inflated counter. The backlist is read more than the
     * arrivals, which is also how a shelf behaves after a few months.
     *
     * @param  list<int>  $viewers
     */
    private function seedViews(Product $product, array $viewers, int $readers): void
    {
        if ($viewers === []) {
            return;
        }

        $rows = [];

        foreach (array_slice($viewers, 0, min($readers, count($viewers))) as $index => $userId) {
            $rows[] = [
                'user_id' => $userId,
                'product_id' => $product->id,
                'viewed_at' => now()->subDays($index + 1),
                'created_at' => now()->subDays($index + 1),
                'updated_at' => now()->subDays($index + 1),
            ];
        }

        DB::table('product_views')->upsert(
            $rows,
            ['user_id', 'product_id'],
            ['viewed_at', 'updated_at'],
        );
    }

    /**
     * @param  list<int>  $picked
     */
    private function shelves(array $picked): void
    {
        $definitions = [
            ['newest', BookShelf::KIND_NEWEST, null],
            ['free', BookShelf::KIND_FREE, null],
            ['popular', BookShelf::KIND_POPULAR, null],
            ['picks', BookShelf::KIND_MANUAL, null],
            ['thiri-maynandi', BookShelf::KIND_AUTHOR, 'Thiri Maynandi'],
            ['tin-ko', BookShelf::KIND_AUTHOR, 'Tin Ko'],
            ['fiction', BookShelf::KIND_CATEGORY, 'fiction'],
            ['dhamma', BookShelf::KIND_CATEGORY, 'dhamma'],
            ['business', BookShelf::KIND_CATEGORY, 'business'],
            ['children', BookShelf::KIND_CATEGORY, 'children'],
        ];

        $position = 0;

        foreach ($definitions as [$slug, $kind, $reference]) {
            $meta = self::SHELVES[$slug];

            $shelf = BookShelf::query()->updateOrCreate(
                ['slug' => $slug],
                [
                    'name' => $meta['name'],
                    'name_my' => $meta['my'],
                    'blurb' => $meta['blurb'],
                    'kind' => $kind,
                    'reference' => $reference,
                    'item_limit' => 12,
                    'position' => $position++,
                    'is_active' => true,
                ],
            );

            if ($kind !== BookShelf::KIND_MANUAL) {
                continue;
            }

            DB::table('book_shelf_product')->where('book_shelf_id', $shelf->id)->delete();

            $rows = [];

            foreach ($picked as $order => $productId) {
                $rows[] = [
                    'book_shelf_id' => $shelf->id,
                    'product_id' => $productId,
                    'position' => $order,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
            }

            if ($rows !== []) {
                DB::table('book_shelf_product')->insert($rows);
            }
        }
    }
}
