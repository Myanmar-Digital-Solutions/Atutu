<?php

namespace App\Modules\Taxi\Http\Controllers;

use App\Http\Controllers\Admin\Concerns\InteractsWithAdminPanel;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Taxi\Models\TaxiRideIssue;
use App\Modules\Taxi\Models\TaxiSafetyEvent;
use App\Modules\Taxi\Services\TaxiIssueService;
use App\Modules\Taxi\Services\TaxiSafetyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class TaxiAdminSafetyController extends Controller
{
    use InteractsWithAdminPanel;

    public function issues(Request $request, TaxiIssueService $issues): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'status' => ['nullable', Rule::in(['all', ...TaxiRideIssue::STATUSES])],
            'type' => ['nullable', Rule::in(['all', ...TaxiRideIssue::TYPES])],
            'limit' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);

        $limit = (int) ($validated['limit'] ?? 50);
        $rows = $issues->adminList($validated, $limit);

        return response()->json([
            'data' => $rows->map(fn (TaxiRideIssue $issue) => [
                ...$issues->payload($issue),
                'user' => $issue->user === null ? null : [
                    'id' => $issue->user->id,
                    'name' => $issue->user->name,
                    'phone' => $issue->user->phone,
                ],
                'ride' => $issue->ride === null ? null : [
                    'id' => $issue->ride->id,
                    'code' => $issue->ride->code,
                    'status' => $issue->ride->status,
                ],
            ])->values()->all(),
            'stats' => [
                'open' => TaxiRideIssue::query()->where('status', TaxiRideIssue::STATUS_OPEN)->count(),
                'in_review' => TaxiRideIssue::query()->where('status', TaxiRideIssue::STATUS_IN_REVIEW)->count(),
                'resolved' => TaxiRideIssue::query()->where('status', TaxiRideIssue::STATUS_RESOLVED)->count(),
                'rejected' => TaxiRideIssue::query()->where('status', TaxiRideIssue::STATUS_REJECTED)->count(),
            ],
            'types' => TaxiRideIssue::TYPES,
            'statuses' => TaxiRideIssue::STATUSES,
        ]);
    }

    public function resolveIssue(
        Request $request,
        TaxiRideIssue $issue,
        TaxiIssueService $issues,
        AuditLogger $audit,
    ): JsonResponse {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'status' => ['required', Rule::in([
                TaxiRideIssue::STATUS_IN_REVIEW,
                TaxiRideIssue::STATUS_RESOLVED,
                TaxiRideIssue::STATUS_REJECTED,
            ])],
            'resolution' => ['nullable', 'string', 'max:2000'],
        ]);

        $issue = $issues->resolve(
            $request->user(),
            $issue,
            (string) $validated['status'],
            $validated['resolution'] ?? null,
        );

        $audit->log('admin.taxi_issue_resolved', $request->user(), $issue, [
            'status' => $issue->status,
            'channel' => 'api',
        ]);

        return response()->json([
            'issue' => $issues->payload($issue),
        ]);
    }

    public function events(Request $request, TaxiSafetyService $safety): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'limit' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);

        $events = $safety->openEvents((int) ($validated['limit'] ?? 50));

        return response()->json([
            'data' => $events->map(fn (TaxiSafetyEvent $event) => [
                ...$safety->eventPayload($event),
                'user' => $event->user === null ? null : [
                    'id' => $event->user->id,
                    'name' => $event->user->name,
                    'phone' => $event->user->phone,
                ],
            ])->values()->all(),
            'stats' => [
                'open_sos' => TaxiSafetyEvent::query()
                    ->where('type', TaxiSafetyEvent::TYPE_SOS)
                    ->where('status', TaxiSafetyEvent::STATUS_OPEN)
                    ->count(),
            ],
        ]);
    }

    public function resolveEvent(
        Request $request,
        TaxiSafetyEvent $event,
        TaxiSafetyService $safety,
        AuditLogger $audit,
    ): JsonResponse {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'resolution' => ['nullable', 'string', 'max:2000'],
        ]);

        $event = $safety->resolve($request->user(), $event, $validated['resolution'] ?? null);

        $audit->log('admin.taxi_safety_event_resolved', $request->user(), $event, [
            'channel' => 'api',
        ]);

        return response()->json([
            'event' => $safety->eventPayload($event),
        ]);
    }
}
