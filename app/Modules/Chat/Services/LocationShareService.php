<?php

namespace App\Modules\Chat\Services;

use App\Modules\Chat\Events\LocationShareEnded;
use App\Modules\Chat\Events\LocationShareStarted;
use App\Modules\Chat\Events\LocationShareUpdated;
use App\Modules\Chat\Events\MessageSent;
use App\Modules\Chat\Models\Conversation;
use App\Modules\Chat\Models\LocationShare;
use App\Modules\Chat\Models\Message;
use App\Modules\Shared\Http\Concerns\BroadcastsSafely;
use App\Modules\Users\Models\User;
use App\Modules\Users\Services\UserPrivacyService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class LocationShareService
{
    use BroadcastsSafely;

    public function __construct(
        private readonly UserPrivacyService $privacy,
        private readonly SpecialMessageService $messages,
    ) {}

    /**
     * Start a location share, optionally posting a `location` message in a
     * conversation. Returns the share and the chat message when one was posted.
     *
     * @param  array<string, mixed>  $data
     * @return array{0: LocationShare, 1: ?Message}
     */
    public function start(User $sharer, array $data, ?Conversation $conversation = null): array
    {
        $this->assertCanShare($sharer);

        $clientId = $this->clientId($data);
        $replyToId = isset($data['reply_to_id']) ? (int) $data['reply_to_id'] : null;

        if ($conversation !== null && $replyToId !== null
            && ! $conversation->messages()->whereKey($replyToId)->exists()) {
            throw ValidationException::withMessages([
                'reply_to_id' => ['The message being replied to is not part of this conversation.'],
            ]);
        }

        if ($conversation !== null && $clientId !== null) {
            $existing = $this->existingForClientId($conversation, $sharer->id, $clientId);

            if ($existing !== null) {
                return [$existing, $existing->message];
            }
        }

        [$audience, $visibleTo] = $this->normaliseAudience($sharer, $conversation, $data);

        $isLive = (bool) ($data['is_live'] ?? true);
        $expiresAt = $isLive ? now()->addMinutes($this->durationMinutes($data)) : null;
        $point = $this->point($data);
        $previous = $this->sharesToSupersede($sharer, $conversation, $data);

        try {
            [$share, $message] = DB::transaction(function () use (
                $sharer,
                $conversation,
                $data,
                $audience,
                $visibleTo,
                $isLive,
                $expiresAt,
                $point,
                $clientId,
                $replyToId,
                $previous,
            ): array {
                foreach ($previous as $old) {
                    $old->forceFill([
                        'status' => LocationShare::STATUS_STOPPED,
                        'stopped_at' => now(),
                    ])->save();
                }

                $share = LocationShare::query()->create([
                    'conversation_id' => $conversation?->id,
                    'user_id' => $sharer->id,
                    'source_type' => $data['source_type'] ?? null,
                    'source_id' => $data['source_id'] ?? null,
                    'label' => $this->label($data),
                    'address' => $data['address'] ?? null,
                    'latitude' => $point['latitude'],
                    'longitude' => $point['longitude'],
                    'accuracy_m' => $point['accuracy_m'],
                    'heading' => $point['heading'],
                    'speed_kph' => $point['speed_kph'],
                    'is_live' => $isLive,
                    'audience' => $audience,
                    'visible_to' => $visibleTo === [] ? null : $visibleTo,
                    'status' => LocationShare::STATUS_ACTIVE,
                    'expires_at' => $expiresAt,
                    'last_updated_at' => now(),
                ]);

                $share->updates()->create($point + ['user_id' => $sharer->id]);

                $message = null;

                if ($conversation !== null) {
                    $message = $this->messages->create(
                        $conversation,
                        $sharer,
                        'location',
                        $this->messageBody($data, $isLive),
                        $share,
                        $clientId,
                        $replyToId,
                    );

                    $share->forceFill([
                        'conversation_id' => $conversation->id,
                        'message_id' => $message->id,
                    ])->save();
                }

                return [$share, $message];
            });
        } catch (UniqueConstraintViolationException $exception) {
            $existing = $conversation === null || $clientId === null
                ? null
                : $this->existingForClientId($conversation, $sharer->id, $clientId);

            if ($existing === null) {
                throw $exception;
            }

            return [$existing, $existing->message];
        }

        $share->load(['user']);

        foreach ($previous as $old) {
            $this->broadcastEnded($old->fresh('user'), LocationShare::STATUS_STOPPED);
        }

        if ($message !== null) {
            $this->broadcastSafely(new MessageSent($message));
        }

        $this->broadcastSafely(new LocationShareStarted($share, $this->viewerIds($share)));

        return [$share, $message];
    }

    /**
     * Append a fresh coordinate to an active live share.
     *
     * @param  array<string, mixed>  $data
     */
    public function push(User $sharer, LocationShare $share, array $data): LocationShare
    {
        $this->assertOwner($sharer, $share);

        if (! $share->isLive()) {
            throw ValidationException::withMessages([
                'is_live' => ['Only live location shares can receive updates.'],
            ]);
        }

        if ($share->status !== LocationShare::STATUS_ACTIVE) {
            abort(410, 'This location share is no longer active.');
        }

        if ($share->hasExpired()) {
            $this->markExpired($share);

            abort(410, 'This location share has expired.');
        }

        $point = $this->point($data);

        $share->forceFill([
            'latitude' => $point['latitude'],
            'longitude' => $point['longitude'],
            'accuracy_m' => $point['accuracy_m'],
            'heading' => $point['heading'],
            'speed_kph' => $point['speed_kph'],
            'last_updated_at' => now(),
        ])->save();

        $update = $share->updates()->create($point + ['user_id' => $sharer->id]);

        $share->load('user');

        $this->broadcastSafely(new LocationShareUpdated(
            $share,
            $update,
            $this->viewerIds($share),
        ));

        return $share;
    }

    /**
     * Stop sharing immediately. Recipients lose access to the coordinates.
     */
    public function stop(User $sharer, LocationShare $share): LocationShare
    {
        $this->assertOwner($sharer, $share);

        if ($share->status !== LocationShare::STATUS_ACTIVE) {
            return $share;
        }

        $viewers = $this->viewerIds($share);

        $share->forceFill([
            'status' => LocationShare::STATUS_STOPPED,
            'stopped_at' => now(),
        ])->save();

        $share->load('user');

        $this->broadcastSafely(new LocationShareEnded(
            $share,
            $viewers,
            LocationShare::STATUS_STOPPED,
        ));

        return $share;
    }

    /**
     * Mark every live share whose timer elapsed. Returns how many were closed.
     */
    public function expireDue(): int
    {
        $expired = 0;

        LocationShare::query()
            ->where('status', LocationShare::STATUS_ACTIVE)
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now())
            ->orderBy('id')
            ->chunkById(100, function (Collection $shares) use (&$expired): void {
                foreach ($shares as $share) {
                    $this->markExpired($share);
                    $expired++;
                }
            });

        return $expired;
    }

    public function canView(User $viewer, LocationShare $share): bool
    {
        if ($viewer->id === $share->user_id) {
            return true;
        }

        if (! $share->isActive()) {
            return false;
        }

        return in_array($viewer->id, $this->viewerIds($share), true);
    }

    public function canManage(User $viewer, LocationShare $share): bool
    {
        return $viewer->id === $share->user_id;
    }

    /**
     * Every user who may receive this share's coordinates right now. The owner
     * is always included so their other devices stay in sync.
     *
     * @return list<int>
     */
    public function viewerIds(LocationShare $share): array
    {
        $owner = $share->user;

        if (! $owner instanceof User) {
            return [];
        }

        $candidates = $this->candidateIds($share);

        if ($candidates === []) {
            return [$owner->id];
        }

        $ids = [$owner->id];

        foreach (User::query()->whereKey($candidates)->get() as $candidate) {
            if ($candidate->id === $owner->id || $candidate->isBanned()) {
                continue;
            }

            if ($this->privacy->canViewLocation($candidate, $owner)) {
                $ids[] = $candidate->id;
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * @return Collection<int, LocationShare>
     */
    public function visibleInConversation(User $viewer, Conversation $conversation): Collection
    {
        return LocationShare::query()
            ->active()
            ->where('conversation_id', $conversation->id)
            ->with(['user', 'latestUpdate'])
            ->latest('last_updated_at')
            ->get()
            ->filter(fn (LocationShare $share) => $this->canView($viewer, $share))
            ->values();
    }

    /**
     * Active shares the viewer can see across chat and other modules.
     *
     * @return Collection<int, LocationShare>
     */
    public function visibleFor(User $viewer): Collection
    {
        return LocationShare::query()
            ->active()
            ->where(function ($query) use ($viewer): void {
                $query->where('user_id', $viewer->id)
                    ->orWhere(fn ($inner) => $inner
                        ->whereNotNull('conversation_id')
                        ->whereHas('conversation.participants', fn ($participants) => $participants
                            ->whereKey($viewer->id)))
                    ->orWhere(fn ($inner) => $inner
                        ->whereJsonContains('visible_to', $viewer->id));
            })
            ->with(['user', 'latestUpdate'])
            ->latest('last_updated_at')
            ->limit(100)
            ->get()
            ->filter(fn (LocationShare $share) => $this->canView($viewer, $share))
            ->values();
    }

    private function markExpired(LocationShare $share): void
    {
        $viewers = $this->viewerIds($share);

        $share->forceFill([
            'status' => LocationShare::STATUS_EXPIRED,
            'stopped_at' => now(),
        ])->save();

        $this->broadcastEnded($share->fresh('user'), LocationShare::STATUS_EXPIRED, $viewers);
    }

    private function broadcastEnded(
        LocationShare $share,
        string $reason,
        ?array $viewers = null,
    ): void {
        $this->broadcastSafely(new LocationShareEnded(
            $share,
            $viewers ?? $this->viewerIds($share),
            $reason,
        ));
    }

    private function assertCanShare(User $sharer): void
    {
        if ($sharer->isBanned()) {
            abort(403, 'You cannot share a location.');
        }

        if ($sharer->location_privacy === User::PRIVACY_NOBODY) {
            abort(403, 'Location sharing is disabled in your privacy settings.');
        }
    }

    private function assertOwner(User $user, LocationShare $share): void
    {
        if ($share->user_id !== $user->id) {
            abort(403, 'You can only manage your own location share.');
        }
    }

    /**
     * @return list<int>
     */
    private function candidateIds(LocationShare $share): array
    {
        if ($share->conversation_id !== null) {
            $ids = Conversation::query()
                ->whereKey($share->conversation_id)
                ->first()
                ?->participants()
                ->pluck('users.id')
                ->map(fn ($id) => (int) $id)
                ->all() ?? [];

            if ($share->audience === LocationShare::AUDIENCE_SELECTED) {
                $ids = array_values(array_intersect($ids, $share->visibleToIds()));
            }

            return $ids;
        }

        return $share->visibleToIds();
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{0: string, 1: list<int>}
     */
    private function normaliseAudience(User $sharer, ?Conversation $conversation, array $data): array
    {
        $audience = (string) ($data['audience'] ?? (
            $conversation !== null
                ? LocationShare::AUDIENCE_CONVERSATION
                : LocationShare::AUDIENCE_SELECTED
        ));

        if (! in_array($audience, [
            LocationShare::AUDIENCE_CONVERSATION,
            LocationShare::AUDIENCE_SELECTED,
        ], true)) {
            throw ValidationException::withMessages([
                'audience' => ['The audience must be conversation or selected.'],
            ]);
        }

        if ($conversation === null) {
            $audience = LocationShare::AUDIENCE_SELECTED;
        }

        $visibleTo = collect($data['visible_to'] ?? [])
            ->map(fn ($id) => (int) $id)
            ->filter(fn (int $id) => $id > 0 && $id !== $sharer->id)
            ->unique()
            ->values()
            ->all();

        $max = max(1, (int) config('atutu.locations.max_audience', 50));

        if (count($visibleTo) > $max) {
            throw ValidationException::withMessages([
                'visible_to' => ["You can share with at most {$max} people at a time."],
            ]);
        }

        if ($audience === LocationShare::AUDIENCE_SELECTED && $visibleTo === []) {
            throw ValidationException::withMessages([
                'visible_to' => ['Choose at least one person who may see your location.'],
            ]);
        }

        if ($conversation !== null) {
            $participants = $conversation->participants()
                ->pluck('users.id')
                ->map(fn ($id) => (int) $id)
                ->all();

            $outsiders = array_diff($visibleTo, $participants);

            if ($outsiders !== []) {
                throw ValidationException::withMessages([
                    'visible_to' => ['Everyone selected must be a participant of this conversation.'],
                ]);
            }

            return [
                $audience,
                $audience === LocationShare::AUDIENCE_SELECTED ? $visibleTo : [],
            ];
        }

        foreach (User::query()->whereKey($visibleTo)->get() as $viewer) {
            if (! $this->privacy->canViewLocation($viewer, $sharer)) {
                throw ValidationException::withMessages([
                    'visible_to' => ['Some selected people cannot see your location under your privacy settings.'],
                ]);
            }
        }

        return [$audience, $visibleTo];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return Collection<int, LocationShare>
     */
    private function sharesToSupersede(
        User $sharer,
        ?Conversation $conversation,
        array $data,
    ): Collection {
        $query = LocationShare::query()
            ->where('user_id', $sharer->id)
            ->where('is_live', true)
            ->active()
            ->with('user');

        if ($conversation !== null) {
            $query->where('conversation_id', $conversation->id);
        } elseif (! empty($data['source_type']) && ! empty($data['source_id'])) {
            $query->where('source_type', $data['source_type'])
                ->where('source_id', (int) $data['source_id']);
        } else {
            return new Collection;
        }

        return $query->get();
    }

    private function existingForClientId(
        Conversation $conversation,
        int $userId,
        string $clientId,
    ): ?LocationShare {
        $message = $conversation->messages()
            ->where('user_id', $userId)
            ->where('client_id', $clientId)
            ->first();

        if ($message === null) {
            return null;
        }

        $message->loadMissing(['reference', 'sender', 'reactions', 'replyTo.sender']);

        $share = $message->reference;

        return $share instanceof LocationShare
            ? $share->setRelation('message', $message)->load('user')
            : null;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{latitude: float, longitude: float, accuracy_m: ?float, heading: ?float, speed_kph: ?float, recorded_at: Carbon}
     */
    private function point(array $data): array
    {
        return [
            'latitude' => (float) $data['latitude'],
            'longitude' => (float) $data['longitude'],
            'accuracy_m' => isset($data['accuracy_m']) ? (float) $data['accuracy_m'] : null,
            'heading' => isset($data['heading']) ? (float) $data['heading'] : null,
            'speed_kph' => isset($data['speed_kph']) ? (float) $data['speed_kph'] : null,
            'recorded_at' => now(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function durationMinutes(array $data): int
    {
        $default = (int) config('atutu.locations.default_duration_minutes', 60);
        $max = max(1, (int) config('atutu.locations.max_duration_minutes', 1440));
        $requested = (int) ($data['duration_minutes'] ?? $default);

        return min(max(1, $requested), $max);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function label(array $data): ?string
    {
        $label = trim((string) ($data['label'] ?? ''));

        return $label === '' ? null : Str::limit($label, 120, '');
    }

    /**
     * The message body stays generic because every conversation member receives
     * it; the label is only exposed through the permission-checked share.
     *
     * @param  array<string, mixed>  $data
     */
    private function messageBody(array $data, bool $isLive): string
    {
        return $isLive ? 'Shared live location' : 'Shared location';
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function clientId(array $data): ?string
    {
        $clientId = trim((string) ($data['client_id'] ?? ''));

        return $clientId === '' ? null : $clientId;
    }
}
