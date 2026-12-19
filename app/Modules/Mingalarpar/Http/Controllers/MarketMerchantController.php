<?php

namespace App\Modules\Mingalarpar\Http\Controllers;

use App\Modules\Mingalarpar\Http\Resources\MarketLocationResource;
use App\Modules\Mingalarpar\Http\Resources\MarketMerchantResource;
use App\Modules\Mingalarpar\Http\Resources\MarketOfferResource;
use App\Modules\Mingalarpar\Http\Resources\MarketRedemptionResource;
use App\Modules\Mingalarpar\Models\MarketLocation;
use App\Modules\Mingalarpar\Models\MarketOffer;
use App\Modules\Mingalarpar\Models\MarketRedemption;
use App\Modules\Mingalarpar\Services\MarketMerchantService;
use App\Modules\Mingalarpar\Services\MarketRedemptionService;
use App\Modules\Mingalarpar\Support\MarketBillProofStorage;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class MarketMerchantController extends Controller
{
    public function applicationStatus(Request $request, MarketMerchantService $merchants): JsonResponse
    {
        $status = $merchants->applicationStatus($request->user());
        $merchant = $status['merchant'];

        return response()->json([
            'data' => [
                ...$status,
                'merchant' => $merchant === null
                    ? null
                    : (new MarketMerchantResource($merchant))->resolve($request),
            ],
        ]);
    }

    public function apply(Request $request, MarketMerchantService $merchants): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'description' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'logo_url' => ['sometimes', 'nullable', 'url', 'max:500'],
            'cover_url' => ['sometimes', 'nullable', 'url', 'max:500'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:30'],
            'email' => ['sometimes', 'nullable', 'email', 'max:190'],
            'website' => ['sometimes', 'nullable', 'url', 'max:255'],
        ]);

        $merchant = $merchants->apply($request->user(), $validated);

        return response()->json([
            'data' => (new MarketMerchantResource($merchant))->resolve($request),
        ], $merchant->wasRecentlyCreated ? 201 : 200);
    }

    public function profile(Request $request, MarketMerchantService $merchants): JsonResponse
    {
        $merchant = $merchants->merchantFor($request->user());
        $merchant->load(['locations' => fn ($query) => $query->active()->with('hours')])
            ->loadCount(['offers', 'locations']);

        return response()->json([
            'data' => (new MarketMerchantResource($merchant))->resolve($request),
        ]);
    }

    public function updateProfile(Request $request, MarketMerchantService $merchants): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:160'],
            'description' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'logo_url' => ['sometimes', 'nullable', 'url', 'max:500'],
            'cover_url' => ['sometimes', 'nullable', 'url', 'max:500'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:30'],
            'email' => ['sometimes', 'nullable', 'email', 'max:190'],
            'website' => ['sometimes', 'nullable', 'url', 'max:255'],
        ]);

        $merchant = $merchants->updateProfile($request->user(), $validated);

        return response()->json([
            'data' => (new MarketMerchantResource($merchant))->resolve($request),
        ]);
    }

    public function locations(Request $request, MarketMerchantService $merchants): JsonResponse
    {
        return response()->json([
            'data' => $merchants->locations($request->user())
                ->map(fn (MarketLocation $location) => (new MarketLocationResource($location))->resolve($request))
                ->values()
                ->all(),
        ]);
    }

    public function storeLocation(Request $request, MarketMerchantService $merchants): JsonResponse
    {
        $validated = $this->validateLocation($request);
        $location = $merchants->createLocation($request->user(), $validated);

        return response()->json([
            'data' => (new MarketLocationResource($location))->resolve($request),
        ], 201);
    }

    public function updateLocation(
        Request $request,
        MarketLocation $location,
        MarketMerchantService $merchants,
    ): JsonResponse {
        $merchants->locationFor($request->user(), $location);

        $validated = $this->validateLocation($request, true);
        $location = $merchants->updateLocation($request->user(), $location, $validated);

        return response()->json([
            'data' => (new MarketLocationResource($location))->resolve($request),
        ]);
    }

    public function destroyLocation(
        Request $request,
        MarketLocation $location,
        MarketMerchantService $merchants,
    ): JsonResponse {
        $merchants->deleteLocation($request->user(), $location);

        return response()->json([
            'data' => ['id' => $location->id, 'deleted' => true],
        ]);
    }

    public function offers(Request $request, MarketMerchantService $merchants): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['nullable', Rule::in(MarketOffer::STATUSES)],
            'q' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $paginator = $merchants->offers($request->user(), $validated);

        return response()->json([
            'data' => collect($paginator->items())
                ->map(fn (MarketOffer $offer) => (new MarketOfferResource($offer))->resolve($request))
                ->values()
                ->all(),
            'meta' => $this->paginationMeta($paginator),
        ]);
    }

    public function showOffer(
        Request $request,
        MarketOffer $offer,
        MarketMerchantService $merchants,
    ): JsonResponse {
        $offer = $merchants->offerFor($request->user(), $offer);

        return response()->json([
            'data' => (new MarketOfferResource($offer))->resolve($request),
        ]);
    }

    public function storeOffer(Request $request, MarketMerchantService $merchants): JsonResponse
    {
        $validated = $this->validateOffer($request);
        $this->assertCreateDiscount($validated);
        $this->assertOfferDates($validated);

        $offer = $merchants->createOffer(
            $request->user(),
            $validated,
            $validated['media'] ?? null,
            $validated['location_ids'] ?? null,
        );

        return response()->json([
            'data' => (new MarketOfferResource($offer))->resolve($request),
        ], 201);
    }

    public function updateOffer(
        Request $request,
        MarketOffer $offer,
        MarketMerchantService $merchants,
    ): JsonResponse {
        $merchants->offerFor($request->user(), $offer);

        $validated = $this->validateOffer($request, true);
        $this->assertPercentValue($offer, $validated);
        $this->assertOfferDates($validated, $offer);

        $offer = $merchants->updateOffer(
            $request->user(),
            $offer,
            $validated,
            array_key_exists('media', $validated) ? $validated['media'] : null,
            array_key_exists('location_ids', $validated) ? $validated['location_ids'] : null,
        );

        return response()->json([
            'data' => (new MarketOfferResource($offer))->resolve($request),
        ]);
    }

    public function destroyOffer(
        Request $request,
        MarketOffer $offer,
        MarketMerchantService $merchants,
    ): JsonResponse {
        $offer = $merchants->deleteOffer($request->user(), $offer);

        return response()->json([
            'data' => (new MarketOfferResource($offer))->resolve($request),
        ]);
    }

    public function submitOffer(
        Request $request,
        MarketOffer $offer,
        MarketMerchantService $merchants,
    ): JsonResponse {
        $offer = $merchants->submitOffer($request->user(), $offer);

        return response()->json([
            'data' => (new MarketOfferResource($offer))->resolve($request),
        ]);
    }

    public function redemptions(Request $request, MarketMerchantService $merchants): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['nullable', Rule::in(MarketRedemption::STATUSES)],
            'offer_id' => ['nullable', 'integer', 'min:1'],
            'q' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $paginator = $merchants->redemptions($request->user(), $validated);

        return response()->json([
            'data' => collect($paginator->items())
                ->map(fn (MarketRedemption $redemption) => (new MarketRedemptionResource($redemption))->resolve($request))
                ->values()
                ->all(),
            'meta' => $this->paginationMeta($paginator),
        ]);
    }

    public function validateCoupon(
        Request $request,
        MarketRedemptionService $redemptions,
    ): JsonResponse {
        $validated = $request->validate([
            'code' => ['required', 'string', 'max:64'],
            'token' => ['nullable', 'string', 'max:128'],
        ]);

        $redemption = $redemptions->validateCoupon(
            $request->user(),
            (string) $validated['code'],
            $validated['token'] ?? null,
        );

        return response()->json([
            'data' => (new MarketRedemptionResource($redemption))->resolve($request),
        ]);
    }

    public function completeRedemption(
        Request $request,
        string $reference,
        MarketRedemptionService $redemptions,
        MarketBillProofStorage $proofs,
    ): JsonResponse {
        $validated = $request->validate([
            'bill_amount' => ['required', 'integer', 'min:'.(int) config('mingalarpar.min_bill', 1), 'max:'.(int) config('mingalarpar.max_bill', 100000000)],
            'discount_amount' => ['nullable', 'integer', 'min:0'],
            'bill_proof' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
        ]);

        $redemption = $redemptions->resolveForMerchant($request->user(), $reference);
        $previousProof = $redemption->bill_proof_path;
        $proofPath = $proofs->store($request->file('bill_proof'), $redemption);

        try {
            $result = $redemptions->complete(
                $request->user(),
                $redemption,
                (int) $validated['bill_amount'],
                isset($validated['discount_amount']) ? (int) $validated['discount_amount'] : null,
                $proofPath,
            );
        } catch (\Throwable $exception) {
            $proofs->delete($proofPath);

            throw $exception;
        }

        if ($previousProof !== null && $previousProof !== $proofPath) {
            $proofs->delete($previousProof);
        }

        return response()->json([
            'data' => [
                'redemption' => (new MarketRedemptionResource($result['redemption']))->resolve($request),
                'savings' => $result['savings'],
                'pending_savings' => $result['pending_savings'],
            ],
        ]);
    }

    public function voidRedemption(
        Request $request,
        string $reference,
        MarketRedemptionService $redemptions,
    ): JsonResponse {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:255'],
        ]);

        $redemption = MarketRedemption::query()->where('reference', $reference)->firstOrFail();
        $redemption = $redemptions->void($request->user(), $redemption, (string) $validated['reason']);

        return response()->json([
            'data' => (new MarketRedemptionResource($redemption))->resolve($request),
        ]);
    }

    public function stats(Request $request, MarketMerchantService $merchants): JsonResponse
    {
        $data = $merchants->stats($request->user());

        return response()->json([
            'data' => [
                'merchant' => (new MarketMerchantResource($data['merchant']))->resolve($request),
                'offers' => $data['offers'],
                'redemptions' => $data['redemptions'],
                'savings' => $data['savings'],
                'daily' => $data['daily'],
                'top_offers' => $data['top_offers'],
            ],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function validateLocation(Request $request, bool $partial = false): array
    {
        $required = $partial ? 'sometimes' : 'required';

        return $request->validate([
            'name' => [$required, 'string', 'max:120'],
            'address' => ['sometimes', 'nullable', 'string', 'max:255'],
            'city' => ['sometimes', 'nullable', 'string', 'max:100'],
            'township' => ['sometimes', 'nullable', 'string', 'max:100'],
            'latitude' => ['sometimes', 'nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['sometimes', 'nullable', 'numeric', 'between:-180,180'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:30'],
            'is_primary' => ['sometimes', 'boolean'],
            'status' => ['sometimes', Rule::in([MarketLocation::STATUS_ACTIVE, MarketLocation::STATUS_INACTIVE])],
            'hours' => ['sometimes', 'array', 'max:7'],
            'hours.*.day_of_week' => ['required_with:hours', 'integer', 'between:0,6', 'distinct'],
            'hours.*.opens_at' => ['nullable', 'date_format:H:i'],
            'hours.*.closes_at' => ['nullable', 'date_format:H:i'],
            'hours.*.is_closed' => ['sometimes', 'boolean'],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function validateOffer(Request $request, bool $partial = false): array
    {
        $required = $partial ? 'sometimes' : 'required';

        return $request->validate([
            'title' => [$required, 'string', 'max:160'],
            'slug' => ['sometimes', 'nullable', 'string', 'max:180'],
            'category_id' => ['sometimes', 'nullable', 'integer', 'exists:mingalarpar_market_categories,id'],
            'description' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'terms' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'discount_type' => [$required, Rule::in(MarketOffer::DISCOUNT_TYPES)],
            'discount_value' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000000'],
            'original_price' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'discounted_price' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'max_discount' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'min_spend' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'redemption_method' => ['sometimes', Rule::in(MarketOffer::REDEMPTION_METHODS)],
            'max_redemptions' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'per_member_limit' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'requires_membership' => ['sometimes', 'boolean'],
            'min_tier_rank' => ['sometimes', 'integer', 'between:0,5'],
            'starts_at' => ['sometimes', 'nullable', 'date'],
            'ends_at' => ['sometimes', 'nullable', 'date'],
            'cover_url' => ['sometimes', 'nullable', 'url', 'max:500'],
            'media' => ['sometimes', 'array', 'max:'.max(1, (int) config('mingalarpar.market.max_offer_media', 8))],
            'media.*.url' => ['required_with:media', 'url', 'max:500'],
            'media.*.type' => ['sometimes', Rule::in(['image', 'video'])],
            'media.*.alt' => ['sometimes', 'nullable', 'string', 'max:160'],
            'location_ids' => ['sometimes', 'array'],
            'location_ids.*' => ['integer', 'min:1', 'exists:mingalarpar_market_locations,id'],
        ]);
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function assertCreateDiscount(array $validated): void
    {
        if (($validated['discount_type'] ?? null) !== MarketOffer::DISCOUNT_CUSTOM
            && ! array_key_exists('discount_value', $validated)) {
            throw ValidationException::withMessages([
                'discount_value' => ['A discount value is required for this discount type.'],
            ]);
        }

        if (($validated['discount_type'] ?? null) === MarketOffer::DISCOUNT_PERCENT
            && (int) ($validated['discount_value'] ?? 0) > 100) {
            throw ValidationException::withMessages([
                'discount_value' => ['A percentage discount cannot exceed 100.'],
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function assertPercentValue(MarketOffer $offer, array $validated): void
    {
        $type = $validated['discount_type'] ?? $offer->discount_type;
        $value = $validated['discount_value'] ?? $offer->discount_value;

        if ($type === MarketOffer::DISCOUNT_PERCENT && (int) $value > 100) {
            throw ValidationException::withMessages([
                'discount_value' => ['A percentage discount cannot exceed 100.'],
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function assertOfferDates(array $validated, ?MarketOffer $offer = null): void
    {
        $startsAt = array_key_exists('starts_at', $validated) ? $validated['starts_at'] : $offer?->starts_at;
        $endsAt = array_key_exists('ends_at', $validated) ? $validated['ends_at'] : $offer?->ends_at;

        if ($startsAt !== null && $endsAt !== null && Carbon::parse($endsAt)->lte(Carbon::parse($startsAt))) {
            throw ValidationException::withMessages([
                'ends_at' => ['The offer must end after it starts.'],
            ]);
        }
    }

    /**
     * @return array<string, int|bool>
     */
    private function paginationMeta($paginator): array
    {
        return [
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'per_page' => $paginator->perPage(),
            'total' => $paginator->total(),
            'has_more' => $paginator->hasMorePages(),
        ];
    }
}
