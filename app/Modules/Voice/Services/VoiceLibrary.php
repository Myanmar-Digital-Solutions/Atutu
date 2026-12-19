<?php

namespace App\Modules\Voice\Services;

use App\Modules\Users\Models\User;
use App\Modules\Voice\Models\VoiceMark;
use App\Modules\Voice\Models\VoiceRecording;
use App\Modules\Voice\Models\VoiceTag;
use App\Modules\Voice\Support\VoicePresets;
use App\Modules\Voice\Support\VoiceStorage;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

/**
 * Writing a member's library: saving a capture, filing it, trimming it, deleting it.
 *
 * The rules that belong in code rather than in a form request live here — the quota,
 * the tag cap, snapping an off-grid sample rate, keeping marks inside the recording.
 * A client can be an old build; the library should still end up consistent.
 */
final class VoiceLibrary
{
    public function __construct(private readonly VoiceStorage $files) {}

    /**
     * @param  array<string, mixed>  $meta
     */
    public function store(User $user, UploadedFile $file, array $meta): VoiceRecording
    {
        $format = $this->format($meta['format'] ?? null, $meta['mode'] ?? null);
        $bytes = (int) $file->getSize();

        $this->assertRoom($user, $bytes);

        $stored = $this->files->store($file, $user, $format, $meta['mime'] ?? null);

        $recording = new VoiceRecording([
            'user_id' => $user->id,
            'title' => $this->title($meta['title'] ?? null),
            'mode' => VoicePresets::exists((string) ($meta['mode'] ?? '')) ? (string) $meta['mode'] : 'standard',
            'format' => $format,
            'mime' => $stored['mime'],
            'codec' => isset($meta['codec']) ? mb_substr((string) $meta['codec'], 0, 40) : null,
            'sample_rate' => VoicePresets::snap((int) ($meta['sample_rate'] ?? 0), VoicePresets::SAMPLE_RATES, 48000),
            'bit_rate' => VoicePresets::bitRateFor($format, $this->intOrNull($meta['bit_rate'] ?? null), VoicePresets::find((string) ($meta['mode'] ?? ''))['bit_rate'] ?? null),
            'channels' => $this->channels($meta['channels'] ?? null),
            'duration_ms' => max(0, (int) ($meta['duration_ms'] ?? 0)),
            'size_bytes' => $stored['bytes'],
            'disk' => $this->files->diskName(),
            'path' => $stored['path'],
            'peaks' => $this->peaks($meta['peaks'] ?? null),
            'is_favorite' => (bool) ($meta['is_favorite'] ?? false),
            'note' => isset($meta['note']) ? mb_substr((string) $meta['note'], 0, 2000) : null,
            'source' => in_array((string) ($meta['source'] ?? ''), VoiceRecording::SOURCES, true)
                ? (string) $meta['source']
                : VoiceRecording::SOURCE_MIC,
            'device' => $this->device($meta['device'] ?? null),
        ]);

        $recording->save();

        $this->syncTags($recording, $meta['tags'] ?? []);
        $this->syncMarks($recording, $meta['marks'] ?? []);

        return $recording->load(['marks', 'tags']);
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    public function update(VoiceRecording $recording, array $changes): VoiceRecording
    {
        if (array_key_exists('title', $changes)) {
            $recording->title = $this->title($changes['title']);
        }

        if (array_key_exists('note', $changes)) {
            $recording->note = mb_substr((string) $changes['note'], 0, 2000);
        }

        if (array_key_exists('is_favorite', $changes)) {
            $recording->is_favorite = (bool) $changes['is_favorite'];
        }

        $recording->save();

        if (array_key_exists('tags', $changes)) {
            $this->syncTags($recording, $changes['tags'] ?? []);
        }

        if (array_key_exists('marks', $changes)) {
            $this->syncMarks($recording, $changes['marks'] ?? []);
        }

        return $recording->load(['marks', 'tags']);
    }

    /**
     * A trim writes a second file and never touches the capture.
     *
     * Replacing an existing trim deletes the superseded derivative — keeping every
     * attempt would let the library fill with abandoned cuts the member cannot see.
     *
     * @param  array{start_ms?:int|null, end_ms?:int|null, fade_ms?:int|null}  $edit
     */
    public function replaceEdit(VoiceRecording $recording, User $user, UploadedFile $file, array $edit): VoiceRecording
    {
        $bytes = (int) $file->getSize();
        $already = (int) $recording->edit_bytes;

        $this->assertRoom($user, $bytes - $already);

        if ($this->files->exists($recording->edit_path)) {
            $this->files->delete((string) $recording->edit_path);
        }

        $format = $this->format($edit['format'] ?? $recording->format, $recording->mode);
        $stored = $this->files->store($file, $user, $format, $edit['mime'] ?? null);

        $start = max(0, (int) ($edit['start_ms'] ?? 0));
        $end = min((int) ($edit['end_ms'] ?? 0), (int) $recording->duration_ms);

        if ($end <= $start) {
            throw ValidationException::withMessages([
                'edit' => 'The trim has to keep at least some of the recording.',
            ]);
        }

        $recording->forceFill([
            'edit_path' => $stored['path'],
            'edit_mime' => $stored['mime'],
            'edit_bytes' => $stored['bytes'],
            'edit_duration_ms' => max(1, (int) ($edit['duration_ms'] ?? $end - $start)),
            'edit' => [
                'start_ms' => $start,
                'end_ms' => $end,
                'fade_ms' => max(0, (int) ($edit['fade_ms'] ?? 0)),
                'trimmed_at' => now()->toIso8601String(),
            ],
        ])->save();

        return $recording;
    }

    /**
     * Drop a mark's file and its derivative together. A recording that leaves the
     * library must not leave either set of bytes behind on the disk.
     */
    public function destroy(VoiceRecording $recording): void
    {
        $this->files->delete((string) $recording->path);
        $this->files->delete($recording->edit_path);

        $recording->marks()->delete();
        $recording->tags()->detach();
        $recording->delete();

        $this->pruneTags((int) $recording->user_id);
    }

    /**
     * Wipes a member's whole library — files, marks and tag links — used by account
     * erasure so a private voice library cannot outlive the account that made it.
     *
     * @return int how many recordings were removed
     */
    public function purge(User $user): int
    {
        $count = 0;

        VoiceRecording::query()->withTrashed()->for($user)->each(function (VoiceRecording $recording) use (&$count): void {
            $this->files->delete((string) $recording->path);
            $this->files->delete($recording->edit_path);
            $recording->marks()->each(fn (VoiceMark $mark) => $mark->delete());
            $recording->tags()->detach();
            $recording->forceDelete();
            $count++;
        });

        VoiceTag::query()->where('user_id', $user->id)->delete();

        return $count;
    }

    /**
     * Names a recording after what it is and when, so an unnamed take is still
     * findable instead of being called "Recording".
     */
    public function nextTitle(User $user, ?string $mode = null): string
    {
        $label = VoicePresets::find((string) $mode)['label'] ?? 'Recording';
        $sequence = VoiceRecording::query()->for($user)->count() + 1;

        return $label.' '.$sequence.' · '.now()->format('j M Y');
    }

    /**
     * Tags arrive as names because that is what a member types. They are resolved to
     * the member's own rows, created when new, and capped so the filter row stays
     * usable rather than becoming a wall of one-use labels.
     *
     * @param  mixed  $names
     */
    public function syncTags(VoiceRecording $recording, mixed $names): void
    {
        $clean = $this->tagNames($names);
        $userId = (int) $recording->user_id;

        if ($clean === []) {
            $recording->tags()->detach();
            $this->pruneTags($userId);

            return;
        }

        $limit = max(1, (int) config('atutu.voice.tag_limit', 40));
        $ids = [];

        foreach (array_slice($clean, 0, $limit) as $name) {
            $existing = VoiceTag::query()->where('user_id', $userId)->where('name', $name)->first();

            if ($existing instanceof VoiceTag) {
                $ids[] = $existing->id;

                continue;
            }

            if (VoiceTag::query()->where('user_id', $userId)->count() >= $limit) {
                // The cap is on the vocabulary, not this recording: file what fits and
                // let the rest go rather than refusing the save outright.
                break;
            }

            try {
                $ids[] = VoiceTag::query()->create([
                    'user_id' => $userId,
                    'name' => $name,
                ])->id;
            } catch (UniqueConstraintViolationException) {
                $ids[] = VoiceTag::query()->where('user_id', $userId)->where('name', $name)->value('id');
            }
        }

        $recording->tags()->sync(array_values(array_filter($ids)));
        $this->pruneTags($userId);
    }

    /**
     * Drop the labels this member's library no longer uses.
     *
     * The filter row is built from the tag table rather than from the recordings, so a
     * label left behind after a rename or a delete would sit in the chips at a count of
     * zero forever — and a tag vocabulary that only ever grows is the same problem.
     */
    private function pruneTags(int $userId): void
    {
        VoiceTag::query()
            ->where('user_id', $userId)
            ->whereDoesntHave('recordings')
            ->delete();
    }

    /**
     * Marks are replaced wholesale, which is what a client that edits them in one
     * sitting expects. Positions outside the recording's length are dropped: a mark
     * past the end of the file is unreachable, and keeping it would only confuse the
     * chapter list later.
     *
     * @param  mixed  $marks
     */
    public function syncMarks(VoiceRecording $recording, mixed $marks): void
    {
        if (! is_array($marks)) {
            return;
        }

        $limit = max(1, (int) config('atutu.voice.mark_limit', 64));
        $length = (int) $recording->duration_ms;

        $rows = [];

        foreach ($marks as $mark) {
            if (! is_array($mark)) {
                continue;
            }

            $position = (int) ($mark['position_ms'] ?? $mark['at'] ?? 0);

            if ($position < 0 || ($length > 0 && $position > $length)) {
                continue;
            }

            $label = trim((string) ($mark['label'] ?? ''));

            $rows[] = [
                'position_ms' => $position,
                'label' => $label === '' ? null : mb_substr($label, 0, 120),
            ];

            if (count($rows) >= $limit) {
                break;
            }
        }

        usort($rows, fn (array $a, array $b): int => $a['position_ms'] <=> $b['position_ms']);

        $recording->marks()->delete();

        if ($rows !== []) {
            $recording->marks()->createMany(array_map(
                static fn (array $row): array => [...$row, 'recording_id' => $recording->id],
                $rows,
            ));
        }
    }

    private function assertRoom(User $user, int $bytes): void
    {
        if ($bytes <= 0) {
            return;
        }

        $usage = $this->files->usage($user);

        if ($usage['bytes'] + $bytes <= $usage['limit']) {
            return;
        }

        throw ValidationException::withMessages([
            'file' => 'Your voice library is full. Delete a few recordings to free up space.',
        ]);
    }

    private function format(mixed $format, mixed $mode): string
    {
        $key = strtolower(trim((string) $format));

        if (in_array($key, VoicePresets::FORMATS, true)) {
            return $key;
        }

        return (string) (VoicePresets::find((string) $mode)['format'] ?? 'webm');
    }

    private function title(mixed $title): string
    {
        $clean = trim((string) $title);

        return $clean === '' ? 'Recording '.now()->format('j M Y H:i') : mb_substr($clean, 0, 180);
    }

    private function channels(mixed $channels): int
    {
        return (int) $channels === 2 ? 2 : 1;
    }

    /**
     * The envelope is stored as plain 0..1 floats, trimmed to the configured bin count
     * so a row of cards stays cheap to render and cheap to send.
     *
     * @return list<float>|null
     */
    private function peaks(mixed $peaks): ?array
    {
        if (! is_array($peaks) || $peaks === []) {
            return null;
        }

        $limit = max(16, (int) config('atutu.voice.peaks', 160));

        $values = [];

        foreach ($peaks as $peak) {
            if (! is_numeric($peak)) {
                continue;
            }

            $values[] = round(min(1.0, max(0.0, (float) $peak)), 4);

            if (count($values) >= $limit) {
                break;
            }
        }

        return $values === [] ? null : $values;
    }

    /**
     * @return array<string, string>|null
     */
    private function device(mixed $device): ?array
    {
        if (! is_array($device)) {
            return null;
        }

        $clean = [];

        foreach (['mic' => 180, 'engine' => 60, 'os' => 60] as $key => $cap) {
            if (isset($device[$key]) && is_string($device[$key])) {
                $clean[$key] = mb_substr(trim($device[$key]), 0, $cap);
            }
        }

        return $clean === [] ? null : $clean;
    }

    /**
     * @param  mixed  $names
     * @return list<string>
     */
    private function tagNames(mixed $names): array
    {
        if (! is_array($names)) {
            return [];
        }

        $clean = [];

        foreach ($names as $name) {
            if (! is_string($name) && ! is_numeric($name)) {
                continue;
            }

            $name = trim((string) $name);

            if ($name === '') {
                continue;
            }

            $name = mb_substr($name, 0, 40);

            if (! in_array($name, $clean, true)) {
                $clean[] = $name;
            }
        }

        return $clean;
    }

    private function intOrNull(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }
}
