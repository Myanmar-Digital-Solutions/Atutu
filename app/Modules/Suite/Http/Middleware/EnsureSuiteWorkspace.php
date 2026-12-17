<?php

namespace App\Modules\Suite\Http\Middleware;

use App\Modules\Suite\Services\WorkspaceService;
use App\Modules\Suite\Support\SuiteAccess;
use App\Modules\Suite\Support\SuiteApps;
use App\Modules\Suite\Support\SuiteAvailability;
use App\Modules\Suite\Support\SuiteContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Locks a suite request onto one workspace and, when the route names its app,
 * onto the role the caller holds inside it.
 *
 * The tenant is taken from the X-Atutu-Workspace header or a `workspace_id`
 * parameter only after it is matched against the caller's seats, so a hand-edited
 * id returns 403 instead of somebody else's data.
 *
 * A named app is cleared on two floors before the seat's role is asked: the app
 * must be one this workspace can open at all (enabled and paid for), then the
 * caller must hold the role the read needs.
 */
class EnsureSuiteWorkspace
{
    public function __construct(
        private readonly WorkspaceService $workspaces,
        private readonly SuiteContext $context,
        private readonly SuiteAvailability $availability,
    ) {}

    public function handle(Request $request, Closure $next, string $app = ''): Response
    {
        $user = $request->user();

        abort_if($user === null, 401, 'Sign in to open your workspace.');

        $requested = $this->requestedId($request);

        if ($requested === null && $request->filled('workspace_id')) {
            throw ValidationException::withMessages([
                'workspace_id' => ['That is not a workspace id.'],
            ]);
        }

        $resolved = $this->workspaces->resolve($user, $requested);

        abort_if($resolved === null, 403, 'You do not hold a seat in that workspace. Create one or ask an admin to invite you.');

        [$workspace, $member] = $resolved;

        // A suspension is the platform's lock-out of one tenant, written from the
        // operator console. It is checked before the app and the role because it
        // outvotes both: no seat of a locked workspace opens anything, whatever
        // plan it is on or whatever the person may normally do there.
        abort_if($workspace->isSuspended(), 403, 'This workspace is suspended by Atutu, so its suite apps are closed. Its seats, records and plan are untouched — contact Atutu to have it reopened.');

        $this->context->set($workspace, $member);

        if ($app !== '') {
            if (! SuiteApps::has($app)) {
                abort(404, 'Unknown suite application ['.$app.'].');
            }

            $this->availability->gate($workspace, $app);

            SuiteAccess::gate($member, $app, SuiteAccess::ACTION_READ);
        }

        return $next($request);
    }

    private function requestedId(Request $request): ?int
    {
        $header = $request->header('X-Atutu-Workspace');
        $value = is_numeric($header) ? (int) $header : $request->integer('workspace_id');

        return $value > 0 ? $value : null;
    }
}
