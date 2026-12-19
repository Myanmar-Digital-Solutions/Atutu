<?php

namespace Tests\Feature;

use App\Modules\Calls\Events\CallRecordingStarted;
use App\Modules\Calls\Events\CallRecordingStopped;
use App\Modules\Calls\Models\Call;
use App\Modules\Calls\Models\CallRecording;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CallRecordingTest extends TestCase
{
    use RefreshDatabase;

    private function enable(): void
    {
        config([
            'atutu.calls.recording.enabled' => true,
            'atutu.calls.recording.retention_days' => 7,
            'atutu.calls.recording.upload_grace_minutes' => 30,
        ]);
    }

    /**
     * @return array{call: Call, caller: User, callee: User}
     */
    private function activeCallBetween(User $caller, User $callee): array
    {
        Sanctum::actingAs($caller);
        $created = $this->postJson('/api/conversations', ['user_id' => $callee->id])->assertSuccessful();
        $conversationId = $created->json('data.id') ?? $created->json('id');

        $callId = $this->postJson("/api/conversations/{$conversationId}/calls")
            ->assertCreated()
            ->json('id');

        Sanctum::actingAs($callee);
        $this->postJson("/api/calls/{$callId}/accept")->assertOk();

        return ['call' => Call::with('participants')->find($callId), 'caller' => $caller, 'callee' => $callee];
    }

    public function test_recording_surface_is_absent_until_the_platform_opts_in(): void
    {
        [$caller, $callee] = [User::factory()->create(), User::factory()->create()];
        $call = $this->activeCallBetween($caller, $callee)['call'];

        Sanctum::actingAs($caller);
        $this->postJson("/api/calls/{$call->id}/recordings")->assertNotFound();
        $this->getJson("/api/calls/{$call->id}/recordings")->assertNotFound();
    }

    public function test_switching_the_surface_off_does_not_lock_people_out_of_an_existing_capture(): void
    {
        Storage::fake('local');

        [$caller, $callee] = [User::factory()->create(), User::factory()->create()];
        $call = $this->activeCallBetween($caller, $callee)['call'];

        Sanctum::actingAs($caller);
        $recording = CallRecording::create([
            'call_id' => $call->id,
            'conversation_id' => $call->conversation_id,
            'recorder_id' => $caller->id,
            'status' => CallRecording::STATUS_READY,
            'media' => Call::MEDIA_AUDIO,
            'started_at' => now()->subMinutes(9),
            'stopped_at' => now()->subMinutes(4),
            'available_at' => now()->subMinutes(3),
            'expires_at' => now()->addDays(7),
            'disk' => 'local',
            'path' => 'call-recordings/held.bin',
            'size_bytes' => 9,
        ]);
        Storage::disk('local')->put($recording->path, 'abcdefghi');

        // No enable() call: the platform is opted out, so nothing new can be captured...
        $this->postJson("/api/calls/{$call->id}/recordings")->assertNotFound();

        // ...and the person whose voice is already stored can still read it and remove it.
        $this->assertSame('abcdefghi', $this->getJson("/api/call-recordings/{$recording->id}/file")
            ->assertOk()
            ->streamedContent());
        $this->deleteJson("/api/call-recordings/{$recording->id}")->assertOk();
        Storage::disk('local')->assertMissing($recording->path);
    }

    public function test_a_participant_can_start_a_recording_and_it_is_announced(): void
    {
        Event::fake([CallRecordingStarted::class]);
        $this->enable();

        [$caller, $callee] = [User::factory()->create(), User::factory()->create()];
        $call = $this->activeCallBetween($caller, $callee)['call'];

        Sanctum::actingAs($caller);
        $started = $this->postJson("/api/calls/{$call->id}/recordings")
            ->assertCreated()
            ->assertJsonPath('status', CallRecording::STATUS_RECORDING)
            ->assertJsonPath('recorder_id', $caller->id)
            ->assertJsonPath('is_recording', true);

        $this->assertNotNull($started->json('started_at'));

        Event::assertDispatched(
            CallRecordingStarted::class,
            fn (CallRecordingStarted $e) => $e->call->id === $call->id
                && $e->recording->recorder_id === $caller->id,
        );

        // The provider mounts these handlers under both API prefixes the platform
        // serves, and the v1 envelope still nests the record under data.
        Sanctum::actingAs($callee);
        $this->getJson("/api/v1/calls/{$call->id}/recordings")
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.0.id', $started->json('id'))
            ->assertJsonPath('data.0.is_recording', true);
    }

    public function test_a_call_holds_only_one_live_recording(): void
    {
        $this->enable();
        Event::fake([CallRecordingStarted::class]);

        [$caller, $callee] = [User::factory()->create(), User::factory()->create()];
        $call = $this->activeCallBetween($caller, $callee)['call'];

        Sanctum::actingAs($caller);
        $this->postJson("/api/calls/{$call->id}/recordings")->assertCreated();
        $this->postJson("/api/calls/{$call->id}/recordings")
            ->assertStatus(409)
            ->assertJsonPath('code', 'already_recording');

        $this->assertSame(1, CallRecording::where('call_id', $call->id)->count());
        Event::assertDispatched(CallRecordingStarted::class, 1);
    }

    public function test_somebody_outside_the_call_cannot_record_it(): void
    {
        $this->enable();

        [$caller, $callee] = [User::factory()->create(), User::factory()->create()];
        $stranger = User::factory()->create();
        $call = $this->activeCallBetween($caller, $callee)['call'];

        Sanctum::actingAs($stranger);
        $this->postJson("/api/calls/{$call->id}/recordings")->assertForbidden();
        $this->getJson("/api/calls/{$call->id}/recordings")->assertForbidden();
    }

    public function test_any_participant_can_stop_a_recording_they_did_not_start(): void
    {
        $this->enable();
        Event::fake([CallRecordingStarted::class, CallRecordingStopped::class]);

        [$caller, $callee] = [User::factory()->create(), User::factory()->create()];
        $call = $this->activeCallBetween($caller, $callee)['call'];

        Sanctum::actingAs($caller);
        $recordingId = $this->postJson("/api/calls/{$call->id}/recordings")->assertCreated()->json('id');

        // The callee never agreed to be recorded and ends it. This is the consent
        // lever: objecting has to be possible without the recorder's permission.
        Sanctum::actingAs($callee);
        $this->postJson("/api/call-recordings/{$recordingId}/stop")
            ->assertOk()
            ->assertJsonPath('status', CallRecording::STATUS_PENDING)
            ->assertJsonPath('stop_reason', CallRecording::STOPPED_BY_PARTICIPANT)
            ->assertJsonPath('stopped_by', $callee->id);

        Event::assertDispatched(
            CallRecordingStopped::class,
            fn (CallRecordingStopped $e) => $e->stoppedBy === $callee->id,
        );
    }

    public function test_the_recorders_upload_becomes_a_downloadable_file(): void
    {
        $this->enable();
        Storage::fake('local');
        Event::fake([CallRecordingStarted::class, CallRecordingStopped::class]);

        [$caller, $callee] = [User::factory()->create(), User::factory()->create()];
        $call = $this->activeCallBetween($caller, $callee)['call'];

        Sanctum::actingAs($caller);
        $recordingId = $this->postJson("/api/calls/{$call->id}/recordings")->assertCreated()->json('id');
        $this->postJson("/api/call-recordings/{$recordingId}/stop")->assertOk();

        $file = UploadedFile::fake()->create('capture.webm', 64, 'audio/webm');
        $uploaded = $this->postJson("/api/call-recordings/{$recordingId}/file", [
            'file' => $file,
            'duration_seconds' => 93,
        ])->assertOk()
            ->assertJsonPath('status', CallRecording::STATUS_READY)
            ->assertJsonPath('has_file', true)
            ->assertJsonPath('duration_seconds', 93);

        $this->assertNotNull($uploaded->json('expires_at'));
        $path = CallRecording::find($recordingId)->path;
        Storage::disk('local')->assertExists($path);
        $bytes = Storage::disk('local')->get($path);

        // What comes back is the capture itself, handed over as an attachment rather
        // than something the browser would try to render.
        $download = $this->getJson("/api/call-recordings/{$recordingId}/file")->assertOk();
        $this->assertSame($bytes, $download->streamedContent());
        $this->assertStringContainsString('attachment', (string) $download->headers->get('content-disposition'));

        // Both people on the call can retrieve what they were part of.
        Sanctum::actingAs($callee);
        $this->assertSame($bytes, $this->getJson("/api/call-recordings/{$recordingId}/file")
            ->assertOk()
            ->streamedContent());
    }

    public function test_only_the_recorder_can_upload_the_capture(): void
    {
        $this->enable();
        Storage::fake('local');
        Event::fake([CallRecordingStarted::class, CallRecordingStopped::class]);

        [$caller, $callee] = [User::factory()->create(), User::factory()->create()];
        $call = $this->activeCallBetween($caller, $callee)['call'];

        Sanctum::actingAs($caller);
        $recordingId = $this->postJson("/api/calls/{$call->id}/recordings")->assertCreated()->json('id');
        $this->postJson("/api/call-recordings/{$recordingId}/stop")->assertOk();

        Sanctum::actingAs($callee);
        $this->postJson("/api/call-recordings/{$recordingId}/file", [
            'file' => UploadedFile::fake()->create('planted.webm', 8, 'audio/webm'),
        ])->assertForbidden();

        $this->assertSame(CallRecording::STATUS_PENDING, CallRecording::find($recordingId)->status);
    }

    public function test_an_outsider_cannot_download_a_recording(): void
    {
        $this->enable();
        Storage::fake('local');
        Event::fake([CallRecordingStarted::class, CallRecordingStopped::class]);

        [$caller, $callee] = [User::factory()->create(), User::factory()->create()];
        $stranger = User::factory()->create();
        $call = $this->activeCallBetween($caller, $callee)['call'];

        Sanctum::actingAs($caller);
        $recordingId = $this->postJson("/api/calls/{$call->id}/recordings")->assertCreated()->json('id');
        $this->postJson("/api/call-recordings/{$recordingId}/stop")->assertOk();
        $this->postJson("/api/call-recordings/{$recordingId}/file", [
            'file' => UploadedFile::fake()->create('capture.webm', 8, 'audio/webm'),
        ])->assertOk();

        Sanctum::actingAs($stranger);
        $this->getJson("/api/call-recordings/{$recordingId}/file")->assertForbidden();
        $this->getJson("/api/call-recordings/{$recordingId}/file")->assertForbidden();
    }

    public function test_retention_deletes_the_bytes_and_keeps_the_fact(): void
    {
        $this->enable();
        Storage::fake('local');
        Event::fake([CallRecordingStarted::class, CallRecordingStopped::class]);

        [$caller, $callee] = [User::factory()->create(), User::factory()->create()];
        $call = $this->activeCallBetween($caller, $callee)['call'];

        Sanctum::actingAs($caller);
        $recording = CallRecording::create([
            'call_id' => $call->id,
            'conversation_id' => $call->conversation_id,
            'recorder_id' => $caller->id,
            'status' => CallRecording::STATUS_READY,
            'media' => Call::MEDIA_AUDIO,
            'started_at' => now()->subDays(9),
            'stopped_at' => now()->subDays(9),
            'available_at' => now()->subDays(9),
            'expires_at' => now()->subDay(),
            'disk' => 'local',
            'path' => 'call-recordings/kept.bin',
            'size_bytes' => 12,
        ]);
        Storage::disk('local')->put($recording->path, 'x');

        $this->artisan('calls:prune-recordings')->assertSuccessful();

        $recording->refresh();
        Storage::disk('local')->assertMissing($recording->path);
        $this->assertSame(CallRecording::STATUS_EXPIRED, $recording->status);
        $this->assertNull($recording->path);
        // The window closing must not erase that a recording ever existed.
        $this->assertNotNull($recording->stopped_at);
    }

    public function test_a_capture_that_never_arrives_is_closed_as_unavailable(): void
    {
        $this->enable();
        Event::fake([CallRecordingStarted::class, CallRecordingStopped::class]);

        [$caller, $callee] = [User::factory()->create(), User::factory()->create()];
        $call = $this->activeCallBetween($caller, $callee)['call'];

        Sanctum::actingAs($caller);
        $recording = CallRecording::create([
            'call_id' => $call->id,
            'conversation_id' => $call->conversation_id,
            'recorder_id' => $caller->id,
            'status' => CallRecording::STATUS_PENDING,
            'media' => Call::MEDIA_AUDIO,
            'started_at' => now()->subHours(2),
            'stopped_at' => now()->subHours(2),
        ]);

        $this->artisan('calls:prune-recordings')->assertSuccessful();

        $recording->refresh();
        $this->assertSame(CallRecording::STATUS_UNAVAILABLE, $recording->status);
        $this->assertSame(CallRecording::STOPPED_NEVER_UPLOADED, $recording->stop_reason);
    }

    public function test_a_participant_can_delete_their_own_recording(): void
    {
        $this->enable();
        Storage::fake('local');
        Event::fake([CallRecordingStarted::class, CallRecordingStopped::class]);

        [$caller, $callee] = [User::factory()->create(), User::factory()->create()];
        $call = $this->activeCallBetween($caller, $callee)['call'];

        Sanctum::actingAs($caller);
        $recordingId = $this->postJson("/api/calls/{$call->id}/recordings")->assertCreated()->json('id');
        $this->postJson("/api/call-recordings/{$recordingId}/stop")->assertOk();
        $this->postJson("/api/call-recordings/{$recordingId}/file", [
            'file' => UploadedFile::fake()->create('capture.webm', 8, 'audio/webm'),
        ])->assertOk();
        $path = CallRecording::find($recordingId)->path;

        $this->deleteJson("/api/call-recordings/{$recordingId}")->assertOk();

        $this->assertNull(CallRecording::find($recordingId));
        Storage::disk('local')->assertMissing($path);
    }

    public function test_ending_the_call_closes_a_live_capture_that_can_still_be_delivered(): void
    {
        $this->enable();
        Storage::fake('local');
        Event::fake([CallRecordingStarted::class, CallRecordingStopped::class]);

        [$caller, $callee] = [User::factory()->create(), User::factory()->create()];
        $call = $this->activeCallBetween($caller, $callee)['call'];

        Sanctum::actingAs($caller);
        $recordingId = $this->postJson("/api/calls/{$call->id}/recordings")->assertCreated()->json('id');

        // Hanging up is not somebody pressing the stop button, so nobody is credited
        // with it — and it must not discard the capture, which is still sitting on the
        // recorder's device waiting to be uploaded.
        $this->postJson("/api/calls/{$call->id}/end")->assertSuccessful();

        $recording = CallRecording::find($recordingId);
        $this->assertSame(CallRecording::STATUS_PENDING, $recording->status);
        $this->assertSame(CallRecording::STOPPED_CALL_ENDED, $recording->stop_reason);
        $this->assertNull($recording->stopped_by);
        $this->assertNotNull($recording->stopped_at);

        Event::assertDispatched(
            CallRecordingStopped::class,
            fn (CallRecordingStopped $e) => $e->stoppedBy === null
                && $e->reason === CallRecording::STOPPED_CALL_ENDED,
        );

        $this->postJson("/api/call-recordings/{$recordingId}/file", [
            'file' => UploadedFile::fake()->create('capture.webm', 12, 'audio/webm'),
        ])->assertOk()->assertJsonPath('status', CallRecording::STATUS_READY);
    }

    public function test_ending_a_call_leaves_recording_alone_while_the_platform_is_opted_out(): void
    {
        [$caller, $callee] = [User::factory()->create(), User::factory()->create()];
        $call = $this->activeCallBetween($caller, $callee)['call'];

        Sanctum::actingAs($caller);
        $recording = CallRecording::create([
            'call_id' => $call->id,
            'conversation_id' => $call->conversation_id,
            'recorder_id' => $caller->id,
            'status' => CallRecording::STATUS_RECORDING,
            'media' => Call::MEDIA_AUDIO,
            'started_at' => now(),
        ]);

        // No enable() call: a checkout whose migrations have not run must still be
        // able to end a call, so teardown may not reach the recording table at all.
        $this->postJson("/api/calls/{$call->id}/end")->assertSuccessful();

        $this->assertSame(CallRecording::STATUS_RECORDING, $recording->fresh()->status);
    }

    public function test_the_expiry_job_closes_a_capture_on_a_call_it_force_ends(): void
    {
        $this->enable();
        Event::fake([CallRecordingStarted::class, CallRecordingStopped::class]);
        config(['atutu.calls.max_duration_minutes' => 30]);

        [$caller, $callee] = [User::factory()->create(), User::factory()->create()];
        $call = $this->activeCallBetween($caller, $callee)['call'];

        Sanctum::actingAs($caller);
        $recordingId = $this->postJson("/api/calls/{$call->id}/recordings")->assertCreated()->json('id');

        // Nobody pressed anything: the sweeper closes a call that outlived the cap, and
        // the capture it leaves behind still has its upload window.
        Call::whereKey($call->id)->update(['answered_at' => now()->subMinutes(31)]);

        $this->artisan('calls:expire-stale')->assertSuccessful();

        $recording = CallRecording::find($recordingId);
        $this->assertSame(CallRecording::STATUS_PENDING, $recording->status);
        $this->assertSame(CallRecording::STOPPED_CALL_ENDED, $recording->stop_reason);
        $this->assertSame(Call::STATUS_ENDED, $call->fresh()->status);
    }

    public function test_a_device_can_find_the_captures_it_still_owes_an_upload_for(): void
    {
        $this->enable();
        Event::fake([CallRecordingStarted::class, CallRecordingStopped::class]);

        [$caller, $callee] = [User::factory()->create(), User::factory()->create()];
        $call = $this->activeCallBetween($caller, $callee)['call'];

        Sanctum::actingAs($caller);
        $live = $this->postJson("/api/calls/{$call->id}/recordings")->assertCreated()->json('id');

        // Already delivered, so nothing is owed on it...
        $uploaded = CallRecording::create([
            'call_id' => $call->id,
            'conversation_id' => $call->conversation_id,
            'recorder_id' => $caller->id,
            'status' => CallRecording::STATUS_READY,
            'media' => Call::MEDIA_AUDIO,
            'started_at' => now()->subHours(2),
            'stopped_at' => now()->subHour(),
            'available_at' => now()->subHour(),
            'disk' => 'local',
            'path' => 'call-recordings/done.bin',
        ]);
        // ...and one the other participant owns, which is not this device's business.
        $theirs = CallRecording::create([
            'call_id' => $call->id,
            'conversation_id' => $call->conversation_id,
            'recorder_id' => $callee->id,
            'status' => CallRecording::STATUS_PENDING,
            'media' => Call::MEDIA_AUDIO,
            'started_at' => now()->subMinutes(30),
            'stopped_at' => now()->subMinutes(20),
        ]);

        $mine = fn () => collect($this->getJson('/api/call-recordings/owed')
            ->assertOk()
            ->json('data'))
            ->pluck('id')
            ->all();

        $this->assertSame([$live], $mine());

        // Newest first, so a client that crashed twice uploads what it owes in order.
        $newer = CallRecording::create([
            'call_id' => $call->id,
            'conversation_id' => $call->conversation_id,
            'recorder_id' => $caller->id,
            'status' => CallRecording::STATUS_PENDING,
            'media' => Call::MEDIA_AUDIO,
            'started_at' => now()->subMinutes(5),
            'stopped_at' => now()->subMinutes(4),
        ]);
        $this->assertSame([$newer->id, $live], $mine());
        $this->assertNotContains($uploaded->id, $mine());
        $this->assertNotContains($theirs->id, $mine());

        // Opting out stops new captures; it does not strand the ones already owed.
        config(['atutu.calls.recording.enabled' => false]);
        $this->assertSame([$newer->id, $live], $mine());
    }

    public function test_a_client_can_ask_whether_recording_exists_before_offering_it(): void
    {
        [$caller, $callee] = [User::factory()->create(), User::factory()->create()];
        $call = $this->activeCallBetween($caller, $callee)['call'];

        Sanctum::actingAs($caller);

        // Opted out: the capture surface is absent, but a client is told so rather than
        // finding out by pressing a button that answers 404.
        $this->getJson('/api/call-recordings/meta')->assertOk()
            ->assertJsonPath('enabled', false)
            ->assertJsonPath('max_bytes', 200 * 1024 * 1024);
        $this->postJson("/api/calls/{$call->id}/recordings")->assertNotFound();

        $this->enable();
        $this->getJson('/api/call-recordings/meta')->assertOk()
            ->assertJsonPath('enabled', true)
            ->assertJsonPath('retention_days', 7)
            ->assertJsonPath('upload_grace_minutes', 30);
    }

    /**
     * The server contract is only honest if some device actually captures, uploads and
     * tells everybody. That code lives in files another session is editing at the same
     * time, so the wiring is pinned here instead of trusting a manual click.
     */
    public function test_the_web_shell_captures_and_delivers_both_sides_of_a_call(): void
    {
        $js = (string) file_get_contents(public_path('web/app.js'));

        $symbols = [
            'callRecordingMeta' => 'the shell asks the platform whether recording exists',
            'openCallCapture' => 'the shell runs a capture over the live call',
            'pipeCallAudioToCapture' => 'the shell folds every track into that capture',
            'releaseCallCapture' => 'the shell closes the capture when the call ends',
            'deliverCallCapture' => 'the shell uploads the finished file',
            'flushCallCaptures' => 'the shell retries what a reload left behind',
        ];
        foreach ($symbols as $symbol => $why) {
            $this->assertMatchesRegularExpression(
                '/function '.preg_quote($symbol, '/').'\s*\(/',
                $js,
                $why.'.'
            );
        }

        // Both halves of the conversation, not just this microphone: the local and remote
        // tracks are mixed through one destination before the MediaRecorder sees them.
        $this->assertStringContainsString('createMediaStreamDestination()', $js);
        $this->assertStringContainsString('new MediaRecorder(', $js);
        $this->assertGreaterThan(
            1,
            substr_count($js, 'pipeCallAudioToCapture('),
            'A capture helper nobody calls records nothing.'
        );

        foreach ([
            "'/call-recordings/meta'",
            "'/call-recordings/owed'",
            '/stop',
            '/file',
        ] as $call) {
            $this->assertStringContainsString($call, $js, "app.js never reaches {$call}.");
        }

        // The notice is the consent rule made visible, so the events have to be handled
        // whether or not this browser is the one recording.
        $this->assertStringContainsString("event === 'call.recording.started'", $js);
        $this->assertStringContainsString("event === 'call.recording.stopped'", $js);
        $this->assertStringContainsString(
            "els.callRecording = \$('#call-recording')",
            $js,
            'The indicator has no element bound to it.'
        );

        $html = (string) file_get_contents(public_path('web/index.html'));
        $this->assertMatchesRegularExpression(
            '/<div class="call-recording" id="call-recording"[^>]*aria-live="polite"/',
            $html,
            'The recording indicator is not a live region, so it announces nothing.'
        );

        $css = (string) file_get_contents(public_path('web/styles.css'));
        $this->assertStringContainsString('.call-recording', $css);
        $this->assertStringContainsString('.call-btn.is-recording', $css);
    }
}
