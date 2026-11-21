<?php

namespace Database\Seeders;

use App\Modules\Dictionary\Models\DictionaryEntry;
use Illuminate\Database\Seeder;

class DictionarySeeder extends Seeder
{
    public function run(): void
    {
        $entries = [
            // Greetings
            ['hello', 'မင်္ဂလာပါ', 'min-ga-la-ba', 'exclamation', 'A polite greeting used at any time of day.', 'Hello, how are you?', 'မင်္ဂလာပါ၊ နေကောင်းလား။', 'greetings', true],
            ['goodbye', 'သွားတော့မယ်', 'thwa-daw-meh', 'exclamation', 'Said when leaving or ending a conversation.', 'Goodbye, see you tomorrow.', 'သွားတော့မယ်၊ မနက်ဖြန်တွေ့မယ်။', 'greetings'],
            ['thank you', 'ကျေးဇူးတင်ပါတယ်', 'kyay-zu tin-ba-deh', 'phrase', 'An expression of gratitude.', 'Thank you for your help.', 'ကူညီပေးတဲ့အတွက် ကျေးဇူးတင်ပါတယ်။', 'greetings', true],
            ['sorry', 'တောင်းပန်ပါတယ်', 'taung-pan-ba-deh', 'phrase', 'Used to apologise for a mistake.', 'Sorry, I am late.', 'တောင်းပန်ပါတယ်၊ နောက်ကျသွားတယ်။', 'greetings'],
            ['please', 'ကျေးဇူးပြုပြီး', 'kyay-zu pyi', 'adverb', 'A polite word added when making a request.', 'Please sit down.', 'ကျေးဇူးပြုပြီး ထိုင်ပါ။', 'greetings'],
            ['yes', 'ဟုတ်ကဲ့', 'hote-keh', 'adverb', 'A word used to agree or confirm.', 'Yes, that is correct.', 'ဟုတ်ကဲ့၊ အဲဒါမှန်ပါတယ်။', 'greetings'],
            ['no', 'မဟုတ်ဘူး', 'ma-hote-bu', 'adverb', 'A word used to disagree or refuse.', 'No, I do not need it.', 'မဟုတ်ဘူး၊ မလိုအပ်ပါဘူး။', 'greetings'],
            ['good morning', 'မင်္ဂလာနံနက်ခင်းပါ', 'min-ga-la nan-net-khin-ba', 'phrase', 'A greeting used in the morning.', 'Good morning, have a nice day.', 'မင်္ဂလာနံနက်ခင်းပါ၊ ကောင်းသောနေ့ဖြစ်ပါစေ။', 'greetings'],
            ['how are you', 'နေကောင်းလား', 'ne-kaung-la', 'phrase', 'A question asking about someone\'s wellbeing.', 'How are you today?', 'ဒီနေ့ နေကောင်းလား။', 'greetings', true],
            ['nice to meet you', 'တွေ့ရတာဝမ်းသာပါတယ်', 'tway-ya-ta wan-tha-ba-deh', 'phrase', 'Said when meeting someone for the first time.', 'Nice to meet you, my name is Aung.', 'တွေ့ရတာဝမ်းသာပါတယ်၊ ကျွန်တော့်နာမည် အောင်ပါ။', 'greetings'],
            ['excuse me', 'ခွင့်လွှတ်ပါ', 'khwin-lut-ba', 'phrase', 'Used to politely get attention or apologise.', 'Excuse me, where is the station?', 'ခွင့်လွှတ်ပါ၊ ဘူတာက ဘယ်မှာလဲ။', 'greetings'],
            ['welcome', 'ကြိုဆိုပါတယ်', 'kyo-so-ba-deh', 'phrase', 'A greeting offered to a guest or newcomer.', 'Welcome to Yangon.', 'ရန်ကုန်မြို့မှ ကြိုဆိုပါတယ်။', 'greetings'],

            // Numbers
            ['one', 'တစ်', 'tit', 'numeral', 'The number 1.', 'I have one brother.', 'ကျွန်တော့်မှာ အစ်ကိုတစ်ယောက်ရှိတယ်။', 'numbers', true],
            ['two', 'နှစ်', 'hnit', 'numeral', 'The number 2.', 'Two cups of tea, please.', 'လက်ဖက်ရည် နှစ်ခွက် ကျေးဇူးပြုပြီး။', 'numbers'],
            ['three', 'သုံး', 'thone', 'numeral', 'The number 3.', 'We waited three hours.', 'ကျွန်တော်တို့ သုံးနာရီစောင့်ခဲ့တယ်။', 'numbers'],
            ['four', 'လေး', 'lay', 'numeral', 'The number 4.', 'The table has four chairs.', 'စားပွဲမှာ ကုလားထိုင်လေးလုံးရှိတယ်။', 'numbers'],
            ['five', 'ငါး', 'nga', 'numeral', 'The number 5.', 'Five people are coming.', 'လူငါးယောက် လာမယ်။', 'numbers'],
            ['six', 'ခြောက်', 'chauk', 'numeral', 'The number 6.', 'The shop opens at six.', 'ဆိုင်က ခြောက်နာရီဖွင့်တယ်။', 'numbers'],
            ['seven', 'ခုနစ်', 'khu-hnit', 'numeral', 'The number 7.', 'There are seven days in a week.', 'တစ်ပတ်မှာ ခုနစ်ရက်ရှိတယ်။', 'numbers'],
            ['eight', 'ရှစ်', 'shit', 'numeral', 'The number 8.', 'The bus leaves at eight.', 'ဘတ်စ်ကား ရှစ်နာရီထွက်တယ်။', 'numbers'],
            ['nine', 'ကိုး', 'ko', 'numeral', 'The number 9.', 'Nine students passed.', 'ကျောင်းသား ကိုးယောက် အောင်ခဲ့တယ်။', 'numbers'],
            ['ten', 'ဆယ်', 'seh', 'numeral', 'The number 10.', 'Ten minutes is enough.', 'ဆယ်မိနစ် လုံလောက်တယ်။', 'numbers'],
            ['hundred', 'ရာ', 'ya', 'numeral', 'The number 100.', 'It costs one hundred kyat.', 'တစ်ရာ ကျပ်ကျတယ်။', 'numbers'],
            ['thousand', 'ထောင်', 'thaung', 'numeral', 'The number 1,000.', 'The phone costs five thousand kyat.', 'ဖုန်းက ငါးထောင် ကျပ်ကျတယ်။', 'numbers'],

            // Family
            ['mother', 'အမေ', 'a-meh', 'noun', 'A female parent.', 'My mother cooks every evening.', 'အမေက ညနေတိုင်း ထမင်းချက်တယ်။', 'family', true],
            ['father', 'အဖေ', 'a-pheh', 'noun', 'A male parent.', 'My father works in a bank.', 'အဖေက ဘဏ်မှာ အလုပ်လုပ်တယ်။', 'family', true],
            ['brother', 'အစ်ကို', 'a-ko', 'noun', 'A male sibling.', 'My brother lives in Mandalay.', 'အစ်ကိုက မန္တလေးမှာ နေတယ်။', 'family'],
            ['sister', 'အစ်မ', 'a-ma', 'noun', 'A female sibling.', 'My sister studies medicine.', 'အစ်မက ဆေးပညာ သင်တယ်။', 'family'],
            ['son', 'သား', 'tha', 'noun', 'A male child.', 'Their son is five years old.', 'သူတို့သားက ငါးနှစ်ရှိပြီ။', 'family'],
            ['daughter', 'သမီး', 'tha-mi', 'noun', 'A female child.', 'Her daughter sings beautifully.', 'သူမရဲ့သမီး သီချင်းကောင်းကောင်း ဆိုတယ်။', 'family'],
            ['grandmother', 'အဘွား', 'a-bwa', 'noun', 'The mother of a parent.', 'My grandmother tells old stories.', 'အဘွားက ရှေးဟောင်းပုံပြင်တွေ ပြောတယ်။', 'family'],
            ['grandfather', 'အဘိုး', 'a-bo', 'noun', 'The father of a parent.', 'My grandfather grows mangoes.', 'အဘိုးက သရက်သီး စိုက်တယ်။', 'family'],
            ['wife', 'ဇနီး', 'za-ni', 'noun', 'A married female partner.', 'His wife works at a school.', 'သူ့ဇနီးက ကျောင်းမှာ အလုပ်လုပ်တယ်။', 'family'],
            ['husband', 'ခင်ပွန်း', 'khin-bun', 'noun', 'A married male partner.', 'Her husband drives a taxi.', 'သူမရဲ့ခင်ပွန်းက တက္ကစီ မောင်းတယ်။', 'family'],
            ['family', 'မိသားစု', 'mi-tha-zu', 'noun', 'A group of parents and children.', 'We are a family of four.', 'ကျွန်တော်တို့က လေးယောက်ရှိတဲ့ မိသားစုပါ။', 'family', true],
            ['child', 'ကလေး', 'ka-lay', 'noun', 'A young person.', 'The child is playing outside.', 'ကလေးက အပြင်မှာ ကစားနေတယ်။', 'family'],

            // Food
            ['rice', 'ထမင်း', 'hta-min', 'noun', 'Cooked rice, the main staple food.', 'Would you like more rice?', 'ထမင်း ထပ်ယူမလား။', 'food', true],
            ['water', 'ရေ', 'ye', 'noun', 'A clear liquid needed for life.', 'Please bring a glass of water.', 'ရေတစ်ခွက် ယူပေးပါ။', 'food', true],
            ['tea', 'လက်ဖက်ရည်', 'let-phet-ye', 'noun', 'A hot drink made from fermented tea leaves.', 'Let us drink tea together.', 'အတူတူ လက်ဖက်ရည် သောက်ရအောင်။', 'food'],
            ['coffee', 'ကော်ဖီ', 'kaw-fi', 'noun', 'A hot drink made from roasted coffee beans.', 'I drink coffee every morning.', 'ကျွန်တော် မနက်တိုင်း ကော်ဖီသောက်တယ်။', 'food'],
            ['noodle soup', 'ခေါက်ဆွဲ', 'khau-swe', 'noun', 'A bowl of noodles served in broth.', 'This noodle soup is very tasty.', 'ဒီခေါက်ဆွဲက အရမ်းအရသာရှိတယ်။', 'food'],
            ['fish', 'ငါး', 'nga', 'noun', 'An animal that lives in water.', 'We eat fish with rice.', 'ကျွန်တော်တို့ ငါးနဲ့ထမင်း စားတယ်။', 'food'],
            ['chicken', 'ကြက်', 'kyet', 'noun', 'A farm bird used for meat and eggs.', 'The chicken curry is spicy.', 'ကြက်သားဟင်းက စပ်တယ်။', 'food'],
            ['pork', 'ဝက်', 'wet', 'noun', 'Meat from a pig.', 'She does not eat pork.', 'သူမ ဝက်သား မစားဘူး။', 'food'],
            ['vegetable', 'ဟင်းသီးဟင်းရွက်', 'hin-thi-hin-ywet', 'noun', 'A plant grown for food.', 'Eat more vegetables every day.', 'နေ့တိုင်း ဟင်းသီးဟင်းရွက် ပိုစားပါ။', 'food'],
            ['fruit', 'သစ်သီး', 'thit-thi', 'noun', 'The sweet part of a plant used as food.', 'Mango is my favourite fruit.', 'သရက်သီးက ကျွန်တော်အကြိုက်ဆုံး သစ်သီးပါ။', 'food'],
            ['spicy', 'စပ်', 'sat', 'adjective', 'Having a strong hot flavour.', 'This salad is too spicy.', 'ဒီသုပ်က အရမ်းစပ်တယ်။', 'food'],
            ['sweet', 'ချို', 'cho', 'adjective', 'Having a taste like sugar.', 'The dessert is very sweet.', 'အချိုပွဲက အရမ်းချိုတယ်။', 'food'],

            // Travel
            ['airport', 'လေဆိပ်', 'lay-zeik', 'noun', 'A place where aircraft take off and land.', 'The airport is far from downtown.', 'လေဆိပ်က မြို့လယ်နဲ့ ဝေးတယ်။', 'travel', true],
            ['bus', 'ဘတ်စ်ကား', 'bat-ka', 'noun', 'A large vehicle that carries passengers.', 'The bus stops at every corner.', 'ဘတ်စ်ကားက ထောင့်တိုင်းမှာ ရပ်တယ်။', 'travel'],
            ['train', 'ရထား', 'ya-hta', 'noun', 'A vehicle that runs on rails.', 'The train to Mandalay leaves at noon.', 'မန္တလေးသွား ရထားက နေ့လယ်ထွက်တယ်။', 'travel'],
            ['taxi', 'တက္ကစီ', 'tek-si', 'noun', 'A car that carries passengers for a fare.', 'Please call a taxi for me.', 'ကျွန်တော့်အတွက် တက္ကစီ ခေါ်ပေးပါ။', 'travel', true],
            ['hotel', 'ဟိုတယ်', 'ho-te', 'noun', 'A building where travellers stay.', 'We booked a hotel near the lake.', 'ကန်နားမှာ ဟိုတယ်တစ်ခု ဘွတ်ကင်လုပ်ထားတယ်။', 'travel'],
            ['road', 'လမ်း', 'lan', 'noun', 'A hard surface for vehicles to travel on.', 'This road leads to the temple.', 'ဒီလမ်းက ဘုရားသွားတဲ့လမ်းပါ။', 'travel'],
            ['ticket', 'လက်မှတ်', 'let-hmat', 'noun', 'A paper that allows travel or entry.', 'I bought two bus tickets.', 'ဘတ်စ်ကား လက်မှတ် နှစ်စောင် ဝယ်ခဲ့တယ်။', 'travel'],
            ['map', 'မြေပုံ', 'myay-pone', 'noun', 'A drawing of an area showing places.', 'Can you show me on the map?', 'မြေပုံပေါ်မှာ ပြပေးနိုင်လား။', 'travel'],
            ['station', 'ဘူတာ', 'bu-ta', 'noun', 'A place where trains or buses stop.', 'The station is a ten minute walk.', 'ဘူတာက ဆယ်မိနစ် လမ်းလျှောက်ရတယ်။', 'travel'],
            ['temple', 'ဘုရား', 'pha-ya', 'noun', 'A sacred building for worship.', 'Shwedagon Pagoda is a famous temple.', 'ရွှေတိဂုံဘုရားက နာမည်ကြီး ဘုရားပါ။', 'travel', true],
            ['luggage', 'ခရီးဆောင်အိတ်', 'kha-yi-zaung-eik', 'noun', 'Bags carried while travelling.', 'My luggage is very heavy.', 'ကျွန်တော့်ခရီးဆောင်အိတ် အရမ်းလေးတယ်။', 'travel'],
            ['passport', 'နိုင်ငံကူးလက်မှတ်', 'naing-ngan-gu let-hmat', 'noun', 'An official document used for international travel.', 'Do not forget your passport.', 'နိုင်ငံကူးလက်မှတ် မမေ့ပါနဲ့။', 'travel'],

            // Business
            ['money', 'ငွေ', 'ngwe', 'noun', 'Coins and notes used to buy things.', 'I do not have enough money.', 'ငွေ မလုံလောက်ဘူး။', 'business', true],
            ['bank', 'ဘဏ်', 'ban', 'noun', 'A place that keeps and lends money.', 'The bank closes at three.', 'ဘဏ်က သုံးနာရီပိတ်တယ်။', 'business'],
            ['company', 'ကုမ္ပဏီ', 'ko-mpa-ni', 'noun', 'A business organisation.', 'She works for a trading company.', 'သူမ ကုန်သွယ်ကုမ္ပဏီတစ်ခုမှာ အလုပ်လုပ်တယ်။', 'business'],
            ['office', 'ရုံး', 'yone', 'noun', 'A place where people work at desks.', 'The office opens at nine.', 'ရုံးက ကိုးနာရီဖွင့်တယ်။', 'business'],
            ['invoice', 'ငွေတောင်းခံလွှာ', 'ngwe-taung-khan-hlwa', 'noun', 'A document requesting payment.', 'Please send the invoice by email.', 'ငွေတောင်းခံလွှာကို အီးမေးလ်နဲ့ ပို့ပါ။', 'business'],
            ['salary', 'လစာ', 'la-za', 'noun', 'Money paid regularly for work.', 'Salary is paid on the last day of the month.', 'လစာကို လကုန်ရက်မှာ ပေးတယ်။', 'business'],
            ['customer', 'ဖောက်သည်', 'phauk-ta', 'noun', 'A person who buys goods or services.', 'The customer is always right.', 'ဖောက်သည်က အမြဲမှန်တယ်။', 'business'],
            ['market', 'စျေး', 'zay', 'noun', 'A place where goods are bought and sold.', 'We buy vegetables at the market.', 'ကျွန်တော်တို့ စျေးမှာ ဟင်းသီးဟင်းရွက် ဝယ်တယ်။', 'business'],
            ['price', 'ဈေးနှုန်း', 'zay-hnun', 'noun', 'The amount of money something costs.', 'What is the price of this bag?', 'ဒီအိတ်ရဲ့ ဈေးနှုန်း ဘယ်လောက်လဲ။', 'business'],
            ['contract', 'စာချုပ်', 'sa-choke', 'noun', 'A written legal agreement.', 'Please read the contract carefully.', 'စာချုပ်ကို သေချာဖတ်ပါ။', 'business'],
            ['meeting', 'အစည်းအဝေး', 'a-si-a-way', 'noun', 'A gathering to discuss something.', 'The meeting starts at ten.', 'အစည်းအဝေးက ဆယ်နာရီစတယ်။', 'business'],
            ['profit', 'အမြတ်', 'a-myat', 'noun', 'The money gained after costs.', 'The shop made a small profit.', 'ဆိုင်က အမြတ်အနည်းငယ် ရခဲ့တယ်။', 'business'],

            // Health
            ['hospital', 'ဆေးရုံ', 'say-yone', 'noun', 'A place where sick people are treated.', 'He was taken to the hospital.', 'သူ့ကို ဆေးရုံ ခေါ်သွားတယ်။', 'health', true],
            ['doctor', 'ဆရာဝန်', 'sa-ya-wun', 'noun', 'A person trained to treat illness.', 'The doctor gave me some medicine.', 'ဆရာဝန်က ဆေးတချို့ ပေးတယ်။', 'health', true],
            ['medicine', 'ဆေး', 'say', 'noun', 'Something taken to treat illness.', 'Take this medicine after meals.', 'ဒီဆေးကို အစာစားပြီး သောက်ပါ။', 'health'],
            ['fever', 'အဖျား', 'a-phya', 'noun', 'A body temperature that is too high.', 'She has a fever and a cough.', 'သူမမှာ အဖျားနဲ့ ချောင်းဆိုးတယ်။', 'health'],
            ['headache', 'ခေါင်းကိုက်', 'gaung-kaik', 'noun', 'A pain in the head.', 'I have a bad headache.', 'ခေါင်းအရမ်းကိုက်တယ်။', 'health'],
            ['pain', 'နာ', 'na', 'noun', 'An unpleasant physical feeling.', 'The pain is getting better.', 'နာကျင်မှု သက်သာလာတယ်။', 'health'],
            ['nurse', 'သူနာပြု', 'thu-na-pyu', 'noun', 'A person who cares for patients.', 'The nurse checked my blood pressure.', 'သူနာပြုက ကျွန်တော့်သွေးဖိအား စစ်တယ်။', 'health'],
            ['clinic', 'ဆေးခန်း', 'say-khan', 'noun', 'A small place for medical treatment.', 'There is a clinic near my house.', 'ကျွန်တော့်အိမ်နားမှာ ဆေးခန်းရှိတယ်။', 'health'],
            ['emergency', 'အရေးပေါ်', 'a-yay-paw', 'noun', 'A sudden dangerous situation.', 'Call emergency services now.', 'အရေးပေါ်ဝန်ဆောင်မှုကို အခုပဲ ခေါ်ပါ။', 'health'],
            ['healthy', 'ကျန်းမာ', 'kyan-ma', 'adjective', 'In good physical condition.', 'Fresh food keeps you healthy.', 'လတ်ဆတ်တဲ့အစားအစာက ကျန်းမာစေတယ်။', 'health'],
            ['sick', 'ဖျား', 'phya', 'adjective', 'Not well; suffering from illness.', 'My son is sick today.', 'ကျွန်တော့်သား ဒီနေ့ ဖျားနေတယ်။', 'health'],
            ['pharmacy', 'ဆေးဆိုင်', 'say-saing', 'noun', 'A shop that sells medicine.', 'The pharmacy is open until nine.', 'ဆေးဆိုင်က ကိုးနာရီအထိ ဖွင့်တယ်။', 'health'],

            // Nature
            ['rain', 'မိုး', 'mo', 'noun', 'Water falling from clouds.', 'The rain will stop soon.', 'မိုး မကြာခင် ရပ်မယ်။', 'nature', true],
            ['sun', 'နေ', 'nay', 'noun', 'The star that gives us light and heat.', 'The sun rises in the east.', 'နေက အရှေ့မှာ ထွက်တယ်။', 'nature', true],
            ['sky', 'ကောင်းကင်', 'kaung-kin', 'noun', 'The space above the earth.', 'The sky is clear today.', 'ဒီနေ့ ကောင်းကင် ကြည်လင်တယ်။', 'nature'],
            ['tree', 'သစ်ပင်', 'thit-pin', 'noun', 'A tall plant with a trunk and branches.', 'There is a big tree in the garden.', 'ဥယျာဉ်ထဲမှာ သစ်ပင်ကြီးတစ်ပင် ရှိတယ်။', 'nature'],
            ['river', 'မြစ်', 'myit', 'noun', 'A large natural stream of water.', 'The river is wide here.', 'ဒီနေရာမှာ မြစ်က ကျယ်တယ်။', 'nature'],
            ['mountain', 'တောင်', 'taung', 'noun', 'A very high hill.', 'We climbed the mountain at dawn.', 'ကျွန်တော်တို့ အရုဏ်တက်ချိန် တောင် တက်ခဲ့တယ်။', 'nature'],
            ['sea', 'ပင်လယ်', 'pin-lay', 'noun', 'A large body of salt water.', 'The sea is calm this morning.', 'ဒီမနက် ပင်လယ် ငြိမ်တယ်။', 'nature'],
            ['flower', 'ပန်း', 'pan', 'noun', 'The colourful part of a plant.', 'She bought a bunch of flowers.', 'သူမ ပန်းတစ်စည်း ဝယ်ခဲ့တယ်။', 'nature'],
            ['wind', 'လေ', 'lay', 'noun', 'Air moving across the land.', 'A cool wind is blowing.', 'အေးမြတဲ့ လေတိုက်နေတယ်။', 'nature'],
            ['cloud', 'တိမ်', 'tein', 'noun', 'A white or grey mass in the sky.', 'Dark clouds mean rain.', 'တိမ်မည်းတာက မိုးရွာမယ်လို့ ဆိုတယ်။', 'nature'],
            ['moon', 'လ', 'la', 'noun', 'The natural satellite of the earth.', 'The moon is bright tonight.', 'ဒီည လ လင်းတယ်။', 'nature'],
            ['star', 'ကြယ်', 'kyay', 'noun', 'A bright point of light in the night sky.', 'I can see many stars tonight.', 'ဒီည ကြယ်တွေ အများကြီး တွေ့နိုင်တယ်။', 'nature'],

            // Everyday
            ['house', 'အိမ်', 'ein', 'noun', 'A building where people live.', 'Their house is near the market.', 'သူတို့အိမ်က စျေးနားမှာ ရှိတယ်။', 'everyday', true],
            ['door', 'တံခါး', 'ta-ga', 'noun', 'A movable barrier at an entrance.', 'Please close the door.', 'တံခါး ပိတ်ပေးပါ။', 'everyday'],
            ['book', 'စာအုပ်', 'sa-oke', 'noun', 'A set of printed pages bound together.', 'I am reading a good book.', 'ကျွန်တော် စာအုပ်ကောင်းတစ်အုပ် ဖတ်နေတယ်။', 'everyday'],
            ['phone', 'ဖုန်း', 'pone', 'noun', 'A device used to make calls.', 'My phone battery is low.', 'ကျွန်တော့်ဖုန်း ဘက်ထရီ နည်းနေတယ်။', 'everyday', true],
            ['clothes', 'အဝတ်အစား', 'a-wut-a-sa', 'noun', 'Items worn on the body.', 'She bought new clothes for the festival.', 'သူမ ပွဲတော်အတွက် အဝတ်အစားအသစ် ဝယ်ခဲ့တယ်။', 'everyday'],
            ['shoes', 'ဖိနပ်', 'phi-nut', 'noun', 'Items worn on the feet.', 'Take off your shoes before entering.', 'မဝင်ခင် ဖိနပ် ချွတ်ပါ။', 'everyday'],
            ['bag', 'အိတ်', 'eik', 'noun', 'A container used to carry things.', 'My bag is on the chair.', 'ကျွန်တော့်အိတ် ကုလားထိုင်ပေါ်မှာ ရှိတယ်။', 'everyday'],
            ['key', 'သော့', 'thaw', 'noun', 'A small metal object used to open locks.', 'I lost my house key.', 'အိမ်သော့ ပျောက်သွားတယ်။', 'everyday'],
            ['chair', 'ကုလားထိုင်', 'ka-la-thaing', 'noun', 'A seat for one person.', 'Please take a chair.', 'ကုလားထိုင်တစ်လုံး ယူပါ။', 'everyday'],
            ['table', 'စားပွဲ', 'sa-bwe', 'noun', 'A flat piece of furniture with legs.', 'Dinner is on the table.', 'ညစာ စားပွဲပေါ်မှာ ရှိတယ်။', 'everyday'],
            ['time', 'အချိန်', 'a-chain', 'noun', 'The measured passing of events.', 'What time is it now?', 'အခု ဘယ်အချိန်လဲ။', 'everyday'],
            ['friend', 'သူငယ်ချင်း', 'thu-nge-chin', 'noun', 'A person you like and trust.', 'My friend lives next door.', 'ကျွန်တော့်သူငယ်ချင်း ဘေးအိမ်မှာ နေတယ်။', 'everyday', true],

            // Verbs
            ['eat', 'စား', 'sa', 'verb', 'To put food in the mouth and swallow it.', 'We eat dinner at seven.', 'ကျွန်တော်တို့ ညစာကို ခုနစ်နာရီမှာ စားတယ်။', 'verbs', true],
            ['drink', 'သောက်', 'thauk', 'verb', 'To take liquid into the mouth.', 'Drink plenty of water.', 'ရေ အများကြီး သောက်ပါ။', 'verbs'],
            ['go', 'သွား', 'thwa', 'verb', 'To move from one place to another.', 'I go to work by bus.', 'ကျွန်တော် ဘတ်စ်ကားနဲ့ အလုပ်သွားတယ်။', 'verbs', true],
            ['come', 'လာ', 'la', 'verb', 'To move towards the speaker.', 'Please come here for a moment.', 'ခဏ ဒီကို လာပါ။', 'verbs'],
            ['see', 'မြင်', 'myin', 'verb', 'To notice something with the eyes.', 'I can see the pagoda from here.', 'ဒီကနေ ဘုရားကို မြင်နိုင်တယ်။', 'verbs'],
            ['hear', 'ကြား', 'kya', 'verb', 'To notice something with the ears.', 'Did you hear that sound?', 'အဲဒီအသံ ကြားလား။', 'verbs'],
            ['speak', 'ပြော', 'pyaw', 'verb', 'To say words; to talk.', 'Do you speak English?', 'အင်္ဂလိပ်လို ပြောနိုင်လား။', 'verbs'],
            ['read', 'ဖတ်', 'hpat', 'verb', 'To look at and understand written words.', 'She reads the newspaper every day.', 'သူမ နေ့တိုင်း သတင်းစာ ဖတ်တယ်။', 'verbs'],
            ['write', 'ရေး', 'ye', 'verb', 'To make letters or words on a surface.', 'Please write your name here.', 'ဒီမှာ နာမည် ရေးပါ။', 'verbs'],
            ['buy', 'ဝယ်', 'we', 'verb', 'To get something by paying money.', 'I want to buy a new phone.', 'ဖုန်းအသစ်တစ်လုံး ဝယ်ချင်တယ်။', 'verbs'],
            ['sell', 'ရောင်း', 'yaung', 'verb', 'To give something for money.', 'They sell fruit at the market.', 'သူတို့ စျေးမှာ သစ်သီး ရောင်းတယ်။', 'verbs'],
            ['sleep', 'အိပ်', 'eik', 'verb', 'To rest with eyes closed at night.', 'I sleep at ten every night.', 'ကျွန်တော် ညတိုင်း ဆယ်နာရီ အိပ်တယ်။', 'verbs'],
        ];

        foreach ($entries as $row) {
            [$word, $myanmar, $pronunciation, $partOfSpeech, $definition, $example, $exampleMyanmar, $category] = $row;
            $featured = $row[8] ?? false;

            DictionaryEntry::query()->updateOrCreate(
                ['word' => $word, 'part_of_speech' => $partOfSpeech],
                [
                    'myanmar' => $myanmar,
                    'pronunciation' => $pronunciation,
                    'definition' => $definition,
                    'example' => $example,
                    'example_myanmar' => $exampleMyanmar,
                    'category' => $category,
                    'is_featured' => (bool) $featured,
                    'source' => 'atutu',
                    'is_curated' => true,
                ]
            );
        }
    }
}
