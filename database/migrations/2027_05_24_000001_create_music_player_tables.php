<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The server half of a device-local music player: the four things a phone cannot
 * keep for itself when the phone is gone.
 *
 * Atutu never holds an audio file. The library is read off the device, the
 * equalizer runs on the device's own DSP, and the bytes stay on the SD card, so
 * every column here describes a *statement about* a file rather than the file.
 * That choice decides the shape of the tables:
 *
 * `music_playlist_tracks` carries the tags a playlist row needs to survive a
 * re-scan — `file_key` is the identity the client computes from title, artist and
 * duration, which is the only thing still true after MediaStore hands out new row
 * ids and the mount path moves. `uri` is kept beside it as a hint for the phone
 * that saved it, never as a promise to the next one: a playlist that stored only
 * content URIs is a list of dead links the day the member buys a new handset.
 *
 * `track_count` and `duration_ms` are denormalised onto the playlist because a
 * library screen sorts and filters on them, and a list of forty playlists should
 * not cost forty count queries. {@see \App\Modules\MusicPlayer\Services\MusicPlaylistSync}
 * is the only writer of those two columns, so a device never reports its own total.
 *
 * `music_plays` is a ledger, not a counter. Every row is one listening event with
 * how far it got (`played_ms`, `completed`), because "what this member was into
 * last week" and "did they finish it" are both questions a smart playlist and a
 * listening report have to answer from the same rows. It is append-only for that
 * reason: a summary would have to be rebuilt every time a phone synced late.
 *
 * `music_prefs` is one row per member, not per device. An equalizer curve is a
 * taste, and a taste is exactly the thing a member expects to be waiting for them
 * on the replacement phone.
 *
 * These are member-owned tables on the default connection, not suite tables: a
 * person building a playlist on a bus is not acting for a workspace, and scoping
 * the library to a tenant would hide it from them the moment they stepped outside
 * one.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('music_playlists', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('description', 500)->nullable();
            // The tile colour the member picked on the device. Kept because a
            // playlist is recognised by its cover, and a rebuilt library that
            // comes back grey is a different-looking list to its owner.
            $table->string('cover_color', 7)->nullable();
            $table->string('kind', 20)->default('manual');
            $table->boolean('is_public')->default(false);

            // Ledger columns owned by the server, never by the client that asks
            // for a save. See MusicPlaylistSync.
            $table->unsignedInteger('play_count')->default(0);
            $table->unsignedInteger('track_count')->default(0);
            $table->unsignedBigInteger('duration_ms')->default(0);

            $table->timestamps();
            $table->softDeletes();

            // The library screen is always "my playlists, newest first".
            $table->index(['user_id', 'updated_at']);
            $table->index('is_public');
        });

        Schema::create('music_playlist_tracks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('playlist_id')->constrained('music_playlists')->cascadeOnDelete();
            $table->unsignedInteger('position');
            $table->string('title', 200);
            $table->string('artist', 200)->nullable();
            $table->string('album', 200)->nullable();

            // The client-computed identity of the device file, stable across a
            // re-scan; a purchased track uses the deterministic shop key instead.
            $table->string('file_key', 64);

            // A hint for the phone that wrote the row, deliberately nullable and
            // never used to authorise a read on another device.
            $table->string('uri', 2048)->nullable();

            $table->unsignedBigInteger('duration_ms')->default(0);
            $table->string('source', 20)->default('device');
            // Whatever else the tag editor cared about: album artist, genre, year,
            // bitrate. Free-form on purpose so a new tag is data, not a migration.
            $table->json('meta')->nullable();
            $table->timestamps();

            $table->unique(['playlist_id', 'position']);
            $table->index(['playlist_id', 'file_key']);
        });

        Schema::create('music_plays', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            // Null when the member played a track from the library rather than from
            // a list; `nullOnDelete` so deleting a playlist never rewrites history.
            $table->foreignId('playlist_id')->nullable()->constrained('music_playlists')->nullOnDelete();
            $table->string('title', 200);
            $table->string('artist', 200)->nullable();
            $table->string('album', 200)->nullable();
            $table->string('file_key', 64)->nullable();
            $table->unsignedBigInteger('duration_ms')->default(0);
            $table->unsignedBigInteger('played_ms')->default(0);
            $table->boolean('completed')->default(false);
            $table->string('source', 20)->default('device');
            // Which handset reported it, so a late sync from an offline phone can be
            // read as a backfill rather than as something played twice today.
            $table->string('device_id', 64)->nullable();
            $table->timestamp('played_at')->nullable();
            $table->timestamps();

            // "Recently played" is the only read that scans this table.
            $table->index(['user_id', 'played_at']);
            $table->index('file_key');
        });

        Schema::create('music_prefs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained('users')->cascadeOnDelete();

            // One member's curve, bands and all, exactly as the device drew it:
            // the server carries it, it never plays it.
            $table->json('equalizer')->nullable();
            // Thousandths of unity (0..1000): the client sends a double and an integer
            // column keeps the round-trip exact instead of rounding a float.
            $table->unsignedSmallInteger('volume')->nullable();
            $table->string('repeat_mode', 20)->nullable();
            $table->boolean('shuffle')->default(false);
            $table->unsignedSmallInteger('sleep_minutes')->nullable();
            // Part of the same screen and sent in the same payload, so it lives here too;
            // without it a member's crossfade choice is silently dropped on every save.
            $table->unsignedTinyInteger('crossfade_seconds')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('music_prefs');
        Schema::dropIfExists('music_plays');
        Schema::dropIfExists('music_playlist_tracks');
        Schema::dropIfExists('music_playlists');
    }
};
