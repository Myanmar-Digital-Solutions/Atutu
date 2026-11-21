<?php

namespace App\Modules\Accounting\Http\Controllers;

use App\Modules\Accounting\Models\Party;
use App\Modules\Accounting\Models\PortalLink;
use App\Modules\Accounting\Services\PortalService;
use App\Modules\Accounting\Support\BooksPayload;
use App\Modules\Suite\Support\SuiteAccess;
use App\Modules\Suite\Support\SuiteContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The merchant's side of the customer portal: who has a link, and how to stop one.
 *
 * A link's address is never stored where it can be read back, so this API shows
 * everything about a link except the only part that would let somebody use it.
 * That part is handed over once, in the response that minted it.
 */
class PortalController extends AccountingController
{
    public function index(Request $request, SuiteContext $context): JsonResponse
    {
        $workspace = $this->authorize($context, SuiteAccess::ACTION_READ);
        $validated = $request->validate([
            'party_id' => ['nullable', 'integer'],
            'live' => ['nullable', 'boolean'],
        ]);

        $links = PortalLink::query()
            ->with('party')
            ->where('workspace_id', $workspace->id)
            ->when($validated['party_id'] ?? null, fn ($q, $id) => $q->where('party_id', (int) $id))
            ->when($request->has('live'), static fn ($q) => $request->boolean('live')
                ? $q->whereNull('revoked_at')->where(
                    static fn ($s) => $s->whereNull('expires_at')->orWhere('expires_at', '>', now()),
                )
                : $q->where(fn ($s) => $s->whereNotNull('revoked_at')->orWhere('expires_at', '<=', now())))
            ->latest('id')
            ->get();

        return response()->json([
            'data' => $links->map(static fn (PortalLink $link): array => BooksPayload::portalLink($link))->all(),
            'meta' => [
                'total' => $links->count(),
                'live' => $links->filter(static fn (PortalLink $link): bool => $link->isLive())->count(),
                'scopes' => PortalLink::SCOPES,
            ],
        ]);
    }

    public function issue(Request $request, SuiteContext $context, PortalService $portal): JsonResponse
    {
        $workspace = $this->authorize($context);
        $validated = $request->validate([
            'party_id' => ['required', 'integer'],
            'label' => ['nullable', 'string', 'max:120'],
            'scopes' => ['nullable', 'array', 'min:1', 'max:2'],
            'scopes.*' => ['string', 'in:'.implode(',', PortalLink::SCOPES)],
            'valid_days' => ['nullable', 'integer', 'min:1', 'max:3650'],
        ]);

        $issued = $portal->issue($workspace, $context->member(), $validated);

        return response()->json([
            'link' => BooksPayload::portalLink($issued['link']->load('party')),
            // The clear token and the address are shown once, here and only here.
            'token' => $issued['token'],
            'url' => $issued['url'],
            'party' => BooksPayload::party($issued['link']->party),
        ], 201);
    }

    public function revoke(
        SuiteContext $context,
        PortalService $portal,
        int $link,
    ): JsonResponse {
        $workspace = $this->authorize($context);
        $row = $this->find($context, PortalLink::class, $link, 'No such portal link in this workspace.');
        $party = Party::query()->where('workspace_id', $workspace->id)->find($row->party_id);

        abort_if($party === null, 404, 'The contact this link was issued for no longer exists.');

        return response()->json([
            'link' => BooksPayload::portalLink($portal->revoke($workspace, $row, $context->member())),
        ]);
    }
}
