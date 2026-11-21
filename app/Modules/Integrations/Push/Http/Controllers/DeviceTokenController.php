<?php

namespace App\Modules\Integrations\Push\Http\Controllers;

use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Users\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class DeviceTokenController extends Controller
{
    public function store(Request $request, AuditLogger $audit): JsonResponse
    {
        $validated = $request->validate([
            'token' => ['required', 'string', 'max:512'],
            'platform' => ['required', Rule::in(['android', 'ios', 'web'])],
            'device_name' => ['nullable', 'string', 'max:120'],
        ]);

        /** @var User $user */
        $user = $request->user();

        $deviceToken = $user->deviceTokens()->updateOrCreate(
            ['token' => $validated['token']],
            [
                'platform' => $validated['platform'],
                'device_name' => $validated['device_name'] ?? null,
                'last_used_at' => now(),
            ],
        );

        $audit->log('push_token.registered', $user, null, [
            'platform' => $validated['platform'],
        ]);

        return response()->json([
            'id' => $deviceToken->id,
            'platform' => $deviceToken->platform,
        ], 201);
    }

    public function destroy(Request $request, AuditLogger $audit): JsonResponse
    {
        $validated = $request->validate([
            'token' => ['required', 'string', 'max:512'],
        ]);

        $deleted = $request->user()
            ->deviceTokens()
            ->where('token', $validated['token'])
            ->delete();

        $audit->log('push_token.removed', $request->user(), null, ['deleted' => $deleted]);

        return response()->json(['ok' => true]);
    }
}
