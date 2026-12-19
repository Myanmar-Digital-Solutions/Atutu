<?php

namespace App\Modules\Cloud\Services;

use App\Modules\Cloud\Models\CloudFile;
use App\Modules\Cloud\Models\CloudUsage;
use App\Modules\Users\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What a member's device and account actually hold, counted from the rows that own
 * the bytes.
 *
 * Every figure here is a column somebody wrote when the file arrived — an attachment
 * size recorded at upload, a grab's transferred bytes, a scan's page renders. Nothing
 * is estimated from a count times an average, because an estimate is what a member
 * gets blamed for when the real number turns out larger.
 *
 * A source is only summed when it is switched on *and* its tables exist. The app
 * builds verticals whose migrations may still be pending on a given box, and a storage
 * gauge that throws on a missing table would take the wallet screen down with it. When
 * a source is off or absent the reading is marked incomplete, which is the difference
 * between a smaller number and a wrong one.
 */
class CloudMeterService
{
    /**
     * @var array<string, bool>
     */
    private array $tables = [];

    /**
     * The sources the deployment may count, in the order a screen should list them.
     *
     * @return list<array{key: string, label: string, column: string, metered: bool, present: bool}>
     */
    public function sources(): array
    {
        return [
            ['key' => 'locker', 'label' => 'Cloud files', 'column' => 'locker_bytes', 'metered' => true, 'present' => true],
            ['key' => 'docscan', 'label' => 'Document scans', 'column' => 'docscan_bytes', 'metered' => $this->enabled('docscan'), 'present' => $this->has('docscan_pages')],
            ['key' => 'grabit', 'label' => 'GrabIT downloads', 'column' => 'grabit_bytes', 'metered' => $this->enabled('grabit'), 'present' => $this->has('grabit_grabs')],
            ['key' => 'chat', 'label' => 'Messages you sent', 'column' => 'chat_bytes', 'metered' => $this->enabled('chat'), 'present' => $this->has('messages')],
            ['key' => 'moments', 'label' => 'Moments you posted', 'column' => 'moment_bytes', 'metered' => $this->enabled('moments'), 'present' => $this->has('moments')],
            ['key' => 'voice', 'label' => 'Voice recordings', 'column' => 'voice_bytes', 'metered' => $this->enabled('voice'), 'present' => $this->has('voice_recordings')],
        ];
    }

    /**
     * Count every source now and store the reading.
     *
     * `quota_bytes` is written only when the caller knows the allowance — a meter has no
     * business deciding what a member paid for — so a plain recount leaves the stored
     * allowance in place rather than zeroing it.
     */
    public function refresh(User $user, ?int $quotaBytes = null): CloudUsage
    {
        $locker = $this->lockerBytes($user);
        $parts = ['locker' => $locker];

        foreach ($this->sources() as $source) {
            if ($source['key'] === 'locker') {
                continue;
            }

            $parts[$source['key']] = $source['metered'] && $source['present']
                ? $this->bytesFor($source['key'], $user)
                : 0;
        }

        $total = 0;

        foreach ($this->sources() as $source) {
            if ($source['metered'] && $source['present']) {
                $total += max(0, (int) $parts[$source['key']]);
            }
        }

        $usage = CloudUsage::query()->firstOrNew(['user_id' => $user->id]);
        $usage->fill([
            'locker_bytes' => $locker,
            'docscan_bytes' => $parts['docscan'],
            'grabit_bytes' => $parts['grabit'],
            'chat_bytes' => $parts['chat'],
            'moment_bytes' => $parts['moments'],
            'voice_bytes' => $parts['voice'],
            'metered_bytes' => $total,
            'is_complete' => $this->complete(),
            'counted_at' => now(),
        ]);

        if ($quotaBytes !== null) {
            $usage->quota_bytes = max(0, $quotaBytes);
        }

        $usage->save();

        return $usage;
    }

    /**
     * The newest reading, recomputed only when it is missing, stale, or predates a
     * change in what the deployment meters.
     *
     * A cached row still gets its allowance stamped: an admin raising the free tier or a
     * member buying space changes the allowance without changing a single byte, and an
     * enforcement sweep compares the two columns on purpose.
     */
    public function reading(User $user, bool $force = false, ?int $quotaBytes = null): CloudUsage
    {
        $row = CloudUsage::query()->where('user_id', $user->id)->first();

        if (! $force && $row !== null && $row->is_complete === $this->complete() && $this->fresh($row)) {
            if ($quotaBytes !== null && (int) $row->quota_bytes !== max(0, $quotaBytes)) {
                $row->forceFill(['quota_bytes' => max(0, $quotaBytes)])->save();
            }

            return $row;
        }

        return $this->refresh($user, $quotaBytes);
    }

    /**
     * The bytes a member holds that a policy can act on: the locker's own rows. The
     * other sources are context for the gauge, not something the locker can lock.
     */
    public function lockerBytes(User $user): int
    {
        if (! $this->has('cloud_files')) {
            return 0;
        }

        return (int) CloudFile::query()
            ->where('user_id', $user->id)
            ->whereIn('status', CloudFile::COUNTED_STATUSES)
            ->sum('bytes');
    }

    /**
     * True when the meter's configuration matches the stored reading, so a deployment
     * that turns a source on does not serve a figure from before the switch.
     */
    public function complete(): bool
    {
        foreach ($this->sources() as $source) {
            if ($source['key'] === 'locker') {
                continue;
            }

            if ($source['metered'] !== $source['present']) {
                return false;
            }
        }

        return true;
    }

    private function fresh(CloudUsage $row): bool
    {
        $ttl = max(0, (int) config('atutu.cloud.meter.cache_ttl', 300));

        if ($ttl === 0 || $row->counted_at === null) {
            return false;
        }

        return $row->counted_at->gt(now()->subSeconds($ttl));
    }

    private function bytesFor(string $key, User $user): int
    {
        return match ($key) {
            'docscan' => $this->docscanBytes($user),
            'grabit' => $this->grabitBytes($user),
            'chat' => $this->chatBytes($user),
            'moments' => $this->momentBytes($user),
            'voice' => $this->voiceBytes($user),
            default => 0,
        };
    }

    /**
     * A scan keeps the photo and the processed render, and both occupy the disk, so
     * both are counted. Pages hang off the document, which is what carries the owner.
     */
    private function docscanBytes(User $user): int
    {
        return (int) DB::table('docscan_pages')
            ->join('docscan_documents', 'docscan_documents.id', '=', 'docscan_pages.document_id')
            ->where('docscan_documents.user_id', $user->id)
            ->selectRaw('COALESCE(SUM(docscan_pages.original_bytes + docscan_pages.processed_bytes), 0) AS bytes')
            ->value('bytes');
    }

    /**
     * Only a finished copy whose bytes are still on the disk counts; a purged or
     * failed transfer holds nothing.
     */
    private function grabitBytes(User $user): int
    {
        return (int) DB::table('grabit_grabs')
            ->where('user_id', $user->id)
            ->where('status', 'done')
            ->sum('bytes_done');
    }

    /**
     * The attachments a member uploaded. A received photo is held in the sender's
     * allowance, not the reader's, and the storage screen says so in the label.
     */
    private function chatBytes(User $user): int
    {
        return (int) DB::table('messages')
            ->where('user_id', $user->id)
            ->whereNotNull('attachment_size')
            ->sum('attachment_size');
    }

    private function momentBytes(User $user): int
    {
        return (int) DB::table('moments')
            ->where('user_id', $user->id)
            ->whereNotNull('media_size')
            ->sum('media_size');
    }

    private function voiceBytes(User $user): int
    {
        return (int) DB::table('voice_recordings')
            ->where('user_id', $user->id)
            ->selectRaw('COALESCE(SUM(size_bytes + edit_bytes), 0) AS bytes')
            ->value('bytes');
    }

    private function enabled(string $key): bool
    {
        return (bool) config('atutu.cloud.meter.'.$key, false);
    }

    private function has(string $table): bool
    {
        return $this->tables[$table] ??= Schema::hasTable($table);
    }
}
