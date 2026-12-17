<?php

declare(strict_types=1);

namespace App\Modules\GrabIT\Services;

use App\Modules\GrabIT\Contracts\ResolvedLink;
use App\Modules\GrabIT\Exceptions\GrabFailed;
use App\Modules\GrabIT\Models\GrabitGrab;
use App\Modules\GrabIT\Models\GrabitLink;
use App\Modules\GrabIT\Models\GrabitPref;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Users\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

/*
 * The queue as a member meets it: what may start, what is waiting, and what each
 * button on a row actually does to the file.
 *
 * Two rules run through this class. The first is that a preference is a wish and
 * the platform's cap is a wall — every number a client sends is squeezed against
 * `GrabitSettings` before it reaches a row, so a member cannot grant themselves
 * twelve connections by asking for them. The second is that a queue row is a
 * promise about bytes: it carries the size the site named and the cap the engine
 * may write, and the engine never learns about a file the API has not already
 * agreed to hold.
 *
 * A row is created from a fresh resolve rather than from the stored link, because
 * the choice of size happens after the inspect and the address a site hands out is
 * good for minutes. That is also why a playlist becomes one row per entry: a queue
 * row is a single file, and a list is a member's way of asking for several.
 */
final class GrabQueue
{
    public const MAX_PRIORITY = 5;

    public function __construct(
        private readonly LinkResolver $links,
        private readonly GrabitSettings $settings,
        private readonly GrabitFiles $files,
        private readonly NotificationService $notifications,
    ) {}

    /**
     * Put a paste into the queue. A second tap on the same file does not add a
     * second transfer — it returns the row that is already waiting.
     *
     * @param  array<string, mixed>  $choice
     * @return list<GrabitGrab>
     */
    public function start(User $user, GrabitLink $link, array $choice = []): array
    {
        $userId = (int) $user->getKey();
        $pref = GrabitPref::for($userId);
        $mode = $this->modeOf($choice);
        $quality = $this->qualityOf($choice, $pref, $mode);

        if ($link->kind === ResolvedLink::KIND_PLAYLIST) {
            return $this->startEntries($userId, $link, $choice, $quality, $mode, $pref);
        }

        return [$this->enqueue($userId, $link, $quality, $mode, $pref, $this->slicesOf($choice, $pref), $this->priorityOf($choice))];
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function paginate(User $user, array $filters = [], int $perPage = 20): LengthAwarePaginator
    {
        return $this->query((int) $user->getKey(), $filters)
            ->with('link:id,thumbnail_path,thumbnail_token,file_ext')
            ->paginate(max(1, min(50, $perPage)))
            ->withQueryString();
    }

    /**
     * The header line: what is running, what is kept, what the allowance has left.
     *
     * @return array<string, mixed>
     */
    public function stats(User|int $user): array
    {
        $userId = $user instanceof User ? (int) $user->getKey() : $user;
        $limits = $this->settings->limits($userId);
        $usage = $this->settings->usage($userId);
        $footprint = $this->settings->footprint($userId);
        $pref = GrabitPref::for($userId);

        return [
            'running' => $footprint['active'],
            'kept' => $footprint['kept'],
            'kept_bytes' => $footprint['kept_bytes'],
            'jobs_today' => $usage['jobs'],
            'bytes_this_month' => $usage['bytes'],
            'allowance' => [
                'active' => $limits['active_jobs'],
                'daily_jobs' => $limits['daily_jobs'],
                'monthly_bytes' => $limits['monthly_bytes'],
                'max_file_bytes' => $limits['max_file_bytes'],
                'retention_days' => $limits['retention_days'],
            ],
            'folder' => $pref->folderHint(),
            'slices' => $pref->slicesAllowed(),
        ];
    }

    /**
     * Stop a transfer and keep what arrived. A working row is left for the pump to
     * notice — it holds the file open and is the one that can delete it.
     */
    public function cancel(GrabitGrab $grab): bool
    {
        $was = (string) $grab->status;

        $stopped = GrabitGrab::query()
            ->where('id', (int) $grab->id)
            ->whereIn('status', GrabitGrab::LIVE_STATUSES)
            ->update([
                'status' => GrabitGrab::STATUS_CANCELED,
                'wait_code' => null,
                'wait_until' => null,
                'error_code' => 'canceled',
                'error' => 'Canceled by you.',
                'hint' => null,
                'finished_at' => now(),
                'updated_at' => now(),
            ]) === 1;

        if (! $stopped) {
            return false;
        }

        $grab->forceFill(['status' => GrabitGrab::STATUS_CANCELED])->save();

        if ($was !== GrabitGrab::STATUS_WORKING) {
            $this->files->delete((string) $grab->part_path);
            $grab->forceFill(['part_path' => null, 'bytes_done' => 0, 'progress' => 0])->save();
        }

        return true;
    }

    /**
     * Start the file over. A retry is clean rather than resumed because the copy a
     * member is retrying is usually the one that failed to finish, and its holes are
     * not worth trusting again.
     */
    public function retry(GrabitGrab $grab): GrabitGrab
    {
        if (! in_array((string) $grab->status, [GrabitGrab::STATUS_FAILED, GrabitGrab::STATUS_CANCELED], true)) {
            throw ValidationException::withMessages([
                'grab' => ['Only a download that stopped can be started again.'],
            ]);
        }

        $this->files->delete((string) $grab->part_path);

        $grab->forceFill([
            'status' => GrabitGrab::STATUS_QUEUED,
            'part_path' => $this->files->partPath((int) $grab->user_id, (int) $grab->id),
            'path' => null,
            'bytes_done' => 0,
            'progress' => 0,
            'speed_bps' => 0,
            'eta_seconds' => null,
            'attempts' => 0,
            'error' => null,
            'error_code' => null,
            'hint' => null,
            'wait_code' => null,
            'wait_until' => null,
            'finished_at' => null,
            'purged_at' => null,
            'expires_at' => null,
            // Nothing the site said a week ago is worth trusting: an address that
            // has to be asked for again makes the engine ask before it writes.
            'resolved_at' => null,
            'stream_url' => null,
            'heartbeat_at' => now(),
        ])->save();

        return $grab;
    }

    /**
     * Throw the copy away and keep the record, so the history still explains what
     * was downloaded and when.
     */
    public function purge(GrabitGrab $grab): bool
    {
        if ((string) $grab->status !== GrabitGrab::STATUS_DONE) {
            return false;
        }

        $this->files->delete((string) $grab->path);

        $grab->forceFill([
            'status' => GrabitGrab::STATUS_PURGED,
            'purged_at' => now(),
            'expires_at' => null,
        ])->save();

        return true;
    }

    public function remove(GrabitGrab $grab): void
    {
        $this->files->delete((string) $grab->path);
        $this->files->delete((string) $grab->part_path);
        $grab->delete();
    }

    /**
     * Throw a paste and everything made from it away.
     *
     * A row still being written is the one thing that cannot be deleted here: the
     * pump holds an open handle on it, and pulling the record out from under a
     * running transfer would leave a part file nothing can account for.
     */
    public function discardLink(GrabitLink $link): void
    {
        $grabs = GrabitGrab::query()->where('link_id', (int) $link->id)->get();

        if ($grabs->contains(fn (GrabitGrab $grab): bool => (string) $grab->status === GrabitGrab::STATUS_WORKING)) {
            throw ValidationException::withMessages([
                'link' => ['A download from this link is still running. Cancel it first.'],
            ]);
        }

        foreach ($grabs as $grab) {
            $this->remove($grab);
        }

        $this->files->delete((string) $link->thumbnail_path);
        $link->delete();
    }

    /**
     * A short-lived address for the member's own copy. Nothing about the file is
     * public: the link carries a signature and dies within the ttl.
     */
    public function downloadUrl(?GrabitGrab $grab): ?string
    {
        $path = (string) ($grab?->path ?? '');

        if ($path === '' || ! $this->files->exists($path)) {
            return null;
        }

        $expiresAt = now()->addSeconds(max(60, (int) config('grabit.download_ttl_seconds', 900)));

        try {
            return $this->files->disk()->temporaryUrl($path, $expiresAt);
        } catch (\Throwable) {
            // A local disk cannot mint a presigned address, so the member's own
            // API door is the download URL: same token they already hold.
            return '/api/v1/grabit/grabs/'.(int) $grab->id.'/file';
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function payload(GrabitGrab $grab): array
    {
        $link = $grab->relationLoaded('link') ? $grab->getRelation('link') : null;

        return [
            'id' => (int) $grab->id,
            'link_id' => $grab->link_id === null ? null : (int) $grab->link_id,
            'title' => (string) $grab->title,
            'filename' => (string) $grab->filename,
            'kind' => $grab->kindKey(),
            'mode' => (string) $grab->mode,
            'site' => (string) $grab->site,
            'quality' => (string) $grab->quality,
            'container' => (string) $grab->container,
            'slices' => (int) $grab->slices,
            'priority' => (int) $grab->priority,
            'status' => (string) $grab->status,
            'state' => $grab->statusLabel(),
            'tone' => $grab->tone(),
            'active' => $grab->isActive(),
            'bytes_done' => (int) $grab->bytes_done,
            'bytes_total' => (int) $grab->bytes_total,
            'bytes_left' => $grab->bytesLeft(),
            'progress' => (float) $grab->progress,
            'speed_bps' => (int) $grab->speed_bps,
            'eta_seconds' => $grab->eta_seconds === null ? null : (int) $grab->eta_seconds,
            'max_bytes' => (int) $grab->max_bytes,
            'attempts' => (int) $grab->attempts,
            'error' => $grab->error === null ? null : [
                'code' => (string) $grab->error_code,
                'message' => (string) $grab->error,
                'hint' => (string) ($grab->hint ?? ''),
            ],
            'thumbnail' => $link instanceof GrabitLink ? $link->thumbnailRef() : null,
            'file_exists' => (string) $grab->status === GrabitGrab::STATUS_DONE && $this->files->exists((string) $grab->path),
            'created_at' => $grab->created_at?->toIso8601String(),
            'started_at' => $grab->started_at?->toIso8601String(),
            'finished_at' => $grab->finished_at?->toIso8601String(),
            'expires_at' => $grab->expires_at?->toIso8601String(),
        ];
    }

    // ── the row ─────────────────────────────────────────────────────────────

    /**
     * @param  array<string, mixed>|null  $entry
     */
    private function enqueue(
        int $userId,
        GrabitLink $link,
        string $quality,
        string $mode,
        GrabitPref $pref,
        int $slices,
        int $priority,
        ?array $entry = null,
    ): GrabitGrab {
        $waiting = $this->waiting($userId, $link, $mode, $quality, $entry);

        if ($waiting !== null) {
            return $waiting;
        }

        $limits = $this->settings->limits($userId);
        $this->assertRoom($userId, $limits, $pref, 0);

        $resolved = $entry === null
            ? $this->links->choice($link, $quality, $mode)
            : $this->links->entry($link, (string) ($entry['url'] ?? ''), $quality, $mode);

        $this->assertRoom($userId, $limits, $pref, $resolved->estimatedBytes());

        $columns = $resolved->grabColumns($quality);

        if ($entry !== null && trim((string) ($entry['title'] ?? '')) !== '') {
            $columns['title'] = mb_substr((string) $entry['title'], 0, 255);
        }

        $grab = new GrabitGrab($columns + [
            'user_id' => $userId,
            'link_id' => (int) $link->id,
            'mode' => $mode,
            'kind' => $resolved->kind,
            'disk' => $this->files->diskName(),
            'slices' => $slices,
            'priority' => $priority,
            'status' => GrabitGrab::STATUS_QUEUED,
            'progress' => 0,
            'bytes_done' => 0,
            'attempts' => 0,
        ]);

        $grab->save();
        $grab->forceFill(['part_path' => $this->files->partPath($userId, (int) $grab->id)])->save();

        $link->forceFill(['status' => GrabitLink::STATUS_QUEUED, 'queued_at' => now()])->save();

        $this->announceQueued($grab, $pref, $resolved);

        return $grab;
    }

    /**
     * A playlist is not one file, so a member who picks five entries gets five rows.
     * The list is capped by config and the entries the paste actually recorded.
     *
     * @param  array<string,mixed>  $choice
     * @return list<GrabitGrab>
     */
    private function startEntries(
        int $userId,
        GrabitLink $link,
        array $choice,
        string $quality,
        string $mode,
        GrabitPref $pref,
    ): array {
        $meta = is_array($link->meta) ? $link->meta : [];
        $list = array_values(array_filter(
            is_array($meta['entry_list'] ?? null) ? $meta['entry_list'] : [],
            static fn ($row): bool => is_array($row) && trim((string) ($row['url'] ?? '')) !== '',
        ));

        $wanted = array_map('intval', array_filter(
            (array) ($choice['entries'] ?? []),
            static fn ($value): bool => is_numeric($value),
        ));

        $ceiling = max(1, (int) config('grabit.sources.max_playlist_entries', 200));
        $slices = $this->slicesOf($choice, $pref);
        $priority = $this->priorityOf($choice);
        $rows = [];

        foreach ($list as $index => $entry) {
            $position = (int) ($entry['index'] ?? $index + 1);

            if ($wanted !== [] && ! in_array($position, $wanted, true)) {
                continue;
            }

            if (count($rows) >= $ceiling) {
                break;
            }

            $rows[] = $this->enqueue($userId, $link, $quality, $mode, $pref, $slices, $priority, $entry);
        }

        if ($rows === []) {
            throw ValidationException::withMessages([
                'entries' => ['None of those entries can be grabbed — re-read the playlist and choose again.'],
            ]);
        }

        return $rows;
    }

    /**
     * The row this member already has waiting for this exact file.
     *
     * @param  array<string, mixed>|null  $entry
     */
    private function waiting(int $userId, GrabitLink $link, string $mode, string $quality, ?array $entry): ?GrabitGrab
    {
        return GrabitGrab::query()
            ->where('user_id', $userId)
            ->where('link_id', (int) $link->id)
            ->where('mode', $mode)
            ->where(function (Builder $query) use ($quality): void {
                if ($quality === '') {
                    $query->whereNull('format_id')->orWhere('format_id', '');

                    return;
                }

                $query->where('format_id', $quality);
            })
            ->when($entry !== null, static function (Builder $query) use ($entry): void {
                $query->where('source_url', mb_substr((string) ($entry['url'] ?? ''), 0, 1024));
            })
            ->active()
            ->orderByDesc('id')
            ->first();
    }

    /**
     * The three walls: files in flight, files today, bytes this month. A zero from
     * config means the platform set no ceiling there.
     *
     * @param  array<string, int>  $limits
     */
    private function assertRoom(int $userId, array $limits, GrabitPref $pref, int $bytes): void
    {
        $running = GrabitGrab::query()->where('user_id', $userId)->active()->count();
        $allowed = $pref->concurrentAllowed();

        if ($allowed > 0 && $running >= $allowed) {
            throw GrabFailed::quota(
                "You already have {$running} downloads in the queue.",
                'Cancel one, or wait for a file to finish.',
            );
        }

        $usage = $this->settings->usage($userId);

        if ($limits['daily_jobs'] > 0 && $usage['jobs'] >= $limits['daily_jobs']) {
            throw GrabFailed::quota(
                'That is every download Atutu allows in a day.',
                'The count starts again tomorrow.',
            );
        }

        if ($bytes <= 0 || $limits['monthly_bytes'] <= 0) {
            return;
        }

        if ($limits['monthly_bytes'] < $usage['bytes'] + $bytes) {
            throw GrabFailed::quota(
                'This file would go over your download allowance for the month.',
                sprintf('%s GB of %s GB is left before the month turns.',
                    number_format(max(0, $limits['monthly_bytes'] - $usage['bytes']) / 1073741824, 1),
                    number_format($limits['monthly_bytes'] / 1073741824, 1),
                ),
            );
        }
    }

    private function announceQueued(GrabitGrab $grab, GrabitPref $pref, ResolvedLink $resolved): void
    {
        if (! (bool) $pref->notify_queued) {
            return;
        }

        $this->notifications->notify(
            (int) $grab->user_id,
            'grabit.queued',
            mb_substr('Queued: '.($grab->title !== '' ? $grab->title : $grab->filename), 0, 160),
            $resolved->estimatedBytes() > 0
                ? sprintf('%s MB will be saved to Atutu.', number_format($resolved->estimatedBytes() / 1048576, 1))
                : 'Atutu will tell you when it is on your device.',
            ['grabit_id' => (int) $grab->id],
            'grabit-'.$grab->id.'-queued',
        );
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function query(int $userId, array $filters): Builder
    {
        $status = trim((string) ($filters['status'] ?? ''));
        $kind = trim((string) ($filters['kind'] ?? ''));
        $search = trim((string) ($filters['q'] ?? ''));

        return GrabitGrab::query()
            ->ownedBy($userId)
            ->when($status === 'active', static fn (Builder $q): Builder => $q->active())
            ->when($status === 'finished', static fn (Builder $q): Builder => $q->finished())
            ->when($status !== '' && ! in_array($status, ['active', 'finished'], true),
                static fn (Builder $q): Builder => $q->where('status', $status))
            ->when($kind !== '', static fn (Builder $q): Builder => $q->where('kind', $kind))
            ->when($search !== '', static function (Builder $q) use ($search): void {
                $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $search).'%';
                $q->where(fn (Builder $i) => $i->where('title', 'like', $like)->orWhere('filename', 'like', $like));
            })
            ->orderByDesc('priority')
            ->orderByDesc('id');
    }

    /**
     * @param  array<string, mixed>  $choice
     */
    private function modeOf(array $choice): string
    {
        $mode = strtolower(trim((string) ($choice['mode'] ?? '')));

        if ($mode === 'audio' || strtolower(trim((string) ($choice['quality'] ?? ''))) === 'audio') {
            return 'audio';
        }

        return 'file';
    }

    /**
     * @param  array<string, mixed>  $choice
     */
    private function qualityOf(array $choice, GrabitPref $pref, string $mode): string
    {
        if ($mode === 'audio') {
            return 'audio';
        }

        $quality = strtolower(trim((string) ($choice['quality'] ?? '')));

        return in_array($quality, GrabitPref::QUALITIES, true)
            ? $quality
            : (string) ($pref->default_quality ?: 'best');
    }

    /**
     * @param  array<string, mixed>  $choice
     */
    private function slicesOf(array $choice, GrabitPref $pref): int
    {
        $asked = (int) ($choice['slices'] ?? 0);

        return $asked > 0
            ? max(1, min($asked, $pref->slicesAllowed()))
            : $pref->slicesAllowed();
    }

    /**
     * @param  array<string, mixed>  $choice
     */
    private function priorityOf(array $choice): int
    {
        return max(0, min(self::MAX_PRIORITY, (int) ($choice['priority'] ?? 0)));
    }
}
