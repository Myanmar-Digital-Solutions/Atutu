<?php

namespace App\Modules\Payments\Http\Controllers;

use App\Modules\Payments\Services\HostedPaymentService;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class WaveCallbackController extends Controller
{
    public function __invoke(Request $request, HostedPaymentService $payments): JsonResponse
    {
        try {
            $payment = $payments->handleCallback($request->all());
        } catch (RuntimeException $exception) {
            $status = in_array($exception->getCode(), [401, 404, 422], true)
                ? $exception->getCode()
                : 500;

            if ($status === 500) {
                Log::error('Wave callback failed.', ['error' => $exception->getMessage()]);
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
