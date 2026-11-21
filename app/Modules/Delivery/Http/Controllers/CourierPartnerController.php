<?php

namespace App\Modules\Delivery\Http\Controllers;

use App\Modules\Delivery\Http\Resources\CourierPartnerResource;
use App\Modules\Delivery\Services\CourierPartnerService;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Shop\Models\Vendor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CourierPartnerController extends Controller
{
    public function show(Request $request, CourierPartnerService $partners): JsonResponse
    {
        $user = $request->user();
        $vendor = $user->vendor()->first();
        $partner = $partners->forUser($user);

        return response()->json([
            'data' => [
                'eligible' => $vendor !== null && $vendor->isActive(),
                'reason' => $this->reason($vendor),
                'vendor' => $vendor === null ? null : [
                    'id' => $vendor->id,
                    'name' => $vendor->name,
                    'slug' => $vendor->slug,
                    'status' => $vendor->status,
                    'is_verified' => (bool) $vendor->is_verified,
                ],
                'partner' => $partner === null
                    ? null
                    : (new CourierPartnerResource($partner->load(['vendor', 'user'])))->resolve($request),
                'defaults' => $partners->defaults(),
            ],
        ]);
    }

    public function store(Request $request, CourierPartnerService $partners): JsonResponse
    {
        $validated = $request->validate($this->rules());
        $partner = $partners->apply($request->user(), $validated);

        return response()->json([
            'data' => (new CourierPartnerResource($partner))->resolve($request),
        ], 201);
    }

    public function update(Request $request, CourierPartnerService $partners): JsonResponse
    {
        $partner = $partners->forUser($request->user());

        if ($partner === null) {
            abort(404, 'You do not have a courier partner profile yet.');
        }

        $validated = $request->validate($this->rules(partial: true));
        $partner = $partners->updateProfile($partner, $validated);

        return response()->json([
            'data' => (new CourierPartnerResource($partner))->resolve($request),
        ]);
    }

    private function reason(?Vendor $vendor): ?string
    {
        if ($vendor === null) {
            return 'business_profile_required';
        }

        if (! $vendor->isActive()) {
            return 'business_profile_inactive';
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function rules(bool $partial = false): array
    {
        $presence = $partial ? 'sometimes' : 'required';

        return [
            'name' => [$presence, 'string', 'max:80'],
            'tagline' => ['nullable', 'string', 'max:140'],
            'phone' => [$presence, 'string', 'max:32'],
            'color' => ['nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'base_fee' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'per_kg' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'per_km' => ['nullable', 'integer', 'min:0', 'max:100000'],
        ];
    }
}
