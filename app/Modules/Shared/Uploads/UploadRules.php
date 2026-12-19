<?php

namespace App\Modules\Shared\Uploads;

/**
 * Central catalogue of upload validation rules (TD-31). The mime allowlists
 * here are the single source of truth that the per-module upload sites share,
 * so a new format or size limit is changed in one place instead of twenty-two.
 */
class UploadRules
{
    public const IMAGE_MIMES = [
        'image/jpeg',
        'image/png',
        'image/gif',
        'image/webp',
        'image/heic',
        'image/heif',
    ];

    public const VIDEO_MIMES = [
        'video/mp4',
        'video/quicktime',
        'video/webm',
        'video/x-matroska',
    ];

    // Recorders put audio in containers fileinfo reads as video: Android's AAC
    // recorder writes an ISO-BMFF (.m4a) reported as video/mp4 and the browser
    // MediaRecorder writes Opus into WebM reported as video/webm. Both wrappers
    // must pass, or a voice note is rejected for its container rather than its
    // content; MessageController still stores the audio mime the client sent.
    public const AUDIO_MIMES = [
        'audio/*',
        'application/ogg',
        'video/mp4',
        'application/mp4',
        'video/webm',
    ];

    public const DOCUMENT_MIMES = [
        'application/pdf',
        'application/msword',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'application/vnd.ms-excel',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'application/vnd.ms-powerpoint',
        'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'text/plain',
        'text/csv',
        'application/zip',
        'application/x-zip-compressed',
    ];

    /**
     * @return list<string>
     */
    public static function image(int $maxKb = 10240): array
    {
        return ['file', 'max:'.max(1, $maxKb), 'mimetypes:'.implode(',', self::IMAGE_MIMES)];
    }

    /**
     * Images and short video, as used by Moments and listing galleries.
     *
     * @return list<string>
     */
    public static function media(int $maxKb = 25600): array
    {
        return [
            'file',
            'max:'.max(1, $maxKb),
            'mimetypes:'.implode(',', array_merge(self::IMAGE_MIMES, self::VIDEO_MIMES)),
        ];
    }

    /**
     * @return list<string>
     */
    public static function audio(int $maxKb = 25600): array
    {
        return ['file', 'max:'.max(1, $maxKb), 'mimetypes:'.implode(',', self::AUDIO_MIMES)];
    }

    /**
     * @return list<string>
     */
    public static function document(int $maxKb = 25600): array
    {
        return ['file', 'max:'.max(1, $maxKb), 'mimetypes:'.implode(',', self::DOCUMENT_MIMES)];
    }

    /**
     * A member's own locker: every family together, because saving a clip and saving a
     * spreadsheet are the same act to the person doing it. The allowlist is still an
     * allowlist — a locker holds files, not executables.
     *
     * @return list<string>
     */
    public static function storage(int $maxKb = 262144): array
    {
        return [
            'file',
            'max:'.max(1, $maxKb),
            'mimetypes:'.implode(',', array_merge(
                self::IMAGE_MIMES,
                self::VIDEO_MIMES,
                self::AUDIO_MIMES,
                self::DOCUMENT_MIMES,
            )),
        ];
    }

    /**
     * Award paperwork: a photo of a licence or a scanned PDF of a contract, so
     * images and documents share one allowlist.
     *
     * @return list<string>
     */
    public static function evidence(int $maxKb = 8192): array
    {
        return [
            'file',
            'max:'.max(1, $maxKb),
            'mimetypes:'.implode(',', array_merge(self::IMAGE_MIMES, self::DOCUMENT_MIMES)),
        ];
    }

    /**
     * Which family a stored file's mime type belongs to, so a surface that only
     * labels a file — an attachment list, a gallery badge — asks the catalogue
     * instead of re-declaring the mime lists a second time.
     */
    public static function familyFor(?string $mime): string
    {
        $mime = strtolower(trim((string) $mime));

        if (str_starts_with($mime, 'image/')) {
            return 'image';
        }

        if (str_starts_with($mime, 'video/')) {
            return 'video';
        }

        if (str_starts_with($mime, 'audio/')) {
            return 'audio';
        }

        return in_array($mime, ['application/ogg', 'application/mp4'], true) ? 'audio' : 'document';
    }

    /**
     * Allowlist for a chat attachment category, mirroring MessageController.
     *
     * @return list<string>
     */
    public static function forChatType(string $type): array
    {
        return match ($type) {
            'image' => self::IMAGE_MIMES,
            'video' => self::VIDEO_MIMES,
            'audio', 'voice' => self::AUDIO_MIMES,
            default => self::DOCUMENT_MIMES,
        };
    }
}
