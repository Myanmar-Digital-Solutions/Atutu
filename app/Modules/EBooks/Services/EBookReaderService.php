<?php

namespace App\Modules\EBooks\Services;

use App\Modules\EBooks\Models\EBookAnnotation;
use App\Modules\EBooks\Models\EBookDownload;
use App\Modules\EBooks\Models\EBookFile;
use App\Modules\EBooks\Models\EBookListenProgress;
use App\Modules\EBooks\Models\EBookReaderSetting;
use App\Modules\Shop\Models\Product;
use App\Modules\Users\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * The parts of reading a book that belong to the reader rather than to the book: how the
 * page is set, what they left in the margins, where the narration stopped, and which files
 * are on their phone.
 *
 * Everything here is written by a client in the middle of an action — a tap on the bookmark
 * icon, a slider, the last position before the screen sleeps — so each method returns the
 * stored row rather than asking the caller to fetch it again. A reader should never wait on
 * a second round trip to confirm a mark was saved.
 */
class EBookReaderService
{
    /**
     * The settings to open a book with: the member's global page set, with the exception they
     * made for this title laid over it.
     *
     * @return array<string, mixed>
     */
    public function settings(User $user, ?Product $product = null): array
    {
        $global = EBookReaderSetting::query()
            ->where('user_id', $user->id)
            ->whereNull('product_id')
            ->first();

        $scoped = $product === null ? null : EBookReaderSetting::query()
            ->where('user_id', $user->id)
            ->where('product_id', $product->id)
            ->first();

        $merged = array_merge(
            EBookReaderSetting::defaults(),
            $global?->getAttributes() ?? [],
            $scoped?->getAttributes() ?? [],
        );

        $payload = EBookReaderSetting::clamp($merged);
        $payload['product_id'] = $product?->id === null ? null : (int) $product->id;
        $payload['per_title'] = $scoped !== null;
        $payload['updated_at'] = $scoped?->updated_at?->toIso8601String() ?? $global?->updated_at?->toIso8601String();

        return $payload;
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function saveSettings(User $user, array $input, ?Product $product = null): EBookReaderSetting
    {
        // A per-title exception is written over the page set the reader is already using, so
        // changing one knob for one book leaves the rest of them alone.
        $attributes = $product === null
            ? EBookReaderSetting::clamp($input)
            : EBookReaderSetting::clamp($input, $this->settings($user, $product));

        $existing = $product === null
            ? EBookReaderSetting::query()->where('user_id', $user->id)->whereNull('product_id')->first()
            : EBookReaderSetting::query()->where('user_id', $user->id)->where('product_id', $product->id)->first();

        if ($existing === null) {
            /** @var EBookReaderSetting $existing */
            $existing = EBookReaderSetting::query()->create($attributes + [
                'user_id' => $user->id,
                'product_id' => $product?->id,
            ]);

            return $existing;
        }

        $existing->fill($attributes)->save();

        return $existing;
    }

    /**
     * A book's marks, in the order a reader looks for them.
     *
     * @return array<string, mixed>
     */
    public function marks(User $user, Product $product): array
    {
        $rows = EBookAnnotation::query()
            ->where('user_id', $user->id)
            ->where('product_id', $product->id)
            ->orderByRaw('COALESCE(page, episode_id, 0) ASC')
            ->orderBy('id')
            ->limit(500)
            ->get();

        $byKind = [
            EBookAnnotation::KIND_BOOKMARK => [],
            EBookAnnotation::KIND_HIGHLIGHT => [],
            EBookAnnotation::KIND_NOTE => [],
        ];

        foreach ($rows as $row) {
            $byKind[$row->kind][] = $row->payload();
        }

        return [
            'count' => $rows->count(),
            'bookmarks' => $byKind[EBookAnnotation::KIND_BOOKMARK],
            'highlights' => $byKind[EBookAnnotation::KIND_HIGHLIGHT],
            'notes' => $byKind[EBookAnnotation::KIND_NOTE],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function addMark(User $user, Product $product, array $data): EBookAnnotation
    {
        $kind = in_array($data['kind'] ?? '', EBookAnnotation::KINDS, true)
            ? (string) $data['kind']
            : EBookAnnotation::KIND_BOOKMARK;

        $quote = isset($data['quote']) ? mb_substr(trim((string) $data['quote']), 0, 2000) : null;
        $content = isset($data['content']) ? mb_substr(trim((string) $data['content']), 0, 4000) : null;
        $locator = isset($data['locator']) ? mb_substr(trim((string) $data['locator']), 0, 320) : null;
        $page = isset($data['page']) && $data['page'] !== '' ? max(1, (int) $data['page']) : null;
        $episodeId = isset($data['episode_id']) && $data['episode_id'] !== '' ? (int) $data['episode_id'] : null;

        if ($page === null && $locator === null && $episodeId === null) {
            throw ValidationException::withMessages([
                'page' => ['Say where in the book this mark belongs — a page, a location, or an episode.'],
            ]);
        }

        // Bookmarking a page twice should move the bookmark, not stack a second one under it.
        if ($kind === EBookAnnotation::KIND_BOOKMARK) {
            $existing = EBookAnnotation::query()
                ->where('user_id', $user->id)
                ->where('product_id', $product->id)
                ->where('kind', $kind)
                ->where('episode_id', $episodeId)
                ->when($page === null, fn ($q) => $q->whereNull('page'), fn ($q) => $q->where('page', $page))
                ->when($locator === null, fn ($q) => $q->whereNull('locator'), fn ($q) => $q->where('locator', $locator))
                ->first();

            if ($existing !== null) {
                return $existing;
            }
        }

        return EBookAnnotation::query()->create([
            'user_id' => $user->id,
            'product_id' => $product->id,
            'episode_id' => $episodeId,
            'kind' => $kind,
            'page' => $page,
            'locator' => $locator,
            'quote' => $quote === '' ? null : $quote,
            'content' => $content === '' ? null : $content,
            'color' => isset($data['color']) ? mb_substr(trim((string) $data['color']), 0, 24) : null,
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function updateMark(EBookAnnotation $annotation, User $user, array $data): EBookAnnotation
    {
        if ($annotation->user_id !== $user->id) {
            abort(404);
        }

        foreach (['quote', 'content', 'color', 'locator'] as $field) {
            if (array_key_exists($field, $data)) {
                $value = $data[$field] === null ? null : mb_substr(trim((string) $data[$field]), 0, 4000);
                $annotation->{$field} = $value === '' ? null : $value;
            }
        }

        if (array_key_exists('page', $data) && $data['page'] !== null && $data['page'] !== '') {
            $annotation->page = max(1, (int) $data['page']);
        }

        $annotation->save();

        return $annotation;
    }

    public function deleteMark(EBookAnnotation $annotation, User $user): void
    {
        if ($annotation->user_id !== $user->id) {
            abort(404);
        }

        $annotation->delete();
    }

    /**
     * Where the narration stopped. A client sends position and duration; the percentage is
     * derived here so a phone with a stale duration cannot mark a book finished by accident.
     *
     * @param  array<string, mixed>  $data
     */
    public function saveListening(User $user, Product $product, array $data): EBookListenProgress
    {
        $position = max(0, (int) ($data['position_seconds'] ?? 0));
        $duration = isset($data['duration_seconds']) && (int) $data['duration_seconds'] > 0
            ? (int) $data['duration_seconds']
            : null;
        $fileId = isset($data['file_id']) && (int) $data['file_id'] > 0 ? (int) $data['file_id'] : null;

        if ($fileId !== null && ! EBookFile::query()->where('id', $fileId)->where('product_id', $product->id)->exists()) {
            throw ValidationException::withMessages(['file_id' => ['That recording is not part of this title.']]);
        }

        $percent = $duration === null
            ? max(0, min(100, (int) ($data['percent'] ?? 0)))
            : (int) floor(min(100, $position / max(1, $duration) * 100));

        $row = EBookListenProgress::query()->firstOrNew([
            'user_id' => $user->id,
            'product_id' => $product->id,
        ]);

        $finished = $percent >= 100 || ($data['completed'] ?? false) === true;

        $row->fill([
            'file_id' => $fileId ?? $row->file_id,
            'position_seconds' => $position,
            'duration_seconds' => $duration ?? $row->duration_seconds,
            'percent' => max((int) $row->percent, $percent),
            'last_listened_at' => now(),
        ]);

        if ($finished) {
            $row->percent = 100;
            $row->completed_at ??= now();
        }

        $row->save();

        return $row;
    }

    public function listening(User $user, Product $product): ?array
    {
        $row = EBookListenProgress::query()
            ->where('user_id', $user->id)
            ->where('product_id', $product->id)
            ->first();

        return $row?->payload();
    }

    /**
     * @return array<string, mixed>
     */
    public function offline(User $user): array
    {
        $rows = EBookDownload::query()
            ->where('user_id', $user->id)
            ->with(['product:id,name,author_name,image_url,product_type'])
            ->latest('downloaded_at')
            ->get();

        $audio = $rows->where('kind', EBookFile::KIND_AUDIO)->pluck('product_id')->unique()->count();
        $text = $rows->whereNotIn('kind', [EBookFile::KIND_AUDIO])->pluck('product_id')->unique()->count();

        return [
            'items' => $rows->map(fn (EBookDownload $row): array => $row->payload() + [
                'name' => $row->product?->name,
                'author' => $row->product?->author_name,
                'cover_url' => $row->product?->image_url,
            ])->values()->all(),
            'quota' => $this->quotaPayload($audio, $text),
            'bytes' => (int) $rows->sum(fn (EBookDownload $row): int => (int) $row->bytes),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function recordOffline(User $user, Product $product, array $data): array
    {
        $file = isset($data['file_id']) && (int) $data['file_id'] > 0
            ? EBookFile::query()->where('id', (int) $data['file_id'])->where('product_id', $product->id)->first()
            : null;

        $kind = (string) ($data['kind'] ?? $file?->kind ?? EBookFile::KIND_PDF);

        if (! in_array($kind, EBookFile::KINDS, true)) {
            $kind = EBookFile::KIND_PDF;
        }

        $audio = $kind === EBookFile::KIND_AUDIO;
        [$used, $limit] = $this->quotaState($user, $audio);

        if ($used >= $limit && ! $this->alreadySaved($user, $product, $kind)) {
            throw ValidationException::withMessages([
                'download' => [$audio
                    ? 'Your collection holds '.$limit.' saved audio books. Delete one to make room.'
                    : 'You can keep '.$limit.' books offline. Delete one to make room.'],
            ]);
        }

        $row = EBookDownload::query()
            ->where('user_id', $user->id)
            ->where('product_id', $product->id)
            ->where('kind', $kind)
            ->when($file !== null, fn ($q) => $q->where('file_id', $file->id), fn ($q) => $q->whereNull('file_id'))
            ->first();

        if ($row === null) {
            $row = EBookDownload::query()->create([
                'user_id' => $user->id,
                'product_id' => $product->id,
                'file_id' => $file?->id,
                'kind' => $kind,
                'device_label' => isset($data['device_label']) ? mb_substr(trim((string) $data['device_label']), 0, 80) : null,
                'bytes' => isset($data['bytes']) ? max(0, (int) $data['bytes']) : ($file === null ? null : (int) $file->size_kb * 1024),
                'downloaded_at' => now(),
            ]);
        } else {
            $row->forceFill([
                'device_label' => isset($data['device_label']) ? mb_substr(trim((string) $data['device_label']), 0, 80) : $row->device_label,
                'bytes' => isset($data['bytes']) ? max(0, (int) $data['bytes']) : $row->bytes,
                'downloaded_at' => now(),
            ])->save();
        }

        return $row->payload() + ['quota' => $this->quotaPayload(
            $this->savedTitles($user, true),
            $this->savedTitles($user, false),
        )];
    }

    public function forgetOffline(EBookDownload $download, User $user): void
    {
        if ($download->user_id !== $user->id) {
            abort(404);
        }

        $download->delete();
    }

    /**
     * @return array{audio_used: int, audio_limit: int, text_used: int, text_limit: int}
     */
    private function quotaPayload(int $audioUsed, int $textUsed): array
    {
        return [
            'audio_used' => $audioUsed,
            'audio_limit' => max(0, (int) config('atutu.ebooks.offline.audio_quota', 10)),
            'text_used' => $textUsed,
            'text_limit' => max(0, (int) config('atutu.ebooks.offline.text_quota', 50)),
        ];
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function quotaState(User $user, bool $audio): array
    {
        $used = $this->savedTitles($user, $audio);
        $limit = $audio
            ? max(0, (int) config('atutu.ebooks.offline.audio_quota', 10))
            : max(0, (int) config('atutu.ebooks.offline.text_quota', 50));

        return [$used, $limit];
    }

    /**
     * Titles counted against the quota. A member who has three files of one audiobook has
     * saved one book, which is what the limit is about.
     */
    private function savedTitles(User $user, bool $audio): int
    {
        return EBookDownload::query()
            ->where('user_id', $user->id)
            ->when($audio, fn ($q) => $q->where('kind', EBookFile::KIND_AUDIO), fn ($q) => $q->whereNotIn('kind', [EBookFile::KIND_AUDIO]))
            ->distinct()
            ->count('product_id');
    }

    private function alreadySaved(User $user, Product $product, string $kind): bool
    {
        return EBookDownload::query()
            ->where('user_id', $user->id)
            ->where('product_id', $product->id)
            ->where('kind', $kind)
            ->exists();
    }
}
