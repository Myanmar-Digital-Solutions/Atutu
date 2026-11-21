<?php

namespace App\Modules\Payments\Http\Controllers;

use App\Modules\Payments\Services\HostedPaymentService;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use RuntimeException;

/**
 * Generic inbound provider webhook. The provider is resolved from the path, the
 * payload signature is verified by that provider's adapter, and settlement is
 * idempotent (a replayed callback never credits twice). Authentication is the
 * signed payload itself, never a user token.
 */
class WebhookController extends Controller
{
    public function __invoke(Request $request, string $provider, HostedPaymentService $payments): JsonResponse
    {
        try {
            $payment = $payments->handleCallback($request->all(), $provider);
        } catch (InvalidArgumentException) {
            return response()->json(['message' => 'Unknown payment provider.'], 404);
        } catch (RuntimeException $exception) {
            $status = in_array($exception->getCode(), [401, 404, 422], true)
                ? $exception->getCode()
                : 500;

            if ($status === 500) {
                Log::error('Provider webhook failed.', [
                    'provider' => $provider,
                    'error' => $exception->getMessage(),
                ]);
            }

            return response()->json([
                'message' => $status === 500
                    ? 'The callback could not be processed.'
                    : $exception->getMessage(),
            ], $status);
        }

        return response()->json([
            'status' => 'ok',
            'payment' => $payment->reference,
            'payment_status' => $payment->status,
        ]);
    }
}
