<?php

namespace App\Modules\Trade\Http\Controllers;

use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Trade\Http\Resources\TradeSignatureRequestResource;
use App\Modules\Trade\Models\TradeContract;
use App\Modules\Trade\Models\TradeSignatureRequest;
use App\Modules\Trade\Services\ESignatureService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TradeESignatureController extends Controller
{
    public function __construct(private readonly ESignatureService $esign) {}

    public function store(Request $request, TradeContract $contract): JsonResponse
    {
        $validated = $request->validate([
            'provider' => ['required', 'string', 'max:40'],
            'signer_user_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $signature = $this->esign->request(
            $request->user(),
            $contract,
            $validated['provider'],
            $validated['signer_user_id'] ?? null,
        );

        return response()->json([
            'data' => (new TradeSignatureRequestResource($signature))->resolve($request),
        ], 201);
    }

    public function show(Request $request, TradeSignatureRequest $signature): JsonResponse
    {
        $this->esign->assertCanView($request->user(), $signature);

        $signature->load(['contract', 'signerOrg', 'signerUser']);

        return response()->json([
            'data' => (new TradeSignatureRequestResource($signature))->resolve($request),
        ]);
    }

    public function callback(Request $request): JsonResponse
    {
        $signature = $this->esign->handleCallback(
            $request->all(),
            $request->header('X-Trade-Signature'),
            $request->getContent(),
        );

        return response()->json([
            'data' => (new TradeSignatureRequestResource($signature))->resolve($request),
        ]);
    }
}
