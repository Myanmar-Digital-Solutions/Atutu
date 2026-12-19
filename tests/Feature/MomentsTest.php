<?php

namespace Tests\Feature;

use App\Modules\Contacts\Models\Contact;
use App\Modules\Moments\Events\MomentCreated;
use App\Modules\Moments\Events\MomentDeleted;
use App\Modules\Moments\Events\MomentUpdated;
use App\Modules\Moments\Models\Moment;
use App\Modules\Moments\Models\MomentComment;
use App\Modules\Notifications\Models\UserNotification;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MomentsTest extends TestCase
{
    use RefreshDatabase;

    private function beFriends(User $first, User $second): void
    {
        Contact::query()->updateOrCreate([
            'user_id' => $first->id,
            'phone' => $second->phone,
        ], [
            'name' => $second->name,
            'matched_user_id' => $second->id,
            'last_synced_at' => now(),
        ]);

        Contact::query()->updateOrCreate([
            'user_id' => $second->id,
            'phone' => $first->phone,
        ], [
            'name' => $first->name,
            'matched_user_id' => $first->id,
            'last_synced_at' => now(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function postMoment(array $payload): array
    {
        return $this->postJson('/api/moments', $payload)->assertCreated()->json();
    }

    /**
     * @return list<int>
     */
    private function feedIds(): array
    {
        return array_map('intval', array_column(
            $this->getJson('/api/moments')->assertOk()->json('data'),
            'id',
        ));
    }

    private function assertPinnedProfilePagination(int $limit): void
    {
        $owner = User::factory()->create();
        $friend = User::factory()->create();
        $this->beFriends($owner, $friend);

        Sanctum::actingAs($owner);
        $oldest = $this->postMoment(['body' => 'Oldest']);
        $pinned = $this->postMoment(['body' => 'Old pin']);
        $middle = $this->postMoment(['body' => 'Middle']);
        $newer = $this->postMoment(['body' => 'Newer']);
        $newest = $this->postMoment(['body' => 'Newest']);
        $this->postJson('/api/moments/'.$pinned['id'].'/pin')->assertOk();

        $expectedIds = [$pinned['id'], $newest['id'], $newer['id'], $middle['id'], $oldest['id']];
        $expectedPages = array_chunk($expectedIds, $limit);
        $url = '/api/users/'.$owner->id.'/moments?limit='.$limit;

        foreach ([$owner, $friend] as $viewer) {
            Sanctum::actingAs($viewer);
            $cursor = null;
            $seenIds = [];

            foreach ($expectedPages as $index => $expectedPageIds) {
                $page = $this->getJson($url.($cursor === null ? '' : '&before_id='.$cursor))
                    ->assertOk()
                    ->json();
                $ids = array_column($page['data'], 'id');

                $this->assertSame($expectedPageIds, $ids);
                $this->assertSame($index < count($expectedPages) - 1, $page['has_more']);
                $seenIds = array_merge($seenIds, $ids);
                $cursor = $ids[count($ids) - 1];
            }

            $this->assertSame($expectedIds, $seenIds);
            $this->assertCount(count($expectedIds), array_unique($seenIds));
            $this->getJson($url.'&before_id='.$cursor)
                ->assertOk()
                ->assertExactJson(['data' => [], 'has_more' => false]);
        }
    }

    public function test_only_mutual_friends_can_see_public_moments(): void
    {
        $owner = User::factory()->create();
        $friend = User::factory()->create();
        $stranger = User::factory()->create();

        Sanctum::actingAs($owner);
        $public = $this->postMoment(['body' => 'Friends only']);
        $private = $this->postMoment(['body' => 'Just for me', 'visibility' => Moment::VISIBILITY_PRIVATE]);

        Sanctum::actingAs($stranger);
        $this->assertNotContains($public['id'], $this->feedIds());
        $this->getJson('/api/moments/'.$public['id'])->assertNotFound();

        // One-way address book entries are not WeChat friendships.
        Contact::query()->create([
            'user_id' => $friend->id,
            'name' => $owner->name,
            'phone' => $owner->phone,
            'matched_user_id' => $owner->id,
            'last_synced_at' => now(),
        ]);
        $this->assertNotContains($public['id'], $this->feedIds());

        $this->beFriends($owner, $friend);

        Sanctum::actingAs($friend);
        $ids = $this->feedIds();
        $this->assertContains($public['id'], $ids);
        $this->assertNotContains($private['id'], $ids);
        $this->getJson('/api/moments/'.$private['id'])->assertNotFound();
    }

    public function test_partial_and_exclude_audiences_control_visibility(): void
    {
        $owner = User::factory()->create();
        $allowed = User::factory()->create();
        $other = User::factory()->create();
        $excluded = User::factory()->create();

        foreach ([$allowed, $other, $excluded] as $friend) {
            $this->beFriends($owner, $friend);
        }

        Sanctum::actingAs($owner);

        $partial = $this->postMoment([
            'body' => 'Only allowed may see',
            'visibility' => Moment::VISIBILITY_PARTIAL,
            'audience_user_ids' => [$allowed->id],
        ]);

        $exclude = $this->postMoment([
            'body' => 'Everyone but excluded',
            'visibility' => Moment::VISIBILITY_EXCLUDE,
            'audience_user_ids' => [$excluded->id],
        ]);

        Sanctum::actingAs($allowed);
        $ids = $this->feedIds();
        $this->assertContains($partial['id'], $ids);
        $this->assertContains($exclude['id'], $ids);

        Sanctum::actingAs($other);
        $ids = $this->feedIds();
        $this->assertNotContains($partial['id'], $ids);
        $this->assertContains($exclude['id'], $ids);
        $this->getJson('/api/moments/'.$partial['id'])->assertNotFound();

        Sanctum::actingAs($excluded);
        $ids = $this->feedIds();
        $this->assertNotContains($partial['id'], $ids);
        $this->assertNotContains($exclude['id'], $ids);

        Sanctum::actingAs($owner);
        $this->postJson('/api/moments', [
            'body' => 'Bad audience',
            'visibility' => Moment::VISIBILITY_PARTIAL,
        ])->assertUnprocessable()->assertJsonValidationErrors('audience_user_ids');

        $stranger = User::factory()->create();
        $this->postJson('/api/moments', [
            'body' => 'Not a friend',
            'visibility' => Moment::VISIBILITY_PARTIAL,
            'audience_user_ids' => [$stranger->id],
        ])->assertUnprocessable()->assertJsonValidationErrors('audience_user_ids');

        $this->postJson('/api/moments', [
            'body' => 'Audience without mode',
            'visibility' => Moment::VISIBILITY_PUBLIC,
            'audience_user_ids' => [$allowed->id],
        ])->assertUnprocessable()->assertJsonValidationErrors('audience_user_ids');
    }

    public function test_profile_visibility_window_hides_older_moments_from_friends(): void
    {
        $owner = User::factory()->create(['moments_visible_days' => 3]);
        $friend = User::factory()->create();
        $this->beFriends($owner, $friend);

        Sanctum::actingAs($owner);
        $old = $this->postMoment(['body' => 'Older than three days']);
        Moment::query()->whereKey($old['id'])->update(['created_at' => now()->subDays(4)]);

        Sanctum::actingAs($friend);
        $this->assertNotContains($old['id'], $this->feedIds());
        $this->getJson('/api/moments/'.$old['id'])->assertNotFound();

        Sanctum::actingAs($owner);
        $this->assertContains($old['id'], $this->feedIds());

        $owner->forceFill(['moments_visible_days' => 0])->save();

        Sanctum::actingAs($friend);
        $this->assertContains($old['id'], $this->feedIds());
    }

    public function test_moment_taps_answer_with_their_own_rate_limit_bucket(): void
    {
        $owner = User::factory()->create();
        Sanctum::actingAs($owner);
        $moment = $this->postMoment(['body' => 'Counting taps']);

        // A feed scroll emits a view beacon per card, so taps are bounded by the
        // dedicated 120/min bucket rather than the shared 240/min API one — and
        // not by the 30/min publishing bucket, which scrolling would empty.
        $limit = (string) config('atutu.limits.moment_taps');

        $this->postJson('/api/moments/'.$moment['id'].'/view')
            ->assertOk()
            ->assertHeader('X-RateLimit-Limit', $limit);

        $this->postJson('/api/moments/'.$moment['id'].'/like')
            ->assertOk()
            ->assertHeader('X-RateLimit-Limit', $limit);

        $this->postJson('/api/moments/'.$moment['id'].'/pin')
            ->assertOk()
            ->assertHeader('X-RateLimit-Limit', $limit);
    }

    public function test_likes_and_comments_are_only_shown_to_mutual_friends(): void
    {
        $owner = User::factory()->create();
        $friend = User::factory()->create();
        $otherFriend = User::factory()->create();

        $this->beFriends($owner, $friend);
        $this->beFriends($owner, $otherFriend);

        Sanctum::actingAs($owner);
        $moment = $this->postMoment(['body' => 'Who can see what']);

        Sanctum::actingAs($otherFriend);
        $this->postJson('/api/moments/'.$moment['id'].'/like')->assertOk();
        $this->postJson('/api/moments/'.$moment['id'].'/comments', ['body' => 'Other friend here'])
            ->assertCreated();

        Sanctum::actingAs($friend);
        $response = $this->getJson('/api/moments/'.$moment['id'])->assertOk();
        $response->assertJsonCount(0, 'likes');
        $response->assertJsonPath('likes_count', 0);
        $response->assertJsonCount(0, 'comments');
        $response->assertJsonPath('comments_count', 0);

        $this->postJson('/api/moments/'.$moment['id'].'/comments', ['body' => 'Friend here'])
            ->assertCreated();

        $response = $this->getJson('/api/moments/'.$moment['id'])->assertOk();
        $response->assertJsonPath('comments.0.body', 'Friend here');
        $response->assertJsonPath('comments_count', 1);

        Sanctum::actingAs($owner);
        $response = $this->getJson('/api/moments/'.$moment['id'])->assertOk();
        $response->assertJsonPath('likes_count', 1);
        $response->assertJsonPath('comments_count', 2);
        $response->assertJsonFragment(['body' => 'Other friend here']);
        $response->assertJsonFragment(['body' => 'Friend here']);
    }

    public function test_likes_are_unique_and_comments_support_replies(): void
    {
        $owner = User::factory()->create();
        $friend = User::factory()->create();
        $this->beFriends($owner, $friend);

        Sanctum::actingAs($owner);
        $moment = $this->postMoment(['body' => 'Engage with me']);

        Sanctum::actingAs($friend);
        $this->postJson('/api/moments/'.$moment['id'].'/like')
            ->assertOk()
            ->assertJsonPath('liked', true)
            ->assertJsonPath('likes_count', 1);

        $this->postJson('/api/moments/'.$moment['id'].'/like')
            ->assertOk()
            ->assertJsonPath('likes_count', 1);

        $this->deleteJson('/api/moments/'.$moment['id'].'/like')
            ->assertOk()
            ->assertJsonPath('liked', false)
            ->assertJsonPath('likes_count', 0);

        $comment = $this->postJson('/api/moments/'.$moment['id'].'/comments', ['body' => 'Nice one!'])
            ->assertCreated()
            ->json();

        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $owner->id,
            'type' => 'moment.comment',
        ]);

        Sanctum::actingAs($owner);
        $reply = $this->postJson('/api/moments/'.$moment['id'].'/comments', [
            'body' => 'Thanks!',
            'parent_id' => $comment['id'],
        ])->assertCreated()->json();

        $this->assertSame($friend->id, $reply['reply_to']['id']);

        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $friend->id,
            'type' => 'moment.reply',
        ]);

        $this->getJson('/api/moments/'.$moment['id'].'/comments')
            ->assertOk()
            ->assertJsonPath('data.0.body', 'Nice one!')
            ->assertJsonPath('data.1.body', 'Thanks!');

        $this->assertDatabaseHas('moments', [
            'id' => $moment['id'],
            'comments_count' => 2,
        ]);
    }

    public function test_deleting_a_comment_removes_its_replies(): void
    {
        $owner = User::factory()->create();
        $friend = User::factory()->create();
        $otherFriend = User::factory()->create();
        $this->beFriends($owner, $friend);
        $this->beFriends($owner, $otherFriend);
        $this->beFriends($friend, $otherFriend);

        Sanctum::actingAs($owner);
        $moment = $this->postMoment(['body' => 'Threaded comments']);

        Sanctum::actingAs($friend);
        $comment = $this->postJson('/api/moments/'.$moment['id'].'/comments', ['body' => 'First'])
            ->assertCreated()
            ->json();

        Sanctum::actingAs($otherFriend);
        $reply = $this->postJson('/api/moments/'.$moment['id'].'/comments', [
            'body' => 'Reply',
            'parent_id' => $comment['id'],
        ])->assertCreated()->json();

        $this->deleteJson('/api/moments/'.$moment['id'].'/comments/'.$comment['id'])->assertForbidden();

        Sanctum::actingAs($friend);
        $this->deleteJson('/api/moments/'.$moment['id'].'/comments/'.$comment['id'])->assertNoContent();

        $this->assertSoftDeleted('moment_comments', ['id' => $comment['id']]);
        $this->assertSoftDeleted('moment_comments', ['id' => $reply['id']]);
        $this->assertDatabaseHas('moments', [
            'id' => $moment['id'],
            'comments_count' => 0,
        ]);
    }

    public function test_moments_accept_up_to_nine_photos_on_the_private_disk(): void
    {
        $disk = (string) config('atutu.moments.media_disk', 'local');

        Storage::fake($disk);
        Storage::fake('public');

        $owner = User::factory()->create();
        Sanctum::actingAs($owner);

        $photos = [];

        for ($i = 1; $i <= 9; $i++) {
            $photos[] = UploadedFile::fake()->image('photo-'.$i.'.jpg', 120, 120);
        }

        $response = $this->post('/api/moments', [
            'body' => 'Nine photos',
            'media' => $photos,
        ])->assertCreated();

        $response->assertJsonCount(9, 'media');
        $response->assertJsonPath('media.0.type', 'image');

        $moment = Moment::query()->findOrFail($response->json('id'));
        $this->assertCount(9, $moment->media);

        foreach ($moment->media as $attachment) {
            Storage::disk($disk)->assertExists($attachment->path);
            Storage::disk('public')->assertMissing($attachment->path);
        }

        $tooMany = [];

        for ($i = 1; $i <= 10; $i++) {
            $tooMany[] = UploadedFile::fake()->image('extra-'.$i.'.jpg', 80, 80);
        }

        $this->post('/api/moments', ['body' => 'Ten photos', 'media' => $tooMany])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('media');

        $this->post('/api/moments', [
            'body' => 'Mixed media',
            'media' => [
                UploadedFile::fake()->image('photo.jpg', 80, 80),
                UploadedFile::fake()->create('clip.mp4', 64, 'video/mp4'),
            ],
        ])->assertUnprocessable()->assertJsonValidationErrors('media');

        $video = $this->post('/api/moments', [
            'body' => 'One video',
            'media' => [UploadedFile::fake()->create('clip.mp4', 64, 'video/mp4')],
        ])->assertCreated();
        $video->assertJsonPath('media.0.type', 'video');

        $this->postJson('/api/moments', ['body' => ''])->assertUnprocessable();

        $this->postJson('/api/moments', ['body' => str_repeat('a', 2001)])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('body');
    }

    public function test_reminders_notify_friends_who_can_see_the_moment(): void
    {
        $owner = User::factory()->create();
        $friend = User::factory()->create();
        $otherFriend = User::factory()->create();
        $this->beFriends($owner, $friend);
        $this->beFriends($owner, $otherFriend);

        Sanctum::actingAs($owner);

        $this->postMoment([
            'body' => 'Look at this',
            'remind_user_ids' => [$friend->id],
        ]);

        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $friend->id,
            'type' => 'moment.mention',
        ]);

        $this->postJson('/api/moments', [
            'body' => 'Secret',
            'visibility' => Moment::VISIBILITY_PRIVATE,
            'remind_user_ids' => [$friend->id],
        ])->assertUnprocessable()->assertJsonValidationErrors('remind_user_ids');

        $this->postJson('/api/moments', [
            'body' => 'Not in audience',
            'visibility' => Moment::VISIBILITY_PARTIAL,
            'audience_user_ids' => [$otherFriend->id],
            'remind_user_ids' => [$friend->id],
        ])->assertUnprocessable()->assertJsonValidationErrors('remind_user_ids');

        $stranger = User::factory()->create();
        $this->postJson('/api/moments', [
            'body' => 'Remind a stranger',
            'remind_user_ids' => [$stranger->id],
        ])->assertUnprocessable()->assertJsonValidationErrors('remind_user_ids');
    }

    public function test_moments_can_be_pinned_to_the_profile(): void
    {
        $owner = User::factory()->create();
        $friend = User::factory()->create();
        $this->beFriends($owner, $friend);

        Sanctum::actingAs($owner);
        $first = $this->postMoment(['body' => 'First']);
        $second = $this->postMoment(['body' => 'Second']);

        $this->postJson('/api/moments/'.$first['id'].'/pin')
            ->assertOk()
            ->assertJsonPath('pinned', true);

        $this->assertNotNull(Moment::query()->findOrFail($first['id'])->pinned_at);

        $this->getJson('/api/users/'.$owner->id.'/moments')
            ->assertOk()
            ->assertJsonPath('data.0.id', $first['id']);

        $this->postJson('/api/moments/'.$second['id'].'/pin')->assertOk();

        $this->assertNull(Moment::query()->findOrFail($first['id'])->pinned_at);
        $this->assertNotNull(Moment::query()->findOrFail($second['id'])->pinned_at);

        $this->getJson('/api/users/'.$owner->id.'/moments')
            ->assertOk()
            ->assertJsonPath('data.0.id', $second['id']);

        Sanctum::actingAs($friend);
        $this->postJson('/api/moments/'.$second['id'].'/pin')->assertNotFound();

        Sanctum::actingAs($owner);
        $this->deleteJson('/api/moments/'.$second['id'].'/pin')
            ->assertOk()
            ->assertJsonPath('pinned', false);
    }

    public function test_blocked_authors_disappear_and_only_the_author_can_delete(): void
    {
        $owner = User::factory()->create();
        $viewer = User::factory()->create();
        $this->beFriends($owner, $viewer);

        Sanctum::actingAs($owner);
        $moment = $this->postMoment(['body' => 'Visible post']);

        Sanctum::actingAs($viewer);
        $this->assertContains($moment['id'], $this->feedIds());

        $this->postJson('/api/blocks', ['user_id' => $owner->id])->assertCreated();

        $this->assertNotContains($moment['id'], $this->feedIds());
        $this->getJson('/api/moments/'.$moment['id'])->assertNotFound();

        $this->deleteJson('/api/moments/'.$moment['id'])->assertNotFound();

        Sanctum::actingAs($owner);
        $this->deleteJson('/api/moments/'.$moment['id'])->assertNoContent();

        $this->assertSoftDeleted('moments', ['id' => $moment['id']]);
        $this->getJson('/api/moments/'.$moment['id'])->assertNotFound();

        $this->assertSame(0, MomentComment::query()->where('moment_id', $moment['id'])->count());
    }

    public function test_owner_can_edit_a_moment_and_change_its_audience(): void
    {
        $owner = User::factory()->create();
        $allowed = User::factory()->create();
        $other = User::factory()->create();
        $stranger = User::factory()->create();

        $this->beFriends($owner, $allowed);
        $this->beFriends($owner, $other);

        Sanctum::actingAs($owner);
        $moment = $this->postMoment(['body' => 'Original']);

        Sanctum::actingAs($other);
        $this->patchJson('/api/moments/'.$moment['id'], ['body' => 'Hijacked'])->assertNotFound();

        Sanctum::actingAs($owner);
        $updated = $this->patchJson('/api/moments/'.$moment['id'], [
            'body' => 'Updated',
            'visibility' => Moment::VISIBILITY_PARTIAL,
            'audience_user_ids' => [$allowed->id],
            'remind_user_ids' => [$allowed->id],
        ])->assertOk()->json();

        $this->assertSame('Updated', $updated['body']);
        $this->assertSame(Moment::VISIBILITY_PARTIAL, $updated['visibility']);
        $this->assertSame([$allowed->id], $updated['audience_user_ids']);
        $this->assertSame([$allowed->id], $updated['reminded_user_ids']);
        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $allowed->id,
            'type' => 'moment.mention',
        ]);

        Sanctum::actingAs($allowed);
        $this->assertContains($moment['id'], $this->feedIds());

        Sanctum::actingAs($other);
        $this->assertNotContains($moment['id'], $this->feedIds());

        Sanctum::actingAs($owner);
        $this->patchJson('/api/moments/'.$moment['id'], ['body' => ''])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('body');

        $this->patchJson('/api/moments/'.$moment['id'], [
            'visibility' => Moment::VISIBILITY_PUBLIC,
            'audience_user_ids' => [$allowed->id],
        ])->assertUnprocessable()->assertJsonValidationErrors('audience_user_ids');

        $this->patchJson('/api/moments/'.$moment['id'], [
            'visibility' => Moment::VISIBILITY_PARTIAL,
            'audience_user_ids' => [$stranger->id],
        ])->assertUnprocessable()->assertJsonValidationErrors('audience_user_ids');

        $this->patchJson('/api/moments/'.$moment['id'], [
            'visibility' => Moment::VISIBILITY_PRIVATE,
            'audience_user_ids' => [],
        ])->assertOk()->assertJsonPath('visibility', Moment::VISIBILITY_PRIVATE);
    }

    public function test_multipart_edit_with_explicitly_empty_relationship_fields_clears_them(): void
    {
        $disk = (string) config('atutu.moments.media_disk', 'local');
        Storage::fake($disk);

        $owner = User::factory()->create();
        $friend = User::factory()->create();
        $this->beFriends($owner, $friend);
        Sanctum::actingAs($owner);

        foreach ([null, ''] as $empty) {
            $moment = $this->postMoment([
                'body' => 'Shared with a friend',
                'visibility' => Moment::VISIBILITY_PARTIAL,
                'audience_user_ids' => [$friend->id],
                'remind_user_ids' => [$friend->id],
                'mention_user_ids' => [$friend->id],
            ]);

            // Omitting the fields must preserve the existing relationships.
            $this->post('/api/moments/'.$moment['id'].'/edit', ['body' => 'Caption only'])
                ->assertOk()
                ->assertJsonPath('audience_user_ids', [$friend->id])
                ->assertJsonPath('reminded_user_ids', [$friend->id])
                ->assertJsonPath('mentions.0.id', $friend->id);

            foreach (['moment_audience', 'moment_reminders', 'moment_mentions'] as $table) {
                $this->assertDatabaseHas($table, ['moment_id' => $moment['id'], 'user_id' => $friend->id]);
            }

            $this->post('/api/moments/'.$moment['id'].'/edit', [
                'visibility' => Moment::VISIBILITY_PUBLIC,
                'audience_user_ids' => $empty,
                'remind_user_ids' => $empty,
                'mention_user_ids' => $empty,
                'media' => [UploadedFile::fake()->image('edited.jpg', 60, 60)],
            ])
                ->assertOk()
                ->assertJsonPath('visibility', Moment::VISIBILITY_PUBLIC)
                ->assertJsonPath('audience_user_ids', [])
                ->assertJsonPath('reminded_user_ids', [])
                ->assertJsonPath('mentions', [])
                ->assertJsonCount(1, 'media');

            foreach (['moment_audience', 'moment_reminders', 'moment_mentions'] as $table) {
                $this->assertDatabaseMissing($table, ['moment_id' => $moment['id']]);
            }
        }
    }

    public function test_owner_can_add_and_remove_media_when_editing(): void
    {
        $disk = (string) config('atutu.moments.media_disk', 'local');

        Storage::fake($disk);
        Storage::fake('public');

        $owner = User::factory()->create();
        $stranger = User::factory()->create();

        Sanctum::actingAs($owner);
        $created = $this->post('/api/moments', [
            'body' => 'Two photos',
            'media' => [
                UploadedFile::fake()->image('first.jpg', 60, 60),
                UploadedFile::fake()->image('second.jpg', 60, 60),
            ],
        ])->assertCreated()->json();

        $moment = Moment::query()->findOrFail($created['id']);
        $first = $moment->media->first();
        $second = $moment->media->last();

        $updated = $this->post('/api/moments/'.$moment->id.'/edit', [
            'body' => 'Photos edited',
            'remove_media_ids' => [$first->id],
            'media' => [UploadedFile::fake()->image('replacement.jpg', 80, 80)],
        ])->assertOk()->json();

        $this->assertCount(2, $updated['media']);
        Storage::disk($disk)->assertMissing($first->path);
        Storage::disk($disk)->assertExists($second->path);

        $this->deleteJson('/api/moments/'.$moment->id.'/media/'.$second->id)->assertNoContent();
        Storage::disk($disk)->assertMissing($second->path);

        $remainingId = (int) $updated['media'][1]['id'];

        $this->patchJson('/api/moments/'.$moment->id, ['body' => null])->assertOk();

        $this->deleteJson('/api/moments/'.$moment->id.'/media/'.$remainingId)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('media');

        Sanctum::actingAs($stranger);
        $this->deleteJson('/api/moments/'.$moment->id.'/media/'.$remainingId)->assertNotFound();

        Sanctum::actingAs($owner);
        $this->patchJson('/api/moments/'.$moment->id, [
            'body' => null,
            'remove_media_ids' => [$remainingId],
        ])->assertUnprocessable()->assertJsonValidationErrors('body');
    }

    public function test_profile_moments_are_cursor_paginated(): void
    {
        $owner = User::factory()->create();

        Sanctum::actingAs($owner);
        $first = $this->postMoment(['body' => 'One']);
        $second = $this->postMoment(['body' => 'Two']);
        $third = $this->postMoment(['body' => 'Three']);

        $page = $this->getJson('/api/users/'.$owner->id.'/moments?limit=2')
            ->assertOk()
            ->json();

        $this->assertSame([$third['id'], $second['id']], array_column($page['data'], 'id'));
        $this->assertTrue($page['has_more']);

        $next = $this->getJson('/api/users/'.$owner->id.'/moments?limit=2&before_id='.$second['id'])
            ->assertOk()
            ->json();

        $this->assertSame([$first['id']], array_column($next['data'], 'id'));
        $this->assertFalse($next['has_more']);
    }

    public function test_profile_pagination_with_limit_one_does_not_skip_posts_after_an_old_pin(): void
    {
        $this->assertPinnedProfilePagination(1);
    }

    public function test_profile_pagination_with_limit_two_does_not_repeat_an_old_pin(): void
    {
        $this->assertPinnedProfilePagination(2);
    }

    public function test_profile_cursor_from_another_users_pin_keeps_the_id_cutoff(): void
    {
        $owner = User::factory()->create();
        $friend = User::factory()->create();
        $other = User::factory()->create();
        $this->beFriends($owner, $friend);
        $this->beFriends($other, $friend);

        Sanctum::actingAs($owner);
        $oldest = $this->postMoment(['body' => 'Visible older post']);
        $this->postMoment(['body' => 'Hidden older post', 'visibility' => Moment::VISIBILITY_PRIVATE]);
        $pinned = $this->postMoment(['body' => 'Wall pin']);
        $this->postJson('/api/moments/'.$pinned['id'].'/pin')->assertOk();

        Sanctum::actingAs($other);
        $otherPin = $this->postMoment(['body' => 'Another wall pin']);
        $this->postJson('/api/moments/'.$otherPin['id'].'/pin')->assertOk();

        Sanctum::actingAs($owner);
        $newest = $this->postMoment(['body' => 'Visible newer post']);

        Sanctum::actingAs($friend);
        $url = '/api/users/'.$owner->id.'/moments?limit=2&before_id=';
        $page = $this->getJson($url.$otherPin['id'])->assertOk()->json();
        $this->assertSame([$oldest['id']], array_column($page['data'], 'id'));
        $this->assertFalse($page['has_more']);

        // A visible pin from this wall skips the cutoff, but never the visibility scope.
        $page = $this->getJson($url.$pinned['id'])->assertOk()->json();
        $this->assertSame([$newest['id'], $oldest['id']], array_column($page['data'], 'id'));
        $this->assertFalse($page['has_more']);
    }

    public function test_hidden_pinned_profile_cursors_do_not_broaden_visibility(): void
    {
        $owner = User::factory()->create();
        $friend = User::factory()->create();
        $stranger = User::factory()->create();
        $this->beFriends($owner, $friend);

        Sanctum::actingAs($owner);
        $oldest = $this->postMoment(['body' => 'Visible older post']);
        $this->postMoment(['body' => 'Hidden older post', 'visibility' => Moment::VISIBILITY_PRIVATE]);
        $hiddenPin = $this->postMoment(['body' => 'Hidden pin', 'visibility' => Moment::VISIBILITY_PRIVATE]);
        $this->postMoment(['body' => 'Visible newer post']);
        $this->postJson('/api/moments/'.$hiddenPin['id'].'/pin')->assertOk();

        $url = '/api/users/'.$owner->id.'/moments?limit=2&before_id='.$hiddenPin['id'];
        Sanctum::actingAs($friend);
        $page = $this->getJson($url)->assertOk()->json();
        $this->assertSame([$oldest['id']], array_column($page['data'], 'id'));
        $this->assertFalse($page['has_more']);

        Sanctum::actingAs($stranger);
        $this->getJson($url)->assertOk()->assertExactJson(['data' => [], 'has_more' => false]);
    }

    public function test_feed_returns_only_the_latest_comment_preview(): void
    {
        config(['atutu.moments.feed_comments' => 2]);

        $owner = User::factory()->create();
        $friend = User::factory()->create();
        $this->beFriends($owner, $friend);

        Sanctum::actingAs($owner);
        $moment = $this->postMoment(['body' => 'Chatty']);

        Sanctum::actingAs($friend);

        for ($i = 1; $i <= 5; $i++) {
            $this->postJson('/api/moments/'.$moment['id'].'/comments', ['body' => 'Comment '.$i])
                ->assertCreated();
        }

        $feedMoment = collect($this->getJson('/api/moments')->assertOk()->json('data'))
            ->firstWhere('id', $moment['id']);

        $this->assertCount(2, $feedMoment['comments']);
        $this->assertSame(['Comment 4', 'Comment 5'], array_column($feedMoment['comments'], 'body'));
        $this->assertSame(5, $feedMoment['comments_count']);
        $this->assertTrue($feedMoment['comments_has_more']);

        $detail = $this->getJson('/api/moments/'.$moment['id'])->assertOk()->json();

        $this->assertCount(5, $detail['comments']);
        $this->assertSame(5, $detail['comments_count']);
        $this->assertFalse($detail['comments_has_more']);
    }

    public function test_new_moment_count_tracks_the_seen_marker(): void
    {
        $viewer = User::factory()->create();
        $friend = User::factory()->create();
        $this->beFriends($viewer, $friend);

        Sanctum::actingAs($friend);
        $this->postMoment(['body' => 'Fresh from a friend']);

        Sanctum::actingAs($viewer);
        $this->getJson('/api/moments/new-count')->assertOk()->assertJsonPath('count', 1);

        $this->postMoment(['body' => 'My own moment']);
        $this->getJson('/api/moments/new-count')->assertOk()->assertJsonPath('count', 1);

        $this->postJson('/api/moments/seen')->assertOk();
        $this->getJson('/api/moments/new-count')->assertOk()->assertJsonPath('count', 0);

        $this->travel(2)->minutes();

        Sanctum::actingAs($friend);
        $this->postMoment(['body' => 'Another one']);

        Sanctum::actingAs($viewer);
        $this->getJson('/api/moments/new-count')->assertOk()->assertJsonPath('count', 1);
    }

    public function test_friends_endpoint_lists_only_mutual_friends(): void
    {
        $me = User::factory()->create();
        $friend = User::factory()->create();
        $stranger = User::factory()->create();

        $this->beFriends($me, $friend);

        Contact::query()->updateOrCreate([
            'user_id' => $stranger->id,
            'phone' => $me->phone,
        ], [
            'name' => $me->name,
            'matched_user_id' => $me->id,
            'last_synced_at' => now(),
        ]);

        Sanctum::actingAs($me);

        $response = $this->getJson('/api/moments/friends')->assertOk();
        $response->assertJsonCount(1, 'data');
        $response->assertJsonPath('data.0.id', $friend->id);
    }

    public function test_reaction_types_can_be_set_and_changed(): void
    {
        $owner = User::factory()->create();
        $friend = User::factory()->create();
        $this->beFriends($owner, $friend);

        Sanctum::actingAs($owner);
        $moment = $this->postMoment(['body' => 'React to me']);

        Sanctum::actingAs($friend);
        $this->postJson('/api/moments/'.$moment['id'].'/like', ['type' => 'love'])
            ->assertOk()
            ->assertJsonPath('liked', true)
            ->assertJsonPath('type', 'love')
            ->assertJsonPath('likes_count', 1);

        $this->assertDatabaseHas('moment_reactions', [
            'moment_id' => $moment['id'],
            'user_id' => $friend->id,
            'type' => 'love',
        ]);

        $detail = $this->getJson('/api/moments/'.$moment['id'])->assertOk()->json();
        $this->assertSame('love', $detail['my_reaction']);
        $this->assertSame(1, $detail['reaction_counts']['love']);
        $this->assertSame('love', $detail['likes'][0]['type']);

        $this->postJson('/api/moments/'.$moment['id'].'/like', ['type' => 'haha'])
            ->assertOk()
            ->assertJsonPath('likes_count', 1)
            ->assertJsonPath('type', 'haha');

        $this->assertDatabaseHas('moment_reactions', [
            'moment_id' => $moment['id'],
            'user_id' => $friend->id,
            'type' => 'haha',
        ]);
        $this->assertDatabaseCount('moment_reactions', 1);

        $this->deleteJson('/api/moments/'.$moment['id'].'/like')
            ->assertOk()
            ->assertJsonPath('liked', false)
            ->assertJsonPath('likes_count', 0);
    }

    public function test_invalid_reaction_type_is_rejected(): void
    {
        $owner = User::factory()->create();
        $friend = User::factory()->create();
        $this->beFriends($owner, $friend);

        Sanctum::actingAs($owner);
        $moment = $this->postMoment(['body' => 'React only with valid types']);

        Sanctum::actingAs($friend);
        $this->postJson('/api/moments/'.$moment['id'].'/like', ['type' => 'dislike'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('type');

        $this->postJson('/api/moments/'.$moment['id'].'/like')
            ->assertOk()
            ->assertJsonPath('type', 'like');
    }

    public function test_mentions_notify_friends_and_validate_audience(): void
    {
        $owner = User::factory()->create();
        $friend = User::factory()->create();
        $otherFriend = User::factory()->create();
        $stranger = User::factory()->create();
        $this->beFriends($owner, $friend);
        $this->beFriends($owner, $otherFriend);

        Sanctum::actingAs($owner);
        $moment = $this->postMoment([
            'body' => 'Hello @'.$friend->username,
            'mention_user_ids' => [$friend->id],
        ]);

        $this->assertSame([$friend->id], array_column($moment['mentions'], 'id'));
        $this->assertDatabaseHas('moment_mentions', [
            'moment_id' => $moment['id'],
            'user_id' => $friend->id,
        ]);
        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $friend->id,
            'type' => 'moment.mention',
        ]);

        $this->postJson('/api/moments', [
            'body' => 'Secret mention',
            'visibility' => Moment::VISIBILITY_PRIVATE,
            'mention_user_ids' => [$friend->id],
        ])->assertUnprocessable()->assertJsonValidationErrors('mention_user_ids');

        $this->postJson('/api/moments', [
            'body' => 'Out of audience',
            'visibility' => Moment::VISIBILITY_PARTIAL,
            'audience_user_ids' => [$otherFriend->id],
            'mention_user_ids' => [$friend->id],
        ])->assertUnprocessable()->assertJsonValidationErrors('mention_user_ids');

        $this->postJson('/api/moments', [
            'body' => 'Mention a stranger',
            'mention_user_ids' => [$stranger->id],
        ])->assertUnprocessable()->assertJsonValidationErrors('mention_user_ids');

        $this->postJson('/api/moments', [
            'body' => 'Mention myself',
            'mention_user_ids' => [$owner->id],
        ])->assertUnprocessable()->assertJsonValidationErrors('mention_user_ids');
    }

    public function test_editing_syncs_mentions_and_notifies_only_new_ones(): void
    {
        $owner = User::factory()->create();
        $friend = User::factory()->create();
        $otherFriend = User::factory()->create();
        $this->beFriends($owner, $friend);
        $this->beFriends($owner, $otherFriend);

        Sanctum::actingAs($owner);
        $moment = $this->postMoment([
            'body' => 'Hi @'.$friend->username,
            'mention_user_ids' => [$friend->id],
        ]);

        $this->patchJson('/api/moments/'.$moment['id'], [
            'mention_user_ids' => [$friend->id, $otherFriend->id],
        ])->assertOk();

        $this->assertDatabaseHas('moment_mentions', [
            'moment_id' => $moment['id'],
            'user_id' => $otherFriend->id,
        ]);
        $this->assertSame(1, UserNotification::query()
            ->where('user_id', $friend->id)->where('type', 'moment.mention')->count());
        $this->assertSame(1, UserNotification::query()
            ->where('user_id', $otherFriend->id)->where('type', 'moment.mention')->count());

        $cleared = $this->patchJson('/api/moments/'.$moment['id'], [
            'mention_user_ids' => [],
        ])->assertOk()->json();
        $this->assertSame([], $cleared['mentions']);
    }

    public function test_moment_created_broadcasts_to_eligible_friends(): void
    {
        $owner = User::factory()->create();
        $friend = User::factory()->create();
        $stranger = User::factory()->create();
        $this->beFriends($owner, $friend);

        $moment = Moment::query()->create([
            'user_id' => $owner->id,
            'body' => 'Broadcast me',
            'visibility' => Moment::VISIBILITY_PUBLIC,
        ]);

        $event = new MomentCreated($moment);
        $this->assertSame('moment.created', $event->broadcastAs());

        $channels = array_map(fn ($channel) => $channel->name, $event->broadcastOn());
        $this->assertContains('private-user.'.$owner->id, $channels);
        $this->assertContains('private-user.'.$friend->id, $channels);
        $this->assertNotContains('private-user.'.$stranger->id, $channels);

        $payload = $event->broadcastWith();
        $this->assertSame($moment->id, $payload['moment_id']);
        $this->assertSame($owner->id, $payload['author_id']);
    }

    public function test_partial_moment_broadcasts_only_to_the_audience(): void
    {
        $owner = User::factory()->create();
        $allowed = User::factory()->create();
        $excluded = User::factory()->create();
        $this->beFriends($owner, $allowed);
        $this->beFriends($owner, $excluded);

        $moment = Moment::query()->create([
            'user_id' => $owner->id,
            'body' => 'Audience only',
            'visibility' => Moment::VISIBILITY_PARTIAL,
        ]);
        $moment->audience()->sync([$allowed->id]);

        $channels = array_map(fn ($channel) => $channel->name, (new MomentCreated($moment))->broadcastOn());
        $this->assertContains('private-user.'.$allowed->id, $channels);
        $this->assertNotContains('private-user.'.$excluded->id, $channels);
    }

    public function test_private_moments_do_not_broadcast_to_friends(): void
    {
        $owner = User::factory()->create();
        $friend = User::factory()->create();
        $this->beFriends($owner, $friend);

        $moment = Moment::query()->create([
            'user_id' => $owner->id,
            'body' => 'Just for me',
            'visibility' => Moment::VISIBILITY_PRIVATE,
        ]);

        $channels = array_map(fn ($channel) => $channel->name, (new MomentCreated($moment))->broadcastOn());
        $this->assertSame(['private-user.'.$owner->id], $channels);
    }

    public function test_moment_updated_and_deleted_carry_ids_only(): void
    {
        $owner = User::factory()->create();
        $moment = Moment::query()->create([
            'user_id' => $owner->id,
            'body' => 'Payload check',
            'visibility' => Moment::VISIBILITY_PUBLIC,
        ]);

        $updated = new MomentUpdated($moment, 'reaction');
        $this->assertSame('moment.updated', $updated->broadcastAs());
        $this->assertSame([
            'event' => 'moment.updated',
            'moment_id' => $moment->id,
            'author_id' => $owner->id,
            'reason' => 'reaction',
        ], $updated->broadcastWith());

        $deleted = new MomentDeleted($moment);
        $this->assertSame('moment.deleted', $deleted->broadcastAs());
        $this->assertSame($moment->id, $deleted->broadcastWith()['moment_id']);
    }
}
