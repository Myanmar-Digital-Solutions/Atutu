<?php

namespace App\Modules\Integrations\Push;

use Minishlink\WebPush\VAPID;

/**
 * VAPID credentials for browser push, stored as two files under the configured
 * keys path. A tab that is open already hears about new activity over the
 * realtime socket, so every reader treats a missing pair as "push is off"
 * instead of an error.
 */
class VapidKeys
{
    private const PUBLIC_FILE = 'public.key';

    private const PRIVATE_FILE = 'private.key';

    /**
     * @return array{subject: string, publicKey: string, privateKey: string}|null
     */
    public static function credentials(): ?array
    {
        $publicKey = self::read(self::PUBLIC_FILE);
        $privateKey = self::read(self::PRIVATE_FILE);

        if ($publicKey === null || $privateKey === null) {
            return null;
        }

        return [
            'subject' => 'mailto:'.config('mail.from.address', 'support@atutu.app'),
            'publicKey' => $publicKey,
            'privateKey' => $privateKey,
        ];
    }

    public static function publicKey(): ?string
    {
        return self::read(self::PUBLIC_FILE);
    }

    /**
     * @return array{publicKey: string, privateKey: string}
     */
    public static function generate(): array
    {
        $keys = VAPID::createVapidKeys();

        self::write(self::PUBLIC_FILE, $keys['publicKey']);
        self::write(self::PRIVATE_FILE, $keys['privateKey']);

        return $keys;
    }

    private static function path(string $file): string
    {
        return rtrim((string) config('services.push.web.keys_path'), '/\\').DIRECTORY_SEPARATOR.$file;
    }

    private static function read(string $file): ?string
    {
        $path = self::path($file);

        if (! is_readable($path)) {
            return null;
        }

        $value = trim((string) file_get_contents($path));

        return $value === '' ? null : $value;
    }

    private static function write(string $file, string $value): void
    {
        $directory = rtrim((string) config('services.push.web.keys_path'), '/\\');

        if (! is_dir($directory) && ! mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new \RuntimeException('The web push keys directory could not be created at '.$directory);
        }

        $path = $directory.DIRECTORY_SEPARATOR.$file;
        file_put_contents($path, $value);
        @chmod($path, 0600);
    }
}
