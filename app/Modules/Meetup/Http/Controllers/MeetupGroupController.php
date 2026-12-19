<?php

namespace App\Modules\Meetup\Http\Controllers;

use App\Modules\Meetup\Models\MeetupEvent;
use App\Modules\Meetup\Models\MeetupGroup;
use App\Modules\Meetup\Models\MeetupGroupMember;
use App\Modules\Meetup\Support\MeetupAccess;
use App\Modules\Meetup\Support\MeetupCategories;
use App\Modules\Meetup\Support\MeetupCounters;
use App\Modules\Meetup\Support\MeetupConversations;
use App\Modules\Meetup\Support\MeetupDefaults;
use App\Modules\Meetup\Support\MeetupFacts;
use App\Modules\Meetup\Support\MeetupNotifier;
use App\Modules\Meetup\Support\MeetupPayload;
use App\Modules\Meetup\Support\MeetupPhotoStorage;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Shared\Uploads\UploadRules;
use App\Modules\Users\Models\User;
use App\Modules\Users\Services\UserPrivacyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The group: creating it, joining it, and running its roster.
 *
 * Every mutating action resolves the group through `MeetupAccess` first. That ordering is
 * the whole privacy story for a private group — an id guess on any endpoint here has
 * nothing to read if the caller is not on the roster.
 */
class MeetupGroupController extends Controller
{
    /**
     * The policy columns that hold a value rather than an absence.
     *
     * @var list<string>
     */
    private const INHERITABLE = ['visibility', 'join_policy', 'post_policy', 'timezone', 'theme_color'];

    public function __construct(
        private readonly MeetupPayload $payload,
        private readonly MeetupCounters $counters,
        private readonly MeetupNotifier $notifier,
        private readonly MeetupPhotoStorage $photos,
        private readonly MeetupConversations $conversations,
        private readonly MeetupFacts $facts,
        private readonly AuditLogger $audit,
    ) {}

    public function show(Request $request, MeetupGroup $group): JsonResponse
    {
        $user = $request->user();
        MeetupAccess::assertCanRead($group, $user);

        $group->increment('views_count');

        // A draft is a half-written plan, so it stays on the organiser's own screen; everyone
        // else sees only what was announced. Cancelled events stay listed either way — the
        // member who booked has to be able to see that it is off.
        $events = $group->events()
            ->when(
                MeetupAccess::manages($group, $user),
                fn ($query) => $query->whereIn('status', [MeetupEvent::STATUS_PUBLISHED, MeetupEvent::STATUS_DRAFT]),
                fn ($query) => $query->published(),
            )
            ->where('starts_at', '>=', now()->subDays(2))
            ->orderBy('starts_at')
            ->limit(20)
            ->get();

        $posts = $group->posts()->topLevel()->visible()->with(['author', 'replies.author', 'reactions'])
            ->orderByDesc('is_pinned')->latest('id')->limit(20)->get();

        return response()->json([
            'group' => $this->payload->group($group->fresh(), $user, full: true),
            'events' => $this->payload->events($events, $user),
            'posts' => $this->payload->posts($posts, $user),
            'past_events' => $group->events()->published()->where('starts_at', '<', now()->subDays(2))
                ->orderByDesc('starts_at')->limit(10)->count(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate($this->groupRules(creating: true));
        $user = $request->user();

        $cover = $request->hasFile('cover')
            ? $this->photos->store($request->file('cover'), 'groups')
            : ($validated['cover_image'] ?? null);

        $group = DB::transaction(function () use ($validated, $user, $cover): MeetupGroup {
            $group = MeetupGroup::create([
                ...collect(MeetupDefaults::withoutBlanks($validated, self::INHERITABLE))->except(['cover_image', 'tags'])->all(),
                'slug' => $this->uniqueSlug($validated['name']),
                'owner_user_id' => $user->id,
                'category' => $validated['category'],
                'tags' => $this->tags($validated['tags'] ?? null),
                'cover_image' => $cover,
                'latitude' => $validated['latitude'] ?? null,
                'longitude' => $validated['longitude'] ?? null,
                // Stated as plainly as the schema states them, because the 201 body is built from
                // this model and a key the form never reached would echo back as null.
                'visibility' => $validated['visibility'] ?? MeetupGroup::VISIBILITY_PUBLIC,
                'join_policy' => $validated['join_policy'] ?? MeetupGroup::JOIN_OPEN,
                'post_policy' => $validated['post_policy'] ?? MeetupGroup::POST_MEMBERS,
                'timezone' => $validated['timezone'] ?? MeetupGroup::FALLBACK_TIMEZONE,
                'theme_color' => $validated['theme_color'] ?? MeetupGroup::THEME_COLOR,
            ]);

            MeetupGroupMember::create([
                'group_id' => $group->id,
                'user_id' => $user->id,
                'role' => MeetupGroupMember::ROLE_OWNER,
                'status' => MeetupGroupMember::STATUS_ACTIVE,
                'joined_at' => now(),
            ]);

            $this->counters->group($group);

            return $group;
        });

        $this->audit->log('meetup.group.created', $user, $group, ['category' => $group->category]);

        return response()->json(['group' => $this->payload->group($group, $user, full: true)], 201);
    }

    public function update(Request $request, MeetupGroup $group): JsonResponse
    {
        MeetupAccess::assertManages($group, $request->user());
        $validated = $request->validate($this->groupRules());

        $changes = MeetupDefaults::withoutBlanks(collect($validated)->except(['cover_image', 'tags'])->all(), self::INHERITABLE);

        if ($request->hasFile('cover')) {
            $this->photos->delete($group->cover_image);
            $changes['cover_image'] = $this->photos->store($request->file('cover'), 'groups');
        } elseif (array_key_exists('cover_image', $validated)) {
            $changes['cover_image'] = $validated['cover_image'];
        }

        if (array_key_exists('tags', $validated)) {
            $changes['tags'] = $this->tags($validated['tags']);
        }

        $group->fill($changes)->save();
        $this->counters->group($group);
        $this->audit->log('meetup.group.updated', $request->user(), $group, ['fields' => array_keys($changes)]);

        return response()->json(['group' => $this->payload->group($group->fresh(), $request->user(), full: true)]);
    }

    /**
     * Archiving keeps the history and stops everything: no new joins, no new events.
     */
    public function archive(Request $request, MeetupGroup $group): JsonResponse
    {
        MeetupAccess::assertManages($group, $request->user());

        $group->forceFill(['status' => MeetupGroup::STATUS_ARCHIVED, 'join_policy' => MeetupGroup::JOIN_CLOSED])->save();
        $this->audit->log('meetup.group.archived', $request->user(), $group);

        return response()->json(['group' => $this->payload->group($group, $request->user(), full: true)]);
    }

    public function join(Request $request, MeetupGroup $group): JsonResponse
    {
        $user = $request->user();

        // A private group has no front door: an outsider cannot ask their way in, they have
        // to be invited. Answering 403 rather than 404 is deliberate here — the group is
        // reachable by link from a member, so hiding its existence would break the invite flow.
        MeetupAccess::assertCanRead($group, $user);
        abort_unless($group->status === MeetupGroup::STATUS_ACTIVE, 410, 'This group is closed.');
        abort_if($group->join_policy === MeetupGroup::JOIN_CLOSED, 403, 'This group is not taking members.');
        abort_if($user->isBanned(), 403, 'Your account cannot join groups.');

        $validated = $request->validate(['message' => ['nullable', 'string', 'max:300']]);
        $existing = MeetupGroupMember::query()->where('group_id', $group->id)->where('user_id', $user->id)->first();

        if ($existing !== null && $existing->status === MeetupGroupMember::STATUS_BANNED) {
            abort(403, 'You cannot join this group.');
        }

        if ($existing?->isActive()) {
            return response()->json(['group' => $this->payload->group($group, $user, full: true), 'status' => 'active']);
        }

        $needsApproval = $group->join_policy === MeetupGroup::JOIN_APPROVED;
        $row = $existing ?? new MeetupGroupMember(['group_id' => $group->id, 'user_id' => $user->id]);

        $row->fill([
            'status' => $needsApproval ? MeetupGroupMember::STATUS_PENDING : MeetupGroupMember::STATUS_ACTIVE,
            'role' => $row->role === MeetupGroupMember::ROLE_OWNER ? MeetupGroupMember::ROLE_OWNER : MeetupGroupMember::ROLE_MEMBER,
            'invite_source' => 'request',
            'message' => $validated['message'] ?? null,
            'joined_at' => $needsApproval ? null : now(),
        ])->save();

        if (! $needsApproval) {
            $this->counters->group($group);
            $this->facts->memberJoined($group->fresh(), $row);
        } else {
            $this->notifier->joinRequested($group, $user, $this->organiserIds($group), isInvite: false);
        }

        $this->audit->log('meetup.group.join', $user, $group, ['status' => $row->status]);

        return response()->json([
            'status' => $row->status,
            'group' => $this->payload->group($group->fresh(), $user, full: true),
        ], $needsApproval ? 202 : 200);
    }

    public function leave(Request $request, MeetupGroup $group): JsonResponse
    {
        $user = $request->user();
        $membership = MeetupAccess::membership($group, $user);

        abort_if($membership === null || ! $membership->isActive(), 404, 'You are not in this group.');

        DB::transaction(function () use ($group, $user, $membership): void {
            $membership->delete();

            if ($group->owner_user_id === $user->id) {
                $successor = $this->successor($group, $user->id);

                if ($successor === null) {
                    $group->forceFill([
                        'status' => MeetupGroup::STATUS_ARCHIVED,
                        'join_policy' => MeetupGroup::JOIN_CLOSED,
                    ])->save();
                } else {
                    $group->forceFill(['owner_user_id' => $successor->user_id])->save();
                    $successor->forceFill(['role' => MeetupGroupMember::ROLE_OWNER])->save();
                }
            }

            $this->counters->group($group->fresh());
        });

        $this->audit->log('meetup.group.left', $user, $group);

        return response()->json(['left' => true, 'group' => $this->payload->group($group->fresh(), $user, full: true)]);
    }

    /**
     * The roster is members-only for a private group; a public one shows who is coming
     * because that is the whole reason somebody browses it.
     */
    public function members(Request $request, MeetupGroup $group): JsonResponse
    {
        $user = $request->user();
        MeetupAccess::assertCanRead($group, $user);

        $validated = $request->validate([
            'status' => ['nullable', 'in:'.implode(',', MeetupGroupMember::STATUSES)],
            'limit' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);

        $rows = $group->members()->with('user')
            ->when(
                ($validated['status'] ?? null) !== null,
                fn ($query) => $query->where('status', $validated['status']),
                fn ($query) => $query->where('status', MeetupGroupMember::STATUS_ACTIVE),
            )
            ->orderByRaw("CASE role WHEN 'owner' THEN 0 WHEN 'organiser' THEN 1 ELSE 2 END")
            ->orderBy('joined_at')
            ->limit((int) ($validated['limit'] ?? 60))
            ->get();

        return response()->json([
            'members' => $this->payload->roster($rows, $user),
            'visibility' => $group->visibility,
        ]);
    }

    public function invite(Request $request, MeetupGroup $group): JsonResponse
    {
        MeetupAccess::assertManages($group, $request->user());
        $validated = $request->validate([
            'user_id' => ['required_without:username', 'nullable', 'integer'],
            'username' => ['required_without:user_id', 'nullable', 'string', 'max:60'],
            'message' => ['nullable', 'string', 'max:300'],
        ]);

        $peer = $this->findPeer($validated, $request->user());
        $privacy = app(UserPrivacyService::class);

        abort_unless($privacy->canStartConversation($request->user(), $peer), 403, 'That member cannot be contacted.');

        $row = MeetupGroupMember::query()->firstOrNew([
            'group_id' => $group->id,
            'user_id' => $peer->id,
        ]);

        $alreadyActive = $row->exists && $row->isActive();

        if (! $alreadyActive) {
            $row->fill([
                'status' => MeetupGroupMember::STATUS_PENDING,
                'invite_source' => 'invite',
                'message' => $validated['message'] ?? null,
                'decided_by' => $request->user()->id,
                'decided_at' => now(),
            ])->save();

            $this->notifier->joinRequested($group, $request->user(), [$peer->id], isInvite: true);
        }

        $this->audit->log('meetup.group.invited', $request->user(), $group, ['invited' => $peer->id]);

        return response()->json(['invited' => $peer->id, 'status' => $alreadyActive ? 'active' : 'pending'], $alreadyActive ? 200 : 202);
    }

    /**
     * One queue for both halves of the same conversation: a member asking to come in and
     * an invite the member has not answered.
     */
    public function decide(Request $request, MeetupGroup $group, int $member): JsonResponse
    {
        MeetupAccess::assertManages($group, $request->user());
        $validated = $request->validate(['decision' => ['required', 'in:approve,decline']]);

        $row = MeetupGroupMember::query()->where('group_id', $group->id)->whereKey($member)->firstOrFail();
        $approved = $validated['decision'] === 'approve';

        $row->markDecided($request->user(), $approved
            ? MeetupGroupMember::STATUS_ACTIVE
            : MeetupGroupMember::STATUS_DECLINED);

        $this->counters->group($group);

        if ($approved) {
            $this->facts->memberJoined($group->fresh(), $row);
        }

        if ($row->user !== null) {
            $this->notifier->membershipDecided($group, $row->user, $approved);
        }

        $this->audit->log('meetup.group.decision', $request->user(), $group, ['member' => $row->user_id, 'decision' => $validated['decision']]);

        return response()->json([
            'member' => ['user_id' => $row->user_id, 'status' => $row->status],
            'group' => $this->payload->group($group->fresh(), $request->user(), full: true),
        ]);
    }

    public function setRole(Request $request, MeetupGroup $group, int $member): JsonResponse
    {
        $actor = $request->user();
        MeetupAccess::assertManages($group, $actor);
        $validated = $request->validate(['role' => ['required', 'in:'.implode(',', [MeetupGroupMember::ROLE_ORGANISER, MeetupGroupMember::ROLE_MEMBER])]]);

        $row = MeetupGroupMember::query()->where('group_id', $group->id)->whereKey($member)->firstOrFail();

        abort_if($row->role === MeetupGroupMember::ROLE_OWNER, 403, 'The group owner is set by transfer, not by role.');
        abort_unless(
            $actor->id === $group->owner_user_id || $row->id !== MeetupAccess::membership($group, $actor)?->id,
            403,
            'Only the group owner can change that.',
        );

        $row->forceFill(['role' => $validated['role']])->save();

        $this->audit->log('meetup.group.role', $actor, $group, ['member' => $row->user_id, 'role' => $validated['role']]);

        return response()->json(['member' => ['user_id' => $row->user_id, 'role' => $row->role]]);
    }

    /**
     * Removing someone is reversible (they may ask again); banning them is not, so the two
     * are one endpoint with an explicit choice rather than a silent default.
     */
    public function remove(Request $request, MeetupGroup $group, int $member): JsonResponse
    {
        MeetupAccess::assertManages($group, $request->user());
        $validated = $request->validate(['ban' => ['nullable', 'boolean']]);

        $row = MeetupGroupMember::query()->where('group_id', $group->id)->whereKey($member)->firstOrFail();

        abort_if($row->role === MeetupGroupMember::ROLE_OWNER, 403, 'The owner cannot be removed.');

        $row->forceFill([
            'status' => filter_var($validated['ban'] ?? false, FILTER_VALIDATE_BOOLEAN)
                ? MeetupGroupMember::STATUS_BANNED
                : MeetupGroupMember::STATUS_DECLINED,
            'decided_by' => $request->user()->id,
            'decided_at' => now(),
        ])->save();

        $this->counters->group($group);
        $this->audit->log('meetup.member.removed', $request->user(), $group, ['member' => $row->user_id, 'banned' => $row->status === MeetupGroupMember::STATUS_BANNED]);

        return response()->json(['removed' => $row->user_id, 'status' => $row->status]);
    }

    /**
     * "Message the organiser" from a group page, "message this attendee" from a list.
     *
     * This hands back a conversation the chat app already owns rather than a Meetup thread:
     * two inboxes for the same pair of people is how a conversation ends up half-empty.
     */
    public function message(Request $request, int $user): JsonResponse
    {
        $peer = User::query()->whereKey($user)->firstOrFail();
        $conversation = $this->conversations->between($request->user(), $peer);
        $created = $conversation->wasRecentlyCreated;

        return response()->json([
            'conversation_id' => $conversation->id,
            'target' => ['screen' => 'chat', 'params' => ['conversation_id' => $conversation->id]],
        ], $created ? 201 : 200);
    }

    /**
     * A wall photo: the client uploads once and keeps the path for the post body.
     */
    public function upload(Request $request): JsonResponse
    {
        $request->validate(['photo' => ['nullable', ...$this->photoRules()]]);

        $path = $this->photos->store($request->file('photo'), 'posts/'.$request->user()->id);

        return response()->json(['path' => $path, 'url' => $this->photos->url($path)], 201);
    }

    /**
     * @return array<string, mixed>
     */
    private function groupRules(bool $creating = false): array
    {
        $rules = [
            'name' => [$creating ? 'required' : 'sometimes', 'string', 'max:160'],
            'name_myanmar' => ['nullable', 'string', 'max:191'],
            'about' => ['nullable', 'string', 'max:5000'],
            'category' => [$creating ? 'required' : 'sometimes', MeetupCategories::rule()],
            'tags' => ['nullable', function (string $attribute, $value, \Closure $fail): void {
                if (is_array($value) && count($value) > 8) {
                    $fail('A group carries at most 8 tags.');
                }
            }],
            'visibility' => ['nullable', 'in:'.implode(',', MeetupGroup::VISIBILITIES)],
            'join_policy' => ['nullable', 'in:'.implode(',', MeetupGroup::JOIN_POLICIES)],
            'post_policy' => ['nullable', 'in:'.implode(',', MeetupGroup::POST_POLICIES)],
            'city' => ['nullable', 'string', 'max:120'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'timezone' => ['nullable', 'timezone'],
            'cover_image' => ['nullable', 'string', 'max:500'],
            'theme_color' => ['nullable', 'regex:/^#[0-9A-Fa-f]{6}$/'],
        ];

        $rules['cover'] = ['nullable', ...$this->photoRules()];

        return $rules;
    }

    /**
     * @return list<string>
     */
    private function photoRules(): array
    {
        return UploadRules::image((int) config('atutu.meetup.max_photo_kb', 8192));
    }

    /**
     * @return list<int>
     */
    private function organiserIds(MeetupGroup $group): array
    {
        return MeetupGroupMember::query()
            ->where('group_id', $group->id)
            ->where('status', MeetupGroupMember::STATUS_ACTIVE)
            ->whereIn('role', [MeetupGroupMember::ROLE_OWNER, MeetupGroupMember::ROLE_ORGANISER])
            ->pluck('user_id')
            ->when($group->owner_user_id, fn ($ids) => $ids->push($group->owner_user_id))
            ->unique()
            ->values()
            ->all();
    }

    private function successor(MeetupGroup $group, int $outgoingId): ?MeetupGroupMember
    {
        return MeetupGroupMember::query()
            ->where('group_id', $group->id)
            ->where('status', MeetupGroupMember::STATUS_ACTIVE)
            ->where('user_id', '!=', $outgoingId)
            ->orderByRaw("CASE role WHEN 'organiser' THEN 0 ELSE 1 END")
            ->orderBy('joined_at')
            ->first();
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function findPeer(array $validated, User $actor): User
    {
        $peer = ! empty($validated['user_id'])
            ? User::query()->find((int) $validated['user_id'])
            : User::query()->where('username', $validated['username'])->first();

        abort_if($peer === null, 404, 'No such member.');
        abort_if($peer->id === $actor->id, 422, 'You are already in the group.');

        return $peer;
    }

    /**
     * @return list<string>|null
     */
    private function tags(mixed $value): ?array
    {
        if (! is_array($value)) {
            return null;
        }

        return collect($value)
            ->map(fn ($tag): string => Str::limit(trim((string) $tag), 30, ''))
            ->filter()
            ->unique()
            ->take(8)
            ->values()
            ->all();
    }

    private function uniqueSlug(string $name): string
    {
        $base = Str::slug(Str::limit($name, 60, '')) ?: 'group';
        $slug = $base;
        $suffix = 2;

        while (MeetupGroup::query()->where('slug', $slug)->exists()) {
            $slug = $base.'-'.$suffix++;
        }

        return $slug;
    }
}
