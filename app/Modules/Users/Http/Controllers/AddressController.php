<?php

namespace App\Modules\Users\Http\Controllers;

use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Users\Http\Resources\UserAddressResource;
use App\Modules\Users\Models\UserAddress;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AddressController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $addresses = $request->user()
            ->addresses()
            ->orderByDesc('is_default')
            ->orderByDesc('id')
            ->get();

        return response()->json([
            'data' => $addresses
                ->map(fn (UserAddress $address) => (new UserAddressResource($address))->resolve($request))
                ->values()
                ->all(),
        ]);
    }

    public function store(Request $request, AuditLogger $audit): JsonResponse
    {
        $validated = $this->validateAddress($request);
        $user = $request->user();

        $address = DB::transaction(function () use ($user, $validated): UserAddress {
            $makeDefault = (bool) ($validated['is_default'] ?? false)
                || ! $user->addresses()->exists();

            if ($makeDefault) {
                $user->addresses()->update(['is_default' => false]);
            }

            return $user->addresses()->create([
                ...$validated,
                'is_default' => $makeDefault,
            ]);
        });

        $audit->log('user.address_created', $request->user(), $address, [
            'label' => $address->displayLabel(),
        ]);

        return response()->json(
            (new UserAddressResource($address))->resolve($request),
            201,
        );
    }

    public function update(Request $request, UserAddress $address, AuditLogger $audit): JsonResponse
    {
        $this->assertOwner($request, $address);

        $validated = $this->validateAddress($request);

        DB::transaction(function () use ($request, $address, $validated): void {
            $wasDefault = $address->is_default;

            if (($validated['is_default'] ?? false) === true) {
                $request->user()->addresses()->whereKeyNot($address->id)->update(['is_default' => false]);
            } elseif ($wasDefault && array_key_exists('is_default', $validated) && $validated['is_default'] === false) {
                $replacement = $request->user()->addresses()
                    ->whereKeyNot($address->id)
                    ->orderByDesc('id')
                    ->first();

                $replacement?->forceFill(['is_default' => true])->save();
            }

            $address->fill($validated)->save();
        });

        $audit->log('user.address_updated', $request->user(), $address, [
            'label' => $address->displayLabel(),
        ]);

        return response()->json((new UserAddressResource($address->refresh()))->resolve($request));
    }

    public function destroy(Request $request, UserAddress $address, AuditLogger $audit): JsonResponse
    {
        $this->assertOwner($request, $address);

        $wasDefault = $address->is_default;

        DB::transaction(function () use ($request, $address, $wasDefault): void {
            $address->delete();

            if ($wasDefault) {
                $request->user()->addresses()
                    ->orderByDesc('id')
                    ->first()
                    ?->forceFill(['is_default' => true])
                    ->save();
            }
        });

        $audit->log('user.address_deleted', $request->user(), $address, [
            'label' => $address->displayLabel(),
        ]);

        return response()->json(null, 204);
    }

    public function setDefault(Request $request, UserAddress $address): JsonResponse
    {
        $this->assertOwner($request, $address);

        DB::transaction(function () use ($request, $address): void {
            $request->user()->addresses()->update(['is_default' => false]);
            $address->forceFill(['is_default' => true])->save();
        });

        return response()->json((new UserAddressResource($address->refresh()))->resolve($request));
    }

    /**
     * @return array<string, mixed>
     */
    private function validateAddress(Request $request): array
    {
        return $request->validate([
            'label' => ['nullable', 'string', 'max:40'],
            'name' => ['required', 'string', 'max:120'],
            'phone' => ['required', 'string', 'max:40'],
            'address' => ['required', 'string', 'max:500'],
            'city' => ['nullable', 'string', 'max:120'],
            'region' => ['nullable', 'string', 'max:120'],
            'postal_code' => ['nullable', 'string', 'max:20'],
            'is_default' => ['nullable', 'boolean'],
        ]);
    }

    private function assertOwner(Request $request, UserAddress $address): void
    {
        if ($address->user_id !== $request->user()->id) {
            abort(404);
        }
    }
}
