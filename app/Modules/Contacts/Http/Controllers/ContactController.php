<?php

namespace App\Modules\Contacts\Http\Controllers;

use App\Modules\Contacts\Http\Requests\SyncContactsRequest;
use App\Modules\Contacts\Http\Resources\ContactResource;
use App\Modules\Contacts\Models\Contact;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Shared\Support\BlindIndex;
use App\Modules\Shared\Support\ContactPhone;
use App\Modules\Users\Http\Resources\UserResource;
use App\Modules\Users\Models\User;
use App\Modules\Users\Services\UserPrivacyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

class ContactController extends Controller
{
    /**
     * Mirrors the device address book into the database and resolves which
     * contacts already belong to Atutu accounts.
     */
    public function sync(
        SyncContactsRequest $request,
        UserPrivacyService $privacy,
        AuditLogger $audit,
    ): JsonResponse {
        $user = $request->user();
        $countryCode = (string) config('atutu.default_country_code', '95');
        $now = now();
        $entries = [];

        foreach ($request->validated('contacts') as $contact) {
            $name = trim((string) ($contact['name'] ?? ''));
            $name = $name === '' ? null : $name;

            foreach ($contact['phones'] as $raw) {
                $phone = ContactPhone::toE164((string) $raw, $countryCode);

                if ($phone === null) {
                    continue;
                }

                if (! array_key_exists($phone, $entries) || ($entries[$phone] === null && $name !== null)) {
                    $entries[$phone] = $name;
                }
            }
        }

        if ($entries === []) {
            return response()->json(['synced' => 0, 'matched' => 0, 'users' => []]);
        }

        $blockedIds = $privacy->blockedUserIds($user);

        $phoneIndexes = array_values(array_filter(array_map(
            static fn (string $phone): ?string => BlindIndex::phone($phone),
            array_keys($entries),
        )));

        $matches = User::query()
            ->whereIn('phone_index', $phoneIndexes)
            ->whereKeyNot($user->id)
            ->whereNull('deactivated_at')
            ->whereNotIn('id', $blockedIds)
            ->get()
            ->keyBy('phone');

        DB::transaction(function () use ($user, $entries, $matches, $now): void {
            foreach ($entries as $phone => $name) {
                Contact::query()->updateOrCreate(
                    ['user_id' => $user->id, 'phone' => $phone],
                    [
                        'name' => $name,
                        'matched_user_id' => $matches->get($phone)?->id,
                        'last_synced_at' => $now,
                    ],
                );
            }

            Contact::query()
                ->where('user_id', $user->id)
                ->whereNotIn('phone', array_keys($entries))
                ->delete();
        });

        $contacts = Contact::query()
            ->where('user_id', $user->id)
            ->with('matchedUser')
            ->get();

        $matchedUsers = $contacts
            ->pluck('matchedUser')
            ->filter()
            ->unique('id')
            ->values();

        $audit->log('contacts.synced', $user, null, ['contacts' => $contacts->count()]);

        return response()->json([
            'synced' => $contacts->count(),
            'matched' => $contacts->whereNotNull('matched_user_id')->count(),
            'users' => UserResource::collection($matchedUsers)->resolve(),
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        $contacts = Contact::query()
            ->where('user_id', $request->user()->id)
            ->with('matchedUser')
            ->orderByRaw('name is null, name')
            ->get();

        return response()->json([
            'data' => ContactResource::collection($contacts)->resolve(),
        ]);
    }

    public function destroyAll(Request $request, AuditLogger $audit): Response
    {
        $deleted = Contact::query()
            ->where('user_id', $request->user()->id)
            ->delete();

        $audit->log('contacts.deleted', $request->user(), null, ['contacts' => $deleted]);

        return response()->noContent();
    }

    public function destroy(Request $request, Contact $contact): Response
    {
        abort_unless($contact->user_id === $request->user()->id, 404);

        $contact->delete();

        return response()->noContent();
    }
}
