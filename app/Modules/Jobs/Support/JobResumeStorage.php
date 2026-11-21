<?php

namespace App\Modules\Jobs\Support;

use App\Modules\Shared\Uploads\ScansMedia;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/**
 * Candidate resumes are private documents. They are stored per member and
 * copied into the application folder when the member applies, so a later
 * resume replacement cannot rewrite an application already on file.
 */
class JobResumeStorage
{
    use ScansMedia;

    public function store(UploadedFile $file, int $userId): string
    {
        $extension = strtolower($file->getClientOriginalExtension() ?: $file->extension() ?: 'pdf');
        $directory = 'job-resumes/'.$userId;
        $name = now()->format('YmdHis').'-'.Str::lower(Str::random(12)).'.'.$extension;

        $this->disk()->putFileAs($directory, $file, $name);

        $path = $directory.'/'.$name;

        $this->queueMediaScan($this->diskName(), $path);

        return $path;
    }

    /**
     * Copy a profile resume into the application folder and return its path.
     */
    public function snapshot(string $path, int $applicationId): ?string
    {
        $disk = $this->disk();

        if (! $disk->exists($path)) {
            return null;
        }

        $target = 'job-applications/'.$applicationId.'/'.basename($path);

        if ($disk->exists($target)) {
            $target = 'job-applications/'.$applicationId.'/'.Str::lower(Str::random(8)).'-'.basename($path);
        }

        return $disk->copy($path, $target) ? $target : null;
    }

    public function exists(string $path): bool
    {
        return $this->disk()->exists($path);
    }

    public function read(string $path): ?string
    {
        $disk = $this->disk();

        return $disk->exists($path) ? (string) $disk->get($path) : null;
    }

    public function mime(string $path): string
    {
        return match (strtolower((string) pathinfo($path, PATHINFO_EXTENSION))) {
            'pdf' => 'application/pdf',
            'doc' => 'application/msword',
            'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            default => 'application/octet-stream',
        };
    }

    public function delete(?string $path): void
    {
        if ($path !== null && trim($path) !== '' && ! Str::startsWith($path, ['http://', 'https://'])) {
            $this->disk()->delete(ltrim($path, '/'));
        }
    }

    /**
     * Resumes are private, so every link has to be time-limited: a signed URL
     * on cloud disks, otherwise the signed route that serves the private local
     * disk. Returns null when neither is configured.
     */
    public function url(?string $path): ?string
    {
        if ($path === null || trim($path) === '' || ! $this->exists($path)) {
            return null;
        }

        $ttl = max(60, (int) config('atutu.jobs.easy_apply.resume_url_ttl', 900));
        $expiresAt = now()->addSeconds($ttl);

        try {
            return $this->disk()->temporaryUrl($path, $expiresAt);
        } catch (\Throwable) {
            // The local driver cannot mint presigned URLs; fall through.
        }

        try {
            return URL::temporarySignedRoute(
                'storage.'.$this->diskName(),
                $expiresAt,
                ['path' => ltrim($path, '/')],
            );
        } catch (\Throwable) {
            return null;
        }
    }

    public function diskName(): string
    {
        return (string) config('atutu.jobs.easy_apply.resume_disk', 'local');
    }

    public function maxKb(): int
    {
        return max(64, (int) config('atutu.jobs.easy_apply.resume_max_kb', 5120));
    }

    private function disk()
    {
        return Storage::disk($this->diskName());
    }
}
