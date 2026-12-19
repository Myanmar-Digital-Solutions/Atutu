<?php

namespace App\Modules\Meetup\Support\Manifests;

use App\Modules\Meetup\Models\MeetupEvent;
use App\Modules\Meetup\Models\MeetupEventResponse;
use App\Modules\Meetup\Models\MeetupGroup;
use App\Modules\Meetup\Models\MeetupGroupMember;
use App\Modules\Meetup\Support\MeetupCategories;
use App\Modules\MiniApps\Support\Bundle\BundleTier;
use App\Modules\MiniApps\Support\Manifest\AbstractMiniAppModule;
use App\Modules\MiniApps\Support\Manifest\MiniAppLink;
use App\Modules\MiniApps\Support\Manifest\MiniAppSearch;
use App\Modules\MiniApps\Support\Manifest\NotificationRoute;
use App\Modules\MiniApps\Support\StatusTone;
use App\Modules\Users\Models\User;

/**
 * Interest groups, the events they schedule, and the wall in between.
 *
 * The tile leads with the member's own commitment — a Thursday class you said you were
 * coming to is the reason the app exists — and falls back to the join queue for an
 * organiser, because a request nobody answers is how a group dies.
 */
final class MeetupManifest extends AbstractMiniAppModule
{
    protected string $slug = 'meetup';

    protected string $name = 'Meetup';

    protected string $description = 'Join interest groups, find local and online events, and keep the conversation going.';

    protected string $icon = 'users';

    protected string $color = '#E5484D';

    protected int $position = 53;

    protected string $module = 'Meetup';

    protected string $delivery = BundleTier::NATIVE;

    public function consumes(): array
    {
        return ['chat.share'];
    }

    public function publishes(): array
    {
        return ['meetup.event.published', 'meetup.member.joined'];
    }

    /**
     * @return array<string, MiniAppLink>
     */
    public function links(): array
    {
        return [
            'home' => MiniAppLink::make('home', 'meetup', label: 'Meetup'),
            'groups' => MiniAppLink::make('groups', 'meetup-groups', label: 'Groups'),
            'group' => MiniAppLink::make('group', 'meetup-group', ['id', 'group_id', 'slug'], label: 'Group'),
            'event' => MiniAppLink::make('event', 'meetup-event', ['id', 'event_id', 'group_id'], label: 'Event'),
            'discussion' => MiniAppLink::make('discussion', 'meetup-discussion', ['group_id', 'event_id', 'post_id'], label: 'Discussion'),
            'saved' => MiniAppLink::make('saved', 'meetup-saved', label: 'Saved'),
            'create' => MiniAppLink::make('create', 'meetup-create', ['group_id', 'mode'], label: 'Plan an event'),
        ];
    }

    /**
     * @return list<NotificationRoute>
     */
    public function notifications(): array
    {
        return [
            NotificationRoute::for('meetup.event_created', 'meetup.event', ['event_id', 'group_id']),
            NotificationRoute::for('meetup.event_updated', 'meetup.event', ['event_id', 'group_id']),
            NotificationRoute::for('meetup.event_cancelled', 'meetup.event', ['event_id', 'group_id']),
            NotificationRoute::for('meetup.join_decided', 'meetup.group', ['group_id']),
            NotificationRoute::for('meetup.join_requested', 'meetup.group', ['group_id']),
            NotificationRoute::for('meetup.invite_sent', 'meetup.group', ['group_id']),
            NotificationRoute::for('meetup.post_reply', 'meetup.discussion', ['group_id', 'event_id', 'post_id']),
        ];
    }

    /**
     * @return list<MiniAppSearch>
     */
    public function searches(): array
    {
        return [
            MiniAppSearch::make(
                'groups',
                'Meetup groups',
                MeetupGroup::class,
                ['name', 'name_myanmar', 'about', 'city'],
                'group',
                'name',
                ['group_id' => 'id'],
                'city',
                'listable',
            ),
            MiniAppSearch::make(
                'events',
                'Meetup events',
                MeetupEvent::class,
                ['title', 'title_myanmar', 'description', 'venue_name', 'city'],
                'event',
                'title',
                ['event_id' => 'id'],
                'city',
                'published',
            ),
        ];
    }

    public function entities(): array
    {
        return ['meetup.group', 'meetup.event'];
    }

    public function relatedApps(): array
    {
        return ['events', 'nearby', 'moments'];
    }

    /**
     * @return array{label: string, tone: string, badge: int|null}|null
     */
    public function statusFor(User $user): ?array
    {
        $going = MeetupEvent::query()
            ->published()
            ->upcoming()
            ->whereHas('responses', fn ($query) => $query
                ->where('user_id', $user->id)
                ->where('status', MeetupEventResponse::STATUS_GOING))
            ->orderBy('starts_at')
            ->first();

        if ($going !== null) {
            return $this->entry('Next: '.$this->dayLabel($going->starts_at), StatusTone::INFO, null);
        }

        $pending = MeetupGroupMember::query()
            ->where('user_id', $user->id)
            ->where('status', MeetupGroupMember::STATUS_PENDING)
            ->count();

        if ($pending > 0) {
            return $this->entry($this->count($pending, 'join request'), StatusTone::WARNING, $pending);
        }

        $waiting = MeetupEventResponse::query()
            ->where('user_id', $user->id)
            ->where('is_saved', true)
            ->whereHas('event', fn ($query) => $query->published()->upcoming())
            ->count();

        return $waiting > 0 ? $this->entry($this->count($waiting, 'saved event'), StatusTone::NEUTRAL, $waiting) : null;
    }

    /**
     * The launcher's category chips come from the same fixed list the groups are filed in.
     *
     * @return list<array<string, string>>
     */
    public static function categories(): array
    {
        return MeetupCategories::payload();
    }
}
