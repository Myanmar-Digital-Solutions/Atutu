<?php

namespace App\Modules\Suite\Http\Middleware;

use App\Modules\Suite\Support\SuitePortal;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Resolves the workspace a public address names and checks that it let this
 * door open.
 *
 * A public request has no seat, so there is nothing to authorize against: the
 * route's slug and the workspace's own switch are the whole credential, which is
 * why both a missing workspace and a closed door return 404 rather than one
 * being a 403. Nothing below this middleware trusts a tenant id in a payload.
 */
class EnsureSuitePortal
{
    public function handle(Request $request, Closure $next, string $app): Response
    {
        $workspace = SuitePortal::find((string) $request->route('workspace'));

        abort_if($workspace === null, 404, 'No such workspace.');
        abort_unless(SuitePortal::isOpen($workspace, $app), 404, 'This workspace does not answer the public.');

        $request->attributes->set(SuitePortal::ATTRIBUTE, $workspace);

        return $next($request);
    }
}
