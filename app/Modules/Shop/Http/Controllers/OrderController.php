<?php

namespace App\Modules\Shop\Http\Controllers;

use App\Modules\Payments\Http\Resources\PaymentResource;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Services\HostedPaymentService;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Shop\Http\Resources\OrderResource;
use App\Modules\Shop\Models\CartItem;
use App\Modules\Shop\Models\Order;
use App\Modules\Shop\Models\Product;
use App\Modules\Shop\Models\Vendor;
use App\Modules\Shop\Services\CartService;
use App\Modules\Shop\Services\CheckoutService;
use App\Modules\Shop\Services\ProductOptionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class OrderController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $orders = $request->user()->orders()
            ->with(['items', 'events', 'paymentMethod', 'shipments.vendor'])
            ->latest('id')
            ->limit(50)
            ->get();

        return response()->json([
            'data' => $orders
                ->map(fn (Order $order) => (new OrderResource($order))->resolve($request))
                ->all(),
        ]);
    }

    public function store(
        Request $request,
        CheckoutService $checkout,
        AuditLogger $audit,
    ): JsonResponse {
        $validated = $this->validateCheckout($request);

        [$order, $payment] = $checkout->place($request->user(), $validated);

        $audit->log('order.placed', $request->user(), $order, [
            'total' => $order->total,
            'payment_status' => $order->payment_status,
        ]);

        return response()->json(
            $this->orderPayload($request, $order, $payment),
            201,
        );
    }

    public function show(Request $request, Order $order): JsonResponse
    {
        $this->assertOwner($request, $order);

        $order->load(['items', 'events', 'paymentMethod', 'shipments.vendor']);

        return response()->json((new OrderResource($order))->resolve($request));
    }

    public function cancel(
        Request $request,
        Order $order,
        CheckoutService $checkout,
        AuditLogger $audit,
    ): JsonResponse {
        $this->assertOwner($request, $order);

        $order = $checkout->cancel($order, $request->user());

        $audit->log('order.cancelled', $request->user(), $order);

        return response()->json((new OrderResource($order))->resolve($request));
    }

    public function reorder(Request $request, Order $order, CartService $cart, ProductOptionService $options): JsonResponse
    {
        $this->assertOwner($request, $order);

        $order->load('items');
        $max = max(1, (int) config('atutu.shop.max_quantity', 99));

        DB::transaction(function () use ($order, $request, $max, $options): void {
            $isRestaurantOrder = Product::query()
                ->whereIn('id', $order->items->pluck('product_id')->filter())
                ->whereHas('vendor', fn ($query) => $query->where('vendor_type', Vendor::TYPE_RESTAURANT))
                ->exists();

            if ($isRestaurantOrder) {
                CartItem::query()->where('user_id', $request->user()->id)->delete();
            }

            foreach ($order->items as $item) {
                if ($item->product_id === null || $item->product_type !== Product::TYPE_PHYSICAL) {
                    continue;
                }

                $product = Product::query()
                    ->active()
                    ->with(['vendor', 'variants', 'optionGroups.options'])
                    ->find($item->product_id);

                if ($product === null || ($product->vendor !== null && ! $product->vendor->isActive())) {
                    continue;
                }

                $variant = $item->product_variant_id === null
                    ? null
                    : $product->variantFor($item->product_variant_id);

                if ($item->product_variant_id !== null
                    && ($variant === null || ! $variant->is_active)) {
                    continue;
                }

                if ($variant === null && $product->requiresVariant()) {
                    continue;
                }

                $stock = $product->tracksStock()
                    ? ($variant?->stock_quantity ?? $product->stock_quantity)
                    : $max;

                if ($stock < 1) {
                    continue;
                }

                $optionIds = $options->idsFromSnapshot($item->options);

                try {
                    $selection = $options->resolve($product, $optionIds);
                } catch (ValidationException) {
                    continue;
                }

                $line = CartItem::query()->firstOrNew([
                    'user_id' => $request->user()->id,
                    'product_id' => $product->id,
                    'variant_key' => CartItem::keyFor($variant?->id, $optionIds),
                ]);

                $line->product_variant_id = $variant?->id;
                $line->options = $selection['options'] === [] ? null : $selection['options'];

                $desired = (int) ($line->quantity ?? 0) + (int) $item->quantity;
                $desired = min($desired, $max, $stock);

                if ($desired < 1) {
                    continue;
                }

                $line->quantity = $desired;
                $line->save();
            }
        });

        return response()->json($cart->payload($request->user(), $request));
    }

    public function pay(
        Request $request,
        Order $order,
        CheckoutService $checkout,
        HostedPaymentService $hosted,
        AuditLogger $audit,
    ): JsonResponse {
        $this->assertOwner($request, $order);

        $validated = $request->validate([
            'use_wallet' => ['nullable', 'boolean'],
            'payment_method_id' => ['nullable', 'integer', 'exists:payment_methods,id'],
            'provider' => ['nullable', 'in:wave'],
        ]);

        if (($validated['use_wallet'] ?? false) === true && isset($validated['payment_method_id'])) {
            throw ValidationException::withMessages([
                'payment_method_id' => ['Choose either a wallet payment or a saved method.'],
            ]);
        }

        if (isset($validated['provider'])) {
            if (($validated['use_wallet'] ?? false) === true || isset($validated['payment_method_id'])) {
                throw ValidationException::withMessages([
                    'provider' => ['Choose either a hosted provider, a wallet payment or a saved method.'],
                ]);
            }

            [$payment, $redirectUrl, $order] = $hosted->startOrderPayment($order, $request->user());

            $audit->log('order.payment_attempted', $request->user(), $order, [
                'payment_status' => $order->payment_status,
                'payment_id' => $payment->id,
                'provider' => 'wave',
            ]);

            return response()->json(
                $this->orderPayload($request, $order, $payment) + [
                    'redirect_url' => $redirectUrl,
                    'mode' => $hosted->mode(),
                ],
                202,
            );
        }

        if (isset($validated['payment_method_id'])) {
            $this->assertOwnedMethod($request, (int) $validated['payment_method_id']);
        }

        [$order, $payment] = $checkout->pay($order, $request->user(), $validated);

        $audit->log('order.payment_attempted', $request->user(), $order, [
            'payment_status' => $order->payment_status,
            'payment_id' => $payment->id,
        ]);

        return response()->json($this->orderPayload($request, $order, $payment));
    }

    /**
     * @return array<string, mixed>
     */
    private function validateCheckout(Request $request): array
    {
        $fulfillmentType = in_array($request->input('fulfillment_type'), Order::FULFILLMENT_TYPES, true)
            ? (string) $request->input('fulfillment_type')
            : Order::FULFILLMENT_DELIVERY;

        $requiresDelivery = $fulfillmentType !== Order::FULFILLMENT_PICKUP;

        $hasPhysicalItems = $requiresDelivery && Product::query()
            ->whereIn('id', CartItem::query()
                ->where('user_id', $request->user()->id)
                ->pluck('product_id'))
            ->where(fn ($query) => $query
                ->whereNull('product_type')
                ->orWhere('product_type', Product::TYPE_PHYSICAL))
            ->exists();

        $usingSavedAddress = $request->filled('shipping_address_id');
        $addressRule = $hasPhysicalItems && ! $usingSavedAddress ? 'required' : 'nullable';

        $validated = $request->validate([
            'fulfillment_type' => ['nullable', 'in:'.implode(',', Order::FULFILLMENT_TYPES)],
            'contact_phone' => ['nullable', 'string', 'max:40'],
            'scheduled_for' => ['nullable', 'date', 'after:now'],
            'shipping_address_id' => ['nullable', 'integer'],
            'shipping_address' => [$addressRule, 'array'],
            'shipping_address.name' => [$addressRule, 'string', 'max:120'],
            'shipping_address.phone' => [$addressRule, 'string', 'max:40'],
            'shipping_address.address' => [$addressRule, 'string', 'max:500'],
            'shipping_address.city' => ['nullable', 'string', 'max:120'],
            'shipping_address.region' => ['nullable', 'string', 'max:120'],
            'shipping_address.postal_code' => ['nullable', 'string', 'max:20'],
            'save_address' => ['nullable', 'boolean'],
            'note' => ['nullable', 'string', 'max:500'],
            'coupon_code' => ['nullable', 'string', 'max:40'],
            'reseller_token' => ['nullable', 'string', 'max:40'],
            'points_redeemed' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'use_wallet' => ['nullable', 'boolean'],
            'payment_method_id' => ['nullable', 'integer', 'exists:payment_methods,id'],
        ]);

        $validated['fulfillment_type'] = $fulfillmentType;

        if (($validated['use_wallet'] ?? false) === true && isset($validated['payment_method_id'])) {
            throw ValidationException::withMessages([
                'payment_method_id' => ['Choose either a wallet payment or a saved method.'],
            ]);
        }

        if (isset($validated['payment_method_id'])) {
            $this->assertOwnedMethod($request, (int) $validated['payment_method_id']);
        }

        if ($usingSavedAddress) {
            $address = $request->user()->addresses()->findOrFail((int) $validated['shipping_address_id']);
            $validated['shipping_address'] = $address->snapshot();
            $validated['shipping_address_id'] = $address->id;
        } elseif (($validated['save_address'] ?? false) === true && isset($validated['shipping_address'])) {
            $address = $request->user()->addresses()->create([
                ...$validated['shipping_address'],
                'label' => $validated['shipping_address']['city'] ?? null,
                'is_default' => ! $request->user()->addresses()->exists(),
            ]);

            if ($address->is_default) {
                $request->user()->addresses()->whereKeyNot($address->id)->update(['is_default' => false]);
            }

            $validated['shipping_address_id'] = $address->id;
        }

        return $validated;
    }

    private function assertOwnedMethod(Request $request, int $paymentMethodId): void
    {
        PaymentMethod::query()
            ->where('user_id', $request->user()->id)
            ->where('status', PaymentMethod::STATUS_ACTIVE)
            ->findOrFail($paymentMethodId);
    }

    private function assertOwner(Request $request, Order $order): void
    {
        if ($order->user_id !== $request->user()->id) {
            abort(404);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function orderPayload(Request $request, Order $order, $payment): array
    {
        return (new OrderResource($order))->resolve($request) + [
            'payment' => $payment === null
                ? null
                : (new PaymentResource($payment))->resolve($request),
        ];
    }
}
