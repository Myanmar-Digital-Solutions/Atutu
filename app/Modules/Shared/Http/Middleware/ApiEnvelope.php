<?php

namespace App\Modules\Shared\Http\Middleware;

use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\HttpResponseException;
use Throwable;

class ApiEnvelope
{
    private const CODES = [
        400 => 'bad_request',
        401 => 'unauthenticated',
        402 => 'payment_required',
        403 => 'forbidden',
        404 => 'not_found',
        405 => 'method_not_allowed',
        409 => 'conflict',
        410 => 'gone',
        413 => 'payload_too_large',
        415 => 'unsupported_media_type',
        419 => 'token_mismatch',
        422 => 'validation_error',
        423 => 'locked',
        429 => 'rate_limited',
        500 => 'server_error',
        501 => 'not_implemented',
        502 => 'bad_gateway',
        503 => 'service_unavailable',
        504 => 'gateway_timeout',
    ];

    private const MESSAGES = [
        400 => 'The request could not be understood.',
        401 => 'Unauthenticated.',
        402 => 'Payment is required.',
        403 => 'You are not allowed to perform this action.',
        404 => 'The requested resource was not found.',
        405 => 'This method is not supported for the route.',
        409 => 'The request conflicts with the current state.',
        410 => 'The requested resource is no longer available.',
        413 => 'The request payload is too large.',
        415 => 'The request media type is not supported.',
        419 => 'The security token has expired.',
        422 => 'The given data was invalid.',
        423 => 'The resource is locked.',
        429 => 'Too many requests.',
        500 => 'An unexpected error occurred.',
        501 => 'The feature is not implemented.',
        502 => 'The upstream service returned an invalid response.',
        503 => 'The service is temporarily unavailable.',
        504 => 'The upstream service timed out.',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        return self::wrapResponse($request, $next($request));
    }

    public static function appliesTo(Request $request): bool
    {
        return $request->is('api/v1') || $request->is('api/v1/*');
    }

    public static function renderThrowable(Throwable $e, Request $request): ?Response
    {
        if (! self::appliesTo($request)) {
            return null;
        }

        if ($e instanceof HttpResponseException) {
            return self::wrapResponse($request, $e->getResponse());
        }

        $headers = [];

        if ($e instanceof ValidationException) {
            $status = $e->status ?: 422;
            $message = $e->getMessage() ?: self::MESSAGES[422];
            $details = $e->errors();
        } elseif ($e instanceof AuthenticationException) {
            $status = 401;
            $message = $e->getMessage() ?: self::MESSAGES[401];
            $details = [];
        } elseif ($e instanceof AuthorizationException) {
            // Sanctum's ability middleware throws this when a token lacks the
            // required ability; it must surface as 403, not a generic 500.
            $status = 403;
            $message = self::MESSAGES[403];
            $details = [];
        } elseif ($e instanceof ThrottleRequestsException) {
            $status = 429;
            $message = self::MESSAGES[429];
            $headers = $e->getHeaders();
            $details = isset($headers['Retry-After'])
                ? ['retry_after' => (int) $headers['Retry-After']]
                : [];
        } elseif ($e instanceof HttpExceptionInterface) {
            $status = $e->getStatusCode() ?: 500;
            $message = trim($e->getMessage()) !== ''
                ? $e->getMessage()
                : self::messageForStatus($status);
            $headers = $e->getHeaders();
            $details = [];
        } else {
            $status = 500;
            $message = app()->hasDebugModeEnabled() && trim($e->getMessage()) !== ''
                ? $e->getMessage()
                : self::MESSAGES[500];
            $details = [];
        }

        return self::envelope(
            $request,
            status: $status,
            data: null,
            meta: [],
            error: [
                'code' => self::CODES[$status] ?? ($status >= 500 ? 'server_error' : 'request_failed'),
                'message' => $message,
                'details' => $details === [] ? null : $details,
            ],
            headers: $headers,
        );
    }

    public static function wrapResponse(Request $request, Response $response): Response
    {
        if (! self::appliesTo($request)) {
            return $response;
        }

        if (! $response instanceof JsonResponse) {
            return $response;
        }

        if (in_array($response->getStatusCode(), [204, 205], true)) {
            return $response;
        }

        $content = $response->getContent();

        if (! is_string($content) || $content === '') {
            return $response;
        }

        $payload = json_decode($content, true);

        if (! is_array($payload)) {
            return $response;
        }

        if (array_key_exists('success', $payload) && is_bool($payload['success'])) {
            return $response;
        }

        // Health checks return the same diagnostic payload with a 503 status;
        // wrapping it as an error would hide the failing checks from probes.
        if ($response->getStatusCode() >= 400 && $request->is('api/v1/health')) {
            return $response;
        }

        if ($response->getStatusCode() >= 400) {
            $message = isset($payload['message']) && is_string($payload['message']) && $payload['message'] !== ''
                ? $payload['message']
                : self::messageForStatus($response->getStatusCode());

            $code = isset($payload['code']) && is_string($payload['code']) && $payload['code'] !== ''
                ? $payload['code']
                : self::codeForStatus($response->getStatusCode());

            $details = array_diff_key($payload, array_flip(['message', 'code', 'errors']));

            if (isset($payload['errors']) && is_array($payload['errors'])) {
                $details['fields'] = $payload['errors'];
            }

            return self::envelope(
                $request,
                status: $response->getStatusCode(),
                data: null,
                meta: [],
                error: [
                    'code' => $code,
                    'message' => $message,
                    'details' => $details === [] ? null : $details,
                ],
                headers: $response->headers->all(),
            );
        }

        $data = $payload;
        $meta = [];

        if (array_key_exists('data', $payload)) {
            $data = $payload['data'];
            $meta = array_diff_key($payload, array_flip(['data']));

            if (isset($payload['meta']) && is_array($payload['meta'])) {
                $meta = array_merge(array_diff_key($meta, array_flip(['meta'])), $payload['meta']);
            }
        }

        return self::envelope($request, $response->getStatusCode(), $data, $meta, null, $response->headers->all());
    }

    private static function envelope(
        Request $request,
        int $status,
        mixed $data,
        array $meta,
        ?array $error,
        array $headers = [],
    ): JsonResponse {
        $requestId = $request->attributes->get('request_id');

        if (is_string($requestId) && $requestId !== '') {
            $meta['request_id'] = $requestId;
        }

        $body = $error !== null
            ? ['success' => false, 'error' => $error]
            : ['success' => true, 'data' => $data, 'meta' => $meta];

        $response = new JsonResponse($body, $status, [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        foreach ($headers as $name => $value) {
            $lower = strtolower((string) $name);

            if (in_array($lower, ['content-length', 'content-type', 'date'], true) || $value === [] || $value === null) {
                continue;
            }

            $response->headers->set($name, $value, false);
        }

        return $response;
    }

    private static function codeForStatus(int $status): string
    {
        return self::CODES[$status] ?? ($status >= 500 ? 'server_error' : 'request_failed');
    }

    private static function messageForStatus(int $status): string
    {
        return self::MESSAGES[$status] ?? ($status >= 500
            ? self::MESSAGES[500]
            : 'The request could not be completed.');
    }
}
