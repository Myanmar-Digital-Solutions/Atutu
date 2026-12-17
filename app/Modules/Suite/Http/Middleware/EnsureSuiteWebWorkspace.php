<?php

namespace App\Modules\Suite\Http\Middleware;

use App\Modules\Suite\Services\WorkspaceService;
use App\Modules\Suite\Support\SuiteAccess;
use App\Modules\Suite\Support\SuiteApps;
use App\Modules\Suite\Support\SuiteAvailability;
use App\Modules\Suite\Support\SuiteContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Locks a browser request onto one workspace, the same way
 * EnsureSuiteWorkspace does for the API.
 *
 * The two exist apart because the suite API is reached with a mobile-ability
 * token while these screens are reached with a signed-in session; the tenant,
 * the entitlement and the role floor are decided by the same services either
 * way, so a screen can never show what the API would refuse.
 *
 * The chosen workspace is remembered per session, and a seat held somewhere
 * else is answered the same as a workspace that does not exist — the suite
 * never confirms a tenant it will not open.
 */
class EnsureSuiteWebWorkspace
{
    public const SESSION_KEY = 'suite_workspace_id';

    public function __construct(
        private readonly WorkspaceService $workspaces,
        private readonly SuiteContext $context,
        private readonly SuiteAvailability $availability,
    ) {}

    public function handle(Request $request, Closure $next, string $app = ''): Response
    {
        $user = Auth::user();

        if ($user === null) {
            // `login` is registered by three portals and the last one wins the
            // name, so the suite asks for the seller sign-in by its own name
            // rather than landing a shop owner on the admin console.
            return redirect()->route('merchant.login');
        }

        $fromLink = $this->linkedId($request);
        $requested = $fromLink ?? $this->rememberedId();

        $resolved = $this->workspaces->resolve($user, $requested);

        if ($resolved === null && $fromLink === null && $requested !== null) {
            // A remembered pointer is only a preference. When it names a
            // workspace this seat has since lost, keeping it would strand the
            // person outside their own launcher, so it is dropped and the best
            // seat they still hold is used. An id they clicked stays refused.
            session()->forget(self::SESSION_KEY);

            $resolved = $this->workspaces->resolve($user, null);
        }

        if ($resolved === null) {
            // Nobody has opened a workspace for this person yet. Sending them to
            // the create screen is the honest answer; pretending an empty tenant
            // exists would hide the one step they still have to take. A refusal
            // for an id they asked for goes back to the launcher instead, and
            // never to create — that person already has a tenant to return to.
            return $this->workspaces->resolve($user, null) === null
                ? redirect()->route('suite.create')
                : redirect()->route('suite.home');
        }

        [$workspace, $member] = $resolved;

        if ($workspace->isSuspended()) {
            // Refused here rather than bounced to the launcher: every suite screen,
            // the launcher included, sits behind this gate, so a redirect would
            // circle back to the same refusal. The API gate refuses it the same way.
            abort(403, 'This workspace is suspended by Atutu, so its suite apps are closed. Its seats, records and plan are untouched — contact Atutu to have it reopened.');
        }

        session()->put(self::SESSION_KEY, (int) $workspace->id);

        $this->context->set($workspace, $member);

        if ($app === '') {
            // Every app-scoped screen carries {app} in its own path, so the gate
            // reads it from the route rather than from a second argument that a
            // future route could forget to pass.
            $app = (string) $request->route('app');
        }

        if ($app !== '') {
            if (! SuiteApps::has($app)) {
                abort(404, 'Unknown suite application ['.$app.'].');
            }

            $state = $this->availability->state($workspace, $app);

            if (! $state['open']) {
                $name = SuiteApps::name($app);

                $reason = match ($state['locked_reason']) {
                    // The plan is the only thing that opens an app, so the way back
                    // in is the bill page rather than a role an owner could hand out.
                    SuiteAvailability::LOCKED_UNSUBSCRIBED => $name
                        .' needs a paid Business Suite plan. Choose one from Plans and billing.',
                    SuiteAvailability::LOCKED_PLAN => $name.' is not part of this workspace’s plan.',
                    default => $name.' is switched off. An owner or admin can open it from the launcher.',
                };

                return redirect()->route('suite.home')->with('suite_notice', $reason);
            }

            SuiteAccess::gate($member, $app, SuiteAccess::ACTION_READ);
        }

        return $next($request);
    }

    /**
     * The switcher links `?workspace=`, which wins over the remembered seat so a
     * person holding two of them can actually move between the two.
     */
    private function linkedId(Request $request): ?int
    {
        $fromQuery = $request->integer('workspace');

        return $fromQuery > 0 ? $fromQuery : null;
    }

    private function rememberedId(): ?int
    {
        $remembered = session(self::SESSION_KEY);

        return is_numeric($remembered) && (int) $remembered > 0 ? (int) $remembered : null;
    }
}
