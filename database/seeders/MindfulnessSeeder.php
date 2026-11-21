<?php

namespace Database\Seeders;

use App\Modules\Mindfulness\Models\MindfulnessItem;
use Illuminate\Database\Seeder;

class MindfulnessSeeder extends Seeder
{
    public function run(): void
    {
        $items = [
            [
                'type' => MindfulnessItem::TYPE_ARTICLE,
                'slug' => 'path-to-true-happiness',
                'title' => 'The Path to True Happiness',
                'title_myanmar' => 'အစစ်အမှန် ချမ်းသာမှုရှာဖွေရေး လမ်းစဉ်',
                'teacher' => 'Atutu Dhamma Library',
                'excerpt' => 'Happiness is not something found outside, but within our own mind.',
                'description' => 'Happiness is not something found outside, but within our own mind. The Buddha taught that craving is the root of unrest, and that contentment (santuṭṭhi) grows when we train the mind to see clearly. This short article walks through the three kinds of happiness taught in the suttas — the happiness of blamelessness, of concentration, and of insight — with simple reflections for daily life.',
                'topic' => 'dhamma',
                'language' => 'en',
                'likes_count' => 2532,
                'comment_count' => 186,
                'is_featured' => true,
                'is_published' => true,
                'position' => 0,
            ],
            [
                'type' => MindfulnessItem::TYPE_ARTICLE,
                'slug' => 'five-precepts-in-daily-life',
                'title' => 'The Five Precepts in Daily Life',
                'title_myanmar' => 'ငါးပါးသီလနှင့် နေ့စဉ်ဘဝ',
                'teacher' => 'Atutu Dhamma Library',
                'excerpt' => 'The five precepts are not commandments, but five training steps that keep the heart at ease.',
                'description' => 'The five precepts are not commandments, but five training steps that keep the heart at ease. Each precept protects both the one who keeps it and the people around them. This article explains each precept in plain language, how to keep it at work and at home, and what to do when we break one — a moment of remorse, a resolve, and beginning again.',
                'topic' => 'daily_life',
                'language' => 'my',
                'likes_count' => 1287,
                'comment_count' => 94,
                'is_published' => true,
                'position' => 1,
            ],
            [
                'type' => MindfulnessItem::TYPE_ARTICLE,
                'slug' => 'metta-meditation-for-beginners',
                'title' => 'Loving-Kindness for Beginners',
                'title_myanmar' => 'မေတ္တာဘာဝနာ အစပြုလေ့ကျင့်ခြင်း',
                'teacher' => 'Atutu Dhamma Library',
                'excerpt' => 'Begin with yourself, then widen the circle until it holds all beings.',
                'description' => 'Begin with yourself, then widen the circle until it holds all beings. Mettā bhāvanā uses simple phrases repeated with warmth — may I be well, may you be well — and slowly softens resentment and fear. This article offers a five-minute daily routine, the traditional order of persons to direct mettā towards, and signs that the practice is working.',
                'topic' => 'loving_kindness',
                'language' => 'en',
                'likes_count' => 943,
                'comment_count' => 58,
                'is_published' => true,
                'position' => 2,
            ],
            [
                'type' => MindfulnessItem::TYPE_BOOK,
                'slug' => 'anapanasati-beginners-guide',
                'title' => 'Ānāpānasati: A Beginner’s Guide',
                'title_myanmar' => 'အာနာပါနဿတိ — အစပြုသူလမ်းညွှန်',
                'teacher' => 'Atutu Dhamma Library',
                'description' => 'A short introduction to mindfulness of breathing: posture, choosing a spot, counting breaths and returning attention without judgement.',
                'topic' => 'meditation',
                'language' => 'en',
                'page_count' => 24,
                'is_featured' => true,
                'is_published' => true,
                'position' => 0,
            ],
            [
                'type' => MindfulnessItem::TYPE_AUDIO,
                'slug' => 'morning-chanting-loving-kindness',
                'title' => 'Morning Chanting — Loving-Kindness',
                'title_myanmar' => 'မနက်ခင်းပရိတ်တရား — မေတ္တာပို့',
                'teacher' => 'Atutu Dhamma Library',
                'narrator' => 'Atutu Dhamma Library',
                'description' => 'A calm morning chant and mettā reflection to begin the day with an open heart.',
                'topic' => 'chanting',
                'language' => 'my',
                'duration_seconds' => 900,
                'is_featured' => true,
                'is_published' => true,
                'position' => 0,
            ],
            [
                'type' => MindfulnessItem::TYPE_VIDEO,
                'slug' => 'introduction-to-vipassana',
                'title' => 'Introduction to Vipassanā',
                'title_myanmar' => 'ဝိပဿနာ တရားအားထုတ်ခြင်း နိဒါန်း',
                'teacher' => 'Atutu Dhamma Library',
                'description' => 'What insight meditation is, how to sit, and how to observe sensations, thoughts and feelings as they arise and pass.',
                'topic' => 'vipassana',
                'language' => 'en',
                'duration_seconds' => 1800,
                'is_featured' => true,
                'is_published' => true,
                'position' => 0,
            ],
            [
                'type' => MindfulnessItem::TYPE_PRACTICE,
                'slug' => 'ten-minute-breathing-practice',
                'title' => '10-Minute Breathing Practice',
                'title_myanmar' => '၁၀ မိနစ် အသက်ရှူ တရားထိုင်ခြင်း',
                'teacher' => 'Atutu Dhamma Library',
                'description' => 'A guided ten-minute sit: settle the body, follow the breath, and close with a short dedication.',
                'topic' => 'meditation',
                'language' => 'my',
                'duration_seconds' => 600,
                'is_featured' => true,
                'is_published' => true,
                'position' => 0,
            ],
            [
                'type' => MindfulnessItem::TYPE_BOOK,
                'slug' => 'dhammapada-selected-verses',
                'title' => 'The Dhammapada — Selected Verses',
                'title_myanmar' => 'ဓမ္မပဒ — ရွေးချယ်ထားသော ဂါထာများ',
                'teacher' => 'Public domain',
                'description' => 'Selected verses on mindfulness, patience and the mind, with short reflections for daily reading.',
                'topic' => 'dhamma',
                'language' => 'en',
                'page_count' => 48,
                'is_published' => true,
                'position' => 1,
            ],
            [
                'type' => MindfulnessItem::TYPE_AUDIO,
                'slug' => 'evening-reflection-impermanence',
                'title' => 'Evening Reflection on Impermanence',
                'title_myanmar' => 'ညနေခင်း အနိစ္စတရား ဆင်ခြင်ခြင်း',
                'teacher' => 'Atutu Dhamma Library',
                'narrator' => 'Atutu Dhamma Library',
                'description' => 'A gentle evening talk on change, letting go and resting the mind before sleep.',
                'topic' => 'daily_life',
                'language' => 'my',
                'duration_seconds' => 720,
                'is_published' => true,
                'position' => 1,
            ],
            [
                'type' => MindfulnessItem::TYPE_GUIDE,
                'slug' => 'ten-paramis-daily-checklist',
                'title' => 'A Daily Checklist of the Ten Paramis',
                'title_myanmar' => 'ပါမီ ဆယ်ပါး နေ့စဉ် စစ်ဆေးမှု',
                'teacher' => 'Offered by the community',
                'excerpt' => 'Ten short questions to ask yourself at the end of the day.',
                'description' => 'A one-page checklist built from the ten paramis — generosity, morality, patience, effort, concentration, wisdom, truthfulness, determination, loving-kindness and equanimity. Each evening, read one line and ask how the day answered it. This is the shape a community offering takes: written by a member, checked by an editor, and credited to the person who shared it.',
                'topic' => 'daily_life',
                'language' => 'en',
                'origin' => MindfulnessItem::ORIGIN_COMMUNITY,
                'status' => MindfulnessItem::STATUS_APPROVED,
                'source_url' => 'https://www.wisdomlib.org/buddhism',
                'is_published' => true,
                'position' => 2,
            ],
        ];

        foreach ($items as $item) {
            $existing = MindfulnessItem::query()->where('slug', $item['slug'])->first();

            // Likes, comments and the publish switch are live state rather than
            // authored content: a re-seed restates the text fields without
            // rewinding engagement or republishing what an editor pulled.
            if ($existing !== null) {
                unset($item['likes_count'], $item['comment_count']);
                $item['is_published'] = (bool) $existing->is_published;
            }

            MindfulnessItem::query()->updateOrCreate(
                ['slug' => $item['slug']],
                [
                    ...$item,
                    'published_at' => ! $item['is_published']
                        ? null
                        : ($existing?->published_at ?? now()),
                ],
            );
        }
    }
}
