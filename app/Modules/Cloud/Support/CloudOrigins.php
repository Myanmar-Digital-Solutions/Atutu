<?php

namespace App\Modules\Cloud\Support;

use App\Modules\Chat\Models\Message;
use App\Modules\DocScan\Models\DocScanExport;
use App\Modules\GrabIT\Models\GrabitGrab;
use App\Modules\Moments\Models\MomentMedia;
use App\Modules\Users\Models\User;
use App\Modules\Voice\Models\VoiceRecording;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

/**
 * The only place that knows how another module's bytes are addressed.
 *
 * Saving a chat photo into the locker means copying a file whose home is some other
 * module's column set: `attachment_path` here, `disk`+`path` there, a `size` named
 * something else again. Spreading those names through the locker service would make
 * every later rename in Chat or Voice a Cloud bug, so the mapping lives here, and a
 * module Cloud does not understand resolves to null instead of a guess.
 *
 * A descriptor is a *claim* about where bytes sit. `CloudStorage::copyFrom` reads the
 * real size back from the disk afterwards, so a module whose `size` column drifted from
 * the file still gets metered honestly.
 */
final class CloudOrigins
{
    /**
     * What a save request may name, and the row that holds the bytes.
     *
     * @var array<string, class-string<Model>>
     */
    public const TYPES = [
        'message' => Message::class,
        'moment_media' => MomentMedia::class,
        'docscan_export' => DocScanExport::class,
        'grabit_grab' => GrabitGrab::class,
        'voice_recording' => VoiceRecording::class,
    ];

    /**
     * Where a saved copy came from, which is also the idempotency key: one locker row
     * per (source, source_type, source_id) per member.
     *
     * @return array{source: string, type: string, disk: string, path: string, name: string, mime: string|null}|null
     */
    public static function describe(Model $subject): ?array
    {
        if ($subject instanceof Message) {
            return self::message($subject);
        }

        if ($subject instanceof MomentMedia) {
            return self::momentMedia($subject);
        }

        if ($subject instanceof DocScanExport) {
            return self::docScanExport($subject);
        }

        if ($subject instanceof GrabitGrab) {
            return self::grabit($subject);
        }

        if ($subject instanceof VoiceRecording) {
            return self::voice($subject);
        }

        return null;
    }

    /**
     * Whether this member may take a copy of the subject at all.
     *
     * Owning the file is not the test — a member who received a photo has no row in the
     * sender's storage but every right to keep their own copy. The test is whether the
     * subject was reachable to them in the first place.
     */
    public static function canAccess(User $user, Model $subject): bool
    {
        if ($subject instanceof Message) {
            if ((int) $subject->user_id === (int) $user->id) {
                return true;
            }

            return $subject->conversation_id !== null
                && $subject->conversation !== null
                && $subject->conversation->participantRole((int) $user->id) !== null;
        }

        if ($subject instanceof MomentMedia) {
            $moment = $subject->moment;

            return $moment !== null
                && ((int) $moment->user_id === (int) $user->id || $moment->visibility !== 'private');
        }

        if ($subject instanceof DocScanExport) {
            return (int) $subject->user_id === (int) $user->id;
        }

        if ($subject instanceof GrabitGrab) {
            return (int) $subject->user_id === (int) $user->id;
        }

        if ($subject instanceof VoiceRecording) {
            return (int) $subject->user_id === (int) $user->id;
        }

        return false;
    }

    /**
     * The row a save request names. Only the types Cloud understands are addressable, so
     * a client cannot point the locker at an arbitrary table.
     */
    public static function subject(string $type, int $id): ?Model
    {
        $class = self::TYPES[$type] ?? null;

        if ($class === null || $id <= 0 || ! Schema::hasTable((new $class)->getTable())) {
            return null;
        }

        return $class::query()->whereKey($id)->first();
    }

    /**
     * @return array{source: string, type: string, disk: string, path: string, name: string, mime: string|null}|null
     */
    private static function message(Message $message): ?array
    {
        if (blank($message->attachment_path)) {
            return null;
        }

        return [
            'source' => 'chat',
            'type' => 'message',
            'disk' => (string) config('atutu.conversations.media_disk', 'local'),
            'path' => (string) $message->attachment_path,
            'name' => (string) ($message->attachment_name ?: basename((string) $message->attachment_path)),
            'mime' => $message->attachment_mime === null ? null : (string) $message->attachment_mime,
        ];
    }

    /**
     * @return array{source: string, type: string, disk: string, path: string, name: string, mime: string|null}|null
     */
    private static function momentMedia(MomentMedia $media): ?array
    {
        if (blank($media->path)) {
            return null;
        }

        return [
            'source' => 'moment',
            'type' => 'moment_media',
            'disk' => (string) config('atutu.moments.media_disk', config('atutu.uploads.disk', 'local')),
            'path' => (string) $media->path,
            'name' => basename((string) $media->path),
            'mime' => $media->mime === null ? null : (string) $media->mime,
        ];
    }

    /**
     * @return array{source: string, type: string, disk: string, path: string, name: string, mime: string|null}|null
     */
    private static function docScanExport(DocScanExport $export): ?array
    {
        if (blank($export->path) || $export->status !== DocScanExport::STATUS_READY) {
            return null;
        }

        return [
            'source' => 'docscan',
            'type' => 'docscan_export',
            'disk' => (string) ($export->disk ?: config('atutu.uploads.disk', 'local')),
            'path' => (string) $export->path,
            'name' => (string) ($export->filename ?: basename((string) $export->path)),
            'mime' => $export->mime === null ? null : (string) $export->mime,
        ];
    }

    /**
     * @return array{source: string, type: string, disk: string, path: string, name: string, mime: string|null}|null
     */
    private static function grabit(GrabitGrab $grab): ?array
    {
        if (blank($grab->path)) {
            return null;
        }

        return [
            'source' => 'grabit',
            'type' => 'grabit_grab',
            'disk' => (string) ($grab->disk ?: config('grabit.disk', 'local')),
            'path' => (string) $grab->path,
            'name' => (string) ($grab->filename ?: basename((string) $grab->path)),
            'mime' => null,
        ];
    }

    /**
     * @return array{source: string, type: string, disk: string, path: string, name: string, mime: string|null}|null
     */
    private static function voice(VoiceRecording $recording): ?array
    {
        if (blank($recording->path)) {
            return null;
        }

        return [
            'source' => 'voice',
            'type' => 'voice_recording',
            'disk' => (string) ($recording->disk ?: config('atutu.uploads.disk', 'local')),
            'path' => (string) $recording->path,
            'name' => trim((string) $recording->title) !== ''
                ? trim((string) $recording->title)
                : basename((string) $recording->path),
            'mime' => $recording->mime === null ? null : (string) $recording->mime,
        ];
    }
}
