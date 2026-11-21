<?php

namespace Database\Seeders;

use App\Modules\Learning\Models\Course;
use App\Modules\Learning\Models\CourseEnrollment;
use App\Modules\Learning\Models\CourseLesson;
use App\Modules\Learning\Models\CourseLessonProgress;
use App\Modules\Learning\Models\CourseReview;
use App\Modules\Learning\Models\CourseSection;
use App\Modules\Learning\Models\InstructorProfile;
use App\Modules\Users\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

class LearningSeeder extends Seeder
{
    private const VIDEOS = [
        'https://storage.googleapis.com/gtv-videos-bucket/sample/BigBuckBunny.mp4',
        'https://storage.googleapis.com/gtv-videos-bucket/sample/ElephantsDream.mp4',
        'https://storage.googleapis.com/gtv-videos-bucket/sample/ForBiggerBlazes.mp4',
        'https://storage.googleapis.com/gtv-videos-bucket/sample/ForBiggerEscapes.mp4',
        'https://storage.googleapis.com/gtv-videos-bucket/sample/ForBiggerFun.mp4',
        'https://storage.googleapis.com/gtv-videos-bucket/sample/ForBiggerJoyrides.mp4',
        'https://storage.googleapis.com/gtv-videos-bucket/sample/Sintel.mp4',
        'https://storage.googleapis.com/gtv-videos-bucket/sample/TearsOfSteel.mp4',
    ];

    public function run(): void
    {
        $instructors = collect([
            ['+959100000101', 'Ko Min Thant', 'minthant', 'Senior Flutter Engineer', 'Min has shipped mobile apps for banks and startups across Southeast Asia and loves teaching beginners.'],
            ['+959100000102', 'Daw Thiri Aung', 'thiriaung', 'Growth Marketer', 'Thiri has led marketing campaigns for local retail brands and teaches practical, budget-friendly growth.'],
            ['+959100000103', 'Sai Lin Htet', 'sailinhtet', 'Product Designer', 'Sai designs digital products for fintech and education teams and mentors junior designers.'],
        ])->mapWithKeys(function (array $row) {
            [$phone, $name, $username, $headline, $bio] = $row;

            $user = User::query()->byPhone($phone)->first();

            if ($user === null) {
                $user = User::query()->create(['phone' => $phone, 'name' => $name]);
            }

            if ($user->username === null && ! User::query()->byUsername($username)->exists()) {
                $user->forceFill(['username' => $username])->save();
            }

            InstructorProfile::query()->updateOrCreate(
                ['user_id' => $user->id],
                ['headline' => $headline, 'bio' => $bio],
            );

            return [$username => $user];
        });

        $learners = collect([
            ['+959100000001', 'Aung Aung', 'aung'],
            ['+959100000002', 'Su Su', 'su'],
            ['+959100000003', 'Nay Lin', 'naylin'],
            ['+959100000004', 'Ei Ei', 'eiei'],
        ])->map(function (array $row) {
            [$phone, $name, $username] = $row;

            $user = User::query()->byPhone($phone)->first();

            if ($user === null) {
                $user = User::query()->create(['phone' => $phone, 'name' => $name]);
            }

            if ($user->username === null && ! User::query()->byUsername($username)->exists()) {
                $user->forceFill(['username' => $username])->save();
            }

            return $user;
        });

        $courses = [
            [
                'instructor' => 'minthant',
                'title' => 'Flutter & Dart: Build Real Mobile Apps',
                'subtitle' => 'Go from zero to a published Flutter app with widgets, state, APIs and Play Store release.',
                'category' => Course::CATEGORY_DEVELOPMENT,
                'level' => Course::LEVEL_INTERMEDIATE,
                'price' => 45000,
                'featured' => true,
                'thumbnail' => 'https://images.unsplash.com/photo-1512941937669-90a1b58e7e9c?auto=format&fit=crop&w=1200&q=80',
                'description' => "Flutter is the fastest way to build beautiful apps for Android, iOS and the web from one codebase.\n\nIn this hands-on course you will build a complete marketplace app. You will learn widgets, layouts, navigation, Riverpod state management, REST APIs, local storage and release builds. Every section ends with a practical exercise so you finish with a portfolio-ready app.",
                'outcomes' => [
                    'Build responsive cross-platform apps with Flutter',
                    'Structure projects with Riverpod and clean architecture',
                    'Connect apps to REST APIs and handle errors',
                    'Publish a signed release build to the Play Store',
                ],
                'requirements' => [
                    'Basic programming knowledge in any language',
                    'A computer with Flutter installed (setup guide included)',
                ],
                'audience' => ['Beginner developers', 'Web developers moving to mobile', 'Students building a portfolio'],
                'sections' => [
                    ['Getting started', [
                        ['Welcome to the course', 320, true, 0],
                        ['Installing Flutter and Android Studio', 540, true, 1],
                        ['Your first app and hot reload', 420, false, 2],
                    ]],
                    ['Building the marketplace app', [
                        ['Widgets and layout deep dive', 720, false, 3],
                        ['State management with Riverpod', 860, false, 4],
                        ['Connecting to a REST API', 780, false, 5],
                    ]],
                ],
            ],
            [
                'instructor' => 'thiriaung',
                'title' => 'Digital Marketing for Myanmar Businesses',
                'subtitle' => 'Practical Facebook, TikTok and content marketing playbooks that work on a small budget.',
                'category' => Course::CATEGORY_MARKETING,
                'level' => Course::LEVEL_BEGINNER,
                'price' => 0,
                'featured' => true,
                'thumbnail' => 'https://images.unsplash.com/photo-1533750516457-a7f992034fec?auto=format&fit=crop&w=1200&q=80',
                'description' => "Marketing does not need a big agency budget. This free course shows you how to reach customers where they already spend time.\n\nYou will set up a Facebook page, plan a weekly content calendar, run low-cost boosted posts and measure what actually brings orders. Examples use real Myanmar restaurants, shops and service businesses.",
                'outcomes' => [
                    'Create a content plan you can actually follow',
                    'Run small-budget Facebook and TikTok campaigns',
                    'Write offers that turn followers into buyers',
                    'Measure results with simple weekly reports',
                ],
                'requirements' => ['A Facebook page for a business or personal brand'],
                'audience' => ['Small business owners', 'Social media managers', 'Freelancers'],
                'sections' => [
                    ['Marketing foundations', [
                        ['Choosing your audience and offer', 400, true, 0],
                        ['Setting up a professional Facebook page', 480, false, 1],
                    ]],
                    ['Content and campaigns', [
                        ['Building a weekly content calendar', 560, false, 2],
                        ['Boosting posts without wasting money', 620, false, 3],
                    ]],
                ],
            ],
            [
                'instructor' => 'sailinhtet',
                'title' => 'UI/UX Design Fundamentals',
                'subtitle' => 'Design clean, usable product interfaces with Figma from first sketch to clickable prototype.',
                'category' => Course::CATEGORY_DESIGN,
                'level' => Course::LEVEL_BEGINNER,
                'price' => 30000,
                'featured' => false,
                'thumbnail' => 'https://images.unsplash.com/photo-1561070791-2526d30994b5?auto=format&fit=crop&w=1200&q=80',
                'description' => "Great products feel obvious to use. This course teaches the design thinking behind that feeling.\n\nYou will learn layout, typography, colour, accessibility and prototyping in Figma. By the end you will have designed a mobile banking flow and a responsive landing page, ready for your portfolio.",
                'outcomes' => [
                    'Apply layout, spacing and type scales with confidence',
                    'Build clickable prototypes in Figma',
                    'Run simple usability tests with real users',
                    'Create a portfolio-ready case study',
                ],
                'requirements' => ['A free Figma account', 'No previous design experience required'],
                'audience' => ['Aspiring product designers', 'Developers who want better UI skills', 'Founders validating ideas'],
                'sections' => [
                    ['Design foundations', [
                        ['What makes an interface feel good', 380, true, 0],
                        ['Layout, grids and spacing', 640, false, 1],
                        ['Typography and colour', 700, false, 2],
                    ]],
                    ['Figma in practice', [
                        ['Wireframing a mobile flow', 720, false, 3],
                        ['Building a clickable prototype', 820, false, 4],
                    ]],
                ],
            ],
            [
                'instructor' => 'minthant',
                'title' => 'Practical REST APIs with Laravel',
                'subtitle' => 'Design, secure and test production-ready APIs for mobile apps.',
                'category' => Course::CATEGORY_IT_SOFTWARE,
                'level' => Course::LEVEL_INTERMEDIATE,
                'price' => 38000,
                'featured' => false,
                'thumbnail' => 'https://images.unsplash.com/photo-1517694712202-14dd9538aa97?auto=format&fit=crop&w=1200&q=80',
                'description' => "Mobile apps are only as good as the API behind them. This course walks through building a real API with Laravel.\n\nYou will cover authentication, validation, pagination, rate limiting, file uploads, payments and feature tests. The patterns apply whether your client is Flutter, React or a web dashboard.",
                'outcomes' => [
                    'Design consistent JSON APIs',
                    'Secure endpoints with token authentication',
                    'Write feature tests that catch regressions',
                    'Handle payments and webhooks safely',
                ],
                'requirements' => ['Comfortable with PHP or another backend language', 'Basic SQL knowledge'],
                'audience' => ['Backend developers', 'Full-stack developers', 'Technical founders'],
                'sections' => [
                    ['API foundations', [
                        ['Routes, controllers and resources', 520, true, 0],
                        ['Validation and error handling', 610, false, 1],
                    ]],
                    ['Production concerns', [
                        ['Authentication and rate limiting', 690, false, 2],
                        ['Feature testing the API', 750, false, 3],
                    ]],
                ],
            ],
            [
                'instructor' => 'thiriaung',
                'title' => 'Business English for the Workplace',
                'subtitle' => 'Speak and write clearly in meetings, emails and interviews.',
                'category' => Course::CATEGORY_LANGUAGE,
                'level' => Course::LEVEL_ALL,
                'price' => 25000,
                'featured' => false,
                'thumbnail' => 'https://images.unsplash.com/photo-1523240795612-9a054b0db644?auto=format&fit=crop&w=1200&q=80',
                'description' => "Good English opens doors at work. This course focuses on the situations you meet every week.\n\nYou will practise writing short emails, joining meetings, giving updates and answering interview questions. Each lesson includes a speaking task you can record and review.",
                'outcomes' => [
                    'Write clear, polite business emails',
                    'Speak confidently in meetings and calls',
                    'Present updates in a simple structure',
                    'Answer common interview questions',
                ],
                'requirements' => ['Pre-intermediate English or above'],
                'audience' => ['Office workers', 'Job seekers', 'Team leaders'],
                'sections' => [
                    ['Everyday workplace English', [
                        ['Emails that get a reply', 450, true, 0],
                        ['Joining and leading meetings', 540, false, 1],
                    ]],
                    ['Career English', [
                        ['Presenting your work', 600, false, 2],
                        ['Interview practice', 660, false, 3],
                    ]],
                ],
            ],
            [
                'instructor' => 'sailinhtet',
                'title' => 'Personal Finance: Save, Budget & Invest',
                'subtitle' => 'Take control of your money with a simple monthly system.',
                'category' => Course::CATEGORY_PERSONAL_DEVELOPMENT,
                'level' => Course::LEVEL_ALL,
                'price' => 0,
                'featured' => false,
                'thumbnail' => 'https://images.unsplash.com/photo-1554224155-6726b3ff858f?auto=format&fit=crop&w=1200&q=80',
                'description' => "Money stress comes from not knowing where it goes. This free course gives you a calm, practical system.\n\nYou will build a monthly budget, set an emergency fund target and understand the basics of saving and investing. Worksheets are included so you can apply everything the same day.",
                'outcomes' => [
                    'Build a monthly budget you will keep',
                    'Set and reach an emergency fund goal',
                    'Understand interest, inflation and risk',
                    'Avoid common debt traps',
                ],
                'requirements' => ['A notebook or spreadsheet'],
                'audience' => ['Anyone starting their first job', 'Families planning monthly spending'],
                'sections' => [
                    ['Know your money', [
                        ['Tracking income and spending', 380, true, 0],
                        ['Building a simple monthly budget', 520, false, 1],
                    ]],
                    ['Growing your money', [
                        ['Emergency funds and debt', 480, false, 2],
                        ['Investing basics for beginners', 640, false, 3],
                    ]],
                ],
            ],
        ];

        foreach ($courses as $position => $data) {
            $instructor = $instructors->get($data['instructor']);

            if ($instructor === null) {
                continue;
            }

            $course = Course::withTrashed()->updateOrCreate(
                ['slug' => Str::slug($data['title'])],
                [
                    'user_id' => $instructor->id,
                    'title' => $data['title'],
                    'subtitle' => $data['subtitle'],
                    'description' => $data['description'],
                    'category' => $data['category'],
                    'level' => $data['level'],
                    'language' => 'en',
                    'thumbnail_url' => $data['thumbnail'],
                    'price' => $data['price'],
                    'currency' => 'MMK',
                    'outcomes' => $data['outcomes'],
                    'requirements' => $data['requirements'],
                    'audience' => $data['audience'],
                    'is_published' => true,
                    'is_featured' => $data['featured'],
                    'published_at' => now()->subDays(30 - $position),
                ],
            );

            if ($course->lessons_count === 0) {
                $lessonIndex = 0;

                foreach ($data['sections'] as $sectionPosition => [$sectionTitle, $lessons]) {
                    $section = CourseSection::query()->create([
                        'course_id' => $course->id,
                        'title' => $sectionTitle,
                        'position' => $sectionPosition,
                    ]);

                    foreach ($lessons as $lessonPosition => [$lessonTitle, $duration, $preview]) {
                        CourseLesson::query()->create([
                            'course_id' => $course->id,
                            'course_section_id' => $section->id,
                            'title' => $lessonTitle,
                            'description' => 'Practical lesson with examples you can follow along.',
                            'video_url' => self::VIDEOS[$lessonIndex % count(self::VIDEOS)],
                            'duration_seconds' => $duration,
                            'is_preview' => $preview,
                            'position' => $lessonPosition,
                        ]);

                        $lessonIndex++;
                    }
                }

                $lessonTotals = CourseLesson::query()
                    ->where('course_id', $course->id)
                    ->selectRaw('COUNT(*) as total, COALESCE(SUM(duration_seconds), 0) as seconds')
                    ->first();

                $course->forceFill([
                    'lessons_count' => (int) ($lessonTotals->total ?? 0),
                    'total_duration_seconds' => (int) ($lessonTotals->seconds ?? 0),
                ])->save();
            }

            $ratings = [5, 4, 5, 4];

            foreach ($learners as $index => $learner) {
                $enrollment = CourseEnrollment::query()->firstOrCreate(
                    ['course_id' => $course->id, 'user_id' => $learner->id],
                    [
                        'price_paid' => $data['price'],
                        'currency' => 'MMK',
                        'progress_percent' => 0,
                        'enrolled_at' => now()->subDays(10 - $index),
                    ],
                );

                if ($index === 0 && ! $enrollment->lessonProgress()->exists()) {
                    $courseLessons = CourseLesson::query()
                        ->where('course_id', $course->id)
                        ->orderBy('id')
                        ->get();
                    $completedCount = (int) floor($courseLessons->count() * 0.4);

                    if ($completedCount > 0) {
                        foreach ($courseLessons->take($completedCount) as $lesson) {
                            CourseLessonProgress::query()->create([
                                'course_enrollment_id' => $enrollment->id,
                                'course_lesson_id' => $lesson->id,
                                'watched_seconds' => $lesson->duration_seconds,
                                'completed_at' => now()->subDays(2),
                            ]);
                        }

                        $enrollment->forceFill([
                            'progress_percent' => (int) round(
                                $completedCount / max(1, $courseLessons->count()) * 100,
                            ),
                            'last_lesson_id' => $courseLessons
                                ->get($completedCount - 1)?->id,
                        ])->save();
                    }
                }

                CourseReview::query()->updateOrCreate(
                    ['course_id' => $course->id, 'user_id' => $learner->id],
                    [
                        'rating' => $ratings[$index % count($ratings)],
                        'comment' => $index === 0
                            ? 'Clear explanations and practical examples. I could apply the lessons straight away.'
                            : 'Useful course with a good pace.',
                    ],
                );
            }

            $aggregate = CourseReview::query()
                ->where('course_id', $course->id)
                ->selectRaw('COUNT(*) as total, COALESCE(AVG(rating), 0) as average')
                ->first();

            $course->forceFill([
                'students_count' => CourseEnrollment::query()->where('course_id', $course->id)->count(),
                'reviews_count' => (int) ($aggregate->total ?? 0),
                'rating_avg' => round((float) ($aggregate->average ?? 0), 2),
            ])->save();
        }
    }
}
