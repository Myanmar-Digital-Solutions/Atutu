<?php

namespace App\Modules\Users\Http\Controllers;

use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Shared\Models\City;
use App\Modules\Users\Http\Requests\UpdateProfileRequest;
use App\Modules\Users\Http\Resources\UserResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MeController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        return response()->json(
            (new UserResource($request->user()))->resolve($request),
        );
    }

    public function update(UpdateProfileRequest $request, AuditLogger $audit): JsonResponse
    {
        $user = $request->user();
        $user->fill($request->safe()->only([
            'name',
            'username',
            'account_type',
            'about',
            'date_of_birth',
            'gender',
            'location',
            'website',
            'discoverable',
            'message_privacy',
            'call_privacy',
            'ringtone_style',
            'caller_identity',
            'last_seen_visibility',
            'profile_photo_visibility',
            'location_privacy',
            'moments_visible_days',
            'read_receipts',
            'push_notifications',
            'push_previews',
        ]));

        $location = $request->safe()->only(['latitude', 'longitude', 'city']);

        if (array_key_exists('latitude', $location)) {
            $user->location_lat = $location['latitude'];
        }
        if (array_key_exists('longitude', $location)) {
            $user->location_lng = $location['longitude'];
        }
        if (array_key_exists('city', $location)) {
            $user->location_city = $location['city'];
        }
        if ($location !== []) {
            $user->location_updated_at = now();
        }

        $market = $request->safe()->only(['country_code', 'city_id']);

        if (array_key_exists('city_id', $market)) {
            if ($market['city_id'] === null) {
                $user->city_id = null;

                if (array_key_exists('country_code', $market)) {
                    $user->country_code = $market['country_code'];
                }
            } else {
                $city = City::query()->find((int) $market['city_id']);

                if ($city !== null) {
                    $user->city_id = $city->id;
                    $user->country_code = $city->country_code;
                }
            }
        } elseif (array_key_exists('country_code', $market)) {
            $user->country_code = $market['country_code'];
            $user->city_id = null;
        }

        $user->save();

        $audit->log('profile.updated', $user, $user, [
            'fields' => array_keys($request->safe()->toArray()),
        ]);

        return response()->json(
            (new UserResource($user->refresh()))->resolve($request),
        );
    }
}
