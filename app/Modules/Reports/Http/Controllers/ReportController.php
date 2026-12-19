<?php

namespace App\Modules\Reports\Http\Controllers;

use App\Modules\Chat\Models\Conversation;
use App\Modules\Chat\Models\Message;
use App\Modules\Meetup\Models\MeetupEvent;
use App\Modules\Meetup\Models\MeetupGroup;
use App\Modules\Meetup\Models\MeetupPost;
use App\Modules\Meetup\Support\MeetupAccess;
use App\Modules\Moments\Models\Moment;
use App\Modules\Moments\Services\MomentVisibility;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Reports\Http\Resources\ReportResource;
use App\Modules\Reports\Models\Report;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Users\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ReportController extends Controller
{
    private const TARGETS = [
        'user' => User::class,
        'message' => Message::class,
        'moment' => Moment::class,
        'conversation' => Conversation::class,
        'meetup_group' => MeetupGroup::class,
        'meetup_event' => MeetupEvent::class,
        'meetup_post' => MeetupPost::class,
    ];

    public function index(Request $request): JsonResponse
    {
        $reports = Report::query()
            ->where('reporter_id', $request->user()->id)
            ->latest('id')
            ->limit(50)
            ->get();

        return response()->json([
            'data' => $reports
                ->map(fn (Report $report) => (new ReportResource($report))->resolve($request))
                ->all(),
        ]);
    }

    public function store(
        Request $request,
        MomentVisibility $visibility,
        NotificationService $notifications,
        AuditLogger $audit,
    ): JsonResponse {
        $validated = $request->validate([
            'target_type' => ['required', Rule::in(array_keys(self::TARGETS))],
            'target_id' => ['required', 'integer', 'min:1'],
            'category' => ['required', Rule::in(Report::CATEGORIES)],
            'description' => ['nullable', 'string', 'max:1000'],
        ]);

        $user = $request->user();
        $class = self::TARGETS[$validated['target_type']];

        $target = $class::query()->find($validated['target_id']);

        if ($target === null) {
            throw ValidationException::withMessages([
                'target_id' => ['The reported content no longer exists.'],
            ]);
        }

        $this->assertCanReport($user, $validated['target_type'], $target, $visibility);

        $duplicate = Report::query()
            ->where('reporter_id', $user->id)
            ->where('reportable_type', $target->getMorphClass())
            ->where('reportable_id', $target->getKey())
            ->whereIn('status', [Report::STATUS_OPEN, Report::STATUS_REVIEWING])
            ->exists();

        if ($duplicate) {
            throw ValidationException::withMessages([
                'target_id' => ['You already have an open report for this content.'],
            ]);
        }

        $report = Report::query()->create([
            'reporter_id' => $user->id,
            'reportable_type' => $target->getMorphClass(),
            'reportable_id' => $target->getKey(),
            'category' => $validated['category'],
            'description' => $validated['description'] ?? null,
            'status' => Report::STATUS_OPEN,
        ]);

        $audit->log('report.created', $user, $report, [
            'target_type' => $validated['target_type'],
            'target_id' => $validated['target_id'],
            'category' => $report->category,
        ]);

        $notifications->notifyAdmins(
            'report.created',
            'New '.$report->category.' report',
            'Report #'.$report->id.' needs review.',
            ['report_id' => $report->id],
        );

        return response()->json(
            (new ReportResource($report))->resolve($request),
            201,
        );
    }

    private function assertCanReport(
        User $user,
        string $targetType,
        object $target,
        MomentVisibility $visibility,
    ): void {
        if ($targetType === 'user') {
            if ($target->getKey() === $user->id) {
                throw ValidationException::withMessages([
                    'target_id' => ['You cannot report yourself.'],
                ]);
            }

            return;
        }

        if ($targetType === 'moment') {
            if (! $visibility->canView($target, $user)) {
                abort(404);
            }

            return;
        }

        if ($targetType === 'conversation') {
            $isMember = $target->participants()->whereKey($user->id)->exists();

            if (! $isMember) {
                abort(404);
            }

            return;
        }

        if ($targetType === 'message') {
            $isMember = Conversation::query()
                ->whereKey($target->conversation_id)
                ->whereHas('participants', fn ($query) => $query->whereKey($user->id))
                ->exists();

            if (! $isMember) {
                abort(404);
            }

            return;
        }

        // Meetup content is reportable only by someone who could legitimately see it, so a
        // report on a private group from an outsider 404s instead of confirming it exists.
        if (str_starts_with($targetType, 'meetup_')) {
            $group = match ($targetType) {
                'meetup_group' => $target,
                'meetup_event' => $target->group,
                default => $target->group ?? $target->event?->group,
            };

            if ($group === null || ! MeetupAccess::canRead($group, $user)) {
                abort(404);
            }
        }
    }
}
