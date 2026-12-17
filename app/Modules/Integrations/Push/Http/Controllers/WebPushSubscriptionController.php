<?php

namespace App\Modules\Integrations\Push\Http\Controllers;

use App\Modules\Integrations\Push\Models\WebPushSubscription;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class WebPushSubscriptionController extends Controller
{
    /**
     * A subscription follows the browser, not the login: the same endpoint
     * re-registered from another account is moved rather than rejected.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'endpoint' => ['required', 'string', 'max:512', 'starts_with:https://'],
            'p256' => ['required', 'string', 'max:120', 'regex:/^[A-Za-z0-9_-]+$/'],
            'auth' => ['required', 'string', 'max:120', 'regex:/^[A-Za-z0-9_-]+$/'],
        ], [
            'endpoint.starts_with' => 'The push endpoint has to be an https:// address.',
            'p256.regex' => 'The browser key is not a base64url value.',
            'auth.regex' => 'The browser secret is not a base64url value.',
        ]);

        $subscription = WebPushSubscription::query()->updateOrCreate(
            ['endpoint' => $validated['endpoint']],
            [
                'user_id' => $request->user()->id,
                'public_key' => $validated['p256'],
                'auth_token' => $validated['auth'],
            ],
        );

        return response()->json(['id' => $subscription->id], 201);
    }

    public function destroy(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'endpoint' => ['required', 'string', 'max:512'],
        ]);

        $deleted = $request->user()
            ->webPushSubscriptions()
            ->where('endpoint', $validated['endpoint'])
            ->delete();

        return response()->json(['ok' => true, 'deleted' => $deleted]);
    }
}
