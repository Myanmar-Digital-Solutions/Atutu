<?php

namespace App\Modules\Mingalarpar\Http\Controllers;

use App\Modules\Mingalarpar\Http\Resources\MingalarparPartnerResource;
use App\Modules\Mingalarpar\Http\Resources\MingalarparRedemptionResource;
use App\Modules\Mingalarpar\Models\MingalarparRedemption;
use App\Modules\Mingalarpar\Services\MingalarparService;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MingalarparPartnerController extends Controller
{
    public function summary(Request $request, MingalarparService $service): JsonResponse
    {
        $partner = $service->partnerFor($request->user(), $this->businessId($request));
        $data = $service->partnerSummary($partner);

        return response()->json([
            'data' => [
                'partner' => (new MingalarparPartnerResource($data['partner']))->resolve($request),
                'stats' => $data['stats'],
                'recent' => $data['recent']
                    ->map(fn ($redemption) => (new MingalarparRedemptionResource($redemption))->resolve($request))
                    ->values()
                    ->all(),
            ],
        ]);
    }

    public function quote(Request $request, MingalarparService $service): JsonResponse
    {
        $validated = $request->validate([
            'token' => ['required', 'string', 'max:2048'],
            'bill_amount' => ['required', 'integer', 'min:'.(int) config('mingalarpar.min_bill', 1), 'max:'.(int) config('mingalarpar.max_bill', 100000000)],
            'business_id' => ['nullable', 'integer', 'exists:businesses,id'],
        ]);

        return response()->json([
            'data' => $service->quote(
                $request->user(),
                $validated['token'],
                (int) $validated['bill_amount'],
                $this->businessId($request),
            ),
        ]);
    }

    public function redeem(Request $request, MingalarparService $service): JsonResponse
    {
        $validated = $request->validate([
            'token' => ['required', 'string', 'max:2048'],
            'bill_amount' => ['required', 'integer', 'min:'.(int) config('mingalarpar.min_bill', 1), 'max:'.(int) config('mingalarpar.max_bill', 100000000)],
            'note' => ['nullable', 'string', 'max:255'],
            'business_id' => ['nullable', 'integer', 'exists:businesses,id'],
        ]);

        $redemption = $service->redeem(
            $request->user(),
            $validated['token'],
            (int) $validated['bill_amount'],
            $validated['note'] ?? null,
            $this->businessId($request),
        );

        return response()->json([
            'data' => (new MingalarparRedemptionResource($redemption))->resolve($request),
        ], 201);
    }

    public function redemptions(Request $request, MingalarparService $service): JsonResponse
    {
        $validated = $request->validate([
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $partner = $service->partnerFor($request->user(), $this->businessId($request));

        return response()->json([
            'data' => $service->partnerRedemptions($partner, (int) ($validated['limit'] ?? 30))
                ->map(fn ($redemption) => (new MingalarparRedemptionResource($redemption))->resolve($request))
                ->values()
                ->all(),
        ]);
    }

    public function void(
        Request $request,
        MingalarparRedemption $redemption,
        MingalarparService $service,
    ): JsonResponse {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:255'],
            'business_id' => ['nullable', 'integer', 'exists:businesses,id'],
        ]);

        $redemption = $service->voidRedemption(
            $request->user(),
            $redemption,
            $validated['reason'],
            $this->businessId($request),
        );

        return response()->json([
            'data' => (new MingalarparRedemptionResource($redemption))->resolve($request),
        ]);
    }

    private function businessId(Request $request): ?int
    {
        $value = $request->input('business_id', $request->query('business_id'));

        if ($value === null || $value === '') {
            return null;
        }

        $id = (int) $value;

        return $id > 0 ? $id : null;
    }
}
