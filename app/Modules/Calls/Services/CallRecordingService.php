<?php

namespace App\Modules\Calls\Services;

use App\Modules\Calls\Events\CallRecordingStarted;
use App\Modules\Calls\Events\CallRecordingStopped;
use App\Modules\Calls\Models\Call;
use App\Modules\Calls\Models\CallRecording;
use App\Modules\Shared\Http\Concerns\BroadcastsSafely;
use App\Modules\Shared\Uploads\MediaScanService;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Call recording lives here rather than in CallController because the media never
 * passes through the server: Atutu calls are peer-to-peer WebRTC with no SFU, so
 * capture happens on a participant's device and the platform only ever receives a
 * finished file. Everything the server can be authoritative about — who was told,
 * who stopped it, how long it is kept — is decided here.
 */
class CallRecordingService
{
    use BroadcastsSafely;

    public function enabled(): bool
    {
        return (bool) config('atutu.calls.recording.enabled', false);
    }

    public function retentionDays(): int
    {
        return max(1, (int) config('atutu.calls.recording.retention_days', 30));
    }

    public function uploadGraceMinutes(): int
    {
        return max(1, (int) config('atutu.calls.recording.upload_grace_minutes', 60));
    }

    public function maxKilobytes(): int
    {
        return max(1, (int) config('atutu.calls.recording.max_mb', 200)) * 1024;
    }

    public function disk(): string
    {
        return (string) config('atutu.calls.recording.disk', 'local');
    }

    public function liveRecording(Call $call): ?CallRecording
    {
        return CallRecording::query()
            ->where('call_id', $call->id)
            ->whereIn('status', [CallRecording::STATUS_RECORDING, CallRecording::STATUS_PENDING])
            ->latest('id')
            ->first();
    }

    /**
     * @return Collection<int, CallRecording>
     */
    public function forCall(Call $call): Collection
    {
        return CallRecording::query()
            ->where('call_id', $call->id)
            ->with('recorder')
            ->latest('id')
            ->get();
    }

    /**
     * The captures this member's own devices still owe an upload for.
     *
     * A recording is finished on a device that may reload, lose its connection or be
     * killed before the bytes arrive, and the blob is not on the server — so without
     * this a client that comes back has no way to learn which ids it is still holding
     * audio for. Rows still `recording` are included because a device that died
     * mid-capture owns a live notice it can no longer honour, and stopping it is the
     * only honest thing the next launch can do.
     *
     * @return Collection<int, CallRecording>
     */
    public function owedUploads(User $user, int $limit = 20): Collection
    {
        return CallRecording::query()
            ->where('recorder_id', $user->id)
            ->whereIn('status', [CallRecording::STATUS_RECORDING, CallRecording::STATUS_PENDING])
            ->latest('id')
            ->limit(max(1, $limit))
            ->get();
    }

    /**
     * Starting is idempotent per call: a retry must not produce a second notice, or
     * a participant sees the indicator blink and cannot tell whether they are recorded.
     */
    public function start(Call $call, User $recorder): CallRecording
    {
        $started = false;

        $recording = DB::transaction(function () use ($call, $recorder, &$started) {
            $locked = Call::query()->whereKey($call->id)->lockForUpdate()->firstOrFail();

            if ($existing = $this->liveRecording($locked)) {
                return $existing->loadMissing('recorder');
            }

            $recording = CallRecording::create([
                'call_id' => $locked->id,
                'conversation_id' => $locked->conversation_id,
                'recorder_id' => $recorder->id,
                'status' => CallRecording::STATUS_RECORDING,
                'media' => $locked->media ?? Call::MEDIA_AUDIO,
                'started_at' => now(),
            ]);

            $started = true;

            return $recording->loadMissing('recorder');
        });

        // Announced only once the row is committed. A notice for a recording that
        // rolled back would tell people they were recorded when nothing was kept.
        if ($started) {
            $this->broadcastSafely(new CallRecordingStarted($call, $recording));
        }

        return $recording;
    }

    /**
     * Anyone in the call may stop it, and the stop ends it for everyone. That is the
     * consent lever: a person who does not want to be recorded is never stuck in it.
     */
    public function stop(CallRecording $recording, ?User $by, string $reason): CallRecording
    {
        if (! $recording->isRecording()) {
            return $recording->loadMissing('recorder');
        }

        $notify = null;

        $recording = DB::transaction(function () use ($recording, $by, $reason, &$notify) {
            $locked = CallRecording::query()->whereKey($recording->id)->lockForUpdate()->firstOrFail();

            if (! $locked->isRecording()) {
                return $locked->loadMissing('recorder');
            }

            // Every stop leaves the row awaiting its upload, including a stop forced by
            // the call ending. The capture lives on the recorder's device after the
            // peers tear down, so a call that drops mid-record still has an hour to
            // deliver; if it never does, closeStaleUploads() closes it as never_uploaded.
            $locked->forceFill([
                'status' => CallRecording::STATUS_PENDING,
                'stopped_at' => now(),
                'stop_reason' => $reason,
                'stopped_by' => $by?->id,
            ])->save();

            // The notice needs the call to find every channel to tell. A recording
            // whose call is gone has nobody left to notify.
            $notify = $locked->call()->first();

            return $locked->loadMissing('recorder');
        });

        if ($notify !== null) {
            $this->broadcastSafely(new CallRecordingStopped($notify, $recording, $by?->id, $reason));
        }

        return $recording;
    }

    /**
     * Ends any capture still running when the call itself ends. Neither CallController
     * nor the expiry job knows recording exists, so this is driven off the existing
     * `CallEnded` event instead of editing them. Returns how many rows were closed.
     */
    public function closeLiveOnCallEnd(Call $call): int
    {
        $live = CallRecording::query()
            ->where('call_id', $call->id)
            ->where('status', CallRecording::STATUS_RECORDING)
            ->get();

        foreach ($live as $recording) {
            // No member pressed this button, so nobody is credited with stopping it.
            $this->stop($recording, null, CallRecording::STOPPED_CALL_ENDED);
        }

        return $live->count();
    }

    /**
     * Accepts the finished capture. The row must be the pending one, and only the
     * recorder's own upload is ever written into it.
     */
    public function attachFile(CallRecording $recording, UploadedFile $file, ?int $durationSeconds = null): CallRecording
    {
        return DB::transaction(function () use ($recording, $file, $durationSeconds) {
            $locked = CallRecording::query()->whereKey($recording->id)->lockForUpdate()->firstOrFail();

            $disk = $this->disk();

            // The object name comes from a hash the filesystem picks, never from the
            // client's filename: an extension a device claims is not something to
            // build a path out of. The bytes are only ever handed back as an
            // attachment download to people authorised to receive them.
            $path = Storage::disk($disk)->putFile('call-recordings/'.$locked->call_id, $file);

            if ($path === false) {
                throw new RuntimeException('The recording could not be stored.');
            }

            $locked->forceFill([
                'status' => CallRecording::STATUS_READY,
                'available_at' => now(),
                'expires_at' => now()->addDays($this->retentionDays()),
                'disk' => $disk,
                'path' => $path,
                'mime' => $file->getClientMimeType(),
                'size_bytes' => $file->getSize(),
                'duration_seconds' => $durationSeconds,
            ])->save();

            app(MediaScanService::class)->queueScan($disk, $path);

            return $locked->loadMissing('recorder');
        });
    }

    public function forget(CallRecording $recording): void
    {
        if ($recording->disk !== null && $recording->path !== null) {
            Storage::disk($recording->disk)->delete($recording->path);
        }

        $recording->delete();
    }

    /**
     * Pending rows whose device never came back are closed here. Without this a
     * stopped recording sits in limbo forever, and the participant list shows an
     * entry that promises a file which will never exist.
     */
    public function closeStaleUploads(): int
    {
        $deadline = now()->subMinutes($this->uploadGraceMinutes());
        $closed = 0;

        CallRecording::query()
            ->where('status', CallRecording::STATUS_PENDING)
            ->whereNotNull('stopped_at')
            ->where('stopped_at', '<', $deadline)
            ->chunkById(100, function ($rows) use (&$closed) {
                foreach ($rows as $row) {
                    $row->forceFill([
                        'status' => CallRecording::STATUS_UNAVAILABLE,
                        'stop_reason' => CallRecording::STOPPED_NEVER_UPLOADED,
                    ])->save();
                    $closed++;
                }
            });

        return $closed;
    }

    /**
     * Retention: the bytes go, and the row is kept as `expired` so the call still
     * shows that a recording existed and when it was deleted. Deleting the row
     * instead would silently erase the fact that a person was recorded.
     */
    public function purgeExpired(): int
    {
        $purged = 0;

        CallRecording::query()
            ->where('status', CallRecording::STATUS_READY)
            ->whereNotNull('expires_at')
            ->where('expires_at', '<', now())
            ->chunkById(100, function ($rows) use (&$purged) {
                foreach ($rows as $row) {
                    if ($row->disk !== null && $row->path !== null) {
                        Storage::disk($row->disk)->delete($row->path);
                    }

                    $row->forceFill([
                        'status' => CallRecording::STATUS_EXPIRED,
                        'disk' => null,
                        'path' => null,
                        'size_bytes' => null,
                    ])->save();
                    $purged++;
                }
            });

        return $purged;
    }
}
