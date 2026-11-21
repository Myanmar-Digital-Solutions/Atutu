<?php

namespace App\Modules\Mingalarpar\Http\Controllers;

use App\Modules\Mingalarpar\Http\Resources\MingalarparCardResource;
use App\Modules\Mingalarpar\Http\Resources\MingalarparPartnerResource;
use App\Modules\Mingalarpar\Models\MingalarparOffer;
use App\Modules\Mingalarpar\Models\MingalarparPartner;
use App\Modules\Mingalarpar\Models\MingalarparTier;
use App\Modules\Mingalarpar\Services\MingalarparService;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Users\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class MingalarparAdminController extends Controller
{
    public function grant(Request $request, MingalarparService $service): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'offer_id' => ['required', 'integer', 'exists:mingalarpar_offers,id'],
            'expires_at' => ['nullable', 'date', 'after:now'],
        ]);

        $user = User::query()->findOrFail($validated['user_id']);
        $offer = MingalarparOffer::query()->findOrFail($validated['offer_id']);

        $expiresAt = isset($validated['expires_at'])
            ? \Illuminate\Support\Carbon::parse($validated['expires_at'])
            : null;

        $card = $service->grant($request->user(), $user, $offer, $expiresAt);
        $card->loadMissing(['tier', 'offer']);
        $card->offer?->loadCount('cards');

        return response()->json([
            'data' => (new MingalarparCardResource($card))->resolve($request),
        ], 201);
    }

    public function upsertPartner(Request $request, MingalarparService $service): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'business_id' => ['required', 'integer', 'exists:businesses,id'],
            'status' => ['nullable', Rule::in(MingalarparPartner::STATUSES)],
            'tier_discounts' => ['nullable', 'array'],
            'tier_discounts.*' => ['integer', 'min:0', 'max:100'],
            'max_discount' => ['nullable', 'integer', 'min:0'],
            'min_spend' => ['nullable', 'integer', 'min:0'],
            'monthly_limit_per_user' => ['nullable', 'integer', 'min:0'],
            'daily_limit_per_user' => ['nullable', 'integer', 'min:0', 'max:20'],
            'note' => ['nullable', 'string', 'max:500'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $tierKeys = MingalarparTier::query()->pluck('key')->all();

        foreach (array_keys($validated['tier_discounts'] ?? []) as $key) {
            if (! in_array($key, $tierKeys, true)) {
                throw ValidationException::withMessages([
                    'tier_discounts' => ['Unknown Mingalarpar tier key: '.$key],
                ]);
            }
        }

        $partner = $service->upsertPartner($request->user(), $validated);

        return response()->json([
            'data' => (new MingalarparPartnerResource($partner))->resolve($request),
        ], 201);
    }

    private function authorizeAdmin(Request $request): void
    {
        abort_unless($request->user()?->isAdmin(), 403, 'Administrator access is required.');
    }
}
