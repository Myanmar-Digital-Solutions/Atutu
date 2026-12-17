<?php

declare(strict_types=1);

namespace App\Modules\GrabIT\Support;

/*
 * The label a row is drawn with.
 *
 * The reference app picks a kind from the file extension first, then the server
 * content type, then the host, and the order is the point: a link that ends in
 * .mp4 is a video even when the host answers it with application/octet-stream,
 * and a page on a video site with no extension at all is still a video, because
 * that is the only thing a member pastes from there.
 *
 * Each kind carries both languages, since the queue shows the badge and the
 * member may be reading Burmese while the record is written in English.
 */
final class LinkKind
{
    /**
     * @var array<string, array{en: string, my: string}>
     */
    private const KINDS = [
        'video' => ['en' => 'Video', 'my' => 'ဗီဒီယို'],
        'audio' => ['en' => 'Audio', 'my' => 'အသံဖိုင်'],
        'image' => ['en' => 'Image', 'my' => 'ပုံ'],
        'archive' => ['en' => 'Archive', 'my' => 'ဖိုင်သိမ်း'],
        'doc' => ['en' => 'Document', 'my' => 'စာရွက်စာတမ်း'],
        'pdf' => ['en' => 'PDF', 'my' => 'PDF'],
        'file' => ['en' => 'File', 'my' => 'ဖိုင်'],
    ];

    /**
     * @var list<string>
     */
    private const VIDEO_EXTENSIONS = [
        'mp4', 'm4v', 'mov', 'mkv', 'webm', 'avi', 'flv', 'wmv', 'mpeg', 'mpg', '3gp', 'ts', 'mpe',
    ];

    /**
     * @var list<string>
     */
    private const AUDIO_EXTENSIONS = [
        'mp3', 'm4a', 'aac', 'wav', 'ogg', 'oga', 'opus', 'flac', 'aiff', 'amr', 'mka',
    ];

    /**
     * @var list<string>
     */
    private const IMAGE_EXTENSIONS = [
        'jpg', 'jpeg', 'png', 'gif', 'webp', 'svg', 'bmp', 'tif', 'tiff', 'ico', 'heic', 'heif', 'avif',
    ];

    /**
     * @var list<string>
     */
    private const ARCHIVE_EXTENSIONS = [
        'zip', 'rar', '7z', 'tar', 'gz', 'tgz', 'bz2', 'xz', 'iso', 'apk', 'xapk', 'dmg', 'img', 'cab',
    ];

    /**
     * @var list<string>
     */
    private const DOC_EXTENSIONS = [
        'pdf', 'epub', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'txt', 'rtf', 'csv', 'mobi', 'azw', 'azw3', 'odt', 'ods',
    ];

    /**
     * Hosts whose links mean a media grab before a single byte is read, because
     * the address is a page, not a file.
     *
     * @var list<string>
     */
    private const MEDIA_HOSTS = [
        'youtube.com', 'youtu.be', 'ytimg.com', 'tiktok.com', 'vm.tiktok.com', 'douyin.com',
        'facebook.com', 'fb.watch', 'fb.com', 'instagram.com', 'instagr.am', 'x.com',
        'twitter.com', 'vimeo.com', 'dailymotion.com', 'soundcloud.com',
    ];

    /**
     * @return array{key: string, en: string, my: string}
     */
    public static function of(string $url, string $contentType = ''): array
    {
        return self::get(self::keyOf($url, $contentType));
    }

    /**
     * A stored row: the extension the resolver wrote wins outright, because the
     * container it chose is a fact about the file, not a guess about the link.
     */
    public static function keyOfStored(string $url, string $extension = '', string $contentType = ''): string
    {
        $extension = strtolower(ltrim($extension, '.'));

        if ($extension !== '') {
            return self::fromExtension($extension);
        }

        return self::keyOf($url, $contentType);
    }

    public static function keyOf(string $url, string $contentType = ''): string
    {
        $extension = Uris::extensionOfUrl($url);

        if ($extension !== '') {
            return self::fromExtension($extension);
        }

        $type = strtolower(strtok(trim($contentType), ';') ?: '');

        if ($type !== '' && $type !== 'application/octet-stream') {
            $fromType = self::fromContentType($type);

            if ($fromType !== '') {
                return $fromType;
            }
        }

        return self::looksLikeMediaSite($url) ? 'video' : 'file';
    }

    /**
     * @return array{key: string, en: string, my: string}
     */
    public static function get(string $key): array
    {
        $entry = self::KINDS[$key] ?? self::KINDS['file'];

        return ['key' => isset(self::KINDS[$key]) ? $key : 'file', 'en' => $entry['en'], 'my' => $entry['my']];
    }

    public static function label(string $key, string $language = 'en'): string
    {
        $entry = self::get($key);

        return $language === 'my' ? $entry['my'] : $entry['en'];
    }

    /**
     * @return list<string>
     */
    public static function keys(): array
    {
        return array_keys(self::KINDS);
    }

    private static function fromExtension(string $extension): string
    {
        return match (true) {
            in_array($extension, self::VIDEO_EXTENSIONS, true) => 'video',
            in_array($extension, self::AUDIO_EXTENSIONS, true) => 'audio',
            in_array($extension, self::IMAGE_EXTENSIONS, true) => 'image',
            in_array($extension, self::ARCHIVE_EXTENSIONS, true) => 'archive',
            $extension === 'pdf' => 'pdf',
            in_array($extension, self::DOC_EXTENSIONS, true) => 'doc',
            default => 'file',
        };
    }

    private static function fromContentType(string $type): string
    {
        return match (true) {
            str_starts_with($type, 'video/') => 'video',
            str_starts_with($type, 'audio/') => 'audio',
            str_starts_with($type, 'image/') => 'image',
            $type === 'application/pdf' => 'pdf',
            $type === 'application/epub+zip' => 'doc',
            in_array($type, [
                'application/zip', 'application/x-zip-compressed', 'application/x-7z-compressed',
                'application/x-rar-compressed', 'application/x-tar', 'application/gzip',
                'application/x-bzip2', 'application/x-iso9660-image',
                'application/vnd.android.package-archive', 'application/x-apple-diskimage',
            ], true) => 'archive',
            in_array($type, [
                'application/msword', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                'application/vnd.ms-excel', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'application/vnd.ms-powerpoint', 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
                'text/plain', 'text/csv', 'text/rtf', 'application/rtf',
            ], true) => 'doc',
            default => '',
        };
    }

    private static function looksLikeMediaSite(string $url): bool
    {
        $host = Uris::hostOf($url);

        if ($host === '') {
            return false;
        }

        foreach (self::MEDIA_HOSTS as $domain) {
            if ($host === $domain || str_ends_with($host, '.'.$domain)) {
                return true;
            }
        }

        return false;
    }
}
