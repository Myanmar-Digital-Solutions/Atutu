<?php

namespace App\Modules\Cloud\Services;

use App\Modules\Cloud\Models\CloudFile;
use App\Modules\Cloud\Models\CloudFolder;
use App\Modules\Cloud\Support\CloudOrigins;
use App\Modules\Cloud\Support\CloudStorage;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * The locker's front door: what goes in, what comes out, and what a member may do to it.
 *
 * Two rules run through every method here. A file is only ever reached through a row
 * that belongs to the requester — the path is never trusted from a client, and a saved
 * copy is a real second copy rather than a pointer, so deleting the message it came from
 * leaves the locker untouched. And every write that lands is metered from the bytes the
 * disk reports back, not from the size the request claimed.
 */
class CloudFileService
{
    public function __construct(
        private readonly CloudQuotaService $quota,
        private readonly CloudMeterService $meter,
        private readonly CloudStorage $storage,
    ) {}

    /*
     * ------------------------------------------------------------------ folders
     */

    /**
     * @return list<array<string, mixed>>
     */
    public function folderTree(User $user): array
    {
        if (! $this->hasFolders()) {
            return [];
        }

        $counts = CloudFile::query()
            ->where('user_id', $user->id)
            ->whereIn('status', CloudFile::COUNTED_STATUSES)
            ->whereNotNull('folder_id')
            ->selectRaw('folder_id, count(*) as files, coalesce(sum(bytes), 0) as bytes')
            ->groupBy('folder_id')
            ->get()
            ->keyBy('folder_id');

        return CloudFolder::query()
            ->where('user_id', $user->id)
            ->where('is_active', true)
            ->orderBy('name')
            ->get()
            ->map(function (CloudFolder $folder) use ($counts): array {
                $row = $counts->get($folder->id);

                return [
                    'id' => (int) $folder->id,
                    'name' => $folder->name,
                    'parent_id' => $folder->parent_id === null ? null : (int) $folder->parent_id,
                    'files' => (int) ($row->files ?? 0),
                    'bytes' => (int) ($row->bytes ?? 0),
                ];
            })
            ->all();
    }

    public function createFolder(User $user, string $name, ?int $parentId = null): CloudFolder
    {
        $parent = $this->resolveFolder($user, $parentId);

        return $this->uniqueFolder($user, $this->cleanName($name, 'Folder'), $parent?->id);
    }

    public function renameFolder(User $user, CloudFolder $folder, string $name): CloudFolder
    {
        $this->assertFolderOwner($user, $folder);

        $folder = $this->uniqueFolder($user, $this->cleanName($name, 'Folder'), $folder->parent_id, $folder);

        return $folder;
    }

    /**
     * A folder may not be moved inside itself or inside anything it contains, which is
     * the one way a locker could stop being listable at all.
     */
    public function moveFolder(User $user, CloudFolder $folder, ?int $parentId): CloudFolder
    {
        $this->assertFolderOwner($user, $folder);
        $parent = $this->resolveFolder($user, $parentId);

        if ($parent !== null) {
            $cursor = $parent;
            $seen = [];

            while ($cursor !== null) {
                if ((int) $cursor->id === (int) $folder->id) {
                    throw ValidationException::withMessages([
                        'parent_id' => ['A folder cannot be moved inside itself.'],
                    ]);
                }

                $seen[(int) $cursor->id] = true;
                $cursor = $cursor->parent_id !== null && ! isset($seen[(int) $cursor->parent_id])
                    ? CloudFolder::query()->whereKey($cursor->parent_id)->first()
                    : null;
            }
        }

        if ($parent !== null && (int) $parent->id === (int) $folder->id) {
            return $folder;
        }

        $folder = $this->uniqueFolder($user, (string) $folder->name, $parent?->id, $folder);

        return $folder;
    }

    /**
     * Deleting a folder takes the directory, not the files. Bytes stay where they were
     * counted, and the rows move up one level, because a member who removes a folder
     * name did not ask to lose a gigabyte.
     *
     * @return array{files: int, folders: int}
     */
    public function deleteFolder(User $user, CloudFolder $folder): array
    {
        $this->assertFolderOwner($user, $folder);

        return DB::transaction(function () use ($user, $folder): array {
            $files = CloudFile::query()
                ->where('user_id', $user->id)
                ->where('folder_id', $folder->id)
                ->update(['folder_id' => $folder->parent_id, 'updated_at' => now()]);

            $children = CloudFolder::query()
                ->where('user_id', $user->id)
                ->where('parent_id', $folder->id)
                ->update(['parent_id' => $folder->parent_id, 'updated_at' => now()]);

            $folder->forceFill(['is_active' => false])->save();

            return ['files' => $files, 'folders' => $children];
        });
    }

    public function folderOrFail(User $user, int $folderId): CloudFolder
    {
        $folder = CloudFolder::query()->whereKey($folderId)->first();

        if ($folder === null || (int) $folder->user_id !== (int) $user->id) {
            abort(404, 'No such folder.');
        }

        return $folder;
    }

    public function fileOrFail(User $user, int $fileId): CloudFile
    {
        $file = CloudFile::query()->whereKey($fileId)->first();

        if ($file === null || (int) $file->user_id !== (int) $user->id) {
            // Another member's file is not a 403: confirming an id exists is itself a
            // leak, and nothing legitimate needs the difference.
            abort(404, 'No such file.');
        }

        return $file;
    }

    /*
     * -------------------------------------------------------------------- writes
     */

    /**
     * A member's own file into their locker, charged by what landed on the disk.
     */
    public function upload(User $user, UploadedFile $file, ?int $folderId = null, ?string $name = null): CloudFile
    {
        $target = $this->resolveFolder($user, $folderId);
        $claimed = (int) $file->getSize();
        $this->quota->assertRoom($user, $claimed > 0 ? $claimed : 1);

        $report = $this->storage->putUpload($file, (int) $user->id);

        try {
            $row = CloudFile::query()->create([
                'user_id' => $user->id,
                'folder_id' => $target?->id,
                'name' => $this->cleanName($name ?: $file->getClientOriginalName(), $report['path']),
                'disk' => $this->storage->diskName(),
                'path' => $report['path'],
                'mime' => $report['mime'],
                'kind' => CloudFile::kindFor($report['mime']),
                'bytes' => $report['bytes'],
                'sha256' => $report['sha256'],
                'source' => CloudFile::SOURCE_UPLOAD,
                'status' => CloudFile::STATUS_ACTIVE,
            ]);
        } catch (\Throwable $exception) {
            // Nothing in the database points at those bytes, so nothing may either.
            $this->storage->delete($report['path']);

            throw $exception;
        }

        $this->meter->refresh($user);

        return $row;
    }

    /**
     * Keep a copy of something the platform already holds — a chat photo, a scan, a
     * recording — as its own locker row with its own bytes.
     *
     * Saving the same thing twice returns the file that is already there instead of
     * charging for it again, because a member who taps "save" twice did not buy twice.
     */
    public function saveSubject(User $user, Model $subject, ?int $folderId = null, ?string $name = null): CloudFile
    {
        $origin = CloudOrigins::describe($subject);

        if ($origin === null) {
            throw ValidationException::withMessages([
                'subject' => ['There is no file on that item to save.'],
            ]);
        }

        if (! CloudOrigins::canAccess($user, $subject)) {
            abort(404, 'No such item.');
        }

        $existing = CloudFile::query()
            ->where('user_id', $user->id)
            ->where('source', $origin['source'])
            ->where('source_type', $origin['type'])
            ->where('source_id', (int) $subject->getKey())
            ->whereIn('status', CloudFile::COUNTED_STATUSES)
            ->orderBy('id')
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        $target = $this->resolveFolder($user, $folderId);
        $size = $this->storage->sizeOf($origin['disk'], $origin['path']) ?? 1;
        $this->quota->assertRoom($user, $size);

        $report = $this->storage->copyFrom($origin['disk'], $origin['path'], (int) $user->id, $origin['mime']);

        try {
            $row = CloudFile::query()->create([
                'user_id' => $user->id,
                'folder_id' => $target?->id,
                'name' => $this->cleanName($name ?: $origin['name'], $report['path']),
                'disk' => $this->storage->diskName(),
                'path' => $report['path'],
                'mime' => $report['mime'],
                'kind' => CloudFile::kindFor($report['mime']),
                'bytes' => $report['bytes'],
                'sha256' => $report['sha256'],
                'source' => $origin['source'],
                'source_type' => $origin['type'],
                'source_id' => (int) $subject->getKey(),
                'status' => CloudFile::STATUS_ACTIVE,
            ]);
        } catch (\Throwable $exception) {
            $this->storage->delete($report['path']);

            throw $exception;
        }

        $this->meter->refresh($user);

        return $row;
    }

    /**
     * Bytes the platform produced for this member, filed as their own copy.
     */
    public function putBytes(User $user, string $bytes, string $name, string $mime, ?int $folderId = null, string $source = CloudFile::SOURCE_UPLOAD): CloudFile
    {
        $target = $this->resolveFolder($user, $folderId);
        $this->quota->assertRoom($user, strlen($bytes));

        $report = $this->storage->putBytes($bytes, (int) $user->id, (string) pathinfo($name, PATHINFO_EXTENSION), $mime);

        $row = CloudFile::query()->create([
            'user_id' => $user->id,
            'folder_id' => $target?->id,
            'name' => $this->cleanName($name, 'file'),
            'disk' => $this->storage->diskName(),
            'path' => $report['path'],
            'mime' => $report['mime'],
            'kind' => CloudFile::kindFor($report['mime']),
            'bytes' => $report['bytes'],
            'sha256' => $report['sha256'],
            'source' => $source,
            'status' => CloudFile::STATUS_ACTIVE,
        ]);

        $this->meter->refresh($user);

        return $row;
    }

    /*
     * -------------------------------------------------------------------- reads
     */

    /**
     * @param  array<string, mixed>  $filters
     * @return LengthAwarePaginator<int, CloudFile>
     */
    public function paginate(User $user, array $filters = []): LengthAwarePaginator
    {
        $status = strtolower(trim((string) ($filters['status'] ?? 'active')));
        $statuses = match ($status) {
            'trash', 'trashed' => [CloudFile::STATUS_TRASHED],
            'locked' => [CloudFile::STATUS_LOCKED],
            'purged' => [CloudFile::STATUS_PURGED],
            'all' => [CloudFile::STATUS_ACTIVE, CloudFile::STATUS_TRASHED, CloudFile::STATUS_LOCKED],
            default => [CloudFile::STATUS_ACTIVE, CloudFile::STATUS_LOCKED],
        };

        $query = CloudFile::query()->where('user_id', $user->id)->whereIn('status', $statuses);

        if (array_key_exists('folder_id', $filters)) {
            // A query string has no null, so clients send the word — and an empty or
            // zero value is the same request as the locker's top level.
            $folderId = strtolower(trim((string) $filters['folder_id']));
            $root = in_array($folderId, ['', '0', 'null', 'none', 'root'], true) || $filters['folder_id'] === null;
            $query->where('folder_id', $root ? null : (int) $folderId);
        }

        foreach (['kind', 'source'] as $key) {
            $value = strtolower(trim((string) ($filters[$key] ?? '')));

            if ($value !== '') {
                $query->where($key, $value);
            }
        }

        if (($filters['is_favorite'] ?? null) !== null && $filters['is_favorite'] !== '') {
            $query->where('is_favorite', filter_var($filters['is_favorite'], FILTER_VALIDATE_BOOLEAN));
        }

        $search = trim((string) ($filters['q'] ?? ''));

        if ($search !== '') {
            $query->where('name', 'like', '%'.Str::limit($search, 80, '').'%');
        }

        [$column, $direction] = match (strtolower(trim((string) ($filters['sort'] ?? 'newest')))) {
            'oldest' => ['created_at', 'asc'],
            'name' => ['name', 'asc'],
            'largest' => ['bytes', 'desc'],
            'smallest' => ['bytes', 'asc'],
            'recent' => ['last_access_at', 'desc'],
            default => ['created_at', 'desc'],
        };

        $query->orderBy($column, $direction)->orderBy('id', $direction);

        $limit = max(1, min(100, (int) ($filters['limit'] ?? config('atutu.cloud.page_limit', 30))));

        return $query->paginate($limit)->withQueryString();
    }

    /**
     * What the locker looks like from the inside: totals per tab, plus the trash.
     *
     * @return array<string, mixed>
     */
    public function stats(User $user): array
    {
        if (! $this->hasFiles()) {
            return ['total' => 0, 'bytes' => 0, 'kinds' => [], 'trash_bytes' => 0, 'favorite' => 0];
        }

        $kinds = CloudFile::query()
            ->where('user_id', $user->id)
            ->whereIn('status', CloudFile::COUNTED_STATUSES)
            ->selectRaw('kind, count(*) as files, coalesce(sum(bytes), 0) as bytes')
            ->groupBy('kind')
            ->get()
            ->mapWithKeys(fn ($row): array => [(string) $row->kind => [
                'files' => (int) $row->files,
                'bytes' => (int) $row->bytes,
            ]])->all();

        $held = CloudFile::query()->where('user_id', $user->id)->whereIn('status', CloudFile::COUNTED_STATUSES);

        return [
            'total' => (int) (clone $held)->count(),
            'bytes' => (int) (clone $held)->sum('bytes'),
            'kinds' => $kinds,
            'trash_bytes' => (int) CloudFile::query()->where('user_id', $user->id)
                ->where('status', CloudFile::STATUS_TRASHED)->sum('bytes'),
            'favorite' => (int) CloudFile::query()->where('user_id', $user->id)
                ->whereIn('status', CloudFile::COUNTED_STATUSES)->where('is_favorite', true)->count(),
        ];
    }

    /**
     * Stream a locker file, counting the read as it happens.
     *
     * The owner check is on every request rather than once at signing time, so a file
     * that was purged between two taps cannot be served from a URL that used to work.
     */
    public function response(User $user, CloudFile $file, Request $request, bool $download = false): Response
    {
        $this->gate($user, $file);

        if ($file->path === null || $this->storage->size($file->path) === null) {
            $file->forceFill(['status' => CloudFile::STATUS_PURGED, 'purged_at' => now()])->save();
            $this->meter->refresh($user);

            abort(410, 'That file is no longer in your locker.');
        }

        $this->touch($file);

        $minutes = max(1, (int) config('atutu.cloud.url_minutes', 20));

        if (! $download && ($url = $this->storage->url($file->path, $minutes)) !== null) {
            // Let the disk itself answer the byte ranges; a redirect keeps a video
            // seekable without holding a PHP worker for the length of the clip.
            return redirect()->away($url);
        }

        // Both answers carry the name the member gave the file: a download is handed over
        // under it, and a preview stays inline so a player can seek it but still says what
        // it is rather than the storage key behind it.
        return $this->storage->response(
            $file->path,
            basename($file->path),
            ['Content-Disposition' => $this->disposition($download ? 'attachment' : 'inline', $file->name)],
        );
    }

    /**
     * A disposition a header may legally hold whatever script the file is named in.
     *
     * `filename` is the ASCII fallback for a reader that only understands that one, and
     * `filename*` the real name for a reader that understands RFC 5987. Sending a Burmese
     * name raw would put bytes outside the allowed range on the wire.
     */
    private function disposition(string $type, string $name): string
    {
        $ascii = trim((string) preg_replace('/[^\x20-\x7E]+/', '_', $name), " \t.-_");

        if ($ascii === '') {
            $ascii = 'file';
        }

        $header = $type.'; filename="'.addcslashes($ascii, '"\\').'"';

        if ($ascii !== $name) {
            $header .= "; filename*=UTF-8''".rawurlencode($name);
        }

        return $header;
    }

    /*
     * ----------------------------------------------------------------- mutations
     */

    public function rename(User $user, CloudFile $file, string $name): CloudFile
    {
        $this->gate($user, $file, true);

        $file->forceFill(['name' => $this->cleanName($name, $file->name)])->save();

        return $file->refresh();
    }

    public function move(User $user, CloudFile $file, ?int $folderId): CloudFile
    {
        $this->gate($user, $file, true);
        $target = $this->resolveFolder($user, $folderId);

        $file->forceFill(['folder_id' => $target?->id])->save();

        return $file->refresh();
    }

    public function setFavorite(User $user, CloudFile $file, bool $favorite): CloudFile
    {
        $this->assertSame($user, $file);

        $file->forceFill(['is_favorite' => $favorite])->save();

        return $file->refresh();
    }

    /**
     * Throw away a file. Bytes stay until the trash window closes so a mistake is
     * reversible, which is also why trashed bytes still count against the allowance.
     */
    public function trash(User $user, CloudFile $file): CloudFile
    {
        $this->assertSame($user, $file);

        if ($file->status === CloudFile::STATUS_PURGED) {
            abort(410, 'That file is already gone.');
        }

        if ($file->status === CloudFile::STATUS_TRASHED) {
            return $file;
        }

        $file->forceFill([
            'status' => CloudFile::STATUS_TRASHED,
            'trashed_at' => now(),
            'locked_at' => null,
        ])->save();

        return $file->refresh();
    }

    public function restore(User $user, CloudFile $file): CloudFile
    {
        $this->assertSame($user, $file);

        if ($file->status === CloudFile::STATUS_PURGED) {
            throw ValidationException::withMessages([
                'cloud_file_id' => ['Those bytes were removed when your storage lapsed. Save the file again to keep it.'],
            ]);
        }

        if ($file->status !== CloudFile::STATUS_TRASHED) {
            return $file;
        }

        $file->forceFill([
            'status' => CloudFile::STATUS_ACTIVE,
            'trashed_at' => null,
        ])->save();

        return $file->refresh();
    }

    /**
     * Remove a file and its bytes now, without waiting for the trash window.
     */
    public function destroy(User $user, CloudFile $file): CloudFile
    {
        $this->assertSame($user, $file);

        if ($file->status === CloudFile::STATUS_PURGED) {
            return $file;
        }

        if (! $this->release($file)) {
            // The member asked for the space back and the disk would not give it. A `503`
            // says so; marking the row purged would hide a file that is still on the disk,
            // still counted and still readable behind a screen that called it gone.
            abort(503, 'The storage service would not release this file. Nothing was deleted; try again.');
        }

        $file->forceFill(['status' => CloudFile::STATUS_PURGED, 'purged_at' => now(), 'trashed_at' => null])->save();
        $this->meter->refresh($user);
        $this->quota->applyPolicy($user);

        return $file->refresh();
    }

    /**
     * @return array{purged: int, freed: int, stuck: int}
     */
    public function emptyTrash(User $user): array
    {
        if (! $this->hasFiles()) {
            return ['purged' => 0, 'freed' => 0, 'stuck' => 0];
        }

        $freed = 0;
        $purged = 0;
        $stuck = 0;

        CloudFile::query()
            ->where('user_id', $user->id)
            ->where('status', CloudFile::STATUS_TRASHED)
            ->orderBy('id')
            ->chunkById(100, function ($rows) use (&$freed, &$purged, &$stuck): void {
                foreach ($rows as $file) {
                    // Read before the write: a purged row occupies nothing, so counting
                    // afterwards would report an emptied gigabyte as zero bytes back.
                    $bytes = $file->occupies();

                    if (! $this->release($file)) {
                        $stuck++;

                        continue;
                    }

                    $freed += $bytes;
                    $file->forceFill([
                        'status' => CloudFile::STATUS_PURGED,
                        'purged_at' => now(),
                        'trashed_at' => null,
                    ])->save();
                    $purged++;
                }
            });

        $this->meter->refresh($user);
        $this->quota->applyPolicy($user);

        return ['purged' => $purged, 'freed' => $freed, 'stuck' => $stuck];
    }

    /**
     * Take the bytes off the disk and say whether they actually went.
     *
     * A row is only removed once its bytes are gone, so every removal here answers the same
     * way: a disk that refused the delete leaves the file counted and the member's next
     * attempt tries again, rather than a screen reporting space that came back while the
     * bytes still sit on the disk. Bytes already absent count as released — there is nothing
     * left to delete and nothing left to charge for.
     */
    private function release(CloudFile $file): bool
    {
        return $this->storage->size($file->path) === null || $this->storage->delete($file->path);
    }

    /**
     * Take back every byte a locker held for a member who is gone.
     *
     * Every other removal here is a member's own decision, and the policy exists to make
     * one they can reverse. A deleted account has nobody to ask, nobody to notify and
     * nobody who could buy the space back, so the trim pass would only park these bytes
     * on the disk with no route to empty them. The rows stay — they are the only record
     * that the bytes existed — and the folders go with them, because a label for a locker
     * no one can open is not information.
     *
     * @return array{files: int, bytes: int, folders: int, stuck: int}
     */
    public function reclaim(User $user): array
    {
        if (! $this->hasFiles()) {
            return ['files' => 0, 'bytes' => 0, 'folders' => 0, 'stuck' => 0];
        }

        $files = 0;
        $bytes = 0;
        $stuck = 0;

        CloudFile::query()
            ->where('user_id', $user->id)
            ->whereIn('status', CloudFile::COUNTED_STATUSES)
            ->orderBy('id')
            ->chunkById(100, function ($rows) use (&$files, &$bytes, &$stuck): void {
                foreach ($rows as $file) {
                    if (! $this->release($file)) {
                        $stuck++;

                        continue;
                    }

                    $bytes += $file->occupies();
                    $file->forceFill([
                        'status' => CloudFile::STATUS_PURGED,
                        'purged_at' => now(),
                        'trashed_at' => null,
                        'locked_at' => null,
                    ])->save();
                    $files++;
                }
            });

        $folders = $this->hasFolders()
            ? (int) CloudFolder::query()->where('user_id', $user->id)->delete()
            : 0;

        $this->meter->refresh($user);

        return ['files' => $files, 'bytes' => $bytes, 'folders' => $folders, 'stuck' => $stuck];
    }

    /**
     * Read a file and let the policy see it, for a caller that only needs the row.
     */
    public function touch(CloudFile $file): void
    {
        $file->forceFill([
            'access_count' => (int) $file->access_count + 1,
            'last_access_at' => now(),
        ])->save();
    }

    /**
     * Purged bytes are never served, and a locker file is never read through another
     * member's row.
     */
    public function gate(User $user, CloudFile $file, bool $writing = false): void
    {
        $this->assertSame($user, $file);

        if ($file->status === CloudFile::STATUS_PURGED) {
            abort(410, 'Those bytes were removed when your storage lapsed.');
        }

        if ($writing && ! $this->quota->enabled()) {
            throw ValidationException::withMessages([
                'cloud' => ['Cloud storage is switched off on this platform.'],
            ]);
        }
    }

    private function assertSame(User $user, CloudFile $file): void
    {
        if ((int) $file->user_id !== (int) $user->id) {
            abort(404, 'No such file.');
        }
    }

    private function assertFolderOwner(User $user, CloudFolder $folder): void
    {
        if ((int) $folder->user_id !== (int) $user->id) {
            abort(404, 'No such folder.');
        }
    }

    private function resolveFolder(User $user, ?int $folderId): ?CloudFolder
    {
        if ($folderId === null || $folderId <= 0) {
            return null;
        }

        $folder = $this->folderOrFail($user, $folderId);

        if (! $folder->is_active) {
            throw ValidationException::withMessages([
                'folder_id' => ['That folder was removed.'],
            ]);
        }

        return $folder;
    }

    /**
     * One name per folder. A clash is resolved with a counter rather than an error, so a
     * member importing ten "receipt.pdf" files gets ten files instead of a wall.
     */
    private function uniqueFolder(User $user, string $name, ?int $parentId, ?CloudFolder $ignore = null): CloudFolder
    {
        $suffix = '';

        for ($try = 0; $try < 100; $try++) {
            $candidate = $try === 0 ? $name : $name.' ('.($try + 1).')';

            $taken = CloudFolder::query()
                ->where('user_id', $user->id)
                ->where('is_active', true)
                ->where('name', $candidate)
                ->where(fn ($q) => $parentId === null ? $q->whereNull('parent_id') : $q->where('parent_id', $parentId))
                ->when($ignore !== null, fn ($q) => $q->whereKeyNot($ignore->id))
                ->exists();

            if (! $taken) {
                $suffix = $candidate;

                break;
            }
        }

        if ($suffix === '') {
            throw ValidationException::withMessages([
                'name' => ['This folder already holds that name.'],
            ]);
        }

        if ($ignore !== null && $ignore->name !== $suffix) {
            $ignore->forceFill(['name' => $suffix])->save();

            return $ignore->refresh();
        }

        return CloudFolder::query()->create([
            'user_id' => $user->id,
            'name' => $suffix,
            'parent_id' => $parentId,
            'is_active' => true,
        ]);
    }

    /**
     * A stored name is display text, never a path. Slashes and control characters go,
     * and the length stops at the column so a long filename cannot truncate silently.
     */
    private function cleanName(?string $name, string $fallback): string
    {
        $clean = str_replace(['/', '\\', "\0"], ' ', (string) $name);
        $clean = preg_replace('/[\x00-\x1F\x7F]/u', '', $clean) ?? '';
        $clean = trim(preg_replace('/\s+/u', ' ', $clean) ?? '');

        if ($clean === '' || $clean === '.' || $clean === '..') {
            $clean = trim(preg_replace('/[\s\/\\\\\x00-\x1F\x7F]/u', '_', basename($fallback)) ?? '');
        }

        if ($clean === '') {
            $clean = 'file';
        }

        return (string) Str::limit($clean, 180, '');
    }

    private function hasFolders(): bool
    {
        return DB::getSchemaBuilder()->hasTable('cloud_folders');
    }

    private function hasFiles(): bool
    {
        return DB::getSchemaBuilder()->hasTable('cloud_files');
    }
}
