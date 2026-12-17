<?php

namespace App\Modules\Legal\Http\Controllers;

use App\Modules\Legal\Models\LegalMatter;
use App\Modules\Legal\Services\LegalService;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Wallet\Services\WalletService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class LegalController extends Controller
{
    public function meta(LegalService $legal): JsonResponse
    {
        return response()->json($legal->meta());
    }

    public function mine(Request $request, LegalService $legal): JsonResponse
    {
        $validated = $request->validate([
            'role' => ['nullable', 'in:all,lawyer,client'],
            'status' => ['nullable', 'string', 'max:20'],
            'kind' => ['nullable', 'string', 'max:32'],
            'q' => ['nullable', 'string', 'max:80'],
            'before_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        return response()->json($legal->myMatters($request->user(), $validated));
    }

    public function store(
        Request $request,
        LegalService $legal,
        WalletService $wallet,
    ): JsonResponse {
        $validated = $request->validate([
            'lawyer_id' => ['required', 'integer', 'min:1'],
            'kind' => ['required', 'string', 'max:32'],
            'title' => ['required', 'string', 'max:160'],
            'summary' => ['nullable', 'string', 'max:4000'],
            'forum' => ['nullable', 'string', 'max:160'],
            'fee' => ['nullable', 'integer', 'min:0'],
        ]);

        $matter = $legal->openMatter($request->user(), $validated);

        return response()->json([
            'matter' => $legal->presentMatter($matter, $request->user()),
            'wallet' => $wallet->summary($request->user()),
        ], 201);
    }

    public function show(
        Request $request,
        LegalMatter $matter,
        LegalService $legal,
    ): JsonResponse {
        $matter = $legal->showMatter($request->user(), $matter);

        return response()->json([
            'matter' => $legal->presentMatter($matter, $request->user()),
        ]);
    }

    public function log(Request $request, LegalMatter $matter, LegalService $legal): JsonResponse
    {
        $validated = $request->validate([
            'kind' => ['required', 'in:note,filing,hearing'],
            'body' => ['required', 'string', 'max:4000'],
            'court' => ['nullable', 'string', 'max:160', 'required_if:kind,hearing'],
            'court_case_number' => ['nullable', 'string', 'max:80'],
            'hearing_at' => ['nullable', 'date', 'required_if:kind,hearing', 'after:now'],
            'appearance' => ['nullable', 'in:in_person,written', 'required_if:kind,hearing'],
        ]);

        $update = $legal->addUpdate($request->user(), $matter, $validated);

        return response()->json([
            'update' => $legal->presentUpdate($update),
            'matter' => $legal->presentMatter($update->matter, $request->user()),
        ], 201);
    }

    public function close(
        Request $request,
        LegalMatter $matter,
        LegalService $legal,
        WalletService $wallet,
    ): JsonResponse {
        $validated = $request->validate([
            'status' => ['required', 'in:settled,judged,closed'],
            'outcome' => ['required', 'string', 'max:4000'],
        ]);

        $closed = $legal->closeMatter($request->user(), $matter, $validated);

        return response()->json([
            'matter' => $legal->presentMatter($closed, $request->user()),
            'wallet' => $wallet->summary($request->user()),
        ]);
    }

    public function withdraw(
        Request $request,
        LegalMatter $matter,
        LegalService $legal,
        WalletService $wallet,
    ): JsonResponse {
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:4000'],
        ]);

        $withdrawn = $legal->withdrawMatter(
            $request->user(),
            $matter,
            isset($validated['reason']) ? (string) $validated['reason'] : null,
        );

        return response()->json([
            'matter' => $legal->presentMatter($withdrawn, $request->user()),
            'wallet' => $wallet->summary($request->user()),
        ]);
    }
}
