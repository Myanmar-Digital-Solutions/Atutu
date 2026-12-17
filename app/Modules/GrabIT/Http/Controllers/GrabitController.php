<?php

declare(strict_types=1);

namespace App\Modules\GrabIT\Http\Controllers;

use App\Modules\GrabIT\Exceptions\GrabFailed;
use App\Modules\GrabIT\Models\GrabitGrab;
use App\Modules\GrabIT\Models\GrabitLink;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Users\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The plumbing every GrabIT endpoint shares: whose row this is, and what a failure
 * is allowed to say.
 *
 * A `GrabFailed` carries a machine reason the client paints with, so it is turned
 * into a body rather than allowed to become a 500 — `ApiEnvelope` then dresses it
 * in the platform's error shape and keeps `hint`/`retryable` as details. Anything
 * else a controller raises (a validation error, a 404) is left to the platform's
 * own renderer, because those already mean the same thing everywhere.
 */
abstract class GrabitController extends Controller
{
    protected function user(Request $request): User
    {
        $user = $request->user();

        abort_unless($user instanceof User, 401, 'Unauthenticated.');

        return $user;
    }

    /**
     * A paste this member made. Somebody else's link is not a 403 — a 404 is the
     * only answer that does not confirm the row exists.
     */
    protected function link(User $user, int $linkId): GrabitLink
    {
        $link = GrabitLink::query()->ownedBy((int) $user->getKey())->find($linkId);

        abort_if($link === null, 404, 'That link is not in your history.');

        return $link;
    }

    protected function grab(User $user, int $grabId): GrabitGrab
    {
        $grab = GrabitGrab::query()
            ->ownedBy((int) $user->getKey())
            ->with('link')
            ->find($grabId);

        abort_if($grab === null, 404, 'That download is not in your queue.');

        return $grab;
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    protected function failure(GrabFailed $e, array $extra = []): JsonResponse
    {
        return response()->json([
            'message' => $e->getMessage(),
            'code' => $e->reason,
            'hint' => $e->hint !== '' ? $e->hint : null,
            'retryable' => $e->retryable,
        ] + $extra, $e->status >= 400 && $e->status < 600 ? $e->status : 422);
    }
}
