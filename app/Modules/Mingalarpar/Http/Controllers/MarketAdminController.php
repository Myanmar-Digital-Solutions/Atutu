<?php

namespace App\Modules\Mingalarpar\Http\Controllers;

use App\Modules\Mingalarpar\Http\Resources\MarketCategoryResource;
use App\Modules\Mingalarpar\Http\Resources\MarketMerchantResource;
use App\Modules\Mingalarpar\Http\Resources\MarketOfferResource;
use App\Modules\Mingalarpar\Http\Resources\MarketRedemptionResource;
use App\Modules\Mingalarpar\Models\MarketCategory;
use App\Modules\Mingalarpar\Models\MarketMerchant;
use App\Modules\Mingalarpar\Models\MarketOffer;
use App\Modules\Mingalarpar\Models\MarketRedemption;
use App\Modules\Mingalarpar\Services\MarketAdminService;
use App\Modules\Mingalarpar\Services\MarketRedemptionService;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

class MarketAdminController extends Controller
{
    public function stats(Request $request, MarketAdminService $admin): JsonResponse
    {
        $this->authorizeAdmin($request);
        $data = $admin->stats();

        return response()->json([
            'data' => [
                'members' => $data['members'],
                'merchants' => $data['merchants'],
                'offers' => $data['offers'],
                'redemptions' => $data['redemptions'],
                'savings' => $data['savings'],
                'recent_redemptions' => $data['recent_redemptions']
                    ->map(fn (MarketRedemption $redemption) => (new MarketRedemptionResource($redemption))->resolve($request))
                    ->values()
                    ->all(),
            ],
        ]);
    }

    public function categories(Request $request, MarketAdminService $admin): JsonResponse
    {
        $this->authorizeAdmin($request);

        return response()->json([
            'data' => $admin->categories()
                ->map(fn (MarketCategory $category) => (new MarketCategoryResource($category))->resolve($request))
                ->values()
                ->all(),
        ]);
    }

    public function storeCategory(Request $request, MarketAdminService $admin): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'parent_id' => ['nullable', 'integer', 'exists:mingalarpar_market_categories,id'],
            'name' => ['required', 'string', 'max:120'],
            'slug' => ['nullable', 'string', 'max:140', 'alpha_dash', Rule::unique('mingalarpar_market_categories', 'slug')],
            'description' => ['nullable', 'string', 'max:500'],
            'icon' => ['nullable', 'string', 'max:80'],
            'image_url' => ['nullable', 'url', 'max:500'],
            'position' => ['nullable', 'integer', 'min:0'],
            'is_featured' => ['nullable', 'boolean'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $category = $admin->createCategory($validated);

        return response()->json([
            'data' => (new MarketCategoryResource($category))->resolve($request),
        ], 201);
    }

    public function updateCategory(
        Request $request,
        MarketCategory $category,
        MarketAdminService $admin,
    ): JsonResponse {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'parent_id' => ['sometimes', 'nullable', 'integer', 'exists:mingalarpar_market_categories,id'],
            'name' => ['sometimes', 'string', 'max:120'],
            'slug' => ['sometimes', 'nullable', 'string', 'max:140', 'alpha_dash', Rule::unique('mingalarpar_market_categories', 'slug')->ignore($category->id)],
            'description' => ['sometimes', 'nullable', 'string', 'max:500'],
            'icon' => ['sometimes', 'nullable', 'string', 'max:80'],
            'image_url' => ['sometimes', 'nullable', 'url', 'max:500'],
            'position' => ['sometimes', 'integer', 'min:0'],
            'is_featured' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $category = $admin->updateCategory($category, $validated);

        return response()->json([
            'data' => (new MarketCategoryResource($category))->resolve($request),
        ]);
    }

    public function destroyCategory(
        Request $request,
        MarketCategory $category,
        MarketAdminService $admin,
    ): JsonResponse {
        $this->authorizeAdmin($request);
        $admin->deleteCategory($category);

        return response()->json([
            'data' => ['id' => $category->id, 'deleted' => true],
        ]);
    }

    public function merchants(Request $request, MarketAdminService $admin): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'status' => ['nullable', Rule::in(MarketMerchant::STATUSES)],
            'q' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $paginator = $admin->merchants($validated);

        return response()->json([
            'data' => collect($paginator->items())
                ->map(fn (MarketMerchant $merchant) => (new MarketMerchantResource($merchant))->resolve($request))
                ->values()
                ->all(),
            'meta' => $this->paginationMeta($paginator),
        ]);
    }

    public function merchant(
        Request $request,
        MarketMerchant $merchant,
        MarketAdminService $admin,
    ): JsonResponse {
        $this->authorizeAdmin($request);

        $merchant->load([
            'owner:id,name,phone',
            'locations' => fn ($query) => $query->with('hours'),
            'offers.category',
            'offers.media',
        ])->loadCount(['locations', 'offers']);

        return response()->json([
            'data' => (new MarketMerchantResource($merchant))->resolve($request),
        ]);
    }

    public function approveMerchant(
        Request $request,
        MarketMerchant $merchant,
        MarketAdminService $admin,
    ): JsonResponse {
        $this->authorizeAdmin($request);

        return response()->json([
            'data' => (new MarketMerchantResource($admin->approveMerchant($request->user(), $merchant)))->resolve($request),
        ]);
    }

    public function rejectMerchant(
        Request $request,
        MarketMerchant $merchant,
        MarketAdminService $admin,
    ): JsonResponse {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'note' => ['required', 'string', 'max:255'],
        ]);

        return response()->json([
            'data' => (new MarketMerchantResource($admin->rejectMerchant($request->user(), $merchant, (string) $validated['note'])))->resolve($request),
        ]);
    }

    public function suspendMerchant(
        Request $request,
        MarketMerchant $merchant,
        MarketAdminService $admin,
    ): JsonResponse {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        return response()->json([
            'data' => (new MarketMerchantResource($admin->suspendMerchant($request->user(), $merchant, $validated['note'] ?? null)))->resolve($request),
        ]);
    }

    public function reactivateMerchant(
        Request $request,
        MarketMerchant $merchant,
        MarketAdminService $admin,
    ): JsonResponse {
        $this->authorizeAdmin($request);

        return response()->json([
            'data' => (new MarketMerchantResource($admin->reactivateMerchant($request->user(), $merchant)))->resolve($request),
        ]);
    }

    public function offers(Request $request, MarketAdminService $admin): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'status' => ['nullable', Rule::in(MarketOffer::STATUSES)],
            'merchant_id' => ['nullable', 'integer', 'min:1'],
            'category_id' => ['nullable', 'integer', 'min:1'],
            'q' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $paginator = $admin->offers($validated);

        return response()->json([
            'data' => collect($paginator->items())
                ->map(fn (MarketOffer $offer) => (new MarketOfferResource($offer))->resolve($request))
                ->values()
                ->all(),
            'meta' => $this->paginationMeta($paginator),
        ]);
    }

    public function offer(
        Request $request,
        MarketOffer $offer,
        MarketAdminService $admin,
    ): JsonResponse {
        $this->authorizeAdmin($request);

        $offer->load(['merchant.owner', 'category', 'media', 'locations', 'redemptions.coupon']);

        return response()->json([
            'data' => (new MarketOfferResource($offer))->resolve($request),
        ]);
    }

    public function reviewOffer(
        Request $request,
        MarketOffer $offer,
        MarketAdminService $admin,
    ): JsonResponse {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'action' => ['required', Rule::in(['approve', 'reject', 'suspend'])],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        $offer = $admin->reviewOffer($request->user(), $offer, (string) $validated['action'], $validated['note'] ?? null);

        return response()->json([
            'data' => (new MarketOfferResource($offer))->resolve($request),
        ]);
    }

    public function featureOffer(
        Request $request,
        MarketOffer $offer,
        MarketAdminService $admin,
    ): JsonResponse {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'featured' => ['required', 'boolean'],
        ]);

        $offer = $admin->featureOffer($request->user(), $offer, (bool) $validated['featured']);

        return response()->json([
            'data' => (new MarketOfferResource($offer))->resolve($request),
        ]);
    }

    public function redemptions(Request $request, MarketAdminService $admin): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'status' => ['nullable', Rule::in(MarketRedemption::STATUSES)],
            'merchant_id' => ['nullable', 'integer', 'min:1'],
            'offer_id' => ['nullable', 'integer', 'min:1'],
            'q' => ['nullable', 'string', 'max:100'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'page' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $paginator = $admin->redemptions($validated);

        return response()->json([
            'data' => collect($paginator->items())
                ->map(fn (MarketRedemption $redemption) => (new MarketRedemptionResource($redemption))->resolve($request))
                ->values()
                ->all(),
            'meta' => $this->paginationMeta($paginator),
        ]);
    }

    public function approveRedemptionBill(
        Request $request,
        MarketRedemption $redemption,
        MarketRedemptionService $redemptions,
    ): JsonResponse {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        $redemption = $redemptions->approveBill(
            $request->user(),
            $redemption,
            $validated['note'] ?? null,
        );

        return response()->json([
            'data' => (new MarketRedemptionResource($redemption))->resolve($request),
        ]);
    }

    public function rejectRedemptionBill(
        Request $request,
        MarketRedemption $redemption,
        MarketRedemptionService $redemptions,
    ): JsonResponse {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'note' => ['required', 'string', 'max:255'],
        ]);

        $redemption = $redemptions->rejectBill($request->user(), $redemption, (string) $validated['note']);

        return response()->json([
            'data' => (new MarketRedemptionResource($redemption))->resolve($request),
        ]);
    }

    private function authorizeAdmin(Request $request): void
    {
        if ($request->user()?->isAdmin() !== true) {
            throw new AccessDeniedHttpException('Administrator access required.');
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
