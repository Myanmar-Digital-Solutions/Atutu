<?php

namespace App\Modules\Jobs\Http\Controllers;

use App\Modules\Jobs\Models\Gig;
use App\Modules\Jobs\Models\GigApplication;
use App\Modules\Jobs\Services\GigBoardService;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The gig board over the API: browse what is on, put a day's work up, and move
 * one accepted slot from "asked" to "paid".
 *
 * Every money decision lives in GigBoardService; this only decides who is allowed
 * to ask for it, so the escrow rules cannot be steered around from a client.
 */
class GigController extends Controller
{
    public function index(Request $request, GigBoardService $gigs): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'category' => ['nullable', Rule::in(Gig::CATEGORIES)],
        ]);

        return response()->json(['data' => $gigs->browse($request->user(), $validated)]);
    }

    public function mine(Request $request, GigBoardService $gigs): JsonResponse
    {
        $validated = $request->validate([
            'as' => ['nullable', Rule::in(['posted', 'taken'])],
            'status' => ['nullable', Rule::in(Gig::STATUSES)],
        ]);

        $as = (string) ($validated['as'] ?? 'posted');

        return response()->json([
            'data' => [
                'posted' => $gigs->posted($request->user(), $validated['status'] ?? null),
                'taken' => $gigs->taken($request->user(), $as === 'taken' ? ($validated['status'] ?? null) : null),
                'earned' => $gigs->earned($request->user()),
            ],
        ]);
    }

    public function show(Request $request, Gig $gig, GigBoardService $gigs): JsonResponse
    {
        if (! $gig->isPublished() && $gig->poster_user_id !== $request->user()->id && ! $request->user()->is_admin) {
            abort(404);
        }

        return response()->json(['data' => $gigs->show($request->user(), $gig)]);
    }

    public function store(Request $request, GigBoardService $gigs): JsonResponse
    {
        $validated = $request->validate([
            'title' => ['required', 'string', 'max:160'],
            'description' => ['nullable', 'string', 'max:2000'],
            'category' => ['required', Rule::in(Gig::CATEGORIES)],
            'area' => ['nullable', 'string', 'max:160'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'wage_amount' => ['required', 'integer', 'min:1'],
            'wage_unit' => ['nullable', Rule::in(Gig::WAGE_UNITS)],
            'duration_hours' => ['nullable', 'integer', 'min:1', 'max:24'],
            'slots' => ['nullable', 'integer', 'min:1', 'max:'.$gigs->maxSlots()],
            'duty_on' => ['required', 'date_format:Y-m-d'],
            'starts_at' => ['nullable', 'date_format:H:i'],
        ]);

        $gig = $gigs->post($request->user(), $validated);

        return response()->json(['data' => $gigs->show($request->user(), $gig)], 201);
    }

    public function apply(Request $request, Gig $gig, GigBoardService $gigs): JsonResponse
    {
        $validated = $request->validate([
            'message' => ['nullable', 'string', 'max:500'],
        ]);

        $application = $gigs->apply($request->user(), $gig, $validated['message'] ?? null);

        return response()->json(['data' => $application], 201);
    }

    public function withdraw(Request $request, GigApplication $application, GigBoardService $gigs): JsonResponse
    {
        return response()->json(['data' => $gigs->withdraw($application, $request->user())]);
    }

    public function accept(Request $request, GigApplication $application, GigBoardService $gigs): JsonResponse
    {
        return response()->json(['data' => $gigs->accept($application, $request->user())]);
    }

    public function decline(Request $request, GigApplication $application, GigBoardService $gigs): JsonResponse
    {
        return response()->json(['data' => $gigs->decline($application, $request->user())]);
    }

    public function done(Request $request, GigApplication $application, GigBoardService $gigs): JsonResponse
    {
        return response()->json(['data' => $gigs->markDone($application, $request->user())]);
    }

    public function release(Request $request, GigApplication $application, GigBoardService $gigs): JsonResponse
    {
        return response()->json(['data' => $gigs->release($application, $request->user())]);
    }

    public function rate(Request $request, GigApplication $application, GigBoardService $gigs): JsonResponse
    {
        $validated = $request->validate([
            'rating' => ['required', 'integer', 'between:1,5'],
            'note' => ['nullable', 'string', 'max:280'],
        ]);

        return response()->json([
            'data' => $gigs->rate(
                $application,
                $request->user(),
                (int) $validated['rating'],
                $validated['note'] ?? null,
            ),
        ]);
    }

    public function cancel(Request $request, Gig $gig, GigBoardService $gigs): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:280'],
        ]);

        return response()->json([
            'data' => $gigs->cancel($gig, $request->user(), $validated['reason'] ?? null),
        ]);
    }
}
