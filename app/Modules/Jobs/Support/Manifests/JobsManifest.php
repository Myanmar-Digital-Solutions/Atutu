<?php

namespace App\Modules\Jobs\Support\Manifests;

use App\Modules\Jobs\Models\JobApplication;
use App\Modules\Jobs\Models\JobPosting;
use App\Modules\MiniApps\Support\Manifest\AbstractMiniAppModule;
use App\Modules\MiniApps\Support\Manifest\MiniAppLink;
use App\Modules\MiniApps\Support\Manifest\MiniAppSearch;
use App\Modules\MiniApps\Support\Manifest\NotificationRoute;
use App\Modules\MiniApps\Support\StatusTone;
use App\Modules\Users\Models\User;

/**
 * Vacancies, applications and the recruiter side of hiring.
 *
 * Application chats are ordinary chat threads, so a new message hands the member to
 * the chat mini app instead of Jobs owning a second inbox.
 */
final class JobsManifest extends AbstractMiniAppModule
{
    protected string $slug = 'jobs';

    protected string $name = 'Jobs';

    protected string $description = 'Find work and hire talent nearby.';

    protected string $icon = 'work';

    protected string $color = '#1D4ED8';

    protected int $position = 16;

    protected string $module = 'Jobs';

    public function consumes(): array
    {
        return ['chat.share', 'notifications.send', 'membership.check'];
    }

    /**
     * @return array<string, MiniAppLink>
     */
    public function links(): array
    {
        return [
            'home' => MiniAppLink::make('home', 'jobs', label: 'Jobs'),
            'posting' => MiniAppLink::make('posting', 'job', [
                'id',
                'job_posting_id',
                'job_application_id',
                'job_company_id',
                'job_saved_search_id',
                'status',
            ], label: 'Job'),
            'application' => MiniAppLink::make('application', 'job-application', ['job_application_id'], label: 'Application'),
            'applicants' => MiniAppLink::make('applicants', 'job-applicants', ['job_posting_id', 'job_application_id'], label: 'Applicants'),
        ];
    }

    /**
     * @return list<NotificationRoute>
     */
    public function notifications(): array
    {
        return [
            NotificationRoute::for('job.application_received', 'jobs.applicants', ['job_posting_id', 'job_application_id']),
            NotificationRoute::for('job.application_withdrawn', 'jobs.applicants', ['job_posting_id', 'job_application_id']),
            NotificationRoute::for('job.application_message', 'chat.thread', ['conversation_id']),
            NotificationRoute::prefixed('job.', 'jobs.posting', [
                'job_posting_id',
                'job_application_id',
                'job_company_id',
                'job_saved_search_id',
                'status',
            ]),
        ];
    }

    /**
     * @return list<MiniAppSearch>
     */
    public function searches(): array
    {
        return [
            MiniAppSearch::make(
                'postings',
                'Jobs',
                JobPosting::class,
                ['title', 'company', 'category', 'location', 'skills'],
                'posting',
                'title',
                ['job_posting_id' => 'id'],
                'location',
                'visible',
            ),
        ];
    }

    public function entities(): array
    {
        return ['job.posting', 'job.application'];
    }

    public function relatedApps(): array
    {
        return ['hireme', 'income', 'moments'];
    }

    /**
     * @return array{label: string, tone: string, badge: int|null}|null
     */
    public function statusFor(User $user): ?array
    {
        $applications = JobApplication::query()
            ->where('user_id', $user->id)
            ->whereIn('status', [
                JobApplication::STATUS_SUBMITTED,
                JobApplication::STATUS_REVIEWING,
                JobApplication::STATUS_SHORTLISTED,
            ])
            ->count();

        if ($applications > 0) {
            return $this->entry($this->count($applications, 'application'), StatusTone::INFO);
        }

        $postings = JobPosting::query()->where('user_id', $user->id)->visible()->count();

        return $postings > 0
            ? $this->entry($this->count($postings, 'posting').' live', StatusTone::NEUTRAL)
            : null;
    }
}
