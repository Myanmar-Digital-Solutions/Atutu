<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /*
     * Three tables, because a paste and a transfer are different objects.
     *
     * A `grabit_links` row is what the member pasted: it holds the metadata the
     * resolver read, and it lives as long as they leave it in the ready list. A
     * `grabit_grabs` row is one attempt at bytes: it carries the offset, the
     * part file and the outcome, and it is what the queue screen shows. A link
     * may have several grabs in its history, so the link is not the job and the
     * job does not own the paste.
     *
     * `grabit_prefs` is one row per member: the reference app keeps these in
     * local storage, and a browser tab cannot, so the server holds them and the
     * limits a platform enforces stay out of the member's reach.
     */
    public function up(): void
    {
        Schema::create('grabit_links', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();

            // A URL is long, and a 1024-column cannot be indexed under utf8mb4 on
            // MySQL, so dedupe and lookup run on this hash instead.
            $table->string('url', 1024);
            $table->char('url_hash', 32);

            // Where the paste actually landed after redirects, and the host the
            // metadata came from — the admin list filters and blocks by host.
            $table->string('final_url', 1024)->nullable();
            $table->string('host', 120)->nullable();
            $table->string('resolver', 24)->default('direct');
            $table->string('kind', 16)->default('unresolved');
            $table->string('site', 32)->default('');

            $table->string('title', 255)->default('');
            $table->string('uploader', 120)->default('');
            $table->unsignedInteger('duration_seconds')->nullable();
            $table->unsignedBigInteger('view_count')->nullable();
            $table->date('published_at')->nullable();
            $table->text('description')->nullable();
            $table->boolean('is_live')->default(false);

            // Thumbnails are re-served from Atutu under a token: the CDNs a grab
            // reads from answer a foreign referrer with a 403, so a hotlinked
            // image would be broken in the browser even when the file is fine.
            $table->string('thumbnail_path', 255)->nullable();
            $table->string('thumbnail_url', 1024)->nullable();
            $table->char('thumbnail_token', 32)->nullable();

            $table->string('file_name', 191)->nullable();
            $table->string('file_ext', 12)->nullable();
            $table->unsignedBigInteger('file_bytes')->nullable();

            // Qualities, formats, playlist entries, per-host warnings. Read as a
            // whole by the card that shows them, never filtered on.
            $table->json('meta')->nullable();

            // resolving | ready | error | queued
            $table->string('status', 16)->default('resolving');
            $table->string('error_code', 32)->nullable();
            $table->string('error', 191)->nullable();
            $table->string('hint', 191)->nullable();
            $table->unsignedTinyInteger('attempts')->default(0);

            // manual | search | chat — how the link got into the list, which is
            // the badge the row wears and the reason an entry can look foreign.
            $table->string('source', 16)->default('manual');
            $table->timestamp('resolved_at')->nullable();
            $table->timestamp('queued_at')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'url_hash']);
            $table->index(['user_id', 'status', 'id']);
            $table->index(['status', 'updated_at']);
            $table->index(['resolver', 'status']);
            $table->index('host');
            $table->unique('thumbnail_token');
        });

        Schema::create('grabit_grabs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('link_id')->nullable()
                ->constrained('grabit_links')->nullOnDelete();

            $table->string('kind', 16)->default('file');
            $table->string('mode', 12)->default('file');
            $table->string('format_id', 24)->nullable();

            // The paste, the page it resolved to and the address the bytes come
            // from. These expire, so `resolved_at` says when to do it again.
            $table->string('source_url', 1024);
            $table->string('stream_url', 1024)->nullable();
            $table->string('stream_host', 120)->nullable();
            $table->timestamp('resolved_at')->nullable();

            $table->string('resolver', 24)->default('direct');
            $table->string('site', 32)->default('');
            $table->string('title', 255)->default('');
            $table->string('quality', 16)->default('');
            $table->string('audio_format', 8)->default('');
            $table->string('audio_bitrate', 8)->default('');
            $table->string('container', 12)->nullable();

            // What the member was promised and what was written. The promised
            // name is decided at create time and a resume must keep it, or the
            // same file appears twice with two names.
            $table->string('filename', 191)->default('download.bin');
            $table->string('disk', 16)->default('local');
            $table->string('path', 255)->nullable();
            $table->string('part_path', 255)->nullable();

            $table->unsignedBigInteger('bytes_total')->nullable();
            $table->unsignedBigInteger('bytes_done')->default(0);
            $table->decimal('progress', 5, 2)->default(0);
            $table->unsignedBigInteger('speed_bps')->default(0);
            $table->unsignedInteger('eta_seconds')->nullable();

            // The most bytes this one transfer may write, which is a file size and
            // not a count — a smallint here would refuse a 512 MB cap outright.
            $table->unsignedBigInteger('max_bytes')->nullable();

            // Slices is what this file is pulled over now, not what the member
            // asked for: a host that answers a Range with the whole body is
            // demoted to one and the row says so.
            $table->unsignedTinyInteger('slices')->default(1);
            $table->unsignedTinyInteger('priority')->default(0);

            // queued | working | waiting | done | failed | canceled | purged
            $table->string('status', 16)->default('queued');
            $table->string('wait_code', 24)->nullable();
            $table->timestamp('wait_until')->nullable();
            $table->string('error_code', 32)->nullable();
            $table->string('error', 191)->nullable();
            $table->string('hint', 191)->nullable();
            $table->unsignedTinyInteger('attempts')->default(0);

            // Headers the host expects, whether Range is honoured, the segment
            // list of a track, the samples used to smooth the speed.
            $table->json('meta')->nullable();

            $table->timestamp('started_at')->nullable();
            // The last pump to move bytes: a grab whose heartbeat went stale is
            // picked up again or closed, never left as an open file forever.
            $table->timestamp('heartbeat_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            // A copy is temporary; the sweep deletes the file once this passes.
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('purged_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status', 'id']);
            $table->index(['status', 'priority', 'id']);
            $table->index(['status', 'wait_until']);
            $table->index(['status', 'heartbeat_at']);
            $table->index(['user_id', 'created_at']);
            $table->index('stream_host');
        });

        Schema::create('grabit_prefs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained('users')->cascadeOnDelete();

            // The name the member's folder of copies is shown under. Atutu cannot
            // pick the browser's download directory, so this namespaces the stored
            // path and the label the row shows instead.
            $table->string('folder_label', 60)->default('My downloads');

            $table->unsignedTinyInteger('max_concurrent')->default(3);
            $table->unsignedTinyInteger('slices')->default(4);
            $table->string('default_quality', 16)->default('best');
            $table->string('default_audio_format', 8)->default('m4a');
            $table->string('default_audio_bitrate', 8)->default('192');

            // Which of the member's own alerts fire. Quiet hours belong to the
            // platform's notification settings, not to one module.
            $table->boolean('notify_done')->default(true);
            $table->boolean('notify_failed')->default(true);
            $table->boolean('notify_queued')->default(false);

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('grabit_prefs');
        Schema::dropIfExists('grabit_grabs');
        Schema::dropIfExists('grabit_links');
        DB::table('mini_apps')->where('slug', 'grabit')->delete();
    }
};
