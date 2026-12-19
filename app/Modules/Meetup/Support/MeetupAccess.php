<?php

namespace App\Modules\Meetup\Support;

use App\Modules\Meetup\Models\MeetupGroup;
use App\Modules\Meetup\Models\MeetupGroupMember;
use App\Modules\Users\Models\User;
use Illuminate\Support\Collection;

/**
 * Who may see and do what inside a group.
 *
 * Kept in one place because the same three questions — read the group, post on the
 * wall, manage the roster — are asked by the discovery feed, the group screen, the
 * event screen and the moderation endpoints, and each one answering them separately
 * is how a private group starts leaking.
 */
final class MeetupAccess
{
    /** @var array<string, MeetupGroupMember|null> */
    private static array $cache = [];

    public static function forget(): void
    {
        self::$cache = [];
    }

    public static function membership(MeetupGroup $group, ?User $user): ?MeetupGroupMember
    {
        if ($user === null) {
            return null;
        }

        $key = $group->id.':'.$user->id;

        if (! array_key_exists($key, self::$cache)) {
            self::$cache[$key] = MeetupGroupMember::query()
                ->where('group_id', $group->id)
                ->where('user_id', $user->id)
                ->first();
        }

        return self::$cache[$key];
    }

    public static function isActiveMember(MeetupGroup $group, ?User $user): bool
    {
        return self::membership($group, $user)?->isActive() ?? false;
    }

    public static function manages(MeetupGroup $group, ?User $user): bool
    {
        if ($user === null) {
            return false;
        }

        return $group->owner_user_id === $user->id
            || self::membership($group, $user)?->isOrganiser() === true;
    }

    /**
     * A private group's roster and wall are for its members; a public one is a shopfront,
     * so an outsider can read it and decide whether to join.
     */
    public static function canRead(MeetupGroup $group, ?User $user): bool
    {
        return $group->visibility !== MeetupGroup::VISIBILITY_PRIVATE || self::isActiveMember($group, $user);
    }

    public static function canPost(MeetupGroup $group, ?User $user): bool
    {
        if ($user === null) {
            return false;
        }

        return $group->post_policy === MeetupGroup::POST_ORGANISERS
            ? self::manages($group, $user)
            : self::isActiveMember($group, $user);
    }

    public static function assertCanRead(MeetupGroup $group, ?User $user): void
    {
        abort_unless(self::canRead($group, $user), 403, 'This group is private.');
    }

    public static function assertMember(MeetupGroup $group, ?User $user): void
    {
        abort_unless(self::isActiveMember($group, $user), 403, 'Join the group first.');
    }

    public static function assertManages(MeetupGroup $group, ?User $user): void
    {
        abort_unless(self::manages($group, $user), 403, 'Only the group organisers can do that.');
    }

    /**
     * A member who blocked someone does not want that person's name in an attendee list,
     * and the feeling is mutual — the platform's existing block graph decides it, so a
     * meetup does not invent a second one.
     *
     * @param  Collection<int, User>  $people
     * @return Collection<int, User>
     */
    public static function withoutBlocked(User $viewer, Collection $people): Collection
    {
        $ids = $people->map(fn (User $person): int => $person->id)->filter()->all();

        if ($ids === []) {
            return $people;
        }

        $hidden = User::query()
            ->whereIn('id', $ids)
            ->whereHas('blockedUsers', fn ($query) => $query->whereKey($viewer->id))
            ->pluck('id')
            ->merge(
                User::query()
                    ->whereIn('id', $ids)
                    ->where('id', '!=', $viewer->id)
                    ->whereHas('blockedByUsers', fn ($query) => $query->whereKey($viewer->id))
                    ->pluck('id'),
            )
            ->unique();

        return $people->reject(fn (User $person): bool => $hidden->contains($person->id));
    }
}
