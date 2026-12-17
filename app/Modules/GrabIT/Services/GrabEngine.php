<?php

declare(strict_types=1);

namespace App\Modules\GrabIT\Services;

use App\Modules\GrabIT\Contracts\ByteStream;
use App\Modules\GrabIT\Exceptions\GrabFailed;
use App\Modules\GrabIT\Models\GrabitGrab;
use App\Modules\GrabIT\Models\GrabitLink;
use App\Modules\GrabIT\Models\GrabitPref;
use App\Modules\GrabIT\Sources\Probe;
use App\Modules\GrabIT\Support\SourceRegistry;
use App\Modules\GrabIT\Support\Uris;
use App\Modules\Notifications\Services\NotificationService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/*
 * The pump: bytes from a site into a member's folder.
 *
 * Nothing in this module moves a single byte until this class runs, and its shape
 * is set by one fact — a web request cannot hold a socket open for an hour, and a
 * shared box should not run twelve of them either. So a pass is deliberately
 * short: claim one row, pull for a bounded time and a bounded number of bytes,
 * write what arrived, and hand the row back for the next pass. `bytes_done` plus a
 * Range header is what makes that resumable instead of wasteful, and a heartbeat
 * written while bytes flow is what lets a killed worker be picked up rather than
 * leaving a file stuck at 40% forever.
 *
 * `slices` is honoured as segment boundaries written at their own offsets, which
 * gives a sliced file its seek positions without one connection per slice. A host
 * that answers a ranged request with the whole body is remembered as non-ranging
 * and pulled as one stream from then on — a restart, not a corrupt file.
 */
final class GrabEngine
{
    /** Bytes one fetch asks a host for, and how often the row is refreshed while they arrive. */
    private const CHUNK_BYTES = 262144;

    private const HEARTBEAT_SECONDS = 2.0;

    private const CHECK_SECONDS = 1.0;

    private const SAMPLES_KEPT = 6;

    private const MAX_SLICES = 16;

    public function __construct(
        private readonly ByteStream $stream,
        private readonly GrabitSettings $settings,
        private readonly GrabitFiles $files,
        private readonly SourceRegistry $sources,
        private readonly Probe $probe,
        private readonly NotificationService $notifications,
    ) {}

    /**
     * One pass over the queue: at most `$limit` rows, no member given more than one
     * of them, so a single busy download cannot hold the pump to itself.
     *
     * @return array{worked: int, moved: int, done: int, parked: int, failed: int, rows: list<array<string, mixed>>}
     */
    public function pumpDue(int $limit = 2): array
    {
        $cap = max(1, $limit);
        $picked = [];
        $owners = [];

        foreach ($this->candidates($cap * 12) as $grab) {
            $owner = (int) $grab->user_id;

            if (($owners[$owner] ?? 0) >= 1) {
                continue;
            }

            $owners[$owner] = 1;
            $picked[] = $this->pump($grab);

            if (count($picked) >= $cap) {
                break;
            }
        }

        $tally = static fn (string $status): int => count(array_filter(
            $picked,
            static fn (array $row): bool => ($row['status'] ?? '') === $status,
        ));

        return [
            'worked' => count($picked),
            'moved' => (int) array_sum(array_column($picked, 'moved')),
            'done' => $tally(GrabitGrab::STATUS_DONE),
            'parked' => $tally(GrabitGrab::STATUS_WAITING) + $tally(GrabitGrab::STATUS_QUEUED),
            'failed' => $tally(GrabitGrab::STATUS_FAILED),
            'rows' => $picked,
        ];
    }

    /**
     * Pull for as long as this pass may run.
     *
     * @return array<string, mixed>
     */
    public function pump(GrabitGrab $grab, ?int $budgetSeconds = null, ?int $budgetBytes = null): array
    {
        $limits = $this->settings->limits((int) $grab->user_id);

        if (! $this->claim($grab, $limits['stale_seconds'])) {
            $grab->refresh();

            return $this->outcome($grab, 0, ['claimed' => false]);
        }

        $row = $grab->fresh() ?? $grab;

        try {
            return $this->transfer($row, $limits, $budgetSeconds, $budgetBytes);
        } catch (GrabFailed $exception) {
            return $this->park($row, $exception, $limits);
        } catch (\Throwable $exception) {
            Log::warning('GrabIT pump died.', [
                'id' => (int) $row->id,
                'error' => $exception->getMessage(),
            ]);

            return $this->park($row, GrabFailed::network($exception->getMessage()), $limits);
        }
    }

    /**
     * Everything that has outlived its welcome: a copy whose retention window
     * closed, a row that stopped breathing, a paste nobody finished resolving, and
     * part files no row points at any more.
     *
     * @return array{purged: int, reclaimed_bytes: int, reset: int, links: int, parts: int}
     */
    public function sweep(): array
    {
        $stale = max(120, (int) config('grabit.stale_grab_seconds', 900));
        $reclaimed = 0;

        $expired = GrabitGrab::query()
            ->where('status', GrabitGrab::STATUS_DONE)
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now())
            ->get();

        foreach ($expired as $grab) {
            $this->files->delete((string) $grab->path);
            $reclaimed += (int) $grab->bytes_done;
            $grab->forceFill(['status' => GrabitGrab::STATUS_PURGED, 'purged_at' => now()])->save();
        }

        $reset = GrabitGrab::query()
            ->where('status', GrabitGrab::STATUS_WORKING)
            ->where(function (Builder $query) use ($stale): void {
                $query->whereNull('heartbeat_at')->orWhere('heartbeat_at', '<=', now()->subSeconds($stale));
            })
            ->update([
                'status' => GrabitGrab::STATUS_QUEUED,
                'wait_code' => GrabitGrab::WAIT_HOST,
                'wait_until' => now(),
                'updated_at' => now(),
            ]);

        $links = GrabitLink::query()->stuck($stale)->get();

        foreach ($links as $link) {
            $link->markError(
                'stale',
                'Atutu stopped waiting for that page.',
                'Paste it again and the link will be read from the top.',
            );
        }

        return [
            'purged' => $expired->count(),
            'reclaimed_bytes' => $reclaimed,
            'reset' => $reset,
            'links' => $links->count(),
            'parts' => $this->sweepParts($stale),
        ];
    }

    // ── the pass ────────────────────────────────────────────────────────────

    /**
     * @param  array<string, int>  $limits
     * @return array<string, mixed>
     */
    private function transfer(GrabitGrab $grab, array $limits, ?int $budgetSeconds, ?int $budgetBytes): array
    {
        $meta = is_array($grab->meta) ? $grab->meta : [];
        $target = $this->target($grab, $meta, $limits);

        // A re-resolve inside target() saved fresh headers with the new address; the
        // plan written at the end of this pass has to carry them, not the old ones.
        $meta['headers'] = $target['headers'];
        $part = (string) ($grab->part_path !== null && $grab->part_path !== ''
            ? $grab->part_path
            : $this->files->partPath((int) $grab->user_id, (int) $grab->id));

        if ($grab->part_path !== $part) {
            $grab->forceFill(['part_path' => $part])->save();
        }

        $work = $this->files->workPath($part);
        $handle = $this->files->open($work, 'c+b');

        if ($handle === null) {
            throw GrabFailed::network('Atutu could not open a place to write this file.');
        }

        $run = $this->openRun($grab, $target, $meta, $part, $handle, $limits, $budgetSeconds, $budgetBytes);

        try {
            $this->loop($run);
        } finally {
            if (is_resource($run->handle)) {
                fclose($run->handle);
            }
        }

        return $this->settle($run, $meta, $limits);
    }

    /**
     * Round-robin over the segments until the file, the budget, the clock or a
     * cancel ends it.
     */
    private function loop(object $run): void
    {
        while (! $run->restart && ! $run->taken && $run->kept < $run->budget && ! $this->timeUp($run)) {
            $index = $this->nextSegment($run->segments, $run->cursor);

            if ($index === null) {
                $run->complete = true;

                return;
            }

            $wrote = $this->pull($run, $index);
            $run->kept += $wrote;
            $run->cursor = $index;

            if ($wrote === 0) {
                // A request that answered with nothing for bytes still missing is a
                // stall, not a pause: asking again in the same pass would only spend
                // the pump. The row goes back to the queue and tries again later.
                return;
            }
        }
    }

    /**
     * One segment, one request, written where it belongs in the file.
     */
    private function pull(object $run, int $index): int
    {
        $segment = $run->segments[$index];
        $from = (int) $segment['start'] + (int) $segment['done'];
        $end = $segment['end'];
        $headers = $run->headers;
        $asked = false;

        // A host known to ignore a partial request is asked plainly, because the body
        // it sends then starts at byte zero and an offset written from it is a hole.
        if ($run->ranges && ($end !== null || $from > 0)) {
            $headers['Range'] = $end === null ? "bytes={$from}-" : "bytes={$from}-{$end}";
            $asked = true;
        }

        $run->writing = 0;
        $run->writingFor = $from;
        $run->allowance = max(1, min(self::CHUNK_BYTES, $run->budget - $run->kept));

        $result = $this->stream->fetch(
            $run->url,
            $headers,
            function (int $status, array $headers, string $attempt) use ($run, $index, $from, $asked): void {
                $this->onHead($run, $index, $from, $asked, $status, $headers);
            },
            function (string $chunk) use ($run): bool {
                return $this->onBody($run, $chunk);
            },
            $this->timeoutFor($run),
        );

        $aborted = (bool) ($result['aborted'] ?? false);
        $wrote = (int) $run->writing;

        $segment = $run->segments[$index];
        $segment['done'] = (int) $segment['done'] + $wrote;
        $run->segments[$index] = $segment;
        $run->bytes += $wrote;
        $this->close($run, $index, $aborted);

        return $wrote;
    }

    /**
     * The last moment to refuse a file: once the headers are in and no body byte
     * has arrived. A page, an executable, or a copy bigger than the cap ends here
     * rather than on the member's disk.
     *
     * @param  array<string, list<string>>  $headers
     */
    private function onHead(object $run, int $index, int $from, bool $asked, int $status, array $headers): void
    {
        if ($status === 416) {
            $this->closeSegment($run, $index);
            $run->complete = $this->closed($run->segments);

            return;
        }

        if ($status >= 400) {
            throw GrabFailed::http($status, $run->host);
        }

        $type = $this->typeOf($headers);

        if ($this->denied($type)) {
            throw GrabFailed::fileType('That address is a web page, not a file. Open it in a browser and grab the file behind it.');
        }

        $whole = $this->declaredTotal($headers, $status, $from, $asked);
        $cap = $this->ceiling($run->grab, $run->limits);

        if ($whole > $cap) {
            throw GrabFailed::tooLarge(
                sprintf('That file is %s MB, over the %s MB limit Atutu keeps for one grab.',
                    number_format($whole / 1048576, 1),
                    number_format($cap / 1048576, 0),
                ),
                'A larger file belongs on the site that hosts it.',
            );
        }

        if ($whole > 0 && ((int) $run->grab->bytes_total <= 0 || $whole !== (int) $run->grab->bytes_total)) {
            $run->total = $whole;
        }

        if ($run->grab->container === '' || $run->grab->filename === '') {
            $this->learnNames($run, $type, $headers);
        }

        if ($asked && $status !== 206) {
            $this->giveUpRanges($run);
        } elseif ($asked) {
            $this->probe->noteRange($run->host, true);
        }
    }

    /**
     * Write at the offset this chunk belongs to, and stop early rather than
     * overrun a budget the next pass will honour.
     */
    private function onBody(object $run, string $chunk): bool
    {
        if ($run->restart || $run->taken) {
            return false;
        }

        if ($this->timeUp($run)) {
            $run->outOfTime = true;

            return false;
        }

        $size = strlen($chunk);

        if ($size === 0) {
            return true;
        }

        if ($run->writing + $size > $run->allowance) {
            $run->budgetOut = true;

            return false;
        }

        if ($run->bytes + $run->writing + $size > $this->ceiling($run->grab, $run->limits)) {
            throw GrabFailed::tooLarge(
                'That file grew past the size Atutu keeps for one grab.',
                'The site announced one size and sent another.',
            );
        }

        $offset = $run->writingFor + $run->writing;

        if (fseek($run->handle, $offset, SEEK_SET) !== 0) {
            throw GrabFailed::network('Atutu could not write this file where it belongs.');
        }

        $put = fwrite($run->handle, $chunk);

        if ($put === false || $put < $size) {
            throw GrabFailed::network('The disk would not take any more of this file.');
        }

        // The cancel check lives in beat(), which runs once a second: a chunk is a
        // quarter megabyte, and asking the database per chunk would cost more than
        // the write does.
        $run->writing += $size;
        $this->beat($run);

        return true;
    }

    /**
     * @param  array<string, mixed>  $meta
     * @param  array<string, int>  $limits
     * @return array<string, mixed>
     */
    private function settle(object $run, array $meta, array $limits): array
    {
        $grab = $run->grab;
        $bytes = $this->bytesOf($run);
        $total = $this->whole($run);
        $state = $this->counters($run, $bytes, $total) + $this->learned($run);

        if ($run->restart) {
            $this->files->delete($run->part);
            $grab->forceFill([
                'bytes_done' => 0,
                'progress' => 0,
                'eta_seconds' => null,
                'status' => GrabitGrab::STATUS_QUEUED,
                'wait_code' => GrabitGrab::WAIT_HOST,
                'wait_until' => now()->addSeconds(max(1, intdiv((int) $limits['retry_backoff_seconds'], 3))),
                'meta' => $this->metaOf($run, $meta, []),
            ] + $state)->save();

            return $this->outcome($grab, $run->kept);
        }

        if ($run->taken) {
            // A cancel or another worker owns the row now; the bytes already on disk
            // stand, and the row keeps the progress the heartbeats reported.
            $grab->forceFill($state + ['meta' => $this->metaOf($run, $meta)])->save();

            return $this->outcome($grab->refresh() ?? $grab, $run->kept);
        }

        if ($this->isComplete($run, $bytes, $total)) {
            return $this->finish($run, $meta, $limits, $bytes, $state);
        }

        if ($run->kept === 0) {
            // A pass that moved nothing is a stall, not progress: parking it spends an
            // attempt and adds a backoff, so a file the site will not hand over
            // finishes as a failure instead of turning the pump forever.
            return $this->park($grab, GrabFailed::network('The site sent nothing for the part of this file Atutu still needs.'), $limits);
        }

        $grab->forceFill($state + [
            'status' => GrabitGrab::STATUS_QUEUED,
            'wait_code' => null,
            'wait_until' => null,
            'meta' => $this->metaOf($run, $meta),
        ])->save();

        return $this->outcome($grab, $run->kept);
    }

    /**
     * The part file becomes the member's copy: same folder, real name, and a
     * retention clock that starts the day it finished arriving.
     *
     * @param  array<string, mixed>  $meta
     * @param  array<string, int>  $limits
     * @param  array<string, mixed>  $columns
     * @return array<string, mixed>
     */
    private function finish(object $run, array $meta, array $limits, int $bytes, array $columns): array
    {
        $grab = $run->grab;
        $filename = $this->nameFor($grab, $run);
        $final = $this->files->finalPath((int) $grab->user_id, (int) $grab->id, $filename);
        $stored = $this->files->isLocal()
            ? $this->renamePart($run, $final)
            : $this->files->store($final, $this->files->workPath($run->part));

        if (! $stored && ! $this->files->exists($final)) {
            return $this->park($grab, GrabFailed::network('The finished file would not stay where Atutu put it.'), $limits);
        }

        $grab->forceFill([
            'bytes_done' => $bytes,
            'path' => $final,
            'part_path' => null,
            'filename' => mb_substr($filename, 0, 191),
            'disk' => $this->files->diskName(),
            'status' => GrabitGrab::STATUS_DONE,
            'progress' => 100,
            'finished_at' => now(),
            'expires_at' => now()->addDays($limits['retention_days']),
            'error_code' => null,
            'error' => null,
            'hint' => null,
            'wait_code' => null,
            'wait_until' => null,
            'meta' => $this->metaOf($run, $meta),
        ] + $columns)->save();

        $this->announce($grab, $bytes, $limits);

        return $this->outcome($grab, $run->kept);
    }

    /**
     * A failure the member can act on, or one the engine will try again for.
     *
     * @param  array<string, int>  $limits
     * @return array<string, mixed>
     */
    private function park(GrabitGrab $grab, GrabFailed $exception, array $limits): array
    {
        $attempts = (int) $grab->attempts + 1;
        $again = $exception->retryable && $attempts < $limits['max_attempts'];

        $columns = [
            'error_code' => mb_substr($exception->reason, 0, 32),
            'error' => mb_substr($exception->getMessage(), 0, 255),
            'hint' => mb_substr($exception->hint, 0, 255) ?: null,
            'attempts' => $attempts,
            'heartbeat_at' => now(),
            'bytes_done' => max((int) $grab->bytes_done, $this->partBytes((string) $grab->part_path)),
        ];

        if ($again) {
            $grab->forceFill($columns + [
                'status' => GrabitGrab::STATUS_WAITING,
                'wait_code' => $exception->reason === 'rate_limited' ? GrabitGrab::WAIT_HOST : GrabitGrab::WAIT_RETRY,
                'wait_until' => now()->addSeconds($limits['retry_backoff_seconds'] * $attempts),
            ])->save();

            return $this->outcome($grab, 0);
        }

        $grab->markFailed($columns);
        $this->files->delete((string) $grab->part_path);
        $this->announceFailure($grab, $exception, $attempts, $limits['max_attempts']);

        return $this->outcome($grab, 0);
    }

    // ── claiming ────────────────────────────────────────────────────────────

    /**
     * Take the row, or discover another worker already holds it.
     *
     * The update is the lock: it matches only a row still in the state this pass
     * read, so two pumps cannot both write one file. A working row is only taken
     * when its heartbeat has gone quiet, which is how a dead worker's file is
     * resumed rather than duplicated.
     */
    private function claim(GrabitGrab $grab, int $staleSeconds): bool
    {
        $status = (string) $grab->status;
        $heartbeat = now()->subSeconds(max(30, $staleSeconds));

        return GrabitGrab::query()
            ->where('id', (int) $grab->getKey())
            ->where('status', $status)
            ->where(function (Builder $query) use ($status, $heartbeat): void {
                if ($status === GrabitGrab::STATUS_WORKING) {
                    $query->where(fn (Builder $i) => $i->whereNull('heartbeat_at')->orWhere('heartbeat_at', '<=', $heartbeat));

                    return;
                }

                $query->where(fn (Builder $i) => $i->whereNull('wait_until')->orWhere('wait_until', '<=', now()));
            })
            ->update([
                'status' => GrabitGrab::STATUS_WORKING,
                'heartbeat_at' => now(),
                'started_at' => $grab->started_at ?? now(),
                'wait_until' => null,
                'updated_at' => now(),
            ]) === 1;
    }

    /**
     * @return Collection<int, GrabitGrab>
     */
    private function candidates(int $limit): Collection
    {
        $heartbeat = now()->subSeconds(max(120, (int) config('grabit.stale_grab_seconds', 900)));

        return GrabitGrab::query()
            ->where(function (Builder $query) use ($heartbeat): void {
                $query->where('status', GrabitGrab::STATUS_QUEUED)
                    ->orWhere(function (Builder $inner): void {
                        $inner->where('status', GrabitGrab::STATUS_WAITING)
                            ->where(fn (Builder $i) => $i->whereNull('wait_until')->orWhere('wait_until', '<=', now()));
                    })
                    ->orWhere(function (Builder $inner) use ($heartbeat): void {
                        $inner->where('status', GrabitGrab::STATUS_WORKING)
                            ->where(fn (Builder $i) => $i->whereNull('heartbeat_at')->orWhere('heartbeat_at', '<=', $heartbeat));
                    });
            })
            ->orderByDesc('priority')
            ->orderByDesc('id')
            ->limit(max(1, $limit))
            ->get();
    }

    // ── run state ───────────────────────────────────────────────────────────

    /**
     * A pass carries a dozen small facts that the head and body callbacks both
     * read. One plain object, every field named here, beats a bag of keys invented
     * at the point of use.
     *
     * @param  array<string, mixed>  $target
     * @param  array<string, mixed>  $meta
     * @param  array<string, int>  $limits
     * @param  resource  $handle
     */
    private function openRun(
        GrabitGrab $grab,
        array $target,
        array $meta,
        string $part,
        $handle,
        array $limits,
        ?int $budgetSeconds,
        ?int $budgetBytes,
    ): object {
        $url = (string) $target['url'];
        $host = Uris::hostOf($url) ?: (string) $grab->stream_host;
        $ranges = $this->rangesHere($meta, $host);
        $total = (int) $grab->bytes_total;
        $onDisk = $this->partBytes($part);

        $run = new \stdClass;
        $run->grab = $grab;
        $run->limits = $limits;
        $run->url = $url;
        $run->host = $host;
        $run->part = $part;
        $run->handle = $handle;
        $run->headers = is_array($target['headers'] ?? null) ? $target['headers'] : [];
        $run->ranges = $ranges;
        $run->total = $total;
        $run->on_disk = $onDisk;
        $run->segments = $this->resume($meta, $total, (int) $grab->slices, $ranges, $onDisk);
        $run->cursor = max(0, (int) ($meta['cursor'] ?? 0));
        $run->bytes = $this->bytesOf($run);
        $run->kept = 0;
        $run->writing = 0;
        $run->writingFor = 0;
        $run->allowance = self::CHUNK_BYTES;
        $run->complete = false;
        $run->restart = false;
        $run->taken = false;
        $run->outOfTime = false;
        $run->budgetOut = false;
        $run->container = '';
        $run->name = '';
        $run->samples = is_array($meta['samples'] ?? null) ? array_slice($meta['samples'], -self::SAMPLES_KEPT) : [];
        $run->start_bytes = $run->bytes;
        $run->started = microtime(true);
        $run->last_beat = $run->started;
        $run->next_check = $run->started;
        $run->deadline = $run->started + max(1, $budgetSeconds ?? $limits['pump_seconds']);
        $run->budget = max(self::CHUNK_BYTES, $budgetBytes ?? $limits['pump_bytes']);

        return $run;
    }

    /**
     * @param  array<string, mixed>  $meta
     * @return array<string, string>
     */
    private function carryHeaders($headers): array
    {
        if (! is_array($headers)) {
            return [];
        }

        $keep = [];

        foreach ($headers as $key => $value) {
            $name = strtolower(trim((string) $key));

            if (is_string($value) && $value !== '' && $name !== '') {
                $keep[$name] = mb_substr($value, 0, 512);
            }
        }

        return $keep;
    }

    /**
     * Segments as they stand now: the saved plan for this file, clamped by what the
     * part file actually holds. A pump killed mid-segment leaves its bytes on disk,
     * and a row that claims more than the file has is a hole, not a resume.
     *
     * @param  array<string, mixed>  $meta
     * @return list<array{start: int, end: int|null, done: int, closed: bool}>
     */
    private function resume(array $meta, int $total, int $slices, bool $ranges, int $onDisk): array
    {
        $plan = is_array($meta['segments'] ?? null) ? $meta['segments'] : [];
        $list = $this->plan($total, $slices, $ranges);

        foreach ($list as $index => $segment) {
            $saved = $plan[$index] ?? null;
            // Bytes only carry across when the host can be asked for a part of the
            // file. A whole-body answer belongs at offset zero, so on such a host a
            // pass starts the file again rather than writing it in the wrong place.
            $done = $ranges && is_array($saved) && (int) ($saved['start'] ?? -1) === (int) $segment['start']
                ? max(0, (int) ($saved['done'] ?? 0))
                : 0;
            $room = max(0, $onDisk - (int) $segment['start']);

            if ($segment['end'] !== null) {
                $span = (int) $segment['end'] - (int) $segment['start'] + 1;
                $done = min($done, $room, $span);
                $closed = $done >= $span;
            } else {
                $done = min($done, $onDisk);
                $closed = false;
            }

            $list[$index] = ['start' => (int) $segment['start'], 'end' => $segment['end'], 'done' => $done, 'closed' => $closed];
        }

        return $list;
    }

    /**
     * @return list<array{start: int, end: int|null, done: int, closed: bool}>
     */
    private function plan(int $total, int $slices, bool $ranges): array
    {
        if ($total <= 0) {
            return [['start' => 0, 'end' => null, 'done' => 0, 'closed' => false]];
        }

        $slices = $ranges ? max(1, min(self::MAX_SLICES, $slices)) : 1;

        if ($slices === 1 || $total < self::CHUNK_BYTES * 4) {
            return [['start' => 0, 'end' => $total - 1, 'done' => 0, 'closed' => false]];
        }

        $span = (int) ceil($total / $slices);
        $list = [];

        for ($start = 0; $start < $total; $start += $span) {
            $list[] = [
                'start' => $start,
                'end' => min($total - 1, $start + $span - 1),
                'done' => 0,
                'closed' => false,
            ];
        }

        return $list;
    }

    /**
     * The next segment to serve, taken in turn rather than run to completion, so a
     * short pass leaves every slice of a file closer than it found them.
     *
     * @param  list<array{start: int, end: int|null, done: int, closed: bool}>  $segments
     */
    private function nextSegment(array $segments, int $cursor): ?int
    {
        $open = [];

        foreach ($segments as $index => $segment) {
            if (! $segment['closed']) {
                $open[] = $index;
            }
        }

        if ($open === []) {
            return null;
        }

        $at = array_search($cursor, $open, true);

        return $at === false ? $open[0] : $open[((int) $at + 1) % count($open)];
    }

    /**
     * @param  list<array{start: int, end: int|null, done: int, closed: bool}>  $segments
     */
    private function closed(array $segments): bool
    {
        foreach ($segments as $segment) {
            if (! $segment['closed']) {
                return false;
            }
        }

        return $segments !== [];
    }

    /**
     * A segment is whole when its bytes are, and an open-ended one when the host
     * closed the body — a stream that ended by itself said everything it had.
     */
    private function close(object $run, int $index, bool $aborted): void
    {
        $segment = $run->segments[$index];

        if ($segment['end'] !== null) {
            $span = (int) $segment['end'] - (int) $segment['start'] + 1;
            $segment['closed'] = (int) $segment['done'] >= $span || $run->restart;
        } else {
            $segment['closed'] = ! $aborted;

            if (! $aborted && $segment['done'] > 0 && $run->total <= 0) {
                $run->total = (int) $segment['done'];
            }
        }

        $run->segments[$index] = $segment;
        $run->complete = $this->closed($run->segments);
    }

    private function closeSegment(object $run, int $index): void
    {
        if (! isset($run->segments[$index])) {
            return;
        }

        $segment = $run->segments[$index];
        $span = $segment['end'] === null
            ? (int) $segment['done']
            : (int) $segment['end'] - (int) $segment['start'] + 1;
        $segment['done'] = max((int) $segment['done'], $span);
        $segment['closed'] = true;
        $run->segments[$index] = $segment;
    }

    /**
     * The plan for the next pass: where each segment stopped, whether this host
     * answers a ranged request, and the byte counts the speed line is drawn from.
     *
     * @param  array<string, mixed>  $meta
     * @param  list<array{start: int, end: int|null, done: int, closed: bool}>|null  $segments
     * @return array<string, mixed>
     */
    private function metaOf(object $run, array $meta, ?array $segments = null): array
    {
        $rows = array_map(static fn (array $segment): array => [
            'start' => (int) $segment['start'],
            'end' => $segment['end'] === null ? null : (int) $segment['end'],
            'done' => (int) $segment['done'],
        ], $segments ?? $run->segments);

        $seen = $run->samples;
        $seen[] = ['at' => (int) microtime(true), 'bytes' => $this->bytesOf($run)];

        return array_merge($meta, [
            'segments' => $rows,
            'cursor' => $run->cursor,
            'ranges' => $run->ranges,
            'samples' => array_slice($seen, -self::SAMPLES_KEPT),
        ]);
    }

    /**
     * Bytes written for this file, which is what the progress bar and the resume
     * point both read.
     */
    private function bytesOf(object $run): int
    {
        $sum = 0;

        foreach ($run->segments as $segment) {
            $sum += (int) $segment['done'];
        }

        return max(0, $sum);
    }

    private function whole(object $run): int
    {
        return (int) ($run->total > 0 ? $run->total : $run->grab->bytes_total);
    }

    /**
     * What the queue screen draws: how far the file got, how fast, how long left.
     *
     * Speed is measured across this pass only. A number averaged over a job that has
     * been resumed five times describes the site as it was yesterday.
     *
     * @return array<string, mixed>
     */
    private function counters(object $run, int $bytes, int $total): array
    {
        $elapsed = max(0.5, microtime(true) - $run->started);
        $speed = (int) max(0, round(max(0, $run->bytes - $run->start_bytes) / $elapsed));

        return [
            'bytes_done' => $bytes,
            'progress' => $total > 0 ? round(min(100, ($bytes / $total) * 100), 2) : (float) $run->grab->progress,
            'speed_bps' => $speed > 0 ? $speed : (int) $run->grab->speed_bps,
            'eta_seconds' => $total > 0 && $speed > 0 ? max(1, (int) ceil(max(0, $total - $bytes) / $speed)) : null,
            'heartbeat_at' => now(),
        ];
    }

    /**
     * What the head revealed that the row did not know: the size it really is, the
     * container it really has, the name the server meant.
     *
     * @return array<string, mixed>
     */
    private function learned(object $run): array
    {
        $columns = [];

        if ($run->total > 0 && (int) $run->grab->bytes_total !== (int) $run->total) {
            $columns['bytes_total'] = (int) $run->total;
        }

        if ($run->container !== '' && $run->container !== (string) $run->grab->container) {
            $columns['container'] = $run->container;
        }

        if ($run->name !== '') {
            $columns['filename'] = mb_substr($run->name, 0, 191);
        }

        return $columns;
    }

    private function beat(object $run): void
    {
        if (microtime(true) < $run->next_check) {
            return;
        }

        $run->next_check = microtime(true) + self::CHECK_SECONDS;

        if (! $this->stillMine($run)) {
            return;
        }

        if (microtime(true) - $run->last_beat >= self::HEARTBEAT_SECONDS) {
            $run->last_beat = microtime(true);
            $bytes = $this->bytesOf($run) + (int) $run->writing;

            GrabitGrab::query()
                ->where('id', (int) $run->grab->id)
                ->where('status', GrabitGrab::STATUS_WORKING)
                ->update(['bytes_done' => $bytes, 'updated_at' => now()]);

            $run->grab->bytes_done = $bytes;
            $run->samples[] = ['at' => (int) microtime(true), 'bytes' => $bytes];

            if (count($run->samples) > self::SAMPLES_KEPT) {
                array_shift($run->samples);
            }
        }
    }

    /**
     * A cancel is a write from the member's own request, so it is found by looking
     * rather than by trusting a row read at the start of the pass.
     */
    private function stillMine(object $run): bool
    {
        $status = GrabitGrab::query()->where('id', (int) $run->grab->id)->value('status');
        $status = $status === null ? '' : (string) $status;

        if ($status === '' || $status === GrabitGrab::STATUS_WORKING) {
            return true;
        }

        $run->taken = true;
        $run->grab->status = $status;

        // A cancel came from the member, so the half-written copy is theirs to
        // throw away. Any other change means another worker owns the row now, and
        // its bytes stay for that worker to resume.
        if ($status === GrabitGrab::STATUS_CANCELED) {
            $this->files->delete($run->part);
        }

        return false;
    }

    private function timeUp(object $run): bool
    {
        return microtime(true) >= $run->deadline;
    }

    private function timeoutFor(object $run): int
    {
        $left = (int) ceil($run->deadline - microtime(true));

        return max(2, min((int) $run->limits['read_stall_seconds'], max(2, $left)));
    }

    // ── the address ─────────────────────────────────────────────────────────

    /**
     * Where the bytes are right now, asked again when the answer may have expired.
     *
     * A site's file link is good for minutes, so a row that has waited longer than
     * the ttl resolves first and only falls back to the address it holds when the
     * resolver has changed its mind about nothing.
     *
     * @param  array<string, mixed>  $meta
     * @param  array<string, int>  $limits
     * @return array<string, mixed>
     */
    private function target(GrabitGrab $grab, array $meta, array $limits): array
    {
        $held = (string) $grab->stream_url;
        $headers = $this->carryHeaders($meta['headers'] ?? null);

        if ($held !== '' && $grab->streamAgeSeconds() <= $limits['stream_ttl_seconds']) {
            return ['url' => $held, 'headers' => $headers];
        }

        $from = trim((string) ($meta['reresolve'] ?? $meta['webpage_url'] ?? ''));

        if ($from === '') {
            if ($held === '') {
                throw GrabFailed::expired();
            }

            return ['url' => $held, 'headers' => $headers];
        }

        $mode = (string) ($grab->mode === 'audio' ? 'audio' : 'file');
        $quality = $mode === 'audio' ? 'audio' : (string) $grab->format_id;

        try {
            $resolved = $this->sources->forResolver((string) $grab->resolver)->resolve($from, $quality, $mode);
            $again = $resolved->bytesUrl();
        } catch (GrabFailed $exception) {
            if ($held === '') {
                throw $exception;
            }

            return ['url' => $held, 'headers' => $headers];
        }

        if ($again === '') {
            throw GrabFailed::noStreams('The site would not name a file to pull.');
        }

        $meta['headers'] = $this->carryHeaders($resolved->meta['headers'] ?? null);
        $grab->forceFill([
            'stream_url' => mb_substr($again, 0, 1024),
            'stream_host' => Uris::hostOf($again) ?: $grab->stream_host,
            'resolved_at' => now(),
            'meta' => $meta,
        ])->save();

        return ['url' => $again, 'headers' => $meta['headers']];
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    private function rangesHere(array $meta, string $host): bool
    {
        if (array_key_exists('ranges', $meta)) {
            return (bool) $meta['ranges'];
        }

        $known = $this->probe->rangeAnswer($host);

        // A host nobody has asked yet is asked for a part: the reply is what teaches
        // this, and treating an untested CDN as incapable of one would throw away the
        // resume that makes a long file survivable.
        return $known === null ? true : $known;
    }

    /**
     * A host that hands back the whole file for a partial request does not do
     * ranges. Believing that the first time keeps every later grab from asking, and
     * restarting this one keeps the offsets honest.
     */
    private function giveUpRanges(object $run): void
    {
        $this->probe->noteRange($run->host, false);
        $run->ranges = false;
        $run->restart = true;
    }

    /**
     * @param  array<string, list<string>>  $headers
     */
    private function declaredTotal(array $headers, int $status, int $from, bool $asked): int
    {
        if ($asked && $status === 206) {
            $range = $this->header($headers, 'content-range');

            if (preg_match('#/(\d+)\s*$#', $range, $match) === 1) {
                return max(0, (int) $match[1]);
            }
        }

        $length = (int) $this->header($headers, 'content-length');

        if ($length <= 0) {
            return 0;
        }

        return $status === 206 ? $from + $length : $length;
    }

    /**
     * The highest byte count this row may write: the size the resolver reported
     * with room for what a site rounds, never more than the platform cap.
     *
     * @param  array<string, int>  $limits
     */
    private function ceiling(GrabitGrab $grab, array $limits): int
    {
        $hard = max(1048576, (int) $limits['max_file_bytes']);
        $promised = (int) $grab->max_bytes;

        return $promised > 0 ? min($promised, $hard) : $hard;
    }

    /**
     * @param  array<string, list<string>>  $headers
     */
    private function learnNames(object $run, string $type, array $headers): void
    {
        if ($run->grab->container === '' && $type !== '') {
            $extension = Uris::extensionForType($type);

            if ($extension !== '') {
                $run->container = $extension;
            }
        }

        if ($run->grab->filename === '') {
            $disposition = $this->header($headers, 'content-disposition');

            if (preg_match('/filename\*?=\s*(?:UTF-8\'\')?"?([^";]+)/i', $disposition, $match) === 1) {
                $run->name = rawurldecode(trim($match[1]));
            }
        }
    }

    /**
     * @param  array<string, list<string>>  $headers
     */
    private function header(array $headers, string $name): string
    {
        foreach ($headers as $key => $values) {
            if (strtolower((string) $key) !== $name) {
                continue;
            }

            $first = is_array($values) ? ($values[0] ?? '') : $values;

            return trim((string) $first);
        }

        return '';
    }

    /**
     * @param  array<string, list<string>>  $headers
     */
    private function typeOf(array $headers): string
    {
        return strtolower(trim(explode(';', $this->header($headers, 'content-type'))[0]));
    }

    private function denied(string $type): bool
    {
        if ($type === '') {
            return false;
        }

        $denied = array_map(
            static fn (string $entry): string => strtolower(trim($entry)),
            (array) config('grabit.extensions.denied_content_types', []),
        );

        return in_array($type, $denied, true);
    }

    // ── the copy ────────────────────────────────────────────────────────────

    private function nameFor(GrabitGrab $grab, object $run): string
    {
        $name = $run->name !== '' ? $run->name : (string) $grab->filename;

        if ($name === '') {
            $name = (string) ($grab->title !== '' ? $grab->title : 'download');
        }

        $extension = (string) ($run->container !== '' ? $run->container : (string) $grab->container);

        if ($extension !== '' && Uris::extensionOf($name) === '') {
            $name .= '.'.$extension;
        }

        return $this->files->safeName($name);
    }

    private function renamePart(object $run, string $final): bool
    {
        $from = $this->files->workPath($run->part);
        $to = $this->files->workPath($final);
        $dir = dirname($to);

        if (! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) {
            return false;
        }

        if (is_resource($run->handle)) {
            fflush($run->handle);
        }

        if (is_file($to) && ! @unlink($to)) {
            return false;
        }

        return @rename($from, $to);
    }

    private function partBytes(string $part): int
    {
        $path = $this->files->workPath($part);

        return is_file($path) ? (int) filesize($path) : 0;
    }

    private function isComplete(object $run, int $bytes, int $total): bool
    {
        if ($run->restart || $run->taken) {
            return false;
        }

        if ($total > 0) {
            return $bytes >= $total;
        }

        return $this->closed($run->segments) && ! $run->outOfTime && ! $run->budgetOut;
    }

    /**
     * Part files no live row owns. A worker killed between passes leaves one, and
     * nothing else ever looks for it.
     */
    private function sweepParts(int $staleSeconds): int
    {
        if (! $this->files->isLocal()) {
            return 0;
        }

        $base = rtrim((string) $this->files->disk()->path(''), '/\\').DIRECTORY_SEPARATOR.$this->files->root();
        $files = glob($base.DIRECTORY_SEPARATOR.'*'.DIRECTORY_SEPARATOR.'*.part');

        if ($files === false || $files === []) {
            return 0;
        }

        $live = GrabitGrab::query()
            ->active()
            ->pluck('id')
            ->mapWithKeys(static fn ($id): array => [(int) $id => true])
            ->all();

        $gone = 0;

        foreach ($files as $path) {
            $path = (string) $path;
            $id = (int) basename($path);

            if ($id <= 0 || isset($live[$id])) {
                continue;
            }

            // A part file still being written belongs to a worker that is running
            // this moment, even if its row was just cancelled or purged.
            if (time() - (int) @filemtime($path) < $staleSeconds) {
                continue;
            }

            if (@unlink($path)) {
                $gone++;
            }
        }

        return $gone;
    }

    // ── the member ──────────────────────────────────────────────────────────

    /**
     * @param  array<string, int>  $limits
     */
    private function announce(GrabitGrab $grab, int $bytes, array $limits): void
    {
        $pref = GrabitPref::for((int) $grab->user_id);

        if (! (bool) $pref->notify_done) {
            return;
        }

        $this->notifications->notify(
            (int) $grab->user_id,
            'grabit.done',
            mb_substr('Saved: '.($grab->filename !== '' ? $grab->filename : $grab->title), 0, 160),
            sprintf('%s MB is in your GrabIT folder for %d days.', number_format($bytes / 1048576, 1), $limits['retention_days']),
            ['grabit_id' => (int) $grab->id, 'filename' => (string) $grab->filename, 'bytes' => $bytes],
            'grabit-'.$grab->id.'-done',
        );
    }

    /**
     * @param  array<string, int>  $limits
     */
    private function announceFailure(GrabitGrab $grab, GrabFailed $exception, int $attempts, int $max): void
    {
        $pref = GrabitPref::for((int) $grab->user_id);

        if (! (bool) $pref->notify_failed) {
            return;
        }

        $this->notifications->notify(
            (int) $grab->user_id,
            'grabit.failed',
            mb_substr('Could not save: '.($grab->title !== '' ? $grab->title : 'that link'), 0, 160),
            $exception->getMessage().($attempts >= $max ? ' (tried '.$attempts.' times)' : ''),
            ['grabit_id' => (int) $grab->id, 'reason' => $exception->reason, 'hint' => $exception->hint],
            'grabit-'.$grab->id.'-failed-'.$attempts,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function outcome(GrabitGrab $grab, int $moved, array $extra = []): array
    {
        return $extra + [
            'id' => (int) $grab->id,
            'status' => (string) $grab->status,
            'moved' => max(0, $moved),
            'bytes_done' => (int) $grab->bytes_done,
            'complete' => (string) $grab->status === GrabitGrab::STATUS_DONE,
        ];
    }
}
