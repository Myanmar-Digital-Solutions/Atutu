<?php

namespace App\Modules\Payments\Http\Controllers;

use App\Modules\Payments\Http\Resources\PaymentMethodResource;
use App\Modules\Payments\Http\Resources\PaymentResource;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Payments\Support\PaymentReceiptStorage;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

class PaymentMethodController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $methods = $request->user()->paymentMethods()
            ->where('status', '!=', PaymentMethod::STATUS_REVOKED)
            ->orderByDesc('is_default')
            ->orderByDesc('id')
            ->get();

        return response()->json([
            'data' => $methods
                ->map(fn (PaymentMethod $method) => (new PaymentMethodResource($method))->resolve($request))
                ->all(),
        ]);
    }

    public function store(
        Request $request,
        PaymentService $payments,
        AuditLogger $audit,
        PaymentReceiptStorage $receipts,
    ): JsonResponse {
        $validated = $request->validate($this->rules($request));

        $receipt = $request->file('receipt');
        $validated['receipt_path'] = $receipt === null
            ? null
            : $receipts->store($receipt);

        try {
            $method = $payments->createMethod($request->user(), $validated);
        } catch (\Throwable $exception) {
            $receipts->delete($validated['receipt_path']);

            throw $exception;
        }

        $audit->log('payment_method.added', $request->user(), $method, [
            'type' => $method->type,
            'provider' => $method->provider,
            'brand' => $method->brand,
            'last4' => $method->last4,
            'status' => $method->status,
            'has_receipt' => $method->receipt_path !== null,
        ]);

        return response()->json(
            (new PaymentMethodResource($method))->resolve($request),
            201,
        );
    }

    public function update(
        Request $request,
        PaymentMethod $paymentMethod,
        PaymentService $payments,
    ): JsonResponse {
        if ($paymentMethod->user_id !== $request->user()->id || ! $paymentMethod->isActive()) {
            abort(404);
        }

        $validated = $request->validate([
            'holder_name' => ['nullable', 'string', 'max:120'],
            'is_default' => ['nullable', 'boolean'],
        ]);

        if (array_key_exists('holder_name', $validated)) {
            $paymentMethod->forceFill(['holder_name' => $validated['holder_name']])->save();
        }

        if (($validated['is_default'] ?? false) === true) {
            $paymentMethod = $payments->setDefault($request->user(), $paymentMethod);
        }

        return response()->json(
            (new PaymentMethodResource($paymentMethod->refresh()))->resolve($request),
        );
    }

    public function destroy(
        Request $request,
        PaymentMethod $paymentMethod,
        PaymentService $payments,
        AuditLogger $audit,
        PaymentReceiptStorage $receipts,
    ): Response {
        $receiptPath = $paymentMethod->receipt_path;
        $payments->revoke($request->user(), $paymentMethod);

        if ($receiptPath !== null) {
            $paymentMethod->forceFill(['receipt_path' => null])->save();
            $receipts->delete($receiptPath);
        }

        $audit->log('payment_method.removed', $request->user(), $paymentMethod, [
            'type' => $paymentMethod->type,
            'brand' => $paymentMethod->brand,
            'last4' => $paymentMethod->last4,
        ]);

        return response()->noContent();
    }

    public function setDefault(
        Request $request,
        PaymentMethod $paymentMethod,
        PaymentService $payments,
    ): JsonResponse {
        $method = $payments->setDefault($request->user(), $paymentMethod);

        return response()->json((new PaymentMethodResource($method))->resolve($request));
    }

    public function payments(Request $request): JsonResponse
    {
        $payments = $request->user()->payments()
            ->with('paymentMethod')
            ->latest('id')
            ->limit(50)
            ->get();

        return response()->json([
            'data' => $payments
                ->map(fn ($payment) => (new PaymentResource($payment))->resolve($request))
                ->all(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function rules(Request $request): array
    {
        $currentYear = (int) now()->year;

        return [
            'type' => ['required', Rule::in([
                PaymentMethod::TYPE_CARD,
                PaymentMethod::TYPE_MOBILE_WALLET,
                PaymentMethod::TYPE_BANK,
            ])],
            'provider' => [
                'required_if:type,'.PaymentMethod::TYPE_MOBILE_WALLET.','.PaymentMethod::TYPE_BANK,
                'nullable',
                'string',
                'max:40',
            ],
            'holder_name' => ['nullable', 'string', 'max:120'],
            'is_default' => ['nullable', 'boolean'],
            'receipt' => [
                'required_if:type,'.PaymentMethod::TYPE_MOBILE_WALLET.','.PaymentMethod::TYPE_BANK,
                'nullable',
                'image',
                'mimes:jpg,jpeg,png,webp',
                'max:4096',
            ],
            'card_number' => [
                'required_if:type,'.PaymentMethod::TYPE_CARD,
                'nullable',
                'string',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    $digits = preg_replace('/\D+/', '', (string) $value) ?? '';

                    if (strlen($digits) < 12 || strlen($digits) > 19) {
                        $fail('Enter a valid card number.');
                    }
                },
            ],
            'exp_month' => [
                'required_if:type,'.PaymentMethod::TYPE_CARD,
                'nullable',
                'integer',
                'between:1,12',
            ],
            'exp_year' => [
                'required_if:type,'.PaymentMethod::TYPE_CARD,
                'nullable',
                'integer',
                'between:'.$currentYear.','.($currentYear + 20),
            ],
            'cvv' => [
                'required_if:type,'.PaymentMethod::TYPE_CARD,
                'nullable',
                'digits_between:3,4',
            ],
            'wallet_phone' => [
                'required_if:type,'.PaymentMethod::TYPE_MOBILE_WALLET,
                'nullable',
                'string',
                'max:40',
            ],
            'account_number' => [
                'required_if:type,'.PaymentMethod::TYPE_BANK,
                'nullable',
                'string',
                'max:40',
            ],
        ];
    }
}
