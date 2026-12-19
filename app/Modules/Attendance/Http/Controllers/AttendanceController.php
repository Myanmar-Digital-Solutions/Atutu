<?php

namespace App\Modules\Attendance\Http\Controllers;

use App\Modules\Attendance\Models\AttendanceRecord;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Users\Http\Resources\UserResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AttendanceController extends Controller
{
    public function today(Request $request): JsonResponse
    {
        $record = $this->recordFor($request->user(), now()->toDateString());

        return response()->json([
            'record' => $record ? $this->payload($record) : null,
        ]);
    }

    public function checkIn(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'note' => ['nullable', 'string', 'max:200'],
        ]);

        $user = $request->user();
        $record = $this->recordFor($user, now()->toDateString());

        if ($record !== null && $record->check_in_at !== null) {
            return response()->json(['message' => 'Already checked in today.'], 409);
        }

        $record ??= new AttendanceRecord([
            'user_id' => $user->id,
            'work_date' => now()->toDateString(),
        ]);

        $record->check_in_at = now();
        if (array_key_exists('note', $validated)) {
            $record->note = $validated['note'];
        }
        $record->save();

        return response()->json(['record' => $this->payload($record)], 201);
    }

    public function checkOut(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'note' => ['nullable', 'string', 'max:200'],
        ]);

        $record = $this->recordFor($request->user(), now()->toDateString());

        if ($record === null || $record->check_in_at === null) {
            return response()->json(['message' => 'Check in first.'], 409);
        }

        if ($record->check_out_at !== null) {
            return response()->json(['message' => 'Already checked out today.'], 409);
        }

        $record->check_out_at = now();
        if (array_key_exists('note', $validated)) {
            $record->note = $validated['note'];
        }
        $record->save();

        return response()->json(['record' => $this->payload($record)]);
    }

    public function history(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
        ]);

        $to = isset($validated['to'])
            ? \Illuminate\Support\Carbon::parse($validated['to'])
            : now();
        $from = isset($validated['from'])
            ? \Illuminate\Support\Carbon::parse($validated['from'])
            : $to->copy()->subDays(30);

        if ($from->gt($to)) {
            return response()->json(['message' => 'The range starts after it ends.'], 422);
        }

        if ($from->diffInDays($to) > 366) {
            return response()->json(['message' => 'Range too long.'], 422);
        }

        $records = AttendanceRecord::query()
            ->where('user_id', $request->user()->id)
            ->whereDate('work_date', '>=', $from->toDateString())
            ->whereDate('work_date', '<=', $to->toDateString())
            ->orderByDesc('work_date')
            ->get();

        $minutes = 0;
        $daysCheckedOut = 0;
        foreach ($records as $record) {
            if ($record->minutes() !== null) {
                $minutes += $record->minutes();
                $daysCheckedOut++;
            }
        }

        return response()->json([
            'records' => $records->map(fn ($record) => $this->payload($record))->values()->all(),
            'summary' => [
                'days_present' => $records->count(),
                'days_checked_out' => $daysCheckedOut,
                'total_minutes' => $minutes,
            ],
        ]);
    }

    /**
     * Managers' day sheet: every member who punched in on the given date.
     */
    public function team(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'date' => ['nullable', 'date'],
        ]);

        $date = isset($validated['date'])
            ? \Illuminate\Support\Carbon::parse($validated['date'])->toDateString()
            : now()->toDateString();

        $records = AttendanceRecord::query()
            ->with('user')
            ->whereDate('work_date', $date)
            ->orderBy('check_in_at')
            ->get();

        return response()->json([
            'date' => $date,
            'records' => $records
                ->map(fn ($record) => $this->payload($record) + [
                    'user' => $record->user ? (new UserResource($record->user))->resolve($request) : null,
                ])
                ->values()
                ->all(),
        ]);
    }

    private function recordFor($user, string $date): ?AttendanceRecord
    {
        // whereDate, not where: the `date` cast stores a full datetime in
        // SQLite and an exact-match binding misses the row.
        return AttendanceRecord::query()
            ->where('user_id', $user->id)
            ->whereDate('work_date', $date)
            ->first();
    }

    private function payload(AttendanceRecord $record): array
    {
        return [
            'id' => $record->id,
            'user_id' => $record->user_id,
            'work_date' => $record->work_date->toDateString(),
            'check_in_at' => optional($record->check_in_at)->toIso8601String(),
            'check_out_at' => optional($record->check_out_at)->toIso8601String(),
            'note' => $record->note,
            'minutes' => $record->minutes(),
        ];
    }
}
