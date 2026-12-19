<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A voice recorder vertical: what a member recorded, where they marked it, how they
 * filed it, and the capture settings they want waiting for them next time.
 *
 * Three decisions are worth the explanation.
 *
 * A trim never touches the recording it came from. `path` holds the bytes the
 * microphone produced and is immutable; a trim writes `edit_path` and remembers the
 * selection in `edit`. That is the difference between an editor and a shredder — a
 * member who cut the intro off a lecture last month can widen that cut today, and a
 * mis-dragged handle costs a re-save rather than the recording.
 *
 * Time is milliseconds. `duration_ms` and `voice_marks.position_ms` share that unit
 * because marks are placed against a seek bar the client is driving from
 * `audio.currentTime`, which is a float of seconds. Storing seconds would round a
 * mark placed at 12.6s to either 12 or 13 and quietly drift against the file.
 *
 * `peaks` caches the waveform envelope. Drawing a card's waveform from the audio
 * means decoding the whole file in the browser, which for a forty-minute lecture is
 * seconds of work and a lot of memory per visible row. The client computes the
 * envelope once at save time and every later render is a cheap array read.
 *
 * These are member-owned tables on the default connection, not suite tables: a person
 * recording their own idea is not acting for a workspace, and scoping the library to a
 * tenant would hide it from them the moment they stepped outside one.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('voice_recordings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('title', 180);

            // The preset the capture ran under, which is what a member filters a
            // growing library by ("just my lecture recordings"). The preset's numbers
            // live on the row, so retuning a preset never rewrites history.
            $table->string('mode', 24)->default('standard');

            // What the client asked for versus what the browser actually wrote:
            // MediaRecorder reports the container it chose, and a requested .wav is
            // encoded by hand. Both are recorded so a library entry explains itself.
            $table->string('format', 12)->default('webm');
            $table->string('mime', 60)->default('audio/webm');
            $table->string('codec', 40)->nullable();

            $table->unsignedInteger('sample_rate')->default(48000);
            $table->unsignedInteger('bit_rate')->nullable();
            $table->unsignedTinyInteger('channels')->default(1);
            $table->unsignedBigInteger('duration_ms')->default(0);
            $table->unsignedBigInteger('size_bytes')->default(0);

            $table->string('disk', 32)->default('local');
            $table->string('path', 320);
            $table->json('peaks')->nullable();

            // The trimmed derivative. Kept beside the original rather than over it.
            $table->string('edit_path', 320)->nullable();
            $table->string('edit_mime', 60)->nullable();
            $table->unsignedBigInteger('edit_bytes')->default(0);
            $table->unsignedBigInteger('edit_duration_ms')->default(0);
            $table->json('edit')->nullable();

            $table->boolean('is_favorite')->default(false);
            $table->text('note')->nullable();

            // 'mic' for a capture, 'file' for a recording imported from the device.
            // Import is how an old recording joins the library and its tags.
            $table->string('source', 12)->default('mic');

            // The microphone and engine that produced the file, kept as free-form
            // data because it is diagnostic context, never a query target.
            $table->json('device')->nullable();

            $table->timestamps();
            $table->softDeletes();

            $table->index(['user_id', 'created_at']);
            $table->index(['user_id', 'is_favorite']);
            $table->index(['user_id', 'mode']);
        });

        Schema::create('voice_marks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('recording_id')->constrained('voice_recordings')->cascadeOnDelete();
            $table->unsignedBigInteger('position_ms');
            // A mark is worth keeping even when the member never named it: the
            // timestamp alone is the thing they wanted from a forty-minute recording.
            $table->string('label', 120)->nullable();
            $table->timestamps();

            $table->index(['recording_id', 'position_ms']);
        });

        Schema::create('voice_tags', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('name', 40);
            $table->string('color', 9)->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'name']);
        });

        Schema::create('voice_recording_tag', function (Blueprint $table) {
            $table->foreignId('recording_id')->constrained('voice_recordings')->cascadeOnDelete();
            $table->foreignId('tag_id')->constrained('voice_tags')->cascadeOnDelete();

            $table->primary(['recording_id', 'tag_id']);
            $table->index('tag_id');
        });

        // One row per member. The browser forgets a chosen microphone between
        // sessions and a phone does not remember that a member prefers 44.1 kHz
        // stereo, so the capture settings have to live with the library they produced.
        Schema::create('voice_preferences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->string('mode', 24)->default('standard');
            $table->string('format', 12)->default('webm');
            $table->unsignedInteger('sample_rate')->default(48000);
            $table->unsignedInteger('bit_rate')->nullable();
            $table->unsignedTinyInteger('channels')->default(1);
            $table->string('device_id', 180)->nullable();
            $table->boolean('echo_cancellation')->default(true);
            $table->boolean('noise_suppression')->default(true);
            $table->boolean('auto_gain_control')->default(true);
            $table->boolean('auto_backup')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('voice_preferences');
        Schema::dropIfExists('voice_recording_tag');
        Schema::dropIfExists('voice_tags');
        Schema::dropIfExists('voice_marks');
        Schema::dropIfExists('voice_recordings');
    }
};
