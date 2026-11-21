<?php

namespace App\Modules\Shop\Http\Controllers;

use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Shop\Exceptions\CouponException;
use App\Modules\Shop\Http\Resources\CouponResource;
use App\Modules\Shop\Http\Resources\DiscountResource;
use App\Modules\Shop\Models\Coupon;
use App\Modules\Shop\Models\Discount;
use App\Modules\Shop\Models\Order;
use App\Modules\Shop\Services\CouponService;
use App\Modules\Shop\Services\PricingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class ShopPromotionController extends Controller
{
    public function coupons(
        Request $request,
        CouponService $coupons,
        PricingService $pricing,
    ): JsonResponse {
        $status = (string) $request->query('status', CouponService::STATUS_AVAILABLE);

        if ($status !== 'all' && ! in_array($status, CouponService::STATUSES, true)) {
            $status = CouponService::STATUS_AVAILABLE;
        }

        $wallet = $coupons->walletFor($request->user(), $pricing->isMember($request->user()), $status);

        $cartChecked = false;

        if ($request->boolean('with_cart')) {
            try {
                $lines = $pricing->cartLines($request->user());
                $subtotal = array_sum(array_column($lines, 'line_total'));

                foreach ($wallet['coupons'] as $coupon) {
                    $issue = $coupons->cartIssue($coupon, $lines, $subtotal);

                    $coupon->setAttribute('cart_eligible', $coupon->can_redeem && $issue === null);
                    $coupon->setAttribute('cart_reason', $issue['reason'] ?? null);
                }

                $cartChecked = true;
            } catch (ValidationException) {
                // An empty or stale cart should not break the coupon wallet.
            }
        }

        return response()->json([
            'data' => $wallet['coupons']
                ->map(fn ($coupon) => (new CouponResource($coupon))->resolve($request))
                ->values()
                ->all(),
            'meta' => [
                'status' => $status,
                'counts' => $wallet['counts'],
                'cart_checked' => $cartChecked,
            ],
        ]);
    }

    public function discounts(Request $request): JsonResponse
    {
        $discounts = Discount::query()->active()->ordered()->get();

        return response()->json([
            'data' => $discounts
                ->map(fn (Discount $discount) => (new DiscountResource($discount))->resolve($request))
                ->values()
                ->all(),
        ]);
    }

    public function quote(Request $request, PricingService $pricing): JsonResponse
    {
        $validated = $request->validate([
            'coupon_code' => ['nullable', 'string', 'max:40'],
            'points_redeemed' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'fulfillment_type' => ['nullable', 'in:'.implode(',', Order::FULFILLMENT_TYPES)],
        ]);

        $quote = $pricing->quoteForCart(
            $request->user(),
            $validated['coupon_code'] ?? null,
            (int) ($validated['points_redeemed'] ?? 0),
            $validated['fulfillment_type'] ?? Order::FULFILLMENT_DELIVERY,
        );

        return response()->json(['data' => $quote]);
    }

    /**
     * Cart-aware coupon check. Always returns 200; `data.valid` tells the
     * client whether the code can be redeemed.
     */
    public function validateCoupon(
        Request $request,
        CouponService $coupons,
        PricingService $pricing,
    ): JsonResponse {
        $validated = $request->validate([
            'coupon_code' => ['required', 'string', 'max:40'],
            'points_redeemed' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'fulfillment_type' => ['nullable', 'in:'.implode(',', Order::FULFILLMENT_TYPES)],
        ]);

        $user = $request->user();
        $code = (string) $validated['coupon_code'];
        $coupon = $coupons->findByCode($code);

        if ($coupon === null) {
            return $this->invalidCoupon($request, null, CouponException::INVALID_CODE);
        }

        try {
            $coupons->assertAvailable($coupon, $user, $pricing->isMember($user));
        } catch (CouponException $exception) {
            return $this->invalidCoupon($request, $coupon, $exception->reason, $exception);
        }

        try {
            $lines = $pricing->cartLines($user);
        } catch (ValidationException) {
            $lines = [];
        }

        if ($lines === []) {
            return response()->json([
                'data' => [
                    'valid' => true,
                    'reason' => null,
                    'message' => null,
                    'cart_checked' => false,
                    'discount' => 0,
                    'coupon' => (new CouponResource($coupon))->resolve($request),
                ],
            ]);
        }

        try {
            $quote = $pricing->quote(
                $user,
                $lines,
                $code,
                (int) ($validated['points_redeemed'] ?? 0),
                $validated['fulfillment_type'] ?? Order::FULFILLMENT_DELIVERY,
            );
        } catch (CouponException $exception) {
            return $this->invalidCoupon($request, $coupon, $exception->reason, $exception);
        }

        return response()->json([
            'data' => [
                'valid' => true,
                'reason' => null,
                'message' => null,
                'cart_checked' => true,
                'discount' => (int) $quote['coupon_discount'],
                'total' => (int) $quote['total'],
                'coupon' => (new CouponResource($coupon))->resolve($request),
            ],
        ]);
    }

    public function bestCoupon(Request $request, PricingService $pricing): JsonResponse
    {
        $validated = $request->validate([
            'fulfillment_type' => ['nullable', 'in:'.implode(',', Order::FULFILLMENT_TYPES)],
        ]);

        $best = $pricing->bestCouponForCart(
            $request->user(),
            $validated['fulfillment_type'] ?? Order::FULFILLMENT_DELIVERY,
        );

        if ($best === null) {
            return response()->json(['data' => null]);
        }

        return response()->json([
            'data' => [
                'coupon' => (new CouponResource($best['coupon']))->resolve($request),
                'discount' => (int) $best['discount'],
                'total' => (int) $best['quote']['total'],
            ],
        ]);
    }

    private function invalidCoupon(
        Request $request,
        ?Coupon $coupon,
        string $reason,
        ?CouponException $exception = null,
    ): JsonResponse {
        return response()->json([
            'data' => [
                'valid' => false,
                'reason' => $reason,
                'message' => $exception?->errors()['coupon_code'][0]
                    ?? CouponException::MESSAGES[$reason]
                    ?? CouponException::MESSAGES[CouponException::INVALID_CODE],
                'cart_checked' => false,
                'discount' => 0,
                'coupon' => $coupon === null
                    ? null
                    : (new CouponResource($coupon))->resolve($request),
            ],
        ]);
    }
}
