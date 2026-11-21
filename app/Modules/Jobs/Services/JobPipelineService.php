<?php

namespace App\Modules\Jobs\Services;

use App\Modules\Chat\Http\Resources\ConversationResource;
use App\Modules\Chat\Services\SystemMessageService;
use App\Modules\Jobs\Models\JobApplication;
use App\Modules\Jobs\Models\JobApplicationEvent;
use App\Modules\Jobs\Models\JobCandidateProfile;
use App\Modules\Jobs\Models\JobPosting;
use App\Modules\Jobs\Models\JobRecentView;
use App\Modules\Jobs\Support\JobText;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The recruiter console: a LinkedIn-style pipeline board over one posting plus
 * the stage rules, candidate tags and the chat handoff.
 */
class JobPipelineService
{
    /**
     * Where a candidate may be moved from each stage.
     */
    public const TRANSITIONS = [
        JobApplication::STATUS_SUBMITTED => [
            JobApplication::STATUS_REVIEWING,
            JobApplication::STATUS_SHORTLISTED,
            JobApplication::STATUS_REJECTED,
        ],
        JobApplication::STATUS_REVIEWING => [
            JobApplication::STATUS_SHORTLISTED,
            JobApplication::STATUS_INTERVIEWED,
            JobApplication::STATUS_REJECTED,
            JobApplication::STATUS_SUBMITTED,
        ],
        JobApplication::STATUS_SHORTLISTED => [
            JobApplication::STATUS_INTERVIEWED,
            JobApplication::STATUS_OFFER,
            JobApplication::STATUS_REJECTED,
            JobApplication::STATUS_REVIEWING,
        ],
        JobApplication::STATUS_INTERVIEWED => [
            JobApplication::STATUS_OFFER,
            JobApplication::STATUS_HIRED,
            JobApplication::STATUS_REJECTED,
            JobApplication::STATUS_SHORTLISTED,
        ],
        JobApplication::STATUS_OFFER => [
            JobApplication::STATUS_HIRED,
            JobApplication::STATUS_REJECTED,
            JobApplication::STATUS_INTERVIEWED,
        ],
        JobApplication::STATUS_HIRED => [],
        JobApplication::STATUS_REJECTED => [
            JobApplication::STATUS_REVIEWING,
            JobApplication::STATUS_SHORTLISTED,
        ],
        JobApplication::STATUS_WITHDRAWN => [],
    ];

    public function __construct(
        private readonly JobBoardService $board,
        private readonly JobConversationService $conversations,
        private readonly SystemMessageService $messages,
        private readonly NotificationService $notifications,
    ) {}

    public function stageLabel(string $status): string
    {
        return match ($status) {
            JobApplication::STATUS_SUBMITTED => 'Applied',
            JobApplication::STATUS_REVIEWING => 'Screening',
            JobApplication::STATUS_SHORTLISTED => 'Shortlisted',
            JobApplication::STATUS_INTERVIEWED => 'Interviewed',
            JobApplication::STATUS_OFFER => 'Offer',
            JobApplication::STATUS_HIRED => 'Hired',
            JobApplication::STATUS_REJECTED => 'Rejected',
            JobApplication::STATUS_WITHDRAWN => 'Withdrew',
            default => Str::headline($status),
        };
    }

    /**
     * @return list<string>
     */
    public function nextStages(string $status): array
    {
        return self::TRANSITIONS[$status] ?? [];
    }

    public function canMove(string $from, string $to): bool
    {
        return in_array($to, $this->nextStages($from), true);
    }

    public function move(User $employer, JobApplication $application, string $stage, ?string $note = null): JobApplication
    {
        $this->assertEmployer($employer, $application);

        if (! in_array($stage, JobApplication::STATUSES, true)) {
            throw ValidationException::withMessages([
                'stage' => ['Choose a pipeline stage.'],
            ]);
        }

        if ($application->status === $stage) {
            return $application->load($this->board->applicationRelations());
        }

        if (! $this->canMove((string) $application->status, $stage)) {
            throw ValidationException::withMessages([
                'stage' => ['A candidate cannot move from '.$this->stageLabel((string) $application->status).' to '.$this->stageLabel($stage).'.'],
            ]);
        }

        return $this->board->setApplicationStatus(
            $application,
            $stage,
            $employer,
            $note ?: $this->stageLabel($stage).' on the Atutu pipeline.',
        );
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function annotate(User $employer, JobApplication $application, array $attributes): JobApplication
    {
        $this->assertEmployer($employer, $application);

        $updates = [];

        if (array_key_exists('tags', $attributes)) {
            $cap = max(1, (int) config('atutu.jobs.pipeline.max_tags', 10));
            $updates['tags'] = JobText::unique((array) ($attributes['tags'] ?? []), $cap, 40);
        }

        if (array_key_exists('rating', $attributes)) {
            $rating = $attributes['rating'];
            $updates['rating'] = ($rating === null || $rating === '') ? null : (int) $rating;

            if ($updates['rating'] !== null && ($updates['rating'] < 1 || $updates['rating'] > 5)) {
                throw ValidationException::withMessages([
                    'rating' => ['Rate candidates from 1 to 5.'],
                ]);
            }
        }

        if ($updates !== []) {
            $application->forceFill($updates)->save();

            JobApplicationEvent::query()->create([
                'job_application_id' => $application->id,
                'actor_id' => $employer->id,
                'type' => JobApplicationEvent::TYPE_NOTE,
                'from_status' => null,
                'to_status' => null,
                'message' => $this->noteMessage($updates),
            ]);
        }

        return $application->refresh()->load($this->board->applicationRelations());
    }

    /**
     * @param  array<string, mixed>  $updates
     */
    private function noteMessage(array $updates): string
    {
        $parts = [];

        if (array_key_exists('tags', $updates)) {
            $parts[] = 'Candidate tags updated.';
        }

        if (array_key_exists('rating', $updates)) {
            $parts[] = $updates['rating'] === null
                ? 'Rating cleared.'
                : 'Candidate rated '.$updates['rating'].'/5.';
        }

        return implode(' ', $parts);
    }

    /**
     * Open (or reuse) the direct thread between an employer and a candidate.
     *
     * @return array{conversation: array<string, mixed>, created: bool}
     */
    public function connect(User $initiator, JobApplication $application, Request $request, ?string $note = null): array
    {
        $employer = $application->job?->employer;
        $candidate = $application->user;

        if ($employer === null || $candidate === null) {
            abort(404);
        }

        $isEmployer = $application->job->isOwnedBy($initiator);

        if (! $isEmployer && $application->user_id !== $initiator->id) {
            abort(403);
        }

        $conversation = $this->conversations->between($initiator, $isEmployer ? $candidate : $employer);
        $wasNew = $conversation->wasRecentlyCreated;

        $body = $note !== null && trim($note) !== ''
            ? Str::limit(trim($note), max(10, (int) config('atutu.jobs.pipeline.message_note_max', 1000)), '')
            : ($isEmployer
                ? $initiator->displayName().' opened a chat about your application for '.$application->job->title.'.'
                : $candidate->displayName().' opened a chat about their application for '.$application->job->title.'.');

        $this->messages->write($conversation, $initiator, $body);

        JobApplicationEvent::query()->create([
            'job_application_id' => $application->id,
            'actor_id' => $initiator->id,
            'type' => JobApplicationEvent::TYPE_MESSAGE,
            'from_status' => null,
            'to_status' => null,
            'message' => $isEmployer ? 'Employer started a chat with the candidate.' : 'Candidate started a chat with the employer.',
        ]);

        $recipient = $isEmployer ? $candidate : $employer;

        $this->notifications->notify(
            $recipient->id,
            'job.application_message',
            'Message about your application',
            $initiator->displayName().' wants to discuss '.$application->job->title.'.',
            [
                'job_posting_id' => $application->job_posting_id,
                'job_application_id' => $application->id,
                'conversation_id' => $conversation->id,
            ],
        );

        $conversation->load(['participants', 'lastMessage.sender']);
        $conversation->setAttribute('unread_count', 0);

        return [
            'conversation' => (new ConversationResource($conversation))->resolve($request),
            'created' => $wasNew,
        ];
    }

    /**
     * The board the employer drags candidates through.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function board(JobPosting $posting, array $filters = []): array
    {
        $status = (string) ($filters['status'] ?? 'all');

        $applications = JobApplication::query()
            ->with($this->board->applicationRelations())
            ->where('job_posting_id', $posting->id)
            ->when($status !== 'all' && in_array($status, JobApplication::STATUSES, true),
                fn (Builder $query) => $query->where('status', $status))
            ->latest('id')
            ->get();

        $grouped = $applications->groupBy('status');

        $stages = array_map(
            fn (string $stage): array => [
                'status' => $stage,
                'label' => $this->stageLabel($stage),
                'count' => $grouped->get($stage)?->count() ?? 0,
                'applications' => $grouped->get($stage, collect())
                    ->map(fn (JobApplication $application): array => [
                        'id' => $application->id,
                        'status' => $application->status,
                        'next_stages' => $this->nextStages((string) $application->status),
                        'applied_via' => $application->applied_via,
                        'has_resume' => $application->hasResume(),
                        'tags' => array_values($application->tags ?? []),
                        'rating' => $application->rating,
                        'is_new' => $application->employer_viewed_at === null,
                        'created_at' => optional($application->created_at)->toIso8601String(),
                        'applicant' => $application->user === null ? null : [
                            'id' => $application->user->id,
                            'name' => $application->user->displayName(),
                            'username' => $application->user->username,
                            'avatar_url' => $application->user->avatar_url,
                        ],
                    ])
                    ->values()
                    ->all(),
            ],
            JobApplication::PIPELINE_STATUSES,
        );

        // Eloquent's except() filters by model primary key, and these items are
        // the grouped batches, so the stages have to be rejected by their key.
        $closed = $grouped
            ->reject(fn ($items, string $stage): bool => in_array($stage, JobApplication::PIPELINE_STATUSES, true))
            ->map(fn ($items, string $stage): array => [
                'status' => $stage,
                'label' => $this->stageLabel($stage),
                'count' => $items->count(),
            ])
            ->values()
            ->all();

        return [
            'stages' => $stages,
            'other' => $closed,
            'totals' => [
                'applicants' => $applications->count(),
                'new' => $applications->whereNull('employer_viewed_at')->count(),
                'easy_apply' => $applications->where('applied_via', JobApplication::VIA_PROFILE)->count(),
            ],
            'insights' => $this->insights($posting),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function insights(JobPosting $posting): array
    {
        $week = Carbon::now()->subWeek();

        return [
            'views_total' => (int) $posting->views_count,
            'viewers_last_week' => JobRecentView::query()
                ->where('job_posting_id', $posting->id)
                ->where('viewed_at', '>=', $week)
                ->count(),
            'applicants_last_day' => JobApplication::query()
                ->where('job_posting_id', $posting->id)
                ->where('created_at', '>=', Carbon::now()->subDay())
                ->count(),
            'resumes_received' => JobApplication::query()
                ->where('job_posting_id', $posting->id)
                ->whereNotNull('resume_path')
                ->count(),
            'open_to_work_viewers' => JobRecentView::query()
                ->where('job_posting_id', $posting->id)
                ->where('viewed_at', '>=', $week)
                ->whereIn('user_id', JobCandidateProfile::query()
                    ->where('open_to_work', true)
                    ->pluck('user_id'))
                ->count(),
        ];
    }

    private function assertEmployer(User $employer, JobApplication $application): void
    {
        if ($application->job === null || ! $application->job->isOwnedBy($employer)) {
            abort(403);
        }
    }
}
