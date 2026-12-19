<?php

namespace Tests\Feature;

use App\Modules\MiniApps\Support\Manifest\ManifestRegistry;
use App\Modules\MiniApps\Support\MiniAppIconSet;
use App\Modules\Users\Models\User;
use App\Modules\Voice\Models\VoiceMark;
use App\Modules\Voice\Models\VoiceRecording;
use App\Modules\Voice\Models\VoiceTag;
use App\Modules\Voice\Services\VoiceLibrary;
use App\Modules\Voice\Support\Manifests\VoiceManifest;
use App\Modules\Voice\Support\VoicePresets;
use App\Modules\Voice\Support\VoiceStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The voice library, end to end: capture in, bytes on disk, marks that survive, private
 * playback out, and a trim that never damages the original.
 *
 * The assertions deliberately read files rather than only status codes. Two failures are
 * cheap to ship and invisible in a JSON response: a recording row whose bytes were never
 * written, and a trim that overwrote the capture it was supposed to protect. Both are
 * checked against the disk here.
 */
class VoiceRecorderTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Sanctum::actingAs(User::factory()->create());
    }

    /**
     * A take as the browser hands it over: real bytes of the stated size, so
     * `Response::file()` has something to stream and quota maths has something to count.
     */
    private function take(string $name = 'lecture.webm', int $kb = 48): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, str_repeat('0123456789abcdef', max(1, $kb * 64)));
    }

    /**
     * The v1 envelope carries a rejection as `error.details.fields`, where Laravel's
     * own validation assertion cannot see it — so the checks go through here.
     *
     * @param  list<string>  $fields
     */
    private function assertRefused(TestResponse $response, string ...$fields): void
    {
        $response->assertUnprocessable();

        foreach ($fields as $field) {
            $this->assertNotSame([], $this->fieldMessages($response, $field), 'the screen keys its message off this field');
        }
    }

    /**
     * A thrown ValidationException lands its messages under `error.details.<field>` and
     * a request that returns its own 422 under `error.details.fields.<field>`, so the
     * wording is read through whichever shape the envelope used.
     *
     * @return list<string>
     */
    private function fieldMessages(TestResponse $response, string $field): array
    {
        $details = (array) $response->json('error.details');
        $carries = isset($details['fields']) && is_array($details['fields']) ? $details['fields'] : $details;
        $messages = $carries[$field] ?? [];

        return array_values(array_map(
            static fn (mixed $message): string => (string) $message,
            is_array($messages) ? $messages : [$messages],
        ));
    }

    private function storeRecording(int $durationMs = 30_000, array $tags = []): VoiceRecording
    {
        return app(VoiceLibrary::class)->store(auth()->user(), $this->take('Monday.wav', 24), [
            'title' => 'Monday take',
            'mode' => 'standard',
            'format' => 'wav',
            'mime' => 'audio/wav',
            'duration_ms' => $durationMs,
            'tags' => $tags,
            'marks' => [['position_ms' => 1000]],
        ]);
    }

    public function test_a_capture_lands_in_the_library_with_its_marks_and_tags(): void
    {
        $user = auth()->user();

        $response = $this->postJson('/api/v1/voice/recordings', [
            'file' => $this->take(),
            'title' => 'Monday lecture',
            'mode' => 'lecture',
            'format' => 'webm',
            'mime' => 'audio/webm;codecs=opus',
            'codec' => 'opus',
            'sample_rate' => 48000,
            'bit_rate' => 128,
            'channels' => 1,
            'duration_ms' => 125000,
            'peaks' => [0.1, 0.9, 0.4],
            'tags' => ['study', 'law'],
            'marks' => [
                ['position_ms' => 4000, 'label' => 'question'],
                ['position_ms' => 90000],
            ],
        ])->assertCreated()
            ->assertJsonPath('data.title', 'Monday lecture')
            ->assertJsonPath('data.mode', 'lecture')
            ->assertJsonPath('data.duration_ms', 125000)
            ->assertJsonPath('data.peaks.2', 0.4)
            ->assertJsonPath('data.marks.0.label', 'question')
            ->assertJsonCount(2, 'data.tags')
            ->assertJsonStructure(['data' => ['id', 'url', 'original_url', 'download_url', 'held_bytes']]);

        $recording = VoiceRecording::query()->for($user)->firstOrFail();

        $this->assertSame((int) $response->json('data.id'), (int) $recording->id);
        $this->assertTrue(Storage::disk('local')->exists($recording->path), 'the recorded bytes must be on disk at '.$recording->path.' ('.json_encode(Storage::disk('local')->allFiles()).', disk '.config('atutu.voice.disk').')');
        $this->assertStringStartsWith('voice/'.$user->id.'/', $recording->path);
        $this->assertSame('webm', pathinfo($recording->path, PATHINFO_EXTENSION));
        $this->assertSame(48 * 1024, (int) $recording->size_bytes);
        $this->assertSame(1, (int) $recording->channels);
        $this->assertSame(48000, (int) $recording->sample_rate);
        $this->assertSame(VoiceRecording::SOURCE_MIC, $recording->source);
        $this->assertCount(2, $recording->marks);
        $this->assertContains('law', $recording->tags->pluck('name')->all());

        $this->assertArrayHasKey('quota', $this->getJson('/api/v1/voice/recordings')->assertOk()->json('meta'));
    }

    public function test_a_second_member_cannot_see_or_touch_the_recording(): void
    {
        $recording = $this->storeRecording();
        $bytes = Storage::disk('local')->get($recording->path);

        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/voice/recordings/'.$recording->id)->assertNotFound();
        $this->patchJson('/api/v1/voice/recordings/'.$recording->id, ['title' => 'not mine'])->assertNotFound();
        $this->putJson('/api/v1/voice/recordings/'.$recording->id.'/trim', [
            'file' => $this->take('cut.wav'),
            'start_ms' => 1000,
            'end_ms' => 2000,
        ])->assertNotFound();
        $this->deleteJson('/api/v1/voice/recordings/'.$recording->id)->assertNotFound();

        $this->getJson('/api/v1/voice/recordings')->assertOk()->assertJsonCount(0, 'data');
        $this->assertSame($bytes, Storage::disk('local')->get($recording->fresh()->path), 'a stranger cannot destroy a take');
        $this->assertSame('Monday take', $recording->fresh()->title);
    }

    public function test_marks_outside_the_take_are_dropped_and_the_vocabulary_is_capped(): void
    {
        config(['atutu.voice.mark_limit' => 3, 'atutu.voice.tag_limit' => 2]);

        $recording = app(VoiceLibrary::class)->store(auth()->user(), $this->take(), [
            'duration_ms' => 10_000,
            'marks' => [
                ['position_ms' => 1500],
                ['position_ms' => 999_999],
                ['position_ms' => 4000],
                ['position_ms' => 7000],
                ['position_ms' => 9000],
            ],
            'tags' => ['a', 'b', 'c', 'd'],
        ]);

        $this->assertSame([1500, 4000, 7000], $recording->marks->pluck('position_ms')->all());
        $this->assertCount(2, $recording->tags);
        $this->assertSame(
            (int) config('atutu.voice.mark_limit'),
            VoiceMark::query()->where('recording_id', $recording->id)->count(),
            'the cap is a ceiling, not a rejection',
        );
    }

    public function test_rates_land_on_the_offered_grid_and_a_wav_has_no_bit_rate(): void
    {
        $user = auth()->user();
        $library = app(VoiceLibrary::class);

        $offGrid = $library->store($user, $this->take('a.webm'), ['sample_rate' => 47110, 'bit_rate' => 130]);
        $this->assertSame(48000, (int) $offGrid->sample_rate);
        $this->assertSame(128, (int) $offGrid->bit_rate);

        $wav = $library->store($user, $this->take('b.wav', 96), ['format' => 'wav', 'bit_rate' => 320]);
        $this->assertNull($wav->bit_rate, 'an uncompressed file has no bit rate to keep');
        $this->assertSame('wav', $wav->format);
        $this->assertSame('wav', pathinfo($wav->path, PATHINFO_EXTENSION));
    }

    public function test_an_unknown_mode_or_format_is_refused_before_anything_is_written(): void
    {
        $this->assertRefused(
            $this->postJson('/api/v1/voice/recordings', ['file' => $this->take(), 'mode' => 'karaoke']),
            'mode',
        );

        // MP3 is on the Play-store list and no browser can encode it, so it stays refused.
        $this->assertRefused(
            $this->postJson('/api/v1/voice/recordings', ['file' => $this->take(), 'format' => 'mp3']),
            'format',
        );

        $this->assertRefused($this->postJson('/api/v1/voice/recordings', []), 'file');

        $this->assertSame(0, VoiceRecording::query()->count());
        $this->assertSame([], Storage::disk('local')->allFiles(), 'a rejected upload must not leave bytes behind');
    }

    public function test_a_full_library_refuses_the_upload_with_a_readable_message(): void
    {
        config(['atutu.voice.library_mb' => 1]);

        $user = auth()->user();
        $row = VoiceRecording::query()->create([
            'user_id' => $user->id,
            'title' => 'Already here',
            'mode' => 'standard',
            'format' => 'webm',
            'mime' => 'audio/webm',
            'sample_rate' => 48000,
            'channels' => 1,
            'duration_ms' => 60_000,
            'size_bytes' => 1_500_000,
            'disk' => 'local',
            'path' => 'voice/'.$user->id.'/old.webm',
        ]);

        $full = $this->postJson('/api/v1/voice/recordings', ['file' => $this->take('more.webm')]);
        $this->assertRefused($full, 'file');
        $this->assertContains(
            'Your voice library is full. Delete a few recordings to free up space.',
            $this->fieldMessages($full, 'file'),
            'a quota rejection has to tell the member what to do about it',
        );

        $this->assertSame(1, VoiceRecording::query()->for($user)->count());
        $this->assertSame($row->id, VoiceRecording::query()->for($user)->value('id'));
    }

    public function test_the_library_filters_sorts_and_counts_for_the_screen(): void
    {
        $user = auth()->user();
        $library = app(VoiceLibrary::class);
        $lecture = $library->store($user, $this->take('a.webm'), ['title' => 'Alpha lecture', 'mode' => 'lecture', 'duration_ms' => 9000, 'tags' => ['exam']]);
        $music = $library->store($user, $this->take('b.webm'), ['title' => 'Zeta jam', 'mode' => 'music', 'duration_ms' => 3000, 'is_favorite' => true, 'tags' => ['exam', 'idea']]);

        $this->getJson('/api/v1/voice/recordings?mode=lecture')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $lecture->id);
        $this->getJson('/api/v1/voice/recordings?favorite=1')->assertOk()->assertJsonPath('data.0.id', $music->id);
        $this->getJson('/api/v1/voice/recordings?tag=idea')->assertOk()->assertJsonPath('data.0.id', $music->id);
        $this->getJson('/api/v1/voice/recordings?q=alpha')->assertOk()->assertJsonPath('data.0.id', $lecture->id);
        $this->getJson('/api/v1/voice/recordings?sort=longest')->assertOk()->assertJsonPath('data.0.id', $lecture->id);
        $this->getJson('/api/v1/voice/recordings?sort=title')->assertOk()->assertJsonPath('data.0.id', $lecture->id);

        $meta = $this->getJson('/api/v1/voice/recordings')->assertOk()->json('meta');
        $this->assertSame(2, collect($meta['tags'])->firstWhere('name', 'exam')['count']);
        $this->assertSame(VoicePresets::MODES, array_column($meta['catalogue']['modes'], 'key'));
        $this->assertNotEmpty($meta['next_title']);
        $this->assertGreaterThan(0, $meta['quota']['bytes']);
        $this->assertSame(2, $meta['quota']['recordings']);
    }

    public function test_metadata_edits_rename_restar_and_replace_tags(): void
    {
        $recording = $this->storeRecording(tags: ['old']);

        $this->patchJson('/api/v1/voice/recordings/'.$recording->id, [
            'title' => 'Renamed take',
            'is_favorite' => true,
            'note' => 'Keep for the exam.',
            'tags' => ['fresh'],
        ])->assertOk()
            ->assertJsonPath('data.title', 'Renamed take')
            ->assertJsonPath('data.is_favorite', true)
            ->assertJsonPath('data.tags.0.name', 'fresh');

        $this->assertSame(0, VoiceTag::query()->where('name', 'old')->count(), 'an orphaned tag is not left behind');
        $this->assertSame([1000], $recording->fresh()->marks->pluck('position_ms')->all());
    }

    public function test_a_trim_is_a_second_file_and_leaves_the_capture_intact(): void
    {
        $recording = $this->storeRecording(durationMs: 60_000);
        $originalBytes = Storage::disk('local')->get($recording->path);

        $this->putJson('/api/v1/voice/recordings/'.$recording->id.'/trim', [
            'file' => $this->take('cut.wav', 12),
            'format' => 'wav',
            'mime' => 'audio/wav',
            'start_ms' => 5000,
            'end_ms' => 25000,
            'duration_ms' => 20000,
        ])->assertOk()
            ->assertJsonPath('data.edit.start_ms', 5000)
            ->assertJsonPath('data.edit.end_ms', 25000)
            ->assertJsonPath('data.edit.duration_ms', 20000)
            ->assertJsonPath('data.held_bytes', $recording->size_bytes + 12_288);

        $recording->refresh();

        $this->assertSame($originalBytes, Storage::disk('local')->get($recording->path), 'the capture must survive its own trim');
        $this->assertNotSame($recording->path, $recording->effectivePath());
        $this->assertTrue(Storage::disk('local')->exists($recording->effectivePath()));
        $this->assertSame(60000, (int) $recording->duration_ms, "the original length is still the library's length");

        $firstDerivative = $recording->edit_path;

        $this->putJson('/api/v1/voice/recordings/'.$recording->id.'/trim', [
            'file' => $this->take('cut2.wav', 9),
            'format' => 'wav',
            'start_ms' => 1000,
            'end_ms' => 30000,
        ])->assertOk();

        $this->assertFalse(Storage::disk('local')->exists($firstDerivative), 'the superseded cut must be deleted');
        $this->assertTrue(Storage::disk('local')->exists($recording->fresh()->edit_path));
    }

    public function test_a_trim_must_keep_something(): void
    {
        $recording = $this->storeRecording();

        $this->assertRefused($this->putJson('/api/v1/voice/recordings/'.$recording->id.'/trim', [
            'file' => $this->take('cut.wav'),
            'start_ms' => 4000,
            'end_ms' => 4000,
        ]), 'end_ms');
    }

    public function test_audio_is_only_reachable_through_a_signed_link(): void
    {
        $recording = $this->storeRecording();

        /*
         * The player's link comes from whichever signer can serve it, and a disk that
         * presigns its own wins; under Storage::fake() that presign is a stub pointing at
         * no route. The app's own door is therefore asked for by name here, because it is
         * the door this deployment depends on and the one `download_url` always uses.
         */
        $link = (string) URL::temporarySignedRoute('voice.audio', now()->addMinutes(5), [
            'recording' => $recording->id,
            'v' => 'auto',
        ]);
        $path = (string) parse_url($link, PHP_URL_PATH);
        $query = (string) parse_url($link, PHP_URL_QUERY);

        $this->assertStringContainsString('/voice/recordings/'.$recording->id.'/audio', $link);

        $play = $this->get($link)->assertOk();
        $this->assertSame('bytes', (string) $play->headers->get('Accept-Ranges'));
        $this->assertSame('audio/wav', (string) $play->headers->get('Content-Type'));
        // A member's voice is not proxy-able, so `private` has to survive the walk
        // through the platform's header middleware.
        $cache = (string) $play->headers->get('Cache-Control');
        $this->assertStringContainsString('private', $cache, json_encode($play->headers->all()));
        $this->assertStringNotContainsString('public', $cache, 'a proxy must not be allowed to hold the library of the member who earned it');
        $this->assertStringContainsString('max-age=', $cache, 'a scrub must be able to reuse the bytes it already fetched');

        // The signature is the whole credential: without it, or with it broken, the bytes
        // stay on the disk.
        $this->get($path)->assertForbidden();
        $this->get($path.'?'.preg_replace('/signature=[^&]+/', 'signature=deadbeef', $query))->assertForbidden();

        $payload = $this->getJson('/api/v1/voice/recordings/'.$recording->id)->assertOk()->json('data');
        $this->assertNotEmpty($payload['url'], 'a row the player cannot open is a dead card');

        $download = (string) $payload['download_url'];
        $this->assertStringContainsString('download=1', (string) parse_url($download, PHP_URL_QUERY));
        $this->get($download)
            ->assertOk()
            ->assertHeaderContains('Content-Disposition', 'attachment');

        // A seek must not refetch the whole file, which is what makes a one-hour lecture draggable.
        $this->get($link, ['Range' => 'bytes=0-99'])->assertStatus(206);
    }

    public function test_preferences_answer_with_the_effective_numbers(): void
    {
        $payload = $this->getJson('/api/v1/voice/preferences')->assertOk()->json('data');

        $this->assertSame(VoicePresets::MODES, array_column($payload['catalogue']['modes'], 'key'));
        $this->assertGreaterThan(0, $payload['limits']['remaining_bytes']);
        $this->assertTrue($payload['capabilities']['noise_suppression']);
        $this->assertSame(48000, (int) $payload['settings']['sample_rate']);

        $saved = $this->putJson('/api/v1/voice/preferences', [
            'mode' => 'music',
            'format' => 'wav',
            'sample_rate' => 47000,
            'bit_rate' => 320,
            'channels' => 2,
            'noise_suppression' => false,
        ])->assertOk()->json('data.settings');

        $this->assertSame(48000, (int) $saved['sample_rate']);
        $this->assertNull($saved['bit_rate'], 'saving a WAV must not keep a bit rate the recorder can never honour');
        $this->assertSame(2, (int) $saved['channels']);
        $this->assertFalse((bool) $saved['noise_suppression']);

        $this->putJson('/api/v1/voice/preferences', ['mode' => 'karaoke'])->assertUnprocessable();
        $this->assertSame('music', $this->getJson('/api/v1/voice/preferences')->assertOk()->json('data.settings.mode'));
    }

    public function test_deleting_a_recording_frees_both_files(): void
    {
        $recording = $this->storeRecording();
        $recording = app(VoiceLibrary::class)->replaceEdit(
            $recording,
            auth()->user(),
            $this->take('cut.wav', 6),
            ['start_ms' => 0, 'end_ms' => 1000, 'format' => 'wav'],
        );
        $paths = [$recording->path, $recording->edit_path];

        $this->deleteJson('/api/v1/voice/recordings/'.$recording->id)->assertOk()->assertJsonPath('data.ok', true);

        $this->assertSoftDeleted('voice_recordings', ['id' => $recording->id]);
        foreach ($paths as $path) {
            $this->assertFalse(Storage::disk('local')->exists((string) $path), "bytes left behind at {$path}");
        }
        $this->assertSame(0, VoiceMark::query()->where('recording_id', $recording->id)->count());
    }

    public function test_preferences_refuse_values_outside_the_catalogue_and_a_trim_needs_its_audio(): void
    {
        $this->assertRefused($this->putJson('/api/v1/voice/preferences', ['format' => 'mp3']), 'format');
        $this->assertRefused($this->putJson('/api/v1/voice/preferences', ['mode' => 'karaoke']), 'mode');
        $this->assertRefused($this->putJson('/api/v1/voice/preferences', ['channels' => 5]), 'channels');

        $this->assertSame(
            'standard',
            $this->getJson('/api/v1/voice/preferences')->assertOk()->json('data.settings.mode'),
            'a refused save must not move the stored preference',
        );

        $recording = $this->storeRecording();
        $this->assertRefused($this->putJson('/api/v1/voice/recordings/'.$recording->id.'/trim', [
            'start_ms' => 0,
            'end_ms' => 1000,
        ]), 'file');
        $this->assertNull($recording->fresh()->edit_path);
    }

    public function test_the_manifest_is_a_tile_that_declares_no_search(): void
    {
        $manifest = new VoiceManifest;
        $tile = $manifest->toArray();

        $this->assertSame('voice', $tile['slug']);
        $this->assertTrue($tile['launcher_tile']);
        $this->assertArrayHasKey($tile['icon'], MiniAppIconSet::all());
        $this->assertSame([], $tile['searches'], 'a private library must not join an index built without a viewer');

        $taken = collect(app(ManifestRegistry::class)->all())
            ->reject(fn ($other, $slug): bool => $slug === 'voice' || ! $other->isLauncherTile())
            ->map(fn ($other): int => $other->position());

        $this->assertNotContains($tile['position'], $taken->all(), 'two tiles may not share a position');

        $user = auth()->user();
        $empty = $manifest->statusFor($user);

        $this->assertSame('neutral', $empty['tone']);
        $this->assertStringContainsString('ready', strtolower((string) $empty['label']));

        app(VoiceLibrary::class)->store($user, $this->take(), ['duration_ms' => 70_000]);
        $status = $manifest->statusFor($user->fresh());

        $this->assertSame('positive', $status['tone']);
        $this->assertStringContainsString('today', (string) $status['label']);
        $this->assertStringContainsString('2 minutes', (string) $status['label']);
        $this->assertNull($status['badge']);
    }

    public function test_purging_removes_every_trace_of_the_member(): void
    {
        $user = auth()->user();
        $recording = $this->storeRecording();

        $this->deleteJson('/api/v1/voice/recordings/'.$recording->id)->assertOk();
        app(VoiceLibrary::class)->purge($user);

        $this->assertSame(0, VoiceRecording::withTrashed()->where('user_id', $user->id)->count());
        $this->assertSame(0, VoiceTag::query()->where('user_id', $user->id)->count());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }
}
