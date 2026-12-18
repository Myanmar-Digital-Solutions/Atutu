<?php

namespace App\Modules\Calendar\Http\Middleware;

use App\Modules\Suite\Services\WorkspaceService;
use App\Modules\Suite\Support\SuiteContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The seat a calendar read is answered for, when the caller happens to hold one.
 *
 * `suite.workspace` is the strict gate: no seat, 401. The calendar cannot use it because a
 * calendar has to answer a person who has never opened a workspace — the almanac is
 * arithmetic, and their own entries and deliveries exist without a tenant — so this asks
 * the same service the same way and stays quiet when nothing is held. What it never does is
 * invent a tenant: the requested id is matched against the caller's own seats, and one they
 * do not hold simply leaves the request outside every workspace rather than falling back to
 * another seat's data.
 *
 * A suspended workspace stays out too. Its records are frozen behind the operator's lock,
 * and a calendar that folded them back in through a read-only surface would reopen the door.
 */
final class ResolveCalendarSeat
{
    public function __construct(
        private readonly WorkspaceService $workspaces,
        private readonly SuiteContext $context,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user !== null && ! $this->context->has()) {
            $seat = $this->workspaces->resolve($user, $this->requestedId($request));

            if ($seat !== null && ! $seat[0]->isSuspended()) {
                $this->context->set($seat[0], $seat[1]);
            }
        }

        return $next($request);
    }

    /** The tenant the caller named, still only ever honoured if they hold a seat in it. */
    private function requestedId(Request $request): ?int
    {
        $header = $request->header('X-Atutu-Workspace');
        $value = is_numeric($header) ? (int) $header : $request->integer('workspace_id');

        return $value > 0 ? $value : null;
    }
}
