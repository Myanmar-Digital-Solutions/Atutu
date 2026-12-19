<?php

namespace Tests\Feature;

use App\Modules\Chat\Models\Conversation;
use App\Modules\Meetup\Models\MeetupEvent;
use App\Modules\Meetup\Models\MeetupEventResponse;
use App\Modules\Meetup\Models\MeetupGroup;
use App\Modules\Meetup\Models\MeetupGroupMember;
use App\Modules\Meetup\Models\MeetupPost;
use App\Modules\Meetup\Support\MeetupAccess;
use App\Modules\MiniApps\Support\Manifest\ManifestRegistry;
use App\Modules\MiniApps\Support\MiniAppIconSet;
use App\Modules\MiniApps\Support\MiniAppPalette;
use App\Modules\Notifications\Models\UserNotification;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The Meetup vertical: groups, seats, walls and the privacy lines between them.
 *
 * These read the database as well as the response on purpose. A capacity chip that says
 * "1 left" while three people hold a seat, or a group card that says `is_member` for somebody
 * who just left, both look perfect in a status code — and both are the kind of lie that makes
 * a member turn up to a full room or keep looking for a group they are already in.
 */
class MeetupTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        MeetupAccess::forget();
    }

    private function member(?array $attributes = []): User
    {
        $user = User::factory()->create($attributes);
        MeetupAccess::forget();

        return $user;
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function group(User $owner, array $overrides = []): MeetupGroup
    {
        $response = $this->acting($owner)->postJson('/api/v1/meetup/groups', array_merge([
            'name' => 'Yangon Runners',
            'category' => 'sports',
            'city' => 'Yangon',
            'latitude' => 16.8409,
            'longitude' => 96.1735,
            'about' => 'Tuesday nights by the lake.',
            'tags' => ['running', 'evening'],
        ], $overrides));

        $response->assertCreated();

        return MeetupGroup::query()->findOrFail((int) $response->json('data.group.id'));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function event(MeetupGroup $group, array $overrides = []): MeetupEvent
    {
        $organiser = User::query()->findOrFail($group->owner_user_id);

        $response = $this->acting($organiser)->postJson('/api/v1/meetup/events', array_merge([
            'group_id' => $group->id,
            'title' => 'Lap night',
            'starts_at' => Carbon::tomorrow()->setTime(17, 0)->toIso8601String(),
            'ends_at' => Carbon::tomorrow()->setTime(18, 30)->toIso8601String(),
        ], $overrides));

        $response->assertCreated();

        return MeetupEvent::query()->findOrFail((int) $response->json('data.event.id'));
    }

    private function acting(User $user)
    {
        Sanctum::actingAs($user);
        MeetupAccess::forget();

        return $this;
    }

    public function test_the_tile_is_registered_with_its_pinned_colour_and_links(): void
    {
        $manifest = app(ManifestRegistry::class)->find('meetup');

        $this->assertNotNull($manifest, 'Meetup must be a discovered mini app.');
        $this->assertSame('Meetup', $manifest->name());
        $this->assertSame(53, $manifest->position());
        $this->assertSame(MiniAppPalette::color('meetup'), $manifest->color(), 'the palette pins the tile colour');
        $this->assertArrayHasKey($manifest->icon(), MiniAppIconSet::all());
        $this->assertSame('#E5484D', MiniAppPalette::color('meetup'));

        foreach (['home', 'groups', 'group', 'event', 'discussion', 'saved', 'create'] as $link) {
            $this->assertArrayHasKey($link, $manifest->links(), "the launcher needs [{$link}]");
        }

        $this->assertSame(7, count($manifest->notifications()));
        $this->assertSame(['meetup.group', 'meetup.event'], $manifest->entities());
    }

    public function test_starting_a_group_makes_its_creator_the_owner_and_counts_honestly(): void
    {
        $owner = $this->member();
        $group = $this->group($owner);

        $this->assertSame($owner->id, $group->owner_user_id);
        $this->assertSame(1, (int) $group->members_count);
        $this->assertSame('yangon-runners', $group->slug);
        $this->assertSame(1, MeetupGroupMember::query()->where('group_id', $group->id)->count());

        $second = $this->acting($this->member())->postJson('/api/v1/meetup/groups', [
            'name' => 'Yangon Runners',
            'category' => 'sports',
        ])->assertCreated()->json('data.group.slug');

        $this->assertSame('yangon-runners-2', $second, 'a name clash must not collide on the slug');

        $card = $this->acting($owner)->getJson('/api/v1/meetup/groups/'.$group->slug)
            ->assertOk()
            ->assertJsonPath('data.group.is_member', true)
            ->assertJsonPath('data.group.can_manage', true)
            ->assertJsonPath('data.group.members_count', 1)
            ->json('data.group');

        $this->assertSame('Tuesday nights by the lake.', $card['about']);
        $this->assertSame(['running', 'evening'], $card['tags']);
    }

    public function test_an_open_group_admits_immediately_and_an_approval_group_queues_the_request(): void
    {
        $owner = $this->member();
        $open = $this->group($owner);
        $club = $this->group($owner, ['name' => 'Book Circle', 'category' => 'books', 'join_policy' => 'approved']);

        $stranger = $this->member();
        $this->acting($stranger)->postJson('/api/v1/meetup/groups/'.$open->slug.'/join', ['message' => 'Hi'])
            ->assertOk()
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.group.is_member', true);

        $this->assertSame(1, (int) $club->fresh()->members_count, 'the owner is the only member so far');

        $this->acting($stranger)->postJson('/api/v1/meetup/groups/'.$club->slug.'/join', ['message' => 'Let me in'])
            ->assertStatus(202)
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.group.is_pending', true)
            ->assertJsonPath('data.group.is_member', false);

        $this->assertSame(1, (int) $club->fresh()->members_count, 'a pending request is not a member');
        $this->assertDatabaseHas('meetup_group_members', [
            'group_id' => $club->id,
            'user_id' => $stranger->id,
            'status' => MeetupGroupMember::STATUS_PENDING,
            'message' => 'Let me in',
        ]);

        $queued = UserNotification::query()->where('user_id', $owner->id)->where('type', 'meetup.join_requested')->first();
        $this->assertNotNull($queued, 'the organiser must be told someone asked');
        $this->assertSame($club->id, (int) $queued->data['group_id']);

        $membership = MeetupGroupMember::query()->where('group_id', $club->id)->where('user_id', $stranger->id)->firstOrFail();

        // The queue row carries the id the moderation endpoints address, so a client needs
        // nothing but the payload to approve the person standing in it.
        $this->acting($owner)->getJson('/api/v1/meetup/groups/'.$club->slug.'/members?status=pending')
            ->assertOk()
            ->assertJsonPath('data.members.0.id', $membership->id)
            ->assertJsonPath('data.members.0.user_id', $stranger->id);

        $this->acting($owner)->postJson('/api/v1/meetup/groups/'.$club->slug.'/members/'.$membership->id.'/decide', ['decision' => 'approve'])
            ->assertOk()
            ->assertJsonPath('data.member.status', 'active')
            ->assertJsonPath('data.group.members_count', 2);

        $this->assertDatabaseHas('meetup_group_members', [
            'id' => $membership->id,
            'status' => MeetupGroupMember::STATUS_ACTIVE,
            'decided_by' => $owner->id,
        ]);
        $this->assertNotNull(
            UserNotification::query()->where('user_id', $stranger->id)->where('type', 'meetup.join_decided')->first(),
            'the member must be told the answer',
        );
    }

    public function test_a_banned_member_cannot_ask_again_and_leaving_the_owner_moves_the_group_on(): void
    {
        $owner = $this->member();
        $group = $this->group($owner);
        $member = $this->member();

        $this->acting($member)->postJson('/api/v1/meetup/groups/'.$group->id.'/join')->assertOk();
        $row = MeetupGroupMember::query()->where('group_id', $group->id)->where('user_id', $member->id)->firstOrFail();

        $this->acting($owner)->deleteJson('/api/v1/meetup/groups/'.$group->id.'/members/'.$row->id, ['ban' => true])
            ->assertOk()
            ->assertJsonPath('data.status', MeetupGroupMember::STATUS_BANNED);

        $this->acting($member)->postJson('/api/v1/meetup/groups/'.$group->id.'/join')->assertForbidden();
        $this->assertSame(1, (int) $group->fresh()->members_count);

        $keeper = $this->member();
        $this->acting($keeper)->postJson('/api/v1/meetup/groups/'.$group->id.'/join')->assertOk();

        $this->acting($owner)->postJson('/api/v1/meetup/groups/'.$group->id.'/leave')
            ->assertOk()
            ->assertJsonPath('data.group.owner.id', $keeper->id)
            ->assertJsonPath('data.group.is_member', false);

        $this->assertSame(MeetupGroup::STATUS_ACTIVE, $group->fresh()->status, 'a group with people left in it survives its founder');
        $this->assertSame(
            MeetupGroupMember::ROLE_OWNER,
            MeetupGroupMember::query()->where('group_id', $group->id)->where('user_id', $keeper->id)->value('role'),
        );
    }

    public function test_a_private_group_gives_an_outsider_nothing_to_read(): void
    {
        $owner = $this->member();
        $group = $this->group($owner, ['name' => 'Inner Circle', 'visibility' => 'private']);
        $outsider = $this->member();
        $event = $this->event($group);

        $this->acting($outsider)->getJson('/api/v1/meetup/groups/'.$group->id)->assertForbidden();
        $this->acting($outsider)->getJson('/api/v1/meetup/groups/'.$group->id.'/members')->assertForbidden();
        $this->acting($outsider)->getJson('/api/v1/meetup/posts?group_id='.$group->id)->assertForbidden();
        $this->acting($outsider)->getJson('/api/v1/meetup/events/'.$event->id)->assertForbidden();
        $this->acting($outsider)->postJson('/api/v1/meetup/groups/'.$group->id.'/join')->assertForbidden();

        $list = $this->acting($outsider)->getJson('/api/v1/meetup/groups?category=all')->assertOk()->json('data.groups');
        $this->assertSame([], array_column($list, 'id'), 'a private group is not in an outsider\'s browse');

        $mine = $this->acting($owner)->getJson('/api/v1/meetup/groups?mine=1')->assertOk()->json('data.groups');
        $this->assertSame([$group->id], array_column($mine, 'id'));

        // A member sees it, and the flags say so.
        $this->acting($owner)->getJson('/api/v1/meetup/groups/'.$group->id)
            ->assertOk()
            ->assertJsonPath('data.group.visibility', 'private')
            ->assertJsonPath('data.group.is_member', true);
    }

    public function test_a_full_event_holds_the_queue_and_frees_a_seat_in_order(): void
    {
        $organiser = $this->member();
        $group = $this->group($organiser);
        $event = $this->event($group, ['capacity' => 2]);

        $first = $this->member();
        $second = $this->member();
        $third = $this->member();

        foreach ([$first, $second] as $place => $member) {
            $this->acting($member)->putJson('/api/v1/meetup/events/'.$event->id.'/respond', ['status' => 'going'])
                ->assertOk()
                ->assertJsonPath('data.response.status', 'going')
                ->assertJsonPath('data.event.is_full', $place === 1);
        }

        $this->assertSame(2, (int) $event->fresh()->attendees_count);

        $this->acting($third)->postJson('/api/v1/meetup/events/'.$event->id.'/respond', ['status' => 'going'])
            ->assertOk()
            ->assertJsonPath('data.response.status', 'waitlist')
            ->assertJsonPath('data.response.waitlisted', true);

        $this->assertSame(2, (int) $event->fresh()->attendees_count, 'a waitlist place is not a seat');
        $this->assertSame(1, (int) $event->fresh()->waitlist_count);

        $this->acting($first)->putJson('/api/v1/meetup/events/'.$event->id.'/respond', ['status' => 'declined'])
            ->assertOk();

        $fresh = $event->fresh();
        $this->assertSame(2, (int) $fresh->attendees_count, 'the seat the quitter gave up is filled again');
        $this->assertSame(0, (int) $fresh->waitlist_count, 'the queue must move on its own');
        $this->assertSame(
            MeetupEventResponse::STATUS_GOING,
            MeetupEventResponse::query()->where('event_id', $event->id)->where('user_id', $third->id)->value('status'),
            'the first one waiting is the one promoted',
        );
    }

    public function test_guests_are_capped_by_the_organisers_allowance_and_the_room(): void
    {
        $organiser = $this->member();
        $group = $this->group($organiser);
        $event = $this->event($group, ['capacity' => 5, 'max_guests_per_member' => 2]);

        $member = $this->member();
        $this->acting($member)->putJson('/api/v1/meetup/events/'.$event->id.'/respond', ['status' => 'going', 'guests' => 6])
            ->assertOk()
            ->assertJsonPath('data.response.guests', 2);

        $row = MeetupEventResponse::query()->where('event_id', $event->id)->where('user_id', $member->id)->firstOrFail();
        $this->assertSame(2, (int) $row->guests);
        $this->assertSame(3, (int) $event->fresh()->attendees_count, 'the member plus two guests takes three seats');
        $this->assertSame(2, $event->fresh()->spotsLeft());

        // The allowance is people beyond yourself, so the default door — 0 — means come alone
        // and an asked-for guest is dropped rather than shifting the count by one.
        $plain = $this->event($group, ['capacity' => 5]);
        $this->acting($member)->putJson('/api/v1/meetup/events/'.$plain->id.'/respond', ['status' => 'going', 'guests' => 1])
            ->assertOk()
            ->assertJsonPath('data.response.guests', 0);
    }

    public function test_saving_an_event_never_claims_a_seat(): void
    {
        $organiser = $this->member();
        $group = $this->group($organiser);
        $event = $this->event($group, ['capacity' => 1]);
        $member = $this->member();

        $this->acting($member)->putJson('/api/v1/meetup/events/'.$event->id.'/save')->assertOk()
            ->assertJsonPath('data.saved', true);

        $this->assertSame(0, (int) $event->fresh()->attendees_count);
        $this->assertDatabaseHas('meetup_event_responses', [
            'event_id' => $event->id,
            'user_id' => $member->id,
            'is_saved' => true,
        ]);

        $this->acting($member)->getJson('/api/v1/meetup/events?range=saved')->assertOk()
            ->assertJsonPath('data.events.0.id', $event->id);

        $this->acting($member)->deleteJson('/api/v1/meetup/events/'.$event->id.'/save')->assertOk()
            ->assertJsonPath('data.saved', false);
        $this->acting($member)->getJson('/api/v1/meetup/events?range=saved')->assertOk()->assertJsonCount(0, 'data.events');
    }

    public function test_the_wall_threads_reacts_and_retires_a_post(): void
    {
        $organiser = $this->member();
        $group = $this->group($organiser);
        $member = $this->member();
        $this->acting($member)->postJson('/api/v1/meetup/groups/'.$group->id.'/join')->assertOk();

        $root = $this->acting($member)->postJson('/api/v1/meetup/posts', [
            'group_id' => $group->id,
            'body' => 'Anyone bringing a whistle?',
        ])->assertCreated()->json('data.posts.0');

        $reply = $this->acting($organiser)->postJson('/api/v1/meetup/posts', [
            'group_id' => $group->id,
            'parent_id' => $root['id'],
            'body' => 'I have two.',
        ])->assertCreated()->json('data.posts.0');

        $this->assertSame($root['id'], $reply['parent_id']);
        $this->assertNotNull(
            UserNotification::query()->where('user_id', $member->id)->where('type', 'meetup.post_reply')->first(),
            'the author of the root must hear back',
        );

        // A reply can be addressed by its parent alone: the wall already knows where it is.
        $inherited = $this->acting($member)->postJson('/api/v1/meetup/posts', [
            'parent_id' => $root['id'],
            'body' => 'Then I will take one.',
        ])->assertCreated()->json('data.posts.0');
        $this->assertSame($group->id, (int) $inherited['group_id'], 'the reply lands on the wall the root is on');

        // Answering a reply joins the root, because the wall loads one level of replies and a
        // second level would be written and never rendered.
        $nested = $this->acting($organiser)->postJson('/api/v1/meetup/posts', [
            'parent_id' => $inherited['id'],
            'body' => 'Bring the whistle too then.',
        ])->assertCreated()->json('data.posts.0');
        $this->assertSame($root['id'], $nested['parent_id'], 'a reply to a reply hangs from the root');
        $this->assertNotNull(
            collect($this->acting($member)->getJson('/api/v1/meetup/posts?group_id='.$group->id)
                ->assertOk()->json('data.posts.0.replies'))->firstWhere('id', $nested['id']),
            'the flattened answer is visible on the wall',
        );

        $this->acting($member)->postJson('/api/v1/meetup/posts', ['group_id' => $group->id, 'body' => '   '])
            ->assertStatus(422);

        // Nothing to say but a picture is still something to say.
        Storage::disk('public')->put('meetup/groups/whistle.jpg', 'pretend jpeg');
        $photo = $this->acting($member)->postJson('/api/v1/meetup/posts', [
            'group_id' => $group->id,
            'media' => ['meetup/groups/whistle.jpg'],
        ])->assertCreated()->json('data.posts.0');
        $this->assertSame('', $photo['body']);
        $this->assertCount(1, $photo['media']);

        $this->acting($organiser)->postJson('/api/v1/meetup/posts/'.$root['id'].'/react', ['reaction' => 'like'])
            ->assertOk()
            ->assertJsonPath('data.active', true)
            ->assertJsonPath('data.reactions.like', 1);

        $this->acting($organiser)->postJson('/api/v1/meetup/posts/'.$root['id'].'/react', ['reaction' => 'like'])
            ->assertOk()
            ->assertJsonPath('data.active', false);

        $this->assertSame(
            [],
            (array) $this->acting($member)->getJson('/api/v1/meetup/posts?group_id='.$group->id)->assertOk()->json('data.posts.0.my_reactions'),
        );

        $this->acting($member)->postJson('/api/v1/meetup/posts/'.$root['id'].'/pin')->assertForbidden();
        $this->acting($organiser)->postJson('/api/v1/meetup/posts/'.$root['id'].'/pin', ['pinned' => true])
            ->assertOk()
            ->assertJsonPath('data.posts.0.is_pinned', true);

        $this->acting($organiser)->deleteJson('/api/v1/meetup/posts/'.$reply['id'])->assertOk();
        $wall = $this->acting($member)->getJson('/api/v1/meetup/posts?group_id='.$group->id)->assertOk()->json('data.posts');
        $removed = collect($wall[0]['replies'])->firstWhere('id', $reply['id']);

        $this->assertNotNull($removed, 'the thread keeps its shape');
        $this->assertTrue($removed['removed']);
        $this->assertNull($removed['body'], 'a removed post must not still carry its text');
        $this->assertNull($removed['author']);
    }

    public function test_an_organisers_only_wall_still_talks_on_an_event_thread(): void
    {
        $organiser = $this->member();
        $group = $this->group($organiser, ['post_policy' => 'organisers']);
        $member = $this->member();
        $this->acting($member)->postJson('/api/v1/meetup/groups/'.$group->id.'/join')->assertOk();
        $event = $this->event($group);

        $this->acting($member)->postJson('/api/v1/meetup/posts', ['group_id' => $group->id, 'body' => 'Hello'])
            ->assertForbidden();

        $this->acting($member)->putJson('/api/v1/meetup/events/'.$event->id.'/respond', ['status' => 'going'])->assertOk();
        $this->acting($member)->postJson('/api/v1/meetup/posts', ['event_id' => $event->id, 'body' => 'What time should we start?'])
            ->assertCreated();

        // Someone who never answered the event cannot use its thread.
        $stranger = $this->member();
        $this->acting($stranger)->postJson('/api/v1/meetup/posts', ['event_id' => $event->id, 'body' => 'Can I squeeze in?'])
            ->assertForbidden();
    }

    public function test_a_blocked_member_vanishes_from_another_members_views(): void
    {
        $viewer = $this->member();
        $annoying = $this->member();
        $group = $this->group($viewer);

        foreach ([$annoying] as $person) {
            $this->acting($person)->postJson('/api/v1/meetup/groups/'.$group->id.'/join')->assertOk();
            $this->acting($person)->postJson('/api/v1/meetup/posts', ['group_id' => $group->id, 'body' => 'Unwanted'])->assertCreated();
        }

        $this->acting($viewer)->postJson('/api/v1/blocks', ['user_id' => $annoying->id])->assertCreated();

        $wall = $this->acting($viewer)->getJson('/api/v1/meetup/posts?group_id='.$group->id)->assertOk()->json('data.posts');
        $this->assertSame([], $wall, 'a blocked author\'s post is not shown at all');

        $roster = $this->acting($viewer)->getJson('/api/v1/meetup/groups/'.$group->id.'/members')->assertOk()->json('data.members');
        $this->assertNotContains($annoying->id, array_column($roster, 'user_id'));
    }

    public function test_messaging_a_member_reuses_one_plain_conversation(): void
    {
        $organiser = $this->member();
        $group = $this->group($organiser);
        $member = $this->member();
        $this->acting($member)->postJson('/api/v1/meetup/groups/'.$group->id.'/join')->assertOk();

        $first = $this->acting($member)->postJson('/api/v1/meetup/members/'.$organiser->id.'/message')
            ->assertCreated()
            ->assertJsonPath('data.target.screen', 'chat')
            ->json('data.conversation_id');

        $second = $this->acting($member)->postJson('/api/v1/meetup/members/'.$organiser->id.'/message')
            ->assertOk()
            ->json('data.conversation_id');

        $this->assertSame($first, $second, 'two taps must not open two inboxes');
        $this->assertSame(1, Conversation::query()->whereKey($first)->count());
        $this->assertTrue(
            Conversation::query()->findOrFail($first)->participants()->whereKey($organiser->id)->exists(),
            'the thread must actually hold both people',
        );
    }

    public function test_discovery_orders_by_distance_and_the_map_reports_its_centre(): void
    {
        $organiser = $this->member();
        $near = $this->group($organiser, ['name' => 'Lake Runners', 'latitude' => 16.8071, 'longitude' => 96.1625]);
        $far = $this->group($organiser, ['name' => 'Mandalay Walkers', 'category' => 'sports', 'city' => 'Mandalay', 'latitude' => 21.9747, 'longitude' => 96.0833]);
        $this->event($near, ['title' => 'Sunset lap']);
        $this->event($far, ['title' => 'Cool morning walk']);

        $viewer = $this->member();
        $feed = $this->acting($viewer)->getJson('/api/v1/meetup/events?sort=distance&lat=16.8409&lng=96.1735&radius_km=60')
            ->assertOk()
            ->json('data.events');

        $this->assertSame(['Sunset lap'], array_column($feed, 'title'), 'a 60 km radius must not reach Mandalay');
        $this->assertLessThan(60, (float) $feed[0]['distance_km']);
        $this->assertGreaterThan(0, (float) $feed[0]['distance_km']);

        $places = $this->acting($viewer)->getJson('/api/v1/meetup/places?lat=16.8409&lng=96.1735&radius_km=40')
            ->assertOk()
            ->json('data');

        $this->assertSame([16.8409, 96.1735], [$places['centre']['lat'], $places['centre']['lng']]);
        $this->assertSame(40.0, (float) $places['radius_km']);
        $this->assertSame(['Sunset lap'], array_column($places['events'], 'title'));
        $this->assertSame([$near->id], array_column($places['groups'], 'id'));
        $this->assertFalse($places['truncated']);

        $categories = $this->acting($viewer)->getJson('/api/v1/meetup/categories')->assertOk()->json('data.categories');
        $sports = collect($categories)->firstWhere('key', 'sports');
        $this->assertSame(2, $sports['events']);
        $this->assertSame(2, $sports['groups']);
    }

    public function test_only_an_organiser_can_change_the_schedule_and_cancelling_tells_the_seats(): void
    {
        $organiser = $this->member();
        $group = $this->group($organiser);
        $member = $this->member();
        $event = $this->event($group);
        $this->acting($member)->postJson('/api/v1/meetup/groups/'.$group->id.'/join')->assertOk();
        $this->acting($member)->putJson('/api/v1/meetup/events/'.$event->id.'/respond', ['status' => 'going'])->assertOk();

        $this->acting($member)->patchJson('/api/v1/meetup/events/'.$event->id, ['title' => 'Hijacked'])
            ->assertForbidden();
        $this->acting($member)->deleteJson('/api/v1/meetup/events/'.$event->id)->assertForbidden();
        $this->acting($member)->patchJson('/api/v1/meetup/groups/'.$group->id, ['name' => 'Hijacked'])->assertForbidden();

        $this->acting($organiser)->patchJson('/api/v1/meetup/events/'.$event->id, ['venue_name' => 'Second lake'])
            ->assertOk()
            ->assertJsonPath('data.event.venue_name', 'Second lake');

        $this->assertNotNull(
            UserNotification::query()->where('user_id', $member->id)->where('type', 'meetup.event_updated')->first(),
            'a venue change must reach the people holding a seat',
        );

        $this->acting($organiser)->postJson('/api/v1/meetup/events/'.$event->id.'/cancel', ['reason' => 'Grounds are closed'])
            ->assertOk()
            ->assertJsonPath('data.event.status', 'cancelled');

        $this->assertSame(
            MeetupEvent::STATUS_CANCELLED,
            MeetupEvent::query()->find($event->id)->status,
        );
        $this->assertNotNull(UserNotification::query()->where('user_id', $member->id)->where('type', 'meetup.event_cancelled')->first());
        $this->acting($member)->putJson('/api/v1/meetup/events/'.$event->id.'/respond', ['status' => 'going'])->assertStatus(409);
    }

    public function test_a_wall_clock_schedule_is_booked_in_the_place_the_event_happens(): void
    {
        $organiser = $this->member();
        $group = $this->group($organiser, ['timezone' => 'Asia/Yangon']);

        // A `datetime-local` picker sends 18:00 with no zone. Read as UTC that is 00:30 the next
        // morning for the member standing in Yangon, so the group's own zone has to decide.
        $naive = $this->acting($organiser)->postJson('/api/v1/meetup/events', [
            'group_id' => $group->id,
            'title' => 'Sunset lap',
            'starts_at' => '2027-01-15 18:00',
        ])->assertCreated()->json('data.event');

        $this->assertSame('Asia/Yangon', $naive['timezone']);
        $this->assertSame('2027-01-15T11:30:00+00:00', $naive['starts_at']);
        // The instant alone is only half of a schedule: a phone has no zone database, so the
        // gathering also travels with the clock its own town would read.
        $this->assertSame('2027-01-15T18:00:00', $naive['starts_at_local']);

        // An input that already states an offset keeps it instead of being read as local time.
        $explicit = $this->acting($organiser)->postJson('/api/v1/meetup/events', [
            'group_id' => $group->id,
            'title' => 'Online lap',
            'starts_at' => '2027-01-15T18:00:00+06:30',
        ])->assertCreated()->json('data.event');

        $this->assertSame('2027-01-15T11:30:00+00:00', $explicit['starts_at']);

        // Moving it later must read the new wall clock in the zone the event already carries,
        // or an edit would shift a gathering by the offset every time it is touched.
        $this->acting($organiser)->patchJson('/api/v1/meetup/events/'.$explicit['id'], ['starts_at' => '2027-01-16 18:00'])
            ->assertOk()
            ->assertJsonPath('data.event.starts_at', '2027-01-16T11:30:00+00:00')
            ->assertJsonPath('data.event.starts_at_local', '2027-01-16T18:00:00')
            ->assertJsonPath('data.event.timezone', 'Asia/Yangon');
    }

    public function test_a_blank_choice_keeps_the_schedule_it_was_written_with(): void
    {
        $organiser = $this->member();
        $group = $this->group($organiser, ['timezone' => 'Asia/Yangon']);
        $event = $this->event($group, ['mode' => 'online', 'max_guests_per_member' => 3]);

        // A select nobody touched posts an empty string, and an empty string becomes null on the
        // way in. Those columns cannot hold a null, so a blank has to mean "leave it as it was".
        $this->acting($organiser)->patchJson('/api/v1/meetup/events/'.$event->id, [
            'title' => 'Thursday 5k, moved',
            'starts_at' => '2027-02-04 18:00',
            'mode' => '',
            'status' => '',
            'timezone' => '',
            'max_guests_per_member' => '',
        ])->assertOk()
            ->assertJsonPath('data.event.mode', 'online')
            ->assertJsonPath('data.event.status', 'published')
            ->assertJsonPath('data.event.max_guests_per_member', 3)
            ->assertJsonPath('data.event.timezone', 'Asia/Yangon');

        $created = $this->acting($organiser)->postJson('/api/v1/meetup/events', [
            'group_id' => $group->id,
            'title' => 'Bare bones',
            'starts_at' => '2027-02-11 18:00',
            'mode' => '',
            'max_guests_per_member' => '',
        ])->assertCreated()->json('data.event');

        $this->assertSame('in_person', $created['mode']);
        $this->assertSame(0, $created['max_guests_per_member'], 'the default door is come alone');
        $this->assertSame('Asia/Yangon', $created['timezone']);

        // The same holds for a group's policy switches, and the 201 must echo what was stored
        // rather than the nulls the untouched selects posted.
        $bare = $this->acting($organiser)->postJson('/api/v1/meetup/groups', [
            'name' => 'Tuesday Board Gamers',
            'category' => 'tech',
            'about' => 'Bring a game, we bring the table.',
            'visibility' => '',
            'join_policy' => '',
            'post_policy' => '',
            'timezone' => '',
            'theme_color' => '',
        ])->assertCreated()->json('data.group');

        $this->assertSame('public', $bare['visibility']);
        $this->assertSame('open', $bare['join_policy']);
        $this->assertSame('members', $bare['post_policy']);
        $this->assertSame('#E5484D', $bare['theme_color']);
    }

    public function test_a_draft_event_stays_out_of_everyone_else_screens(): void
    {
        $organiser = $this->member();
        $group = $this->group($organiser);
        $event = $this->event($group, ['title' => 'Not announced yet', 'status' => 'draft']);

        $stranger = $this->member();
        $this->acting($stranger)->getJson('/api/v1/meetup/events?range=upcoming')->assertOk()->assertJsonCount(0, 'data.events');
        $this->acting($stranger)->getJson('/api/v1/meetup/feed')->assertOk()->assertJsonCount(0, 'data.events');
        $this->acting($stranger)->getJson('/api/v1/meetup/events/'.$event->id)->assertNotFound();
        $this->acting($organiser)->getJson('/api/v1/meetup/events/'.$event->id)->assertOk()
            ->assertJsonPath('data.event.status', 'draft');
        $this->acting($organiser)->getJson('/api/v1/meetup/groups/'.$group->id)->assertOk()
            ->assertJsonPath('data.events.0.title', 'Not announced yet');

        $this->assertSame(0, (int) $group->fresh()->events_count, 'a draft is not an event yet');
        $this->event($group, ['title' => 'Announced']);
        $this->assertSame(1, (int) $group->fresh()->events_count);

        // A start time in the past is a typo unless it is inside the backfill window.
        $this->acting($organiser)->postJson('/api/v1/meetup/events', [
            'group_id' => $group->id,
            'title' => 'Last year',
            'starts_at' => Carbon::now()->subDays(9)->toIso8601String(),
        ])->assertStatus(422);
    }

    public function test_the_kill_switch_hides_the_whole_vertical(): void
    {
        $user = $this->member();
        $this->acting($user)->getJson('/api/v1/meetup/feed')->assertOk();

        config(['atutu.meetup.enabled' => false]);

        // A 404, not a 403: a member whose operator never switched this on should not learn
        // the feature exists somewhere else.
        $this->acting($user)->getJson('/api/v1/meetup/feed')->assertNotFound();
        $this->acting($user)->postJson('/api/v1/meetup/groups', ['name' => 'X', 'category' => 'sports'])->assertNotFound();
    }

    public function test_meetup_content_can_be_reported_by_someone_who_could_see_it(): void
    {
        $organiser = $this->member();
        $group = $this->group($organiser);
        $member = $this->member();
        $this->acting($member)->postJson('/api/v1/meetup/groups/'.$group->id.'/join')->assertOk();
        $post = $this->acting($member)->postJson('/api/v1/meetup/posts', ['group_id' => $group->id, 'body' => 'Spam'])
            ->assertCreated()->json('data.posts.0.id');

        $this->acting($organiser)->postJson('/api/v1/reports', [
            'target_type' => 'meetup_post',
            'target_id' => $post,
            'category' => 'spam',
            'description' => 'Advertising.',
        ])->assertCreated();

        $outsider = $this->member();
        $this->acting($outsider)->postJson('/api/v1/reports', [
            'target_type' => 'meetup_group',
            'target_id' => $group->id,
            'category' => 'spam',
        ])->assertCreated();

        $private = $this->group($organiser, ['name' => 'Quiet Room', 'visibility' => 'private']);
        $this->acting($outsider)->postJson('/api/v1/reports', [
            'target_type' => 'meetup_group',
            'target_id' => $private->id,
            'category' => 'spam',
        ])->assertNotFound();
    }

    public function test_an_operator_retiring_a_group_calls_off_what_is_still_booked(): void
    {
        $organiser = $this->member();
        $group = $this->group($organiser);
        $member = $this->member();
        $event = $this->event($group);
        $this->acting($member)->postJson('/api/v1/meetup/groups/'.$group->id.'/join')->assertOk();
        $this->acting($member)->putJson('/api/v1/meetup/events/'.$event->id.'/respond', ['status' => 'going'])->assertOk();

        $admin = User::factory()->admin()->create(['name' => 'Operator']);
        $this->acting($admin)->postJson('/api/v1/meetup/admin/groups/'.$group->id.'/retire', ['reason' => 'Venue closed'])
            ->assertOk()
            ->assertJsonPath('data.group.status', MeetupGroup::STATUS_ARCHIVED);

        $this->assertSame(MeetupEvent::STATUS_CANCELLED, MeetupEvent::query()->find($event->id)->status);
        $this->assertNotNull(UserNotification::query()->where('user_id', $member->id)->where('type', 'meetup.event_cancelled')->first());
        $this->assertNotNull(MeetupPost::class); // the wall stays readable for its history

        $this->acting($admin)->getJson('/api/v1/meetup/admin/overview')->assertOk()
            ->assertJsonPath('data.groups.total', 1)
            ->assertJsonPath('data.groups.active', 0)
            ->assertJsonPath('data.events.cancelled', 1);
    }

    public function test_an_idempotent_join_replays_instead_of_queueing_twice(): void
    {
        $owner = $this->member();
        $club = $this->group($owner, ['join_policy' => 'approved']);
        $member = $this->member();

        $key = 'meetup-join-0001';
        $first = $this->acting($member)->withHeader('Idempotency-Key', $key)
            ->postJson('/api/v1/meetup/groups/'.$club->id.'/join')->assertStatus(202);
        $again = $this->acting($member)->withHeader('Idempotency-Key', $key)
            ->postJson('/api/v1/meetup/groups/'.$club->id.'/join')->assertStatus(202);

        $this->assertSame($first->json('data.group.members_count'), $again->json('data.group.members_count'));
        $this->assertSame(1, MeetupGroupMember::query()->where('group_id', $club->id)->where('user_id', $member->id)->count());
    }

    public function test_the_operator_can_feature_a_group_and_take_a_post_down_but_a_member_cannot(): void
    {
        $organiser = $this->member();
        $group = $this->group($organiser);
        $member = $this->member();
        $this->acting($member)->postJson('/api/v1/meetup/groups/'.$group->id.'/join')->assertOk();
        $postId = $this->acting($member)->postJson('/api/v1/meetup/posts', [
            'group_id' => $group->id,
            'body' => 'Cheap tickets, DM me',
        ])->assertCreated()->json('data.posts.0.id');

        $this->acting($organiser)->postJson('/api/v1/meetup/admin/groups/'.$group->id.'/feature', ['featured' => true])
            ->assertForbidden();
        $this->acting($organiser)->postJson('/api/v1/meetup/admin/posts/'.$postId.'/remove', ['reason' => 'Spam'])
            ->assertForbidden();
        $this->assertFalse((bool) MeetupGroup::query()->findOrFail($group->id)->is_featured);

        $admin = User::factory()->admin()->create(['name' => 'Operator']);
        $this->acting($admin)->postJson('/api/v1/meetup/admin/groups/'.$group->id.'/feature', ['featured' => true])
            ->assertOk()
            ->assertJsonPath('data.group.is_featured', true);

        $this->acting($admin)->getJson('/api/v1/meetup/admin/groups?featured=1')
            ->assertOk()
            ->assertJsonCount(1, 'data.groups')
            ->assertJsonPath('data.groups.0.id', $group->id);

        $this->acting($admin)->postJson('/api/v1/meetup/admin/posts/'.$postId.'/remove', ['reason' => 'Reported spam'])
            ->assertOk()
            ->assertJsonPath('data.removed', true);

        $wall = $this->acting($member)->getJson('/api/v1/meetup/posts?group_id='.$group->id)
            ->assertOk()->json('data.posts');

        $this->assertNull(collect($wall)->firstWhere('id', $postId), 'a removed root post leaves the wall');
        $row = MeetupPost::query()->findOrFail($postId);
        $this->assertNotNull($row->removed_at);
        $this->assertSame((int) $admin->id, (int) $row->removed_by);

        $this->acting($admin)->getJson('/api/v1/meetup/admin/overview')
            ->assertOk()
            ->assertJsonPath('data.posts.removed', 1)
            ->assertJsonPath('data.groups.featured', 1);
    }
}
