<?php

namespace App\Modules\Learning\Support\Manifests;

use App\Modules\Learning\Models\Course;
use App\Modules\Learning\Models\CourseEnrollment;
use App\Modules\MiniApps\Support\Manifest\AbstractMiniAppModule;
use App\Modules\MiniApps\Support\Manifest\MiniAppLink;
use App\Modules\MiniApps\Support\Manifest\MiniAppSearch;
use App\Modules\MiniApps\Support\Manifest\NotificationRoute;
use App\Modules\MiniApps\Support\StatusTone;
use App\Modules\Users\Models\User;

/**
 * Video courses, enrolments and progress.
 */
final class LearningManifest extends AbstractMiniAppModule
{
    protected string $slug = 'learning';

    protected string $name = 'Learning';

    protected string $description = 'Learn anything with expert-led online video courses.';

    protected string $icon = 'school';

    protected string $color = '#A435F0';

    protected int $position = 21;

    protected string $module = 'Learning';

    public function consumes(): array
    {
        return ['wallet.charge', 'wallet.refund', 'membership.check', 'chat.share'];
    }

    /**
     * @return array<string, MiniAppLink>
     */
    public function links(): array
    {
        return [
            'home' => MiniAppLink::make('home', 'learning', label: 'Learning'),
            'course' => MiniAppLink::make('course', 'course', ['id', 'course_id'], label: 'Course'),
            'player' => MiniAppLink::make('player', 'learning-player', ['course_id'], label: 'Lesson'),
        ];
    }

    /**
     * @return list<NotificationRoute>
     */
    public function notifications(): array
    {
        return [
            NotificationRoute::prefixed('course.', 'learning.course', ['course_id']),
        ];
    }

    /**
     * @return list<MiniAppSearch>
     */
    public function searches(): array
    {
        return [
            MiniAppSearch::make(
                'courses',
                'Courses',
                Course::class,
                ['title', 'subtitle', 'description', 'category'],
                'course',
                'title',
                ['course_id' => 'id'],
                'category',
                'published',
            ),
        ];
    }

    public function entities(): array
    {
        return ['learning.course', 'learning.enrollment'];
    }

    public function relatedApps(): array
    {
        return ['books', 'membership', 'wallet'];
    }

    /**
     * @return array{label: string, tone: string, badge: int|null}|null
     */
    public function statusFor(User $user): ?array
    {
        $count = CourseEnrollment::query()
            ->where('user_id', $user->id)
            ->whereNull('completed_at')
            ->count();

        return $count > 0 ? $this->entry($this->count($count, 'course'), StatusTone::INFO) : null;
    }
}
