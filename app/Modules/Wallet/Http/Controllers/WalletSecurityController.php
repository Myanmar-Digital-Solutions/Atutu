<?php

namespace App\Modules\Wallet\Http\Controllers;

use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Wallet\Services\WalletSecurityService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class WalletSecurityController extends Controller
{
    public function show(Request $request, WalletSecurityService $security): JsonResponse
    {
        return response()->json($security->status($request->user()));
    }

    public function store(Request $request, WalletSecurityService $security): JsonResponse
    {
        $validated = $request->validate([
            'pin' => ['required', 'digits_between:4,6'],
            'current_pin' => ['nullable', 'digits_between:4,6'],
        ]);

        $user = $request->user();

        if ($user->hasWalletPin()) {
            $security->changePin($user, (string) ($validated['current_pin'] ?? ''), $validated['pin']);
        } else {
            $security->setPin($user, $validated['pin']);
        }

        return response()->json($security->status($user->refresh()));
    }

    public function destroy(Request $request, WalletSecurityService $security): JsonResponse
    {
        $validated = $request->validate([
            'pin' => ['required', 'digits_between:4,6'],
        ]);

        $user = $request->user();
        $security->removePin($user, $validated['pin']);

        return response()->json($security->status($user->refresh()));
    }
}
