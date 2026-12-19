<?php

namespace Tests\Feature;

use App\Modules\MiniApps\Platform\CapabilityRequest;
use App\Modules\MiniApps\Platform\PlatformEventBus;
use App\Modules\MusicPlayer\Models\MusicPlay;
use App\Modules\MusicPlayer\Models\MusicPlaylist;
use App\Modules\MusicPlayer\Models\MusicPlaylistTrack;
use App\Modules\MusicPlayer\Models\MusicPrefs;
use App\Modules\MusicPlayer\Platform\MusicPlayerNowPlaying;
use App\Modules\MusicPlayer\Platform\MusicPlayerPlaylists;
use App\Modules\MusicPlayer\Services\MusicPlayerTileStatus;
use App\Modules\Shop\Models\Product;
use App\Modules\Shop\Models\ProductGrant;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Tests\TestCase;

/**
 * The thirteen music routes, the two capability handlers and the tile line, read back as the
 * answers the handset parses.
 *
 * Assertions name the keys used by `MusicApi` and `music_models.dart` rather than the resources'
 * source, because the failure worth catching is "the phone cannot read this", not "the array
 * changed shape". Every call goes to `/api/v1`, where `ApiEnvelope` turns the controllers'
 * `{'data': …, 'total': n}` into `data` plus `meta` — which is what `ApiClient::_normalize`
 * flattens back on the client, and why a list here keeps its counters in `meta`.
 */
class MusicPlayerTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/v1/music-player';

    /** @var list<string> */
    private array $storedFiles = [];

    protected function tearDown(): void
    {
        $disk = (string) config('atutu.shop.digital_disk', 'local');

        foreach ($this->storedFiles as $path) {
            Storage::disk($disk)->delete($path);
        }

        parent::tearDown();
    }

    public function test_every_route_needs_a_signed_in_member(): void
    {
        // A real row belonging to somebody else, written straight to the table: acting as that
        // member here would leave the door under test already open.
        $owner = $this->makeMember();
        $playlist = MusicPlaylist::query()->create(['user_id' => $owner->id, 'name' => 'Someone else\'s list'])->id;

        // Real ids, so a refusal can only come from the door and not from route binding.
        $calls = [
            ['get', '/playlists'],
            ['post', '/playlists', ['name' => 'Any']],
            ['get', '/playlists/'.$playlist],
            ['patch', '/playlists/'.$playlist, ['name' => 'Mine now']],
            ['delete', '/playlists/'.$playlist],
            ['post', '/playlists/'.$playlist.'/tracks', ['tracks' => [['file_key' => 'k', 'title' => 'T']]]],
            ['delete', '/playlists/'.$playlist.'/tracks', ['track_ids' => [1]]],
            ['patch', '/playlists/'.$playlist.'/order', ['tracks' => [['id' => 1, 'position' => 1]]]],
            ['get', '/history'],
            ['post', '/plays', ['title' => 'Heard it']],
            ['get', '/prefs'],
            ['put', '/prefs', ['shuffle' => true]],
            ['get', '/purchases'],
        ];

        foreach ($calls as $call) {
            [$verb, $path] = $call;
            $body = $call[2] ?? [];

            $this->{$verb.'Json'}(self::API.$path, $body)
                ->assertUnauthorized()
                ->assertJsonPath('error.code', 'unauthenticated');
        }
    }

    // ── playlists ───────────────────────────────────────────────────────────

    public function test_a_list_and_its_songs_arrive_in_one_call(): void
    {
        $user = $this->member();

        $data = $this->postJson(self::API.'/playlists', [
            'name' => 'Evening drive',
            'description' => 'Slow ones',
            'cover_color' => '#6D28D9',
            'tracks' => [
                $this->track('key-a', 'First', 180_000),
                $this->track('key-b', 'Second', 90_500),
                $this->track('key-c', 'Third', 60_000),
            ],
        ])->assertCreated()->assertJsonPath('success', true)->json('data');

        $this->assertSame($data['id'], $data['server_id']);
        $this->assertSame($user->id, $data['owner_id'], 'the owner is told whose list this is');
        $this->assertSame('Evening drive', $data['name']);
        $this->assertSame('#6D28D9', $data['cover_color']);
        $this->assertSame('manual', $data['kind']);
        $this->assertFalse($data['is_public']);
        $this->assertSame(3, $data['track_count'], 'the server counts, never the handset');
        $this->assertSame(330_500, $data['duration_ms']);
        $this->assertSame('3 tracks · 5 min 30 sec', $data['summary']);
        $this->assertSame(['First', 'Second', 'Third'], array_column($data['tracks'], 'title'));
        $this->assertSame([1, 2, 3], array_column($data['tracks'], 'position'));
        $this->assertSame(['key-a', 'key-b', 'key-c'], array_column($data['tracks'], 'file_key'));
        $this->assertIsInt($data['tracks'][0]['id'], 'a handset needs the row id to delete by');
        $this->assertNull($data['tracks'][0]['path'], 'a server row names no file on this phone');
        $this->assertNull($data['tracks'][0]['play_count'], 'the ledger was not read for this answer');
        $this->assertSame('Chill', $data['tracks'][0]['genre'], 'a tag with no column of its own rides in meta');
        $this->assertSame(2024, $data['tracks'][0]['year']);
        $this->assertNotNull($data['created_at']);
    }

    public function test_resending_a_batch_adds_nothing(): void
    {
        $this->member();
        $playlist = $this->createPlaylist('Evening drive', ['key-a', 'key-b']);

        $data = $this->postJson(self::API.'/playlists/'.$playlist['id'].'/tracks', [
            'tracks' => [$this->track('key-a', 'First'), $this->track('key-b', 'Second')],
        ])->assertOk()->json('data');

        $this->assertSame(0, $data['added']);
        $this->assertSame(2, $data['skipped']);
        $this->assertFalse($data['capped']);
        $this->assertSame([], $data['tracks'], 'only the rows this call created come back');
        $this->assertSame(2, $data['playlist']['track_count'], 'a retry must not double the list');
    }

    public function test_an_insert_at_a_position_shifts_what_was_already_there(): void
    {
        $this->member();
        $playlist = $this->createPlaylist('Evening drive', ['key-a', 'key-b', 'key-c']);

        $this->postJson(self::API.'/playlists/'.$playlist['id'].'/tracks', [
            'tracks' => [$this->track('key-new', 'Inserted')],
            'position' => 2,
        ])->assertOk()->assertJsonPath('data.added', 1);

        $rows = $this->playlist($playlist['id']);

        $this->assertSame(['key-a', 'key-new', 'key-b', 'key-c'], array_column($rows['tracks'], 'file_key'));
        $this->assertSame([1, 2, 3, 4], array_column($rows['tracks'], 'position'), 'contiguous, with no gap at the seam');
        $this->assertSame(4, $rows['track_count']);
    }

    public function test_a_delete_closes_the_gap_it_leaves(): void
    {
        $this->member();
        $playlist = $this->createPlaylist('Evening drive', ['key-a', 'key-b', 'key-c']);
        $middle = $this->playlist($playlist['id'])['tracks'][1]['id'];

        $data = $this->deleteJson(self::API.'/playlists/'.$playlist['id'].'/tracks', [
            'track_ids' => [$middle, 999_999],
        ])->assertOk()->json('data');

        $this->assertSame(1, $data['removed'], 'an id this list does not hold is ignored, not an error');
        $this->assertSame(2, $data['playlist']['track_count']);
        $this->assertSame(242_000, $data['playlist']['duration_ms']);

        $after = $this->playlist($playlist['id'])['tracks'];
        $this->assertSame(['key-a', 'key-c'], array_column($after, 'file_key'));
        $this->assertSame([1, 2], array_column($after, 'position'));
    }

    public function test_a_delete_that_removed_nothing_is_refused(): void
    {
        $this->member();
        $playlist = $this->createPlaylist('Evening drive', ['key-a']);

        $this->deleteJson(self::API.'/playlists/'.$playlist['id'].'/tracks', ['track_ids' => [424_242]])
            ->assertStatus(422)
            ->assertJsonPath('error.details.track_ids.0', 'None of those tracks are in this playlist.');

        $this->deleteJson(self::API.'/playlists/'.$playlist['id'].'/tracks', [])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'validation_error');

        $this->assertSame(1, $this->playlist($playlist['id'])['track_count']);
    }

    public function test_an_order_must_name_every_row_of_the_list(): void
    {
        $this->member();
        $playlist = $this->createPlaylist('Evening drive', ['key-a', 'key-b', 'key-c']);
        $ids = array_column($this->playlist($playlist['id'])['tracks'], 'id');

        $partial = $this->patchJson(self::API.'/playlists/'.$playlist['id'].'/order', [
            'tracks' => [['id' => $ids[2], 'position' => 1], ['id' => $ids[0], 'position' => 2]],
        ])->assertStatus(422);
        $this->assertContains(
            'The order must list every track in this playlist exactly once.',
            $this->flatErrors($partial->json('error.details')),
        );

        $shared = $this->patchJson(self::API.'/playlists/'.$playlist['id'].'/order', [
            'tracks' => [
                ['id' => $ids[0], 'position' => 1],
                ['id' => $ids[1], 'position' => 1],
                ['id' => $ids[2], 'position' => 3],
            ],
        ])->assertStatus(422);
        $this->assertContains('Two tracks are being placed in the same slot.', $this->flatErrors($shared->json('error.details')));

        $doubled = $this->patchJson(self::API.'/playlists/'.$playlist['id'].'/order', [
            'tracks' => [
                ['id' => $ids[0], 'position' => 1],
                ['id' => $ids[0], 'position' => 2],
                ['id' => $ids[2], 'position' => 3],
            ],
        ])->assertStatus(422);
        $this->assertContains('A track appears twice in the new order.', $this->flatErrors($doubled->json('error.details')));

        $this->assertSame(
            ['key-a', 'key-b', 'key-c'],
            array_column($this->playlist($playlist['id'])['tracks'], 'file_key'),
            'a refused order leaves the list exactly as it was',
        );
    }

    public function test_a_reorder_lands_in_the_order_the_member_drew(): void
    {
        $this->member();
        $playlist = $this->createPlaylist('Evening drive', ['key-a', 'key-b', 'key-c']);
        $reverse = array_reverse(array_column($this->playlist($playlist['id'])['tracks'], 'id'));

        $data = $this->patchJson(self::API.'/playlists/'.$playlist['id'].'/order', [
            'tracks' => [
                ['id' => $reverse[0], 'position' => 1],
                ['id' => $reverse[1], 'position' => 2],
                ['id' => $reverse[2], 'position' => 3],
            ],
        ])->assertOk()->json('data');

        $this->assertSame(['key-c', 'key-b', 'key-a'], array_column($data['tracks'], 'file_key'));
        $this->assertSame([1, 2, 3], array_column($data['tracks'], 'position'));

        // (playlist_id, position) is unique, so the service parks every row above the list
        // before dropping it back into place. A half-finished pass would have collided.
        $this->assertSame([1, 2, 3], MusicPlaylistTrack::query()
            ->where('playlist_id', $playlist['id'])
            ->orderBy('position')
            ->pluck('position')
            ->all());
    }

    public function test_a_private_list_of_somebody_else_does_not_exist(): void
    {
        $owner = $this->member();
        $playlist = $this->createPlaylist('Evening drive', ['key-a']);
        $this->otherMember();

        $missing = $this->getJson(self::API.'/playlists/'.$playlist['id'])
            ->assertNotFound()
            ->assertJsonPath('error.code', 'not_found');
        $this->assertSame('That playlist is not published.', $missing->json('error.message'));

        $this->patchJson(self::API.'/playlists/'.$playlist['id'], ['name' => 'Mine now'])->assertNotFound();
        $this->deleteJson(self::API.'/playlists/'.$playlist['id'])->assertNotFound();
        $this->postJson(self::API.'/playlists/'.$playlist['id'].'/tracks', ['tracks' => [$this->track('key-z', 'Planted')]])->assertNotFound();
        $this->patchJson(self::API.'/playlists/'.$playlist['id'].'/order', [
            'tracks' => [['id' => 1, 'position' => 1]],
        ])->assertNotFound();
        $this->assertSame([], $this->getJson(self::API.'/playlists')->assertOk()->json('data'));
        $this->assertSame([], $this->getJson(self::API.'/playlists?scope=public')->assertOk()->json('data'));

        $this->assertSame(1, $this->playlistAs($owner, $playlist['id'])['track_count'], 'nothing was planted from outside');
        $this->assertSame('Evening drive', MusicPlaylist::query()->find($playlist['id'])->name);
    }

    public function test_a_published_list_reads_but_belongs_to_nobody_else(): void
    {
        $this->member();
        $playlist = $this->createPlaylist('Shared road mix', ['key-a', 'key-b'], ['is_public' => true]);
        $this->postJson(self::API.'/plays', ['title' => 'First', 'file_key' => 'key-a', 'duration_ms' => 10_000, 'played_ms' => 10_000])->assertCreated();
        $this->otherMember();

        $data = $this->getJson(self::API.'/playlists/'.$playlist['id'])->assertOk()->json('data');
        $this->assertNull($data['owner_id'], 'a stranger is not handed an internal user id');
        $this->assertSame('Shared road mix', $data['name']);
        $this->assertSame(2, $data['track_count']);
        $this->assertNull($data['tracks'][0]['play_count'], "the viewer's own ledger says nothing about this row");
        $this->assertNull($data['tracks'][0]['last_played_at']);
        $this->assertContains($playlist['id'], array_column($this->getJson(self::API.'/playlists?scope=public')->json('data'), 'id'));

        $this->patchJson(self::API.'/playlists/'.$playlist['id'], ['name' => 'Renamed by a stranger'])
            ->assertForbidden()
            ->assertJsonPath('error.message', 'Only the member who built this playlist can change it.');
        $this->deleteJson(self::API.'/playlists/'.$playlist['id'])->assertForbidden();
        $this->postJson(self::API.'/playlists/'.$playlist['id'].'/tracks', ['tracks' => [$this->track('key-z', 'Planted')]])->assertForbidden();

        $this->assertSame('Shared road mix', MusicPlaylist::query()->find($playlist['id'])->name);
        $this->assertSame(2, MusicPlaylistTrack::query()->where('playlist_id', $playlist['id'])->count());
    }

    public function test_the_index_keeps_the_shelf_and_the_square_apart(): void
    {
        $owner = $this->member();
        $mine = $this->createPlaylist('My private list', ['key-a']);
        $other = $this->createPlaylist('My other list', ['key-b']);

        $stranger = $this->makeMember();
        $theirs = $this->createPlaylistAs($stranger, 'Their published list', ['is_public' => true]);

        $this->member();

        $square = $this->getJson(self::API.'/playlists?scope=public')->assertOk();
        $this->assertSame('public', $square->json('meta.scope'));
        $this->assertSame([$theirs['id']], array_column($square->json('data'), 'id'));
        $this->assertSame(1, $square->json('meta.total'));
        $this->assertNull($square->json('data.0.owner_id'));

        $shelf = $this->getJson(self::API.'/playlists')->assertOk();
        $this->assertSame('mine', $shelf->json('meta.scope'));
        $this->assertSame([], $shelf->json('data'), 'a member\'s shelf never shows a stranger\'s list, published or not');
        $this->assertSame(0, $shelf->json('meta.total'));

        $this->signIn($owner);
        $own = $this->getJson(self::API.'/playlists')->assertOk();
        $this->assertSame(['My other list', 'My private list'], array_column($own->json('data'), 'name'));
        $this->assertSame(2, $own->json('meta.total'));
        $this->assertNull($own->json('data.0.tracks'), 'the index answer did not look the rows up');
        $this->assertEqualsCanonicalizing([$mine['id'], $other['id']], array_column($own->json('data'), 'id'));

        $this->assertSame(
            ['Their published list'],
            array_column($this->getJson(self::API.'/playlists?scope=public&q=published')->assertOk()->json('data'), 'name'),
        );
        $this->assertSame(
            [],
            $this->getJson(self::API.'/playlists?q=published')->assertOk()->json('data'),
            'a shelf search cannot reach a stranger\'s list',
        );
    }

    public function test_a_list_is_ordered_by_the_last_thing_the_member_touched(): void
    {
        $user = $this->member();
        $first = $this->createPlaylist('First built', ['key-a']);
        $this->travel(2)->minutes();
        $this->createPlaylist('Second built', ['key-b']);

        $this->assertSame(['Second built', 'First built'], array_column($this->getJson(self::API.'/playlists')->assertOk()->json('data'), 'name'));

        $this->travel(3)->minutes();
        $this->patchJson(self::API.'/playlists/'.$first['id'], ['description' => 'touched again'])->assertOk();

        $names = array_column($this->getJson(self::API.'/playlists')->assertOk()->json('data'), 'name');
        $this->assertSame(['First built', 'Second built'], $names, 'the shelf is ordered by what was touched last');
        $this->assertSame(
            MusicPlaylist::query()->ownedBy($user)->inLibraryOrder()->pluck('id')->all(),
            array_column($this->getJson(self::API.'/playlists')->json('data'), 'id'),
        );
    }

    public function test_a_rename_keeps_what_it_was_not_asked_to_change(): void
    {
        $this->member();
        $playlist = $this->createPlaylist('Old name', ['key-a'], ['description' => 'Keep me', 'cover_color' => '#123456']);

        $data = $this->patchJson(self::API.'/playlists/'.$playlist['id'], ['name' => 'New name'])->assertOk()->json('data');

        $this->assertSame('New name', $data['name']);
        $this->assertSame('Keep me', $data['description'], 'an absent key means unchanged, never cleared');
        $this->assertSame('#123456', $data['cover_color']);
        $this->assertSame(1, $data['track_count']);
        $this->assertNull($data['tracks'], 'a rename did not look the rows up');

        $this->assertNull(
            $this->patchJson(self::API.'/playlists/'.$playlist['id'], ['description' => ''])->assertOk()->json('data.description'),
            'an empty string clears the line — the request normalization hands "" over as null',
        );
        $this->assertSame(
            'Written again',
            $this->patchJson(self::API.'/playlists/'.$playlist['id'], ['description' => 'Written again'])->assertOk()->json('data.description'),
        );
        $this->assertFalse(MusicPlaylist::query()->find($playlist['id'])->is_public, 'a save never opens the list by accident');
    }

    public function test_a_list_is_announced_the_once_it_becomes_public(): void
    {
        $user = $this->member();
        $bus = $this->spy(PlatformEventBus::class);

        $playlist = $this->createPlaylist('Quiet list', ['key-a']);
        $this->patchJson(self::API.'/playlists/'.$playlist['id'], ['is_public' => true])->assertOk()->assertJsonPath('data.is_public', true);
        $this->patchJson(self::API.'/playlists/'.$playlist['id'], ['is_public' => true, 'name' => 'Still public'])->assertOk();
        $this->patchJson(self::API.'/playlists/'.$playlist['id'], ['name' => 'Renamed again'])->assertOk()
            ->assertJsonPath('data.name', 'Renamed again');

        // Once for the real change, and nothing for a list that was already shared.
        $bus->shouldHaveReceived('publish')
            ->once()
            ->with('music-player.playlist.shared', Mockery::type('array'), Mockery::type(User::class), 'music-player');

        $this->assertTrue((bool) MusicPlaylist::query()->find($playlist['id'])->is_public);
        $this->assertSame($user->id, MusicPlaylist::query()->find($playlist['id'])->user_id);
    }

    public function test_a_bad_payload_is_refused_before_it_reaches_the_table(): void
    {
        $this->member();

        $this->postJson(self::API.'/playlists', ['name' => ''])->assertStatus(422)
            ->assertJsonPath('error.details.name.0', 'Give the list a name so you can find it again.');
        $this->postJson(self::API.'/playlists', ['name' => 'X', 'cover_color' => 'purple'])->assertStatus(422)
            ->assertJsonPath('error.details.cover_color.0', 'A cover colour is a hex value like #6D28D9.');
        $this->postJson(self::API.'/playlists', ['name' => 'X', 'kind' => 'vibes'])->assertStatus(422)
            ->assertJsonPath('error.code', 'validation_error');

        $untitled = $this->postJson(self::API.'/playlists', [
            'name' => 'X',
            'tracks' => [['file_key' => 'k', 'title' => '']],
        ])->assertStatus(422);
        $this->assertArrayHasKey('tracks.0.title', $untitled->json('error.details'));

        $this->postJson(self::API.'/playlists', [
            'name' => 'X',
            'tracks' => [['file_key' => 'k', 'title' => 'Fine', 'source' => 'cloud']],
        ])->assertStatus(422);
        $this->postJson(self::API.'/playlists', [
            'name' => 'X',
            'tracks' => [['file_key' => '', 'title' => 'No key']],
        ])->assertStatus(422);
        $this->postJson(self::API.'/playlists/'.$this->createPlaylist('Evening drive', ['key-a'])['id'].'/tracks', [
            'tracks' => [],
        ])->assertStatus(422)->assertJsonPath('error.details.tracks.0', 'Nothing to add — send the tracks you want in this list.');

        $this->assertSame(1, MusicPlaylistTrack::query()->count(), 'a refused batch wrote no rows');

        $empty = $this->postJson(self::API.'/playlists', ['name' => 'X', 'tracks' => []])->assertCreated();
        $this->assertSame(0, $empty->json('data.track_count'));
        $this->assertSame([], $empty->json('data.tracks'));
        $this->assertSame('0 tracks · 0 min 0 sec', $empty->json('data.summary'));

        $this->assertSame(
            2,
            MusicPlaylist::query()->count(),
            'only the two accepted payloads left a row: every refusal above wrote nothing',
        );
    }

    // ── the ledger ──────────────────────────────────────────────────────────

    public function test_a_played_time_is_clamped_to_the_track_that_played(): void
    {
        $this->member();

        $buffered = $this->postJson(self::API.'/plays', [
            'title' => 'Over-counted',
            'file_key' => 'key-a',
            'duration_ms' => 10_000,
            'played_ms' => 25_000,
        ])->assertCreated()->json('data');

        $this->assertSame(10_000, $buffered['played_ms'], 'a handset that counts its buffer cannot inflate the total');
        $this->assertEqualsWithDelta(1.0, $buffered['progress'], 0.0001);
        $this->assertTrue($buffered['completed'], 'sitting through the whole file is completion, said or not');
        $this->assertSame('device', $buffered['source']);

        $skipped = $this->postJson(self::API.'/plays', [
            'title' => 'Skipped early',
            'file_key' => 'key-b',
            'duration_ms' => 180_000,
            'played_ms' => 9_000,
            'completed' => false,
            'device_id' => 'phone-1',
        ])->assertCreated()->json('data');

        $this->assertSame(9_000, $skipped['played_ms']);
        $this->assertFalse($skipped['completed'], 'a nine-second listen stays a nine-second listen');
        $this->assertEqualsWithDelta(0.05, $skipped['progress'], 0.0001);
        $this->assertSame('phone-1', $skipped['device_id']);

        $this->postJson(self::API.'/plays', ['title' => ''])->assertStatus(422)
            ->assertJsonPath('error.details.title.0', 'A played track needs a title, or the history has nothing to show.');
        $this->postJson(self::API.'/plays', ['title' => 'X', 'played_ms' => 86_400_001])->assertStatus(422);
        $this->postJson(self::API.'/plays', ['title' => 'X', 'source' => 'radio'])->assertStatus(422);

        $this->assertDatabaseCount('music_plays', 2);
    }

    public function test_a_clock_running_ahead_lands_on_today_instead_of_the_future(): void
    {
        $this->member();

        $data = $this->postJson(self::API.'/plays', [
            'title' => 'From next week',
            'duration_ms' => 60_000,
            'played_at' => now()->addDays(7)->toIso8601String(),
        ])->assertCreated()->json('data');

        $this->assertSame('today', $data['day']);
        $this->assertTrue(Carbon::parse($data['played_at'])->lte(now()->addMinutes(10)));

        // Skew of a couple of minutes is the clock, not a lie, so it is kept as sent.
        $kept = $this->postJson(self::API.'/plays', [
            'title' => 'A little ahead',
            'played_at' => now()->addSeconds(120)->toIso8601String(),
        ])->assertCreated()->json('data');
        $this->assertTrue(Carbon::parse($kept['played_at'])->gt(now()));
    }

    public function test_a_play_named_against_somebody_elses_list_is_recorded_unlisted(): void
    {
        $this->member();
        $theirs = $this->createPlaylist('Their list', ['key-a'], ['is_public' => true]);
        $this->otherMember();

        $data = $this->postJson(self::API.'/plays', [
            'title' => 'Heard elsewhere',
            'file_key' => 'key-a',
            'playlist_id' => $theirs['id'],
            'duration_ms' => 60_000,
            'played_ms' => 30_000,
        ])->assertCreated()->json('data');

        $this->assertNull($data['playlist_id'], 'a listen cannot be attributed to a list the caller does not hold');
        $this->assertSame(0, MusicPlaylist::query()->find($theirs['id'])->play_count);
    }

    public function test_history_is_the_ledger_under_day_headings_newest_first(): void
    {
        $this->member();
        $playlist = $this->createPlaylist('Evening drive', ['key-a']);

        $this->postJson(self::API.'/plays', ['title' => 'Earliest', 'file_key' => 'key-a', 'played_at' => now()->subDays(9)->toIso8601String()])->assertCreated();
        $this->postJson(self::API.'/plays', ['title' => 'Yesterday', 'file_key' => 'key-a', 'played_at' => now()->subDay()->toIso8601String()])->assertCreated();
        $this->postJson(self::API.'/plays', [
            'title' => 'Right now', 'artist' => 'Someone', 'file_key' => 'key-a',
            'playlist_id' => $playlist['id'], 'duration_ms' => 200_000, 'played_ms' => 200_000,
        ])->assertCreated();

        $response = $this->getJson(self::API.'/history')->assertOk();
        $days = $response->json('data');

        $this->assertCount(3, $days);
        $this->assertSame('today', $days[0]['day']);
        $this->assertSame(now()->toDateString(), $days[0]['date']);
        $this->assertSame('Right now', $days[0]['plays'][0]['title']);
        $this->assertSame($playlist['id'], $days[0]['plays'][0]['playlist_id']);
        $this->assertSame(200_000, $days[0]['plays'][0]['played_ms']);
        $this->assertTrue($days[0]['plays'][0]['completed']);
        $this->assertSame('yesterday', $days[1]['day']);
        $this->assertSame(now()->subDay()->toDateString(), $days[1]['date']);
        $this->assertSame(now()->subDays(9)->format('j M'), $days[2]['day'], 'older than a week reads as a date');
        $this->assertSame(3, $response->json('meta.total'));
        $this->assertFalse($response->json('meta.has_more'));

        $page = $this->getJson(self::API.'/history?per_page=2&page=2')->assertOk();
        $this->assertSame(1, count($page->json('data.0.plays')));
        $this->assertSame('Earliest', $page->json('data.0.plays.0.title'));
        $this->assertSame(3, $page->json('meta.total'));
        $this->assertFalse($page->json('meta.has_more'));

        $this->assertSame(1, MusicPlaylist::query()->find($playlist['id'])->play_count);
    }

    public function test_history_can_be_filtered_to_one_kind_of_listen(): void
    {
        $this->member();
        $this->postJson(self::API.'/plays', ['title' => 'From the phone', 'file_key' => 'key-a'])->assertCreated();
        $this->postJson(self::API.'/plays', ['title' => 'Bought on Music', 'file_key' => 'shop-9', 'source' => 'shop'])->assertCreated();

        $shop = $this->getJson(self::API.'/history?source=shop')->assertOk();
        $this->assertSame(['Bought on Music'], array_column($shop->json('data.0.plays'), 'title'));
        $this->assertSame(1, $shop->json('meta.total'));

        $unknown = $this->getJson(self::API.'/history?source=nonsense')->assertOk();
        $this->assertSame(2, $unknown->json('meta.total'), 'an unknown source is ignored rather than answering with nothing');
    }

    public function test_a_deleted_list_leaves_the_listening_it_witnessed(): void
    {
        $this->member();
        $playlist = $this->createPlaylist('Evening drive', ['key-a']);
        $this->postJson(self::API.'/plays', [
            'title' => 'Heard in the list', 'file_key' => 'key-a', 'playlist_id' => $playlist['id'],
            'duration_ms' => 60_000, 'played_ms' => 60_000,
        ])->assertCreated();

        $deleted = $this->deleteJson(self::API.'/playlists/'.$playlist['id'])->assertOk()->json('data');
        $this->assertSame($playlist['id'], $deleted['id']);
        $this->assertTrue($deleted['deleted']);

        $this->assertSoftDeleted('music_playlists', ['id' => $playlist['id']]);
        $this->assertSame(0, MusicPlaylistTrack::query()->count(), 'the rows of a list go with it');
        $this->assertSame(1, MusicPlay::query()->count(), 'what the member heard is not the list to lose');

        $play = $this->getJson(self::API.'/history')->assertOk()->json('data.0.plays.0');
        $this->assertSame('Heard in the list', $play['title']);
        $this->assertSame(60_000, $play['played_ms']);
        $this->assertNull($play['playlist_id'], 'the ledger stops naming a list that is gone');

        $this->getJson(self::API.'/playlists/'.$playlist['id'])->assertNotFound();
        $this->assertSame([], $this->getJson(self::API.'/playlists')->assertOk()->json('data'));
    }

    public function test_the_owner_gets_their_own_listening_counts_back(): void
    {
        $this->member();
        $playlist = $this->createPlaylist('Evening drive', ['key-a', 'key-never']);

        $this->postJson(self::API.'/plays', ['title' => 'First', 'file_key' => 'key-a', 'duration_ms' => 10_000, 'played_ms' => 10_000])->assertCreated();
        $this->postJson(self::API.'/plays', ['title' => 'Again', 'file_key' => 'key-a', 'duration_ms' => 10_000, 'played_ms' => 4_000])->assertCreated();

        $rows = $this->playlist($playlist['id'])['tracks'];

        $this->assertSame(2, $rows[0]['play_count']);
        $this->assertNotNull($rows[0]['last_played_at']);
        $this->assertNull($rows[1]['play_count'], 'never played and never looked up are different answers');
        $this->assertNull($rows[1]['last_played_at']);
        $this->assertSame(0, $this->playlist($playlist['id'])['play_count'], 'a list only counts the listens said to come from it');
    }

    // ── the playback screen ─────────────────────────────────────────────────

    public function test_prefs_say_nothing_until_the_member_has_said_something(): void
    {
        $user = $this->member();

        $data = $this->getJson(self::API.'/prefs')->assertOk()->json('data');

        $this->assertNull($data['repeat_mode']);
        $this->assertNull($data['volume']);
        $this->assertNull($data['sleep_minutes']);
        $this->assertNull($data['crossfade_seconds']);
        $this->assertNull($data['equalizer']);
        $this->assertFalse($data['shuffle'], 'the flag column has a default, so it is never a preference nobody set');
        $this->assertNotNull($data['updated_at']);
        $this->assertSame(1, MusicPrefs::query()->count(), 'a read creates the row a later write needs');
        $this->assertSame($user->id, MusicPrefs::query()->sole()->user_id);
    }

    public function test_only_the_keys_a_screen_actually_sent_are_written(): void
    {
        $this->member();

        $this->putJson(self::API.'/prefs', ['shuffle' => true])->assertOk()->assertJsonPath('data.shuffle', true);
        $this->putJson(self::API.'/prefs', ['volume' => 0.42])->assertOk()->assertJsonPath('data.volume', 0.42);
        $final = $this->putJson(self::API.'/prefs', ['repeat_mode' => 'one', 'crossfade_seconds' => 4])->assertOk()->json('data');

        $this->assertSame('one', $final['repeat_mode']);
        $this->assertSame(4, $final['crossfade_seconds']);
        $this->assertTrue($final['shuffle'], 'a screen that saves its repeat button must not clear shuffle');
        $this->assertSame(0.42, $final['volume'], 'thousandths keep the round trip exact');
        $this->assertNull($final['sleep_minutes']);
        $this->assertNull($final['equalizer']);
        $this->assertSame(420, MusicPrefs::query()->sole()->volume);

        $this->putJson(self::API.'/prefs', [])->assertOk();
        $this->assertSame(0.42, $this->getJson(self::API.'/prefs')->json('data.volume'), 'an empty save changes nothing');

        $ceiling = $this->putJson(self::API.'/prefs', ['volume' => 1])->assertOk();
        $this->assertSame(1.0, (float) $ceiling->json('data.volume'));
        $this->assertSame(1000, MusicPrefs::query()->sole()->volume);

        $this->assertSame(1, MusicPrefs::query()->count(), 'one row per member, however many saves');
    }

    public function test_the_equalizer_curve_comes_back_exactly_as_it_was_drawn(): void
    {
        $this->member();

        $curve = [
            'id' => 'member-curve',
            'name' => 'My hearing',
            'enabled' => true,
            'preselect' => -1,
            'bass_boost' => 350,
            'virtualizer' => 200,
            'gains_db' => [-6.5, -2, 0, 3, 6.5],
            'bands' => [
                ['frequency_hz' => 60, 'gain_millibel' => -650],
                ['frequency_hz' => 250, 'gain_millibel' => -200],
                ['frequency_hz' => 1000, 'gain_millibel' => 0],
                ['frequency_hz' => 4000, 'gain_millibel' => 300],
                ['frequency_hz' => 12000, 'gain_millibel' => 650],
            ],
        ];

        $this->putJson(self::API.'/prefs', ['equalizer' => $curve])->assertOk()
            ->assertJsonPath('data.equalizer.name', 'My hearing');

        $stored = $this->getJson(self::API.'/prefs')->assertOk()->json('data.equalizer');

        $this->assertEquals($curve, $stored);
        $this->assertSame($curve['gains_db'], $stored['gains_db'], 'the curve keeps its order and its decimals');
        $this->assertSame($curve['bands'], $stored['bands']);
        $this->assertSame([-650, -200, 0, 300, 650], array_column($stored['bands'], 'gain_millibel'));
    }

    public function test_a_gain_the_hardware_cannot_apply_is_refused_not_clamped(): void
    {
        $this->member();

        $decibels = $this->putJson(self::API.'/prefs', ['equalizer' => ['gains_db' => [-25, 0]]])->assertStatus(422);
        $this->assertArrayHasKey('equalizer.gains_db.0', $decibels->json('error.details'));

        $millibel = $this->putJson(self::API.'/prefs', ['equalizer' => ['bands' => [['frequency_hz' => 60, 'gain_millibel' => 2000]]]])->assertStatus(422);
        $this->assertContains('That gain is outside the range an equalizer can apply.', $this->flatErrors($millibel->json('error.details')));

        $tooMany = $this->putJson(self::API.'/prefs', ['equalizer' => ['gains_db' => array_fill(0, 11, 0)]])->assertStatus(422);
        $this->assertContains('An equalizer curve holds up to 10 bands.', $this->flatErrors($tooMany->json('error.details')));

        $this->assertNull($this->getJson(self::API.'/prefs')->json('data.equalizer'), 'nothing half-written survived a refusal');

        // The edge the audio-effect unit itself reports: ±1500 millibel, and the frequencies a
        // band can be tuned to.
        $this->putJson(self::API.'/prefs', ['equalizer' => [
            'gains_db' => [-20, 20],
            'bands' => [['frequency_hz' => 20, 'gain_millibel' => -1500], ['frequency_hz' => 24000, 'gain_millibel' => 1500]],
        ]])->assertOk();
        $this->putJson(self::API.'/prefs', ['equalizer' => ['bands' => [['frequency_hz' => 10, 'gain_millibel' => 0]]]])->assertStatus(422);
        $this->putJson(self::API.'/prefs', ['equalizer' => ['bass_boost' => 1001]])->assertStatus(422);
        $this->putJson(self::API.'/prefs', ['equalizer' => ['preselect' => -2]])->assertStatus(422);
    }

    public function test_an_option_outside_its_own_bounds_is_refused(): void
    {
        $this->member();

        $this->putJson(self::API.'/prefs', ['repeat_mode' => 'loop'])->assertStatus(422);
        $this->putJson(self::API.'/prefs', ['volume' => 1.5])->assertStatus(422);
        $this->putJson(self::API.'/prefs', ['sleep_minutes' => 0])->assertStatus(422);
        $this->putJson(self::API.'/prefs', ['sleep_minutes' => 601])->assertStatus(422);
        $this->putJson(self::API.'/prefs', ['crossfade_seconds' => 31])->assertStatus(422);
        $this->putJson(self::API.'/prefs', ['shuffle' => 'maybe'])->assertStatus(422);
        $this->putJson(self::API.'/prefs', ['equalizer' => 'not-a-curve'])->assertStatus(422);
        $this->postJson(self::API.'/plays', ['title' => 'X', 'playlist_id' => 0])->assertStatus(422);

        $this->putJson(self::API.'/prefs', ['repeat_mode' => null])->assertOk()->assertJsonPath('data.repeat_mode', null);
        $data = $this->putJson(self::API.'/prefs', [
            'repeat_mode' => 'all', 'sleep_minutes' => 45, 'crossfade_seconds' => 0, 'volume' => 1,
        ])->assertOk()->json('data');

        $this->assertSame('all', $data['repeat_mode']);
        $this->assertSame(45, $data['sleep_minutes']);
        $this->assertSame(0, $data['crossfade_seconds']);
        $this->assertSame(1.0, (float) $data['volume']);
    }

    // ── the shelf of purchases ──────────────────────────────────────────────

    public function test_purchases_are_this_members_music_and_nothing_else(): void
    {
        $user = $this->member();
        $track = $this->product(Product::TYPE_MUSIC, ['author_name' => 'Than Gyi', 'duration_seconds' => 214, 'album_title' => 'Night trains']);
        $book = $this->product(Product::TYPE_EBOOK, ['name' => 'A cookbook']);
        $buyer = $this->makeMember();
        $other = $this->product(Product::TYPE_MUSIC, ['name' => 'Somebody else bought this']);

        $this->grant($user, $track);
        $this->grant($user, $book);
        $this->grant($buyer, $other);

        $data = $this->getJson(self::API.'/purchases')->assertOk()->json('data');

        $this->assertCount(1, $data, 'a book is not a song, and another member\'s purchase is not mine');
        $row = $data[0];
        $this->assertSame('shop-'.$track->id, $row['file_key']);
        $this->assertSame('shop', $row['source']);
        $this->assertSame('Mandalay Nights', $row['title']);
        $this->assertSame('Than Gyi', $row['artist']);
        $this->assertSame('Night trains', $row['album']);
        $this->assertSame(214_000, $row['duration_ms']);
        $this->assertSame('mp3', $row['format']);
        $this->assertSame($track->id, $row['product_id']);
        $this->assertSame($track->slug, $row['slug']);
        $this->assertTrue($row['owned']);
        $this->assertTrue($row['can_stream']);
        $this->assertStringContainsString('/storage/', (string) $row['stream_url']);
        $this->assertSame($row['stream_url'], $row['uri']);
        $this->assertNotNull($row['expires_at'], 'a signed address has to say that it goes dead');
        $this->assertNull($row['path'], 'a purchase is not a file on this phone');
        $this->assertNull($row['bitrate'], 'nobody read a bitrate off a shop row');
        $this->assertNull($row['play_count']);
        $this->assertSame(1, $this->getJson(self::API.'/purchases?limit=1')->json('meta.total'));

        $this->signIn($buyer);
        $this->assertSame([$other->id], array_column($this->getJson(self::API.'/purchases')->assertOk()->json('data'), 'product_id'));
    }

    public function test_a_member_who_bought_nothing_is_told_so(): void
    {
        $this->member();

        $this->getJson(self::API.'/purchases')->assertOk()
            ->assertJsonPath('data', [])
            ->assertJsonPath('meta.total', 0);
    }

    // ── what the platform sees ──────────────────────────────────────────────

    public function test_the_tile_counts_lists_and_stays_quiet_when_there_are_none(): void
    {
        $user = $this->member();
        $status = new MusicPlayerTileStatus;

        $this->assertNull($status->forUser($user), 'an empty library is not something to announce');

        $this->createPlaylist('One list', ['key-a']);
        $this->createPlaylist('Two list', ['key-b']);

        $entry = $status->forUser($user->fresh());
        $this->assertSame('2 playlists', $entry['label']);
        $this->assertNull($entry['badge'], 'nothing in a music library is ever overdue');
        $this->assertSame('neutral', $entry['tone']);

        $this->deleteJson(self::API.'/playlists/'.MusicPlaylist::query()->ownedBy($user)->orderBy('id')->value('id'))->assertOk();
        $this->assertSame('1 playlist', $status->forUser($user->fresh())['label'], 'a deleted list is not one the member has');
    }

    public function test_the_now_playing_chip_only_claims_a_listen_that_is_fresh(): void
    {
        $user = $this->member();
        $handler = new MusicPlayerNowPlaying;
        $this->assertSame('music-player.now_playing', $handler->capability());

        $quiet = $handler->handle(CapabilityRequest::make('music-player.now_playing', [], $user, 'moments'));
        $this->assertTrue($quiet->succeeded());
        $this->assertFalse($quiet->data['playing']);
        $this->assertNull($quiet->data['now_playing']);
        $this->assertNull($quiet->data['last_play']);
        $this->assertSame('This member has not played anything in Music Player.', $quiet->message);

        $playlist = $this->createPlaylist('Evening drive', ['key-a']);
        $this->postJson(self::API.'/plays', [
            'title' => 'Side road', 'artist' => 'Someone', 'file_key' => 'key-a',
            'playlist_id' => $playlist['id'], 'duration_ms' => 100_000, 'played_ms' => 40_000,
        ])->assertCreated();

        $live = $handler->handle(CapabilityRequest::make('music-player.now_playing', [], $user, 'moments'));
        $this->assertTrue($live->data['playing']);
        $this->assertSame('Playing: Side road — Someone', $live->message);
        $this->assertSame('Side road', $live->data['now_playing']['title']);
        $this->assertSame($playlist['id'], $live->data['now_playing']['playlist_id']);
        $this->assertSame('Evening drive', $live->data['now_playing']['playlist_name']);
        $this->assertEqualsWithDelta(0.4, $live->data['now_playing']['progress'], 0.0001);
        $this->assertLessThan(5, $live->data['stale_seconds']);

        // An unnamed artist is left out of the sentence rather than written as "Unknown artist".
        MusicPlay::query()->create([
            'user_id' => $user->id,
            'title' => 'No artist',
            'playlist_id' => $playlist['id'],
            'played_at' => now(),
        ]);
        $this->assertSame('Playing: No artist', $handler->handle(CapabilityRequest::make('music-player.now_playing', [], $user, 'moments'))->message);
        $this->assertSame($playlist['id'], $handler->handle(CapabilityRequest::make('music-player.now_playing', [], $user, 'moments'))->data['now_playing']['playlist_id']);

        $this->deleteJson(self::API.'/playlists/'.$playlist['id'])->assertOk();
        $after = $handler->handle(CapabilityRequest::make('music-player.now_playing', [], $user, 'moments'));
        $this->assertNull($after->data['now_playing']['playlist_id'], 'a chip will not link at a list that is gone');
        $this->assertNull($after->data['now_playing']['playlist_name']);

        $listener = $this->makeMember();
        MusicPlay::query()->create(['user_id' => $listener->id, 'title' => 'Half an hour ago', 'played_at' => now()->subMinutes(30)]);

        $stale = $handler->handle(CapabilityRequest::make('music-player.now_playing', [], $listener, 'moments'));
        $this->assertFalse($stale->data['playing']);
        $this->assertNull($stale->data['now_playing']);
        $this->assertSame('Half an hour ago', $stale->data['last_play']['title']);
        $this->assertGreaterThan(1_700, $stale->data['stale_seconds']);
        $this->assertSame(600, $stale->data['within_seconds']);

        $widened = $handler->handle(CapabilityRequest::make('music-player.now_playing', ['within_seconds' => 3600], $listener, 'moments'));
        $this->assertTrue($widened->data['playing'], 'the window is the caller\'s to widen');
        $this->assertSame(3600, $widened->data['within_seconds']);
        $this->assertSame('Half an hour ago', $widened->data['now_playing']['title']);

        $denied = $handler->handle(CapabilityRequest::make('music-player.now_playing', [], null, 'moments'));
        $this->assertFalse($denied->succeeded());
        $this->assertSame('music-player.now_playing needs a signed-in member.', $denied->message);
    }

    public function test_another_app_never_sees_somebody_elses_private_lists(): void
    {
        $owner = $this->member();
        $this->createPlaylist('Private draft', ['key-a']);
        $public = $this->createPlaylist('Open mix', ['key-b'], ['is_public' => true]);
        $viewer = $this->makeMember();
        $handler = new MusicPlayerPlaylists;
        $this->assertSame('music-player.playlists', $handler->capability());

        $mine = $handler->handle(CapabilityRequest::make('music-player.playlists', [], $owner, 'moments'));
        $this->assertSame('mine', $mine->data['scope']);
        $this->assertSame(['Open mix', 'Private draft'], array_column($mine->data['playlists'], 'name'));
        $this->assertSame(2, $mine->data['total']);
        $this->assertSame($public['id'], $mine->data['playlists'][0]['playlist_id']);
        $this->assertSame('2 min 0 sec', $mine->data['playlists'][0]['duration_label']);
        $this->assertTrue($mine->data['playlists'][0]['is_public']);

        $asked = $handler->handle(CapabilityRequest::make(
            'music-player.playlists',
            ['user_id' => $owner->id, 'scope' => 'mine'],
            $viewer,
            'moments',
        ));
        $this->assertSame('public', $asked->data['scope'], 'the private word is ignored when the caller is not the owner');
        $this->assertSame(['Open mix'], array_column($asked->data['playlists'], 'name'));
        $this->assertArrayNotHasKey('owner_id', $asked->data['playlists'][0]);

        $this->assertSame(1, $handler->handle(CapabilityRequest::make('music-player.playlists', ['limit' => 1], $owner, 'moments'))->data['total']);
        $this->assertSame([], $handler->handle(CapabilityRequest::make('music-player.playlists', [], $viewer, 'moments'))->data['playlists']);
        $this->assertFalse($handler->handle(CapabilityRequest::make('music-player.playlists', [], null, 'moments'))->succeeded());
    }

    // ── scaffolding ─────────────────────────────────────────────────────────

    /** A member the test acts as. */
    private function member(): User
    {
        $user = $this->makeMember();
        Sanctum::actingAs($user);

        return $user;
    }

    /** A different member the test now acts as, leaving the first one's rows on the table. */
    private function otherMember(): User
    {
        return $this->member();
    }

    /** A member nobody is signed in as. */
    private function makeMember(): User
    {
        return User::factory()->create();
    }

    private function signIn(User $user): void
    {
        Sanctum::actingAs($user);
    }

    /**
     * @param  list<string>  $keys
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function createPlaylist(string $name, array $keys = [], array $extra = []): array
    {
        return $this->postJson(self::API.'/playlists', array_merge([
            'name' => $name,
            'tracks' => $this->tracks($keys),
        ], $extra))->assertCreated()->json('data');
    }

    /**
     * @param  list<string>  $keys
     * @return list<array<string, mixed>>
     */
    private function tracks(array $keys): array
    {
        $rows = [];

        foreach ($keys as $index => $key) {
            $rows[] = $this->track($key, 'Track '.($index + 1), 120_000 + $index * 1_000);
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function createPlaylistAs(User $user, string $name, array $extra = []): array
    {
        Sanctum::actingAs($user);

        return $this->postJson(self::API.'/playlists', array_merge(['name' => $name], $extra))
            ->assertCreated()
            ->json('data');
    }

    /** @return array<string, mixed> */
    private function playlist(int $id): array
    {
        return $this->getJson(self::API.'/playlists/'.$id)->assertOk()->json('data');
    }

    /**
     * @return array<string, mixed>
     */
    private function playlistAs(User $user, int $id): array
    {
        Sanctum::actingAs($user);

        return $this->playlist($id);
    }

    /**
     * @param  array<string, mixed>  $meta
     * @return array<string, mixed>
     */
    private function track(string $key, string $title, int $ms = 180_000, array $meta = []): array
    {
        return [
            'file_key' => $key,
            'title' => $title,
            'artist' => 'Someone',
            'album' => 'A record',
            'uri' => 'content://media/external/audio/media/'.abs(crc32($key)),
            'duration_ms' => $ms,
            'source' => 'device',
            'meta' => $meta === [] ? ['genre' => 'Chill', 'year' => 2024] : $meta,
        ];
    }

    private function grant(User $user, Product $product): void
    {
        ProductGrant::query()->create([
            'user_id' => $user->id,
            'product_id' => $product->id,
            'source' => ProductGrant::SOURCE_ADMIN,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function product(string $type, array $attributes = []): Product
    {
        $extension = $type === Product::TYPE_MUSIC ? 'mp3' : 'pdf';

        return Product::query()->create(array_merge([
            'name' => 'Mandalay Nights',
            'slug' => 'music-player-'.uniqid(),
            'sku' => 'MP-'.uniqid(),
            'product_type' => $type,
            'price' => 3000,
            'currency' => 'ATT',
            'stock_quantity' => 0,
            'digital_path' => $this->store($extension),
            'digital_file_name' => 'sample.'.$extension,
            'digital_mime' => $type === Product::TYPE_MUSIC ? 'audio/mpeg' : 'application/pdf',
            'digital_size' => 20,
            'is_active' => true,
        ], $attributes));
    }

    private function store(string $extension): string
    {
        $path = 'shop-digital/tests/music-player-'.uniqid().'.'.$extension;
        Storage::disk((string) config('atutu.shop.digital_disk', 'local'))->put($path, 'test-digital-payload');
        $this->storedFiles[] = $path;

        return $path;
    }

    /**
     * Validation keys for wildcard rules contain dots, so they arrive as one flat array key and
     * cannot be read back with a dotted JSON path.
     *
     * @param  array<string, mixed>|null  $details
     * @return list<string>
     */
    private function flatErrors(?array $details): array
    {
        $rows = $details ?? [];
        $messages = [];

        array_walk_recursive($rows, static function (mixed $value) use (&$messages): void {
            if (is_string($value)) {
                $messages[] = $value;
            }
        });

        return $messages;
    }
}
