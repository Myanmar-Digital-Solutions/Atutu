<?php

namespace App\Modules\GuestRequests\Http\Controllers;

use App\Modules\GuestRequests\Models\GuestRequest;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Users\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class GuestRequestController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'title' => ['required', 'string', 'max:120'],
            'details' => ['nullable', 'string', 'max:1000'],
            'category' => ['nullable', 'string', 'max:40'],
        ]);

        $record = GuestRequest::create([
            'user_id' => $request->user()->id,
            'title' => $validated['title'],
            'details' => $validated['details'] ?? null,
            'category' => $validated['category'] ?? null,
        ]);

        return response()->json(['request' => $this->payload($record)], 201);
    }

    public function mine(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['nullable', 'in:'.implode(',', GuestRequest::STATUSES)],
        ]);

        $query = GuestRequest::query()
            ->where('user_id', $request->user()->id)
            ->orderByDesc('created_at')
            ->limit(100);

        if (isset($validated['status'])) {
            $query->where('status', $validated['status']);
        }

        return response()->json([
            'requests' => $query->get()
                ->map(fn ($record) => $this->payload($record))
                ->values()
                ->all(),
        ]);
    }

    /**
     * The staff board: everything guests have asked for, newest first.
     */
    public function board(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['nullable', 'in:'.implode(',', GuestRequest::STATUSES)],
            'category' => ['nullable', 'string', 'max:40'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);

        $query = GuestRequest::query()
            ->with(['user', 'assignee'])
            ->orderByDesc('created_at')
            ->limit($validated['limit'] ?? 100);

        if (isset($validated['status'])) {
            $query->where('status', $validated['status']);
        }
        if (isset($validated['category'])) {
            $query->where('category', $validated['category']);
        }

        return response()->json([
            'requests' => $query->get()
                ->map(fn ($record) => $this->payload($record) + [
                    'requester' => $this->userPayload($record->user),
                    'assignee' => $this->userPayload($record->assignee),
                ])
                ->values()
                ->all(),
        ]);
    }

    public function update(Request $request, GuestRequest $guestRequest): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['sometimes', 'in:'.implode(',', GuestRequest::STATUSES)],
            'assigned_to' => ['sometimes', 'nullable', 'integer', 'exists:users,id'],
        ]);

        $user = $request->user();

        if (! $user->isAdmin()) {
            // A guest may only withdraw their own request.
            abort_unless(
                $guestRequest->user_id === $user->id
                    && (! isset($validated['status']) || $validated['status'] === GuestRequest::STATUS_CANCELLED)
                    && ! array_key_exists('assigned_to', $validated),
                403,
                'Not allowed.',
            );
        }

        if (isset($validated['status'])) {
            $guestRequest->status = $validated['status'];
            if (in_array($validated['status'], [GuestRequest::STATUS_DONE, GuestRequest::STATUS_CANCELLED], true)) {
                $guestRequest->handled_at = now();
            }
        }
        if (array_key_exists('assigned_to', $validated)) {
            $guestRequest->assigned_to = $validated['assigned_to'];
        }
        $guestRequest->save();

        return response()->json(['request' => $this->payload($guestRequest)]);
    }

    private function payload(GuestRequest $record): array
    {
        return [
            'id' => $record->id,
            'title' => $record->title,
            'details' => $record->details,
            'category' => $record->category,
            'status' => $record->status,
            'assigned_to' => $record->assigned_to,
            'handled_at' => optional($record->handled_at)->toIso8601String(),
            'created_at' => optional($record->created_at)->toIso8601String(),
        ];
    }

    private function userPayload(?User $user): ?array
    {
        if ($user === null) {
            return null;
        }

        return ['id' => $user->id, 'name' => $user->name];
    }
}
