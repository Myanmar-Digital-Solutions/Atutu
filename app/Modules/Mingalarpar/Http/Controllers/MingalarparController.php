<?php

namespace App\Modules\Mingalarpar\Http\Controllers;

use App\Modules\Mingalarpar\Http\Resources\MingalarparCardResource;
use App\Modules\Mingalarpar\Http\Resources\MingalarparOfferResource;
use App\Modules\Mingalarpar\Http\Resources\MingalarparPartnerResource;
use App\Modules\Mingalarpar\Http\Resources\MingalarparRedemptionResource;
use App\Modules\Mingalarpar\Models\MingalarparCard;
use App\Modules\Mingalarpar\Models\MingalarparOffer;
use App\Modules\Mingalarpar\Services\MingalarparService;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MingalarparController extends Controller
{
    public function overview(Request $request, MingalarparService $service): JsonResponse
    {
        $data = $service->overview($request->user());

        return response()->json([
            'data' => [
                'cards' => $data['cards']
                    ->map(fn (MingalarparCard $card) => (new MingalarparCardResource($card))->resolve($request))
                    ->values()
                    ->all(),
                'benefit' => $data['benefit'],
                'offers' => $data['offers']
                    ->map(fn (MingalarparOffer $offer) => (new MingalarparOfferResource($offer))->resolve($request))
                    ->values()
                    ->all(),
                'partner' => $data['partner'] === null
                    ? null
                    : (new MingalarparPartnerResource($data['partner']))->resolve($request),
                'stats' => $data['stats'],
                'usage' => $data['usage'],
                'recent_redemptions' => $data['recent_redemptions']
                    ->map(fn ($redemption) => (new MingalarparRedemptionResource($redemption))->resolve($request))
                    ->values()
                    ->all(),
            ],
        ]);
    }

    public function offers(Request $request, MingalarparService $service): JsonResponse
    {
        return response()->json([
            'data' => $service->availableOffers($request->user())
                ->map(fn (MingalarparOffer $offer) => (new MingalarparOfferResource($offer))->resolve($request))
                ->values()
                ->all(),
        ]);
    }

    public function purchase(Request $request, MingalarparService $service): JsonResponse
    {
        $validated = $request->validate([
            'offer_id' => ['required', 'integer', 'exists:mingalarpar_offers,id'],
            'use_wallet' => ['nullable', 'boolean'],
        ]);

        $offer = MingalarparOffer::query()->findOrFail($validated['offer_id']);
        $card = $service->purchase(
            $request->user(),
            $offer,
            ($validated['use_wallet'] ?? true) === true,
        );

        return response()->json($this->cardResource($request, $card), 201);
    }

    public function renew(Request $request, MingalarparCard $card, MingalarparService $service): JsonResponse
    {
        $card = $service->renew($request->user(), $card);

        return response()->json($this->cardResource($request, $card));
    }

    public function cancel(Request $request, MingalarparCard $card, MingalarparService $service): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $card = $service->cancel($request->user(), $card, $validated['reason'] ?? null);

        return response()->json($this->cardResource($request, $card));
    }

    public function qr(Request $request, MingalarparCard $card, MingalarparService $service): JsonResponse
    {
        $data = $service->qrToken($request->user(), $card);

        return response()->json([
            'data' => [
                'token' => $data['token'],
                'expires_at' => $data['expires_at'],
                'ttl' => $data['ttl'],
                'card' => (new MingalarparCardResource($data['card']))->resolve($request),
            ],
        ]);
    }

    public function partners(Request $request, MingalarparService $service): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'category' => ['nullable', 'string', 'max:40'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        return response()->json([
            'data' => $service->partners(
                $validated['q'] ?? null,
                $validated['category'] ?? null,
                (int) ($validated['limit'] ?? 50),
            )
                ->map(fn ($partner) => (new MingalarparPartnerResource($partner))->resolve($request))
                ->values()
                ->all(),
        ]);
    }

    public function redemptions(Request $request, MingalarparService $service): JsonResponse
    {
        $validated = $request->validate([
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        return response()->json([
            'data' => $service->redemptionsFor($request->user(), (int) ($validated['limit'] ?? 30))
                ->map(fn ($redemption) => (new MingalarparRedemptionResource($redemption))->resolve($request))
                ->values()
                ->all(),
        ]);
    }

    private function cardResource(Request $request, MingalarparCard $card): array
    {
        $card->loadMissing(['tier', 'offer']);
        $card->offer?->loadCount('cards');

        return [
            'data' => (new MingalarparCardResource($card))->resolve($request),
        ];
    }
}
