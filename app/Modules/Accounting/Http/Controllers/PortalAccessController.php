<?php

namespace App\Modules\Accounting\Http\Controllers;

use App\Modules\Accounting\Models\Party;
use App\Modules\Accounting\Models\PortalLink;
use App\Modules\Accounting\Services\PortalService;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Suite\Models\SuiteWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The customer's side of the portal: no login, and nothing to log in to.
 *
 * The key is the whole capability. It names one contact in one workspace, it
 * carries read rights over that contact's own documents, and it expires — which
 * is why every route here answers 404 for a dead link instead of explaining
 * which of the three ways to be dead it was.
 *
 * It arrives as a query parameter, not a path segment, because the API request
 * logger writes `$request->path()` and a link credential has no business
 * appearing in a log file.
 */
class PortalAccessController extends Controller
{
    public function home(Request $request, PortalService $portal): JsonResponse
    {
        [$link, $workspace] = $this->open($request, $portal);

        $home = $portal->home($workspace, $link);

        if (! $link->sees(PortalLink::SCOPE_DOCUMENTS)) {
            $home['documents'] = [];
        }

        return response()->json($home);
    }

    public function documents(Request $request, PortalService $portal): JsonResponse
    {
        [$link, $workspace] = $this->open($request, $portal);

        abort_unless($link->sees(PortalLink::SCOPE_DOCUMENTS), 404, 'This link does not open documents.');

        $party = $this->party($workspace, $link);

        return response()->json([
            'party' => ['name' => $party->name, 'company' => $party->company],
            'currency' => $this->currency($workspace),
            'documents' => $portal->documents($workspace, $party),
        ]);
    }

    public function statement(Request $request, PortalService $portal): JsonResponse
    {
        [$link, $workspace] = $this->open($request, $portal);

        abort_unless($link->sees(PortalLink::SCOPE_STATEMENT), 404, 'This link does not open a statement.');

        $party = $this->party($workspace, $link);

        return response()->json([
            'party' => ['name' => $party->name, 'company' => $party->company],
            'currency' => $this->currency($workspace),
            'statement' => $portal->statement($workspace, $party, $portal->documents($workspace, $party)),
        ]);
    }

    /**
     * @return array{0: PortalLink, 1: SuiteWorkspace}
     */
    private function open(Request $request, PortalService $portal): array
    {
        $link = $portal->resolve((string) $request->query('key', ''));

        abort_if($link === null, 404, 'This link is closed or has expired.');

        $workspace = SuiteWorkspace::query()->active()->find($link->workspace_id);

        abort_if($workspace === null, 404, 'This link is closed or has expired.');

        return [$link, $workspace];
    }

    private function party(SuiteWorkspace $workspace, PortalLink $link): Party
    {
        $party = Party::query()->where('workspace_id', $workspace->id)->find($link->party_id);

        abort_if($party === null, 404, 'This link is closed or has expired.');

        return $party;
    }

    private function currency(SuiteWorkspace $workspace): string
    {
        return $workspace->currencyCode();
    }
}
