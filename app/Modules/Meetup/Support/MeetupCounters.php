<?php

namespace App\Modules\Meetup\Support;

use App\Modules\Meetup\Models\MeetupEvent;
use App\Modules\Meetup\Models\MeetupGroup;
use App\Modules\Meetup\Models\MeetupGroupMember;
use App\Modules\Meetup\Models\MeetupPost;
use App\Modules\Meetup\Models\MeetupPostReaction;

/**
 * The denormalised counts the cards render.
 *
 * Recomputed from the rows that own the fact, after the write, rather than incremented in
 * place: an increment survives a rolled-back transaction and a banned-then-forgiven member,
 * and a group whose header says 40 when the roster says 39 is a group nobody trusts.
 */
final class MeetupCounters
{
    public function group(MeetupGroup $group): MeetupGroup
    {
        $group->forceFill([
            'members_count' => MeetupGroupMember::query()
                ->where('group_id', $group->id)
                ->where('status', MeetupGroupMember::STATUS_ACTIVE)
                ->count(),
            'events_count' => MeetupEvent::query()
                ->where('group_id', $group->id)
                ->where('status', MeetupEvent::STATUS_PUBLISHED)
                ->count(),
        ])->save();

        return $group;
    }

    public function post(MeetupPost $post): MeetupPost
    {
        $post->forceFill([
            'reactions_count' => MeetupPostReaction::query()->where('post_id', $post->id)->count(),
        ])->save();

        return $post;
    }
}
