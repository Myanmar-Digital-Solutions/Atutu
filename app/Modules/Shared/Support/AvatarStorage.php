<?php

namespace App\Modules\Shared\Support;

use App\Modules\Shared\Uploads\ScansMedia;
use App\Modules\Users\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class AvatarStorage
{
    use ScansMedia;

    public function store(UploadedFile $file, string $directory = 'avatars'): string
    {
        $path = $file->store($directory, $this->disk());

        $this->queueMediaScan($this->disk(), $path);

        return $path;
    }

    public function delete(?string $stored): void
    {
        $path = $this->path($stored);

        if ($path === null) {
            return;
        }

        Storage::disk($this->disk())->delete($path);
    }

    public function url(?string $stored): ?string
    {
        if ($stored === null || trim($stored) === '') {
            return null;
        }

        // Avatars uploaded before the move to a private disk are still public
        // URLs until the migration rewrites them to relative paths.
        if ($this->isLegacyUrl($stored)) {
            return $stored;
        }

        $disk = Storage::disk($this->disk());

        if (! $disk->exists($stored)) {
            return null;
        }

        try {
            $ttl = max(60, (int) config('atutu.avatars.url_ttl', 21600));

            return $disk->temporaryUrl($stored, now()->addSeconds($ttl));
        } catch (\Throwable) {
            return null;
        }
    }

    public function visibleFor(User $target, ?User $viewer, bool $isSelf = false): ?string
    {
        if (! $isSelf && ! $this->canView($target, $viewer)) {
            return null;
        }

        return $this->url($target->avatar_url);
    }

    public function path(?string $stored): ?string
    {
        if ($stored === null || trim($stored) === '') {
            return null;
        }

        if (Str::startsWith($stored, ['http://', 'https://'])) {
            return Str::contains($stored, '/storage/')
                ? Str::after($stored, '/storage/')
                : null;
        }

        return ltrim($stored, '/');
    }

    public function isLegacyUrl(string $stored): bool
    {
        return Str::startsWith($stored, ['http://', 'https://']);
    }

    private function canView(User $target, ?User $viewer): bool
    {
        return match ($target->profile_photo_visibility) {
            User::PRIVACY_NOBODY => false,
            User::PRIVACY_CONTACTS => $viewer !== null && $target->hasInContacts($viewer->id),
            default => true,
        };
    }

    private function disk(): string
    {
        return (string) config('atutu.avatars.disk', 'local');
    }
}
