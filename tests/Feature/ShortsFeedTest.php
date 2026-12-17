<?php

namespace Tests\Feature;

use App\Modules\MiniApps\Platform\CapabilityBroker;
use App\Modules\Notifications\Models\UserNotification;
use App\Modules\Shorts\Models\Short;
use App\Modules\Shorts\Models\ShortComment;
use App\Modules\Shorts\Models\ShortFollow;
use App\Modules\Shorts\Models\ShortLike;
use App\Modules\Shorts\Models\ShortViewEvent;
use App\Modules\Users\Models\User;
use Database\Seeders\ShortsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * A clip goes live the moment its creator uploads it — nobody approves it first — so
 * every rule that protects a member here is one the server applies afterwards: who may
 * see the clip, whose tap counts, and what a moderator may do to somebody else's work.
 */
class ShortsFeedTest extends TestCase
{
    use RefreshDatabase;

    private User $creator;

    private User $viewer;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');

        $this->creator = User::factory()->create(['name' => 'Ninn Wet']);
        $this->viewer = User::factory()->create(['name' => 'Zaw Zaw']);
        $this->admin = User::factory()->admin()->create();
    }

    public function test_the_for_you_rail_shows_public_clips_featured_first_and_nothing_else(): void
    {
        $quiet = $this->clip(['caption' => 'Morning tea #လက်ဖက်ရည်']);
        $star = $this->clip(['caption' => 'Lethwei night #လက်ဝှေ့', 'is_featured' => true]);
        $this->clip(['visibility' => Short::VISIBILITY_PRIVATE]);
        $this->clip(['visibility' => Short::VISIBILITY_FOLLOWERS]);
        $this->clip(['hidden_at' => now(), 'hidden_reason' => 'copyright']);

        $feed = $this->getJson('/api/shorts')
            ->assertOk()
            ->assertJsonPath('rail', 'for-you')
            ->assertJsonPath('total', 2);

        $this->assertSame([$star->id, $quiet->id], array_column($feed->json('data'), 'id'));

        // A guest has liked nothing and follows nobody, so the buttons must not lie.
        $this->assertFalse($feed->json('data.0.liked_by_me'));
        $this->assertNull($feed->json('data.0.creator_followed'));
        $this->assertSame('/shorts/media/'.$star->id, $feed->json('data.0.video.url'));
    }

    public function test_rails_a_guest_cannot_answer_are_refused_rather_than_emptied(): void
    {
        $this->getJson('/api/shorts?rail=following')->assertStatus(401);
        $this->getJson('/api/shorts?rail=mine')->assertStatus(401);

        Sanctum::actingAs($this->viewer);
        $this->getJson('/api/shorts?rail=mine')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_following_a_creator_opens_their_followers_only_clips(): void
    {
        $family = $this->clip(['visibility' => Short::VISIBILITY_FOLLOWERS, 'caption' => 'Family clip']);

        // A guest is asked to sign in; a signed-in stranger is told who to follow.
        $this->getJson('/api/shorts/'.$family->id)
            ->assertUnauthorized()
            ->assertJsonPath('message', 'Sign in to watch this short.');

        Sanctum::actingAs($this->viewer);

        $this->getJson('/api/shorts/'.$family->id)
            ->assertForbidden()
            ->assertJsonPath('message', 'Follow Ninn Wet to watch this short.');
        $this->getJson('/api/shorts?rail=following')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/shorts/media/'.$family->id)->assertForbidden();

        $this->postJson('/api/shorts/creators/'.$this->creator->id.'/follow')
            ->assertOk()
            ->assertJsonPath('following', true)
            ->assertJsonPath('followers', 1);

        $this->assertSame(1, UserNotification::query()->where('type', 'short.follow')->count());

        $this->getJson('/api/shorts?rail=following')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/shorts/'.$family->id)
            ->assertOk()
            ->assertJsonPath('data.creator_followed', true);
        $this->getJson('/api/shorts/media/'.$family->id)->assertOk();

        $this->deleteJson('/api/shorts/creators/'.$this->creator->id.'/follow')
            ->assertOk()
            ->assertJsonPath('following', false);

        // Unfollowing closes the door again, including on the bytes already streamed.
        $this->getJson('/api/shorts/'.$family->id)->assertForbidden();
        $this->getJson('/api/shorts/media/'.$family->id)->assertForbidden();
    }

    public function test_a_private_clip_is_nobody_s_business_but_its_author_s(): void
    {
        $private = $this->clip(['visibility' => Short::VISIBILITY_PRIVATE]);

        $this->getJson('/api/shorts/'.$private->id)->assertUnauthorized();

        Sanctum::actingAs($this->viewer);
        $this->getJson('/api/shorts/'.$private->id)
            ->assertForbidden()
            ->assertJsonPath('message', 'This short is private.');
        $this->getJson('/api/shorts/media/'.$private->id)->assertForbidden();

        Sanctum::actingAs($this->creator);
        $this->getJson('/api/shorts/'.$private->id)
            ->assertOk()
            ->assertJsonPath('data.is_owner', true);
        $this->getJson('/api/shorts?rail=mine')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/shorts/media/'.$private->id)->assertOk();
    }

    public function test_a_clip_answers_a_byte_range_so_a_player_can_seek_without_the_whole_file(): void
    {
        $clip = $this->clip();
        $body = str_repeat('mp4box-', 100);
        Storage::disk('local')->put($clip->video_path, $body);

        Sanctum::actingAs($this->viewer);

        // A StreamedResponse would answer these with the whole file at 200, which is
        // what left the scrubber dead and Safari refusing to play the clip at all.
        $whole = $this->getJson('/api/shorts/media/'.$clip->id)
            ->assertOk()
            ->assertHeader('Accept-Ranges', 'bytes');
        $this->assertSame($body, $whole->streamedContent());

        $middle = $this->getJson('/api/shorts/media/'.$clip->id, ['Range' => 'bytes=100-199'])
            ->assertStatus(206)
            ->assertHeader('Content-Range', 'bytes 100-199/'.strlen($body));
        $this->assertSame(substr($body, 100, 100), $middle->streamedContent());

        $tail = $this->getJson('/api/shorts/media/'.$clip->id, ['Range' => 'bytes=600-'])
            ->assertStatus(206);
        $this->assertSame(substr($body, 600), $tail->streamedContent());
    }

    public function test_following_yourself_is_refused(): void
    {
        Sanctum::actingAs($this->creator);

        $this->postJson('/api/shorts/creators/'.$this->creator->id.'/follow')->assertStatus(422);

        $this->assertSame(0, ShortFollow::query()->count());
    }

    public function test_an_upload_lands_in_the_feed_with_its_hashtags_read_from_the_caption(): void
    {
        Sanctum::actingAs($this->creator);

        $posted = $this->postJson('/api/shorts', [
            'video' => UploadedFile::fake()->create('clip.mp4', 64, 'video/mp4'),
            'poster' => UploadedFile::fake()->create('cover.jpg', 12, 'image/jpeg'),
            'caption' => 'Mohinga at six #မုန့်ဟင်းခါး #streetfood',
            'duration_seconds' => 44,
            'width' => 720,
            'height' => 1280,
        ])
            ->assertCreated()
            ->assertJsonPath('data.creator.name', 'Ninn Wet')
            ->assertJsonPath('data.visibility', Short::VISIBILITY_PUBLIC)
            ->assertJsonPath('data.is_owner', true);

        $id = $posted->json('data.id');
        $short = Short::query()->findOrFail($id);

        // A Myanmar hashtag has to work: it is how half of these clips get found.
        $this->assertSame(['မုန့်ဟင်းခါး', 'streetfood'], $short->tags);
        $this->assertSame('မုန့်ဟင်းခါး', $short->topic);
        $this->assertTrue($short->isVertical());
        $this->assertStringStartsWith('shorts/'.$this->creator->id.'/', $short->video_path);
        Storage::disk('local')->assertExists($short->video_path);
        Storage::disk('local')->assertExists((string) $short->poster_path);
        $this->assertSame('/shorts/media/'.$id, $posted->json('data.video.url'));

        // Only the first hashtag becomes the shelf, so the rest cannot be browsed that way.
        $this->getJson('/api/shorts?rail=topic&topic=streetfood')->assertOk()->assertJsonPath('total', 0);
        $this->getJson('/api/shorts?rail=topic&topic=မုန့်ဟင်းခါး')
            ->assertOk()
            ->assertJsonPath('total', 1);
    }

    public function test_an_upload_needs_a_video_and_a_signed_in_creator(): void
    {
        $this->postJson('/api/shorts', ['caption' => 'no file'])->assertUnauthorized();

        Sanctum::actingAs($this->creator);
        $this->postJson('/api/shorts', ['caption' => 'no file'])->assertStatus(422);

        $this->postJson('/api/shorts', [
            'video' => UploadedFile::fake()->create('notes.txt', 8, 'text/plain'),
        ])->assertStatus(422);

        $this->assertSame(0, Short::query()->count());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_a_creator_edits_the_words_and_never_the_published_file(): void
    {
        $short = $this->clip(['caption' => 'First cut #old']);
        $path = $short->video_path;

        Sanctum::actingAs($this->creator);

        $this->patchJson('/api/shorts/'.$short->id, [
            'caption' => 'Second cut #new',
            'visibility' => Short::VISIBILITY_FOLLOWERS,
            'allow_comments' => false,
        ])
            ->assertOk()
            ->assertJsonPath('data.caption', 'Second cut #new')
            ->assertJsonPath('data.visibility', Short::VISIBILITY_FOLLOWERS)
            ->assertJsonPath('data.allow_comments', false);

        $fresh = $short->fresh();
        $this->assertSame(['new'], $fresh->tags);
        $this->assertSame('new', $fresh->topic);
        $this->assertSame($path, $fresh->video_path);
        $this->assertDatabaseHas('audit_logs', ['action' => 'short.updated']);

        // A stranger cannot rewrite it; the row simply is not theirs to find.
        Sanctum::actingAs($this->viewer);
        $this->patchJson('/api/shorts/'.$short->id, ['caption' => 'Hijacked'])->assertNotFound();
        $this->assertSame('Second cut #new', $short->fresh()->caption);
    }

    public function test_deleting_a_clip_takes_its_file_with_it(): void
    {
        $short = $this->clip();
        $path = $short->video_path;

        Sanctum::actingAs($this->viewer);
        $this->deleteJson('/api/shorts/'.$short->id)->assertNotFound();
        Storage::disk('local')->assertExists($path);

        Sanctum::actingAs($this->creator);
        $this->deleteJson('/api/shorts/'.$short->id)->assertNoContent();

        $this->assertSoftDeleted('shorts', ['id' => $short->id]);
        Storage::disk('local')->assertMissing($path);
        $this->getJson('/api/shorts/'.$short->id)->assertNotFound();
        $this->getJson('/api/shorts')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_a_like_counts_once_and_tells_the_creator(): void
    {
        $short = $this->clip();

        Sanctum::actingAs($this->viewer);

        $this->postJson('/api/shorts/'.$short->id.'/like')
            ->assertOk()
            ->assertJsonPath('liked', true)
            ->assertJsonPath('likes_count', 1);

        // A second press is the same tap remembered, not a second like.
        $this->postJson('/api/shorts/'.$short->id.'/like')
            ->assertOk()
            ->assertJsonPath('likes_count', 1);

        $this->assertSame(1, ShortLike::query()->where('short_id', $short->id)->count());
        $this->assertSame(1, UserNotification::query()->where('type', 'short.like')->count());

        $this->getJson('/api/shorts')
            ->assertOk()
            ->assertJsonPath('data.0.liked_by_me', true);

        $this->deleteJson('/api/shorts/'.$short->id.'/like')
            ->assertOk()
            ->assertJsonPath('liked', false)
            ->assertJsonPath('likes_count', 0);

        $this->deleteJson('/api/shorts/'.$short->id.'/like')
            ->assertOk()
            ->assertJsonPath('likes_count', 0);

        $this->assertSame(0, ShortLike::query()->count());
    }

    public function test_a_creator_is_not_notified_of_their_own_tap(): void
    {
        $short = $this->clip();

        Sanctum::actingAs($this->creator);
        $this->postJson('/api/shorts/'.$short->id.'/like')->assertOk()->assertJsonPath('likes_count', 1);

        $this->assertSame(0, UserNotification::query()->count());
    }

    public function test_liking_a_clip_you_cannot_watch_is_refused(): void
    {
        $private = $this->clip(['visibility' => Short::VISIBILITY_PRIVATE]);

        Sanctum::actingAs($this->viewer);
        $this->postJson('/api/shorts/'.$private->id.'/like')->assertForbidden();

        $this->assertSame(0, ShortLike::query()->count());
    }

    public function test_comments_follow_the_creator_s_switch_and_the_writer_s_ownership(): void
    {
        $open = $this->clip();
        $shut = $this->clip(['allow_comments' => false]);

        Sanctum::actingAs($this->viewer);

        $this->postJson('/api/shorts/'.$shut->id.'/comments', ['body' => 'Hey'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'This creator has turned comments off.');

        $posted = $this->postJson('/api/shorts/'.$open->id.'/comments', ['body' => '  Where is this?  '])
            ->assertCreated()
            ->assertJsonPath('data.body', 'Where is this?')
            ->assertJsonPath('data.user.name', 'Zaw Zaw')
            ->json('data.id');

        $this->assertSame(1, (int) $open->fresh()->comments_count);
        $this->assertSame(1, UserNotification::query()->where('type', 'short.comment')->count());

        $this->getJson('/api/shorts/'.$open->id.'/comments')
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('has_more', false);

        $this->postJson('/api/shorts/'.$open->id.'/comments', ['body' => str_repeat('a', 1200)])->assertStatus(422);
        $this->postJson('/api/shorts/'.$open->id.'/comments', ['body' => '  '])->assertStatus(422);

        // Only the writer or the clip's author may take a comment down.
        $this->deleteJson('/api/shorts/'.$open->id.'/comments/'.$posted)->assertOk();
        $this->assertSame(0, (int) $open->fresh()->comments_count);

        $stranger = User::factory()->create();
        Sanctum::actingAs($stranger);
        $mine = $this->postJson('/api/shorts/'.$open->id.'/comments', ['body' => 'From a stranger'])
            ->assertCreated()
            ->json('data.id');
        $this->deleteJson('/api/shorts/'.$open->id.'/comments/'.$mine)->assertOk();
    }

    public function test_a_comment_on_a_clip_you_cannot_watch_is_refused_before_it_is_written(): void
    {
        $hidden = $this->clip(['visibility' => Short::VISIBILITY_PRIVATE]);

        Sanctum::actingAs($this->viewer);
        $this->postJson('/api/shorts/'.$hidden->id.'/comments', ['body' => 'Hello?'])->assertForbidden();
        $this->getJson('/api/shorts/'.$hidden->id.'/comments')->assertForbidden();

        $this->assertSame(0, ShortComment::query()->count());
    }

    public function test_a_view_is_counted_once_per_window_and_a_finished_one_is_upgraded(): void
    {
        $short = $this->clip();

        $this->postJson('/api/shorts/'.$short->id.'/view', ['completed' => false])
            ->assertAccepted()
            ->assertJsonPath('counted', true)
            ->assertJsonPath('views_count', 1);

        $this->postJson('/api/shorts/'.$short->id.'/view')
            ->assertAccepted()
            ->assertJsonPath('counted', false)
            ->assertJsonPath('views_count', 1);

        // Coming back and finishing the clip changes what the clip is worth, not the head count.
        $this->postJson('/api/shorts/'.$short->id.'/view', ['completed' => true])
            ->assertAccepted()
            ->assertJsonPath('counted', false);

        $this->assertTrue((bool) ShortViewEvent::query()->where('short_id', $short->id)->value('completed'));
        $this->assertSame(1, ShortViewEvent::query()->where('short_id', $short->id)->count());

        Sanctum::actingAs($this->viewer);
        $this->postJson('/api/shorts/'.$short->id.'/view')
            ->assertAccepted()
            ->assertJsonPath('views_count', 2);

        $this->assertSame(2, (int) $short->fresh()->views_count);
    }

    public function test_a_swipe_on_a_clip_you_cannot_open_is_not_counted(): void
    {
        $removed = $this->clip(['hidden_at' => now(), 'hidden_reason' => 'under review']);

        $this->postJson('/api/shorts/'.$removed->id.'/view')
            ->assertUnauthorized()
            ->assertJsonPath('message', 'This short is unavailable.');

        Sanctum::actingAs($this->viewer);
        $this->postJson('/api/shorts/'.$removed->id.'/view')
            ->assertForbidden()
            ->assertJsonPath('message', 'This short was removed by a moderator.');

        $this->assertSame(0, ShortViewEvent::query()->count());
        $this->assertSame(0, (int) $removed->fresh()->views_count);
        $this->getJson('/api/shorts')->assertOk()->assertJsonCount(0, 'data');

        // Moderators still reach the clip, and can read why it came down.
        Sanctum::actingAs($this->admin);
        $this->getJson('/api/shorts/'.$removed->id)
            ->assertOk()
            ->assertJsonPath('data.is_hidden', true)
            ->assertJsonPath('data.hidden_reason', 'under review');
    }

    public function test_a_share_returns_atutus_own_link_and_reports_the_chat_door_honestly(): void
    {
        $short = $this->clip(['caption' => 'Tea shop latte #လက်ဖက်ရည်']);

        Sanctum::actingAs($this->viewer);

        $shared = $this->postJson('/api/shorts/'.$short->id.'/share')
            ->assertCreated()
            ->assertJsonPath('short_id', $short->id)
            ->assertJsonPath('shares_count', 1);

        $this->assertSame(rtrim((string) config('app.url'), '/').'/web/?short='.$short->id, $shared->json('url'));
        $this->assertStringContainsString('via Atutu', (string) $shared->json('text'));

        // A conversation that is not the viewer's is refused, and the counter says so
        // rather than quietly claiming a share that never arrived.
        $this->postJson('/api/shorts/'.$short->id.'/share', ['conversation_id' => 4242])
            ->assertCreated()
            ->assertJsonPath('shared_to_chat', false)
            ->assertJsonPath('shares_count', 2);

        $this->assertSame(2, (int) $short->fresh()->shares_count);
    }

    public function test_a_creator_page_answers_with_the_clips_a_viewer_may_see_and_their_numbers(): void
    {
        $public = $this->clip();
        $private = $this->clip(['visibility' => Short::VISIBILITY_PRIVATE]);
        $hers = $this->clip(['user_id' => $this->viewer->id]);

        // Before anyone signs in: the page carries the public clip and the honest totals.
        $guest = $this->getJson('/api/shorts/creators/'.$this->creator->id)
            ->assertOk()
            ->assertJsonPath('creator.name', 'Ninn Wet')
            ->assertJsonPath('creator.clips', 2)
            ->assertJsonPath('creator.followers', 0)
            ->assertJsonPath('page', 1);

        $this->assertSame([$public->id], array_column($guest->json('data'), 'id'));

        Sanctum::actingAs($this->creator);
        $this->postJson('/api/shorts/'.$hers->id.'/like')->assertOk()->assertJsonPath('likes_count', 1);
        $this->postJson('/api/shorts/creators/'.$this->viewer->id.'/follow')->assertOk();

        // The author sees their own private clip on their own page. Their numbers still
        // read zero likes, because a like they gave somebody else is not a like received.
        $own = $this->getJson('/api/shorts/creators/'.$this->creator->id)
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('creator.clips', 2)
            ->assertJsonPath('creator.likes', 0)
            ->assertJsonPath('creator.following', 1)
            ->json('data');

        $this->assertSame(
            [$private->id, $public->id],
            array_column($own, 'id'),
            'The author owns every row on their own page, private clips included.'
        );
        $this->assertSame([true, true], array_column($own, 'is_owner'));

        // A stranger's tap is what moves the numbers, and a follow still does not
        // unlock the private clip.
        Sanctum::actingAs($this->viewer);
        $this->postJson('/api/shorts/'.$public->id.'/like')->assertOk();
        $this->postJson('/api/shorts/creators/'.$this->creator->id.'/follow')->assertOk();

        $this->getJson('/api/shorts/creators/'.$this->creator->id)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('creator.likes', 1)
            ->assertJsonPath('creator.followers', 1);
    }

    public function test_trending_orders_by_the_likes_a_clip_earned_and_then_by_views(): void
    {
        $skipped = $this->clip(['caption' => 'Loud but boring', 'likes_count' => 4, 'views_count' => 900]);
        $loved = $this->clip(['caption' => 'Nobody shared it yet', 'likes_count' => 40, 'views_count' => 60]);

        $trending = $this->getJson('/api/shorts?rail=trending')->assertOk()->json('data');

        $this->assertSame([$loved->id, $skipped->id], array_column($trending, 'id'));
    }

    public function test_the_feed_pages_and_an_unknown_rail_is_a_validation_error(): void
    {
        foreach (range(1, 4) as $index) {
            $this->clip(['caption' => 'Clip '.$index]);
        }

        $this->getJson('/api/shorts?limit=2')
            ->assertOk()
            ->assertJsonPath('per_page', 2)
            ->assertJsonPath('page', 1)
            ->assertJsonPath('has_more', true)
            ->assertJsonCount(2, 'data');

        $this->getJson('/api/shorts?limit=2&page=2')
            ->assertOk()
            ->assertJsonPath('page', 2)
            ->assertJsonPath('has_more', false);

        $this->getJson('/api/shorts?rail=rumbly')->assertStatus(422);
    }

    public function test_the_console_hides_and_restores_a_clip_with_a_reason(): void
    {
        $short = $this->clip();

        $this->actingAs($this->viewer)
            ->from(route('admin.shorts.index'))
            ->post(route('admin.shorts.hide', $short), ['reason' => 'noise'])
            ->assertForbidden();

        $this->actingAs($this->admin);

        $this->from(route('admin.shorts.show', $short))
            ->post(route('admin.shorts.hide', $short), [])
            ->assertSessionHasErrors('reason');

        $this->from(route('admin.shorts.show', $short))
            ->post(route('admin.shorts.hide', $short), ['reason' => 'Copyright claim from the music owner'])
            ->assertRedirect(route('admin.shorts.show', $short));

        $hidden = $short->fresh();
        $this->assertNotNull($hidden->hidden_at);
        $this->assertSame('Copyright claim from the music owner', $hidden->hidden_reason);
        $this->assertDatabaseHas('audit_logs', ['action' => 'admin.short_hidden']);

        $this->getJson('/api/shorts')->assertOk()->assertJsonCount(0, 'data');

        $this->post(route('admin.shorts.restore', $short))->assertRedirect();
        $this->assertNull($short->fresh()->hidden_at);
        $this->assertDatabaseHas('audit_logs', ['action' => 'admin.short_restored']);
        $this->getJson('/api/shorts')->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_a_moderator_may_narrow_an_audience_but_never_widen_it(): void
    {
        $public = $this->clip();
        $private = $this->clip(['visibility' => Short::VISIBILITY_PRIVATE]);

        $this->actingAs($this->admin);

        $this->from(route('admin.shorts.show', $public))
            ->post(route('admin.shorts.visibility', $public), ['visibility' => Short::VISIBILITY_FOLLOWERS])
            ->assertSessionHasNoErrors();
        $this->assertSame(Short::VISIBILITY_FOLLOWERS, $public->fresh()->visibility);

        $this->from(route('admin.shorts.show', $public))
            ->post(route('admin.shorts.visibility', $public), ['visibility' => Short::VISIBILITY_PUBLIC])
            ->assertSessionHasErrors('visibility');

        $this->from(route('admin.shorts.show', $private))
            ->post(route('admin.shorts.visibility', $private), ['visibility' => Short::VISIBILITY_PUBLIC])
            ->assertSessionHasErrors('visibility');

        $this->assertSame(Short::VISIBILITY_PRIVATE, $private->fresh()->visibility);
    }

    public function test_a_takedown_needs_a_reason_and_removes_the_file(): void
    {
        $short = $this->clip();
        $path = $short->video_path;

        $this->actingAs($this->admin);

        $this->from(route('admin.shorts.show', $short))
            ->delete(route('admin.shorts.destroy', $short), ['reason' => ''])
            ->assertSessionHasErrors('reason');

        Storage::disk('local')->assertExists($path);

        $this->delete(route('admin.shorts.destroy', $short), ['reason' => 'Court order'])
            ->assertRedirect(route('admin.shorts.index'));

        // A takedown keeps the row for the audit trail but takes the bytes: a clip a
        // moderator pulled must not stay streamable because somebody restored it later.
        $this->assertSoftDeleted('shorts', ['id' => $short->id]);
        Storage::disk('local')->assertMissing($path);
        $this->assertDatabaseHas('audit_logs', ['action' => 'admin.short_deleted']);
    }

    public function test_the_console_removes_a_comment_and_plays_the_file_for_review(): void
    {
        $short = $this->clip();
        $comment = ShortComment::query()->create([
            'short_id' => $short->id,
            'user_id' => $this->viewer->id,
            'body' => 'Abuse in the replies',
        ]);
        $short->forceFill(['comments_count' => 1])->save();

        $this->actingAs($this->admin)
            ->delete(route('admin.shorts.comments.destroy', [$short, $comment]))
            ->assertRedirect();

        $this->assertSame(0, ShortComment::query()->count());
        $this->assertSame(0, (int) $short->fresh()->comments_count);
        $this->assertDatabaseHas('audit_logs', ['action' => 'admin.short_comment_deleted']);

        $this->get(route('admin.shorts.media', $short))->assertOk();
        $this->assertDatabaseHas('audit_logs', ['action' => 'admin.short_media_reviewed']);
    }

    public function test_the_console_pages_render_the_review_desk(): void
    {
        $short = $this->clip(['caption' => ' Mohinga for twelve people #မုန့်ဟင်းခါး', 'topic' => 'မုန့်ဟင်းခါး']);
        ShortLike::query()->create(['short_id' => $short->id, 'user_id' => $this->viewer->id]);
        $short->forceFill(['likes_count' => 1, 'views_count' => 12])->save();

        $this->actingAs($this->admin);

        $this->get(route('admin.shorts.index'))
            ->assertOk()
            ->assertSee('Shorts')
            ->assertSee('မုန့်ဟင်းခါး', false);

        $this->get(route('admin.shorts.index', ['state' => 'hidden']))->assertOk();
        $this->get(route('admin.shorts.creators'))->assertOk()->assertSee('Ninn Wet');
        $this->get(route('admin.shorts.show', $short))
            ->assertOk()
            ->assertSee('Review playback')
            ->assertSee('Takedown');

        $this->actingAs($this->viewer);
        $this->get(route('admin.shorts.index'))->assertForbidden();
    }

    public function test_the_platform_answers_with_the_clips_that_trend(): void
    {
        $star = $this->clip(['caption' => 'Featured clip #tea', 'likes_count' => 30]);
        $this->clip(['visibility' => Short::VISIBILITY_PRIVATE, 'likes_count' => 99]);
        $this->clip(['likes_count' => 88, 'hidden_at' => now()]);

        $result = app(CapabilityBroker::class)->invoke('shorts.top', ['limit' => 5], null, 'shorts');

        $this->assertTrue($result->succeeded());
        $this->assertSame([$star->id], array_column($result->data['clips'], 'id'));
        $this->assertSame('Ninn Wet', $result->data['clips'][0]['creator']);
    }

    public function test_the_module_disappears_when_shorts_are_switched_off(): void
    {
        $short = $this->clip();

        config(['atutu.shorts.enabled' => false]);

        $this->getJson('/api/shorts')->assertNotFound();
        $this->getJson('/api/shorts/'.$short->id)->assertNotFound();

        Sanctum::actingAs($this->creator);
        $this->postJson('/api/shorts/'.$short->id.'/like')->assertNotFound();
        $this->postJson('/api/shorts', [
            'video' => UploadedFile::fake()->create('clip.mp4', 32, 'video/mp4'),
        ])->assertNotFound();

        $this->assertSame(1, Short::query()->count());
    }

    public function test_the_demo_seed_fills_the_feed_with_counters_its_rows_support(): void
    {
        $this->seed(ShortsSeeder::class);

        $feed = $this->getJson('/api/shorts')->assertOk();
        $this->assertGreaterThan(0, (int) $feed->json('total'));

        foreach (Short::query()->get() as $short) {
            $this->assertSame(
                ShortLike::query()->where('short_id', $short->id)->count(),
                (int) $short->likes_count,
                'A seeded feed must not show a number its own rows disagree with.'
            );
            $this->assertSame(
                ShortComment::query()->where('short_id', $short->id)->count(),
                (int) $short->comments_count
            );
            $this->assertSame(
                ShortViewEvent::query()->where('short_id', $short->id)->count(),
                (int) $short->views_count
            );
        }

        $this->assertGreaterThan(0, ShortFollow::query()->where('followed_id', $this->creator->id)->count());
        $this->getJson('/api/shorts?rail=topic&topic=YBS')->assertOk()->assertJsonPath('total', 1);
    }

    /**
     * A clip on the disk is what the endpoints judge: a row whose file was written
     * points at a real path, so `video.url` is never a promise the stream cannot keep.
     */
    private function clip(array $attributes = []): Short
    {
        $path = 'shorts/'.$this->creator->id.'/'.Str::lower(Str::random(20)).'.mp4';
        Storage::disk('local')->put($path, 'ftypmp42 fake clip bytes');

        $short = new Short();
        $short->forceFill(array_merge([
            'user_id' => $this->creator->id,
            'caption' => 'Demo clip '.Str::lower(Str::random(4)),
            'video_path' => $path,
            'video_mime' => 'video/mp4',
            'video_size' => 8192,
            'duration_seconds' => 30,
            'width' => 720,
            'height' => 1280,
            'visibility' => Short::VISIBILITY_PUBLIC,
            'allow_comments' => true,
        ], $attributes))->save();

        return $short;
    }
}
