<?php

namespace App\Modules\Shared\Http\Middleware;

use App\Modules\Shared\Models\IdempotencyKey;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Replays stored responses for retried money-moving requests that carry the
 * same Idempotency-Key header, so a client retry after a timeout can never
 * double-charge a wallet or duplicate an order.
 */
class HandleIdempotencyKey
{
    public function handle(Request $request, Closure $next): Response
    {
        $key = trim((string) $request->header('Idempotency-Key', ''));

        if ($key === '' || ! in_array($request->method(), ['POST', 'PUT', 'PATCH'], true)) {
            return $next($request);
        }

        $user = $request->user();

        if ($user === null) {
            return $next($request);
        }

        if (preg_match('/^[A-Za-z0-9._:-]{8,128}$/', $key) !== 1) {
            throw ValidationException::withMessages([
                'Idempotency-Key' => ['The Idempotency-Key header must be 8-128 characters (letters, digits, dot, underscore, colon, hyphen).'],
            ]);
        }

        $scope = $request->path();
        $requestHash = hash('sha256', (string) $request->getContent());

        $record = $this->acquire((int) $user->id, $scope, $key, $requestHash);
        $lease = $record->created_at?->getTimestamp();

        if ($record->isCompleted()) {
            // Replay the stored pre-envelope body as a JsonResponse so the
            // ApiEnvelope middleware wraps it identically to the original
            // response on /api/v1, keeping the envelope contract consistent.
            return new JsonResponse(
                json_decode((string) $record->response_body, true),
                (int) $record->response_code,
                ['Idempotency-Replayed' => 'true'],
            );
        }

        $response = $next($request);

        $content = $response->getContent();

        // Synchronous PHP cannot heartbeat a lease while the handler runs, so
        // the lease window is generous and this write is a compare-and-swap:
        // if a retry reclaimed the lease (created_at moved), the stale original
        // must not overwrite the retry's stored response.
        $saved = IdempotencyKey::query()
            ->whereKey($record->id)
            ->whereNull('completed_at')
            ->where('created_at', $record->created_at)
            ->update([
                'response_code' => $response->getStatusCode(),
                'response_body' => is_string($content) && strlen($content) <= 1_000_000 ? $content : null,
                'completed_at' => now(),
                'updated_at' => now(),
            ]);

        if ($saved === 0) {
            $current = $record->refresh();

            if ($current->isCompleted() && $current->created_at?->getTimestamp() !== $lease) {
                return new JsonResponse(
                    json_decode((string) $current->response_body, true),
                    (int) $current->response_code,
                    ['Idempotency-Replayed' => 'true'],
                );
            }
        }

        return $response;
    }

    private function acquire(int $userId, string $scope, string $key, string $requestHash): IdempotencyKey
    {
        try {
            return IdempotencyKey::query()->create([
                'user_id' => $userId,
                'scope' => $scope,
                'key' => $key,
                'request_hash' => $requestHash,
            ]);
        } catch (UniqueConstraintViolationException) {
            // Another request claimed this key first; inspect what it left behind.
        }

        $existing = IdempotencyKey::query()
            ->where('user_id', $userId)
            ->where('scope', $scope)
            ->where('key', $key)
            ->firstOrFail();

        if ($existing->request_hash !== $requestHash) {
            throw ValidationException::withMessages([
                'Idempotency-Key' => ['This Idempotency-Key was already used with a different request payload.'],
            ]);
        }

        if ($existing->isCompleted()) {
            return $existing;
        }

        $pendingTimeout = max(10, (int) config('atutu.idempotency.pending_timeout', 300));
        $cutoff = now()->subSeconds($pendingTimeout);

        // The previous attempt died mid-flight (process killed before it could
        // record a response). Claim it with an atomic compare-and-swap: the
        // conditional UPDATE resets created_at, so exactly one retry wins the
        // claim and any concurrent retry sees a fresh record and backs off.
        // This prevents two retries from both re-running the money operation.
        $claimed = IdempotencyKey::query()
            ->whereKey($existing->id)
            ->whereNull('completed_at')
            ->where('created_at', '<=', $cutoff)
            ->update(['created_at' => now(), 'updated_at' => now()]);

        if ($claimed === 0) {
            $existing->refresh();

            if ($existing->isCompleted()) {
                return $existing;
            }

            abort(409, 'A request with this Idempotency-Key is already being processed.');
        }

        return $existing->refresh();
    }
}
