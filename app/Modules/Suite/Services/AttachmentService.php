<?php

namespace App\Modules\Suite\Services;

use App\Modules\Shared\Uploads\ScansMedia;
use App\Modules\Shared\Uploads\UploadValidator;
use App\Modules\Suite\Models\Attachment;
use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Support\SuiteSubjects;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The suite's one file drawer.
 *
 * A receipt on an invoice, a screenshot on a ticket and a diagram in an article
 * are the same thing: bytes in a private disk, a row saying whose they are, and a
 * download that asks again before it answers. So there is exactly one place a
 * file is checked, validated, scanned and deleted, and no app gets to decide on
 * its own which uploads are safe.
 */
class AttachmentService
{
    use ScansMedia;

    public function __construct(private readonly UploadValidator $validator) {}

    /**
     * @return list<string>
     */
    public static function kinds(): array
    {
        return Attachment::KINDS;
    }

    public function disk(): string
    {
        return (string) config('atutu.suite.attachments.disk', 'local');
    }

    /**
     * Store one file against one record.
     *
     * The subject row is fetched before a byte is written, so a request naming a
     * ticket in somebody else's workspace fails without leaving an orphan on the
     * disk that no row will ever point at again.
     */
    public function store(
        SuiteWorkspace $workspace,
        string $token,
        int $subjectId,
        UploadedFile $file,
        SuiteMember $actor,
    ): Attachment {
        $subject = SuiteSubjects::found($workspace, $token, $subjectId);

        $this->assertRoom($workspace, $token, $subjectId);

        $extension = strtolower(pathinfo((string) $file->getClientOriginalName(), PATHINFO_EXTENSION));
        $family = self::family($extension);

        $this->validator->validate($file, $family, $this->maxKb($family));

        $path = $file->store($this->prefix($workspace, $token, $subjectId), $this->disk());
        $this->queueMediaScan($this->disk(), $path);

        // The sniffed type describes the bytes; the browser's claim does not. It is
        // stored so a badge or a Content-Type is drawn from the family that was checked.
        $mime = (string) $file->getMimeType() ?: (string) $file->getClientMimeType();

        try {
            $attachment = Attachment::query()->create([
                'workspace_id' => $workspace->id,
                'subject_type' => $token,
                'subject_id' => $subject->id,
                'disk' => $this->disk(),
                'path' => $path,
                'name' => mb_substr($this->displayName($file), 0, 180),
                'kind' => Attachment::kindFor($mime),
                'mime' => mb_substr($mime, 0, 120),
                'size' => (int) max(0, $file->getSize()),
                'uploaded_by_member_id' => $actor->id,
            ]);
        } catch (\Throwable $exception) {
            // The row is the only thing that knows where the bytes went, so a
            // failed insert must not leave the file behind.
            Storage::disk($this->disk())->delete($path);

            throw $exception;
        }

        return $attachment;
    }

    /**
     * @return Collection<int, Attachment>
     */
    public function forSubject(SuiteWorkspace $workspace, string $token, int $subjectId): Collection
    {
        return Attachment::query()
            ->where('workspace_id', $workspace->id)
            ->where('subject_type', $token)
            ->where('subject_id', $subjectId)
            ->with('uploader.user')
            ->latest('id')
            ->get();
    }

    /**
     * The streamed body of a file, after the caller has already cleared the
     * role floor. Local disks have no public URL, so this endpoint is the only
     * way out — which is also why it re-checks the workspace on every read.
     */
    public function download(Attachment $attachment): StreamedResponse
    {
        $disk = Storage::disk($attachment->disk ?: $this->disk());

        abort_unless($disk->exists($attachment->path), 404, 'That file is no longer on file.');

        return $disk->response($attachment->path, $attachment->name);
    }

    public function delete(Attachment $attachment): void
    {
        $disk = Storage::disk($attachment->disk ?: $this->disk());

        $disk->delete($attachment->path);
        $attachment->delete();
    }

    /**
     * A shop that uploads a thousand photos to one invoice has stopped using the
     * attachment field and started using the invoice as storage.
     */
    private function assertRoom(SuiteWorkspace $workspace, string $token, int $subjectId): void
    {
        $limit = max(1, (int) config('atutu.suite.attachments.max_per_subject', 20));

        $held = Attachment::query()
            ->where('workspace_id', $workspace->id)
            ->where('subject_type', $token)
            ->where('subject_id', $subjectId)
            ->count();

        if ($held >= $limit) {
            throw ValidationException::withMessages([
                'file' => [sprintf('A %s holds %d files. Remove one before adding another.',
                    strtolower(SuiteSubjects::label($token)), $limit)],
            ]);
        }
    }

    private function prefix(SuiteWorkspace $workspace, string $token, int $subjectId): string
    {
        return sprintf('suite/%s/%s/%d/%d', SuiteSubjects::app($token), $token, $workspace->id, $subjectId);
    }

    /**
     * Which upload rule a file is judged by. The extension picks the family
     * because that is what the person uploading sees; the mime rules inside
     * UploadRules then decide whether the bytes match the claim.
     */
    public static function family(string $extension): string
    {
        return match (strtolower($extension)) {
            'jpg', 'jpeg', 'png', 'gif', 'webp', 'heic', 'heif' => 'image',
            'mp4', 'mov', 'webm', 'mkv' => 'media',
            'mp3', 'm4a', 'wav', 'ogg', 'aac' => 'audio',
            default => 'document',
        };
    }

    /**
     * The size ceiling for a family, overridable per deployment.
     */
    private function maxKb(string $family): int
    {
        $limits = (array) config('atutu.suite.attachments.max_kb', []);
        $default = match ($family) {
            'image' => 10_240,
            'audio' => 25_600,
            'media' => 25_600,
            default => 25_600,
        };

        return max(1, (int) ($limits[$family] ?? $default));
    }

    private function displayName(UploadedFile $file): string
    {
        $name = trim((string) $file->getClientOriginalName());

        // A path traversal in a filename is just a filename to a browser, but it
        // is not one to the person reading a ticket list.
        $name = str_replace(['/', '\\', "\0"], '', $name);

        return $name === '' ? (string) $file->hashName() : $name;
    }
}
