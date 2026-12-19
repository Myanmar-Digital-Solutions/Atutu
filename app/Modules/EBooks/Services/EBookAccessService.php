<?php

namespace App\Modules\EBooks\Services;

use App\Modules\EBooks\Models\EBookFile;
use App\Modules\EBooks\Models\EBookPromotion;
use App\Modules\EBooks\Models\EBookRental;
use App\Modules\EBooks\Support\EBookStorage;
use App\Modules\Shop\Models\Product;
use App\Modules\Shop\Services\ProductAccessService;
use App\Modules\Users\Models\User;
use Illuminate\Support\Collection;

/**
 * Whether this member may open this book right now, and what they get if they may.
 *
 * Four doors lead into a title, and a reader is not required to know which one they used:
 * they bought it, they borrowed it, it was always free, or it is Friday. Each is checked in
 * that order so the answer a member sees in their wallet history matches the door that opened.
 *
 * Titles that predate this module carry their file in `products.digital_path` and never got a
 * row in `ebook_files`, so a book is synthesised from the product when the new table is empty.
 * Without that fallback the existing catalogue would read as a shelf of covers with nothing
 * inside.
 */
class EBookAccessService
{
    public function __construct(
        private readonly ProductAccessService $shop,
        private readonly EBookRentalService $rentals,
        private readonly EBookStorage $storage,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function resolve(?User $user, Product $product, ?EBookRental $rental = null): array
    {
        $owned = $user === null ? false : $this->shop->owns($user, $product);
        $rental ??= $user === null || $owned ? null : $this->rentals->openRental($user, $product);
        $borrowed = $rental !== null && $rental->isOpen();
        $free = $product->isFree();
        $freeDay = ! $owned && ! $borrowed && ! $free && EBookPromotion::openTo($product);

        $canRead = $owned || $borrowed || $free || $freeDay;
        $ttl = max(60, (int) config('atutu.ebooks.file_ttl', 3600));

        return [
            'can_read' => $canRead,
            'owned' => $owned,
            'borrowed' => $borrowed,
            'is_free' => $free,
            'free_today' => $freeDay,
            'source' => match (true) {
                $owned => 'owned',
                $borrowed => 'rental',
                $freeDay => 'free_day',
                $free => 'free',
                default => null,
            },
            'rental' => $rental?->payload(),
            'ends_at' => $borrowed ? $rental?->ends_at?->toIso8601String() : null,
            'expires_at' => $canRead ? now()->addSeconds($ttl)->toIso8601String() : null,
            'files' => $this->filePayloads($product, $canRead),
            'formats' => $this->formats($product),
            'has_audio' => $this->files($product)->contains(fn (EBookFile $file): bool => $file->kind === EBookFile::KIND_AUDIO),
            'sample_url' => $this->sampleUrl($product),
        ];
    }

    /**
     * The one file a reader should open: an explicitly marked primary, else the richest
     * format they are allowed — an EPUB reads better than a PDF on a phone, and a PDF beats
     * a sample.
     *
     * @return array<string, mixed>|null
     */
    public function primaryFile(Product $product, bool $canRead = true): ?array
    {
        $files = $this->files($product)->filter(fn (EBookFile|array $file): bool => $canRead || $file['kind'] === EBookFile::KIND_SAMPLE);

        $ranked = [
            EBookFile::KIND_EPUB => 0,
            EBookFile::KIND_PDF => 1,
            EBookFile::KIND_AUDIO => 2,
            EBookFile::KIND_SAMPLE => 3,
        ];

        // Chained least-significant first: sortBy is stable, so the last pass wins.
        $best = $files
            ->sortBy(fn ($file): int => (int) ($file['position'] ?? 0))
            ->sortBy(fn ($file): int => $ranked[$file['kind']] ?? 9)
            ->sortBy(fn ($file): int => (int) ($file['is_primary'] ?? false) === 1 ? 0 : 1)
            ->first();

        if ($best === null) {
            return null;
        }

        // The sample is the one file a reader who has not paid may fetch, so its link is
        // handed out whatever the title's access state is.
        return $this->filePayload($best, $canRead || $best['kind'] === EBookFile::KIND_SAMPLE);
    }

    /**
     * @return array<string, mixed>
     */
    private function filePayload(EBookFile|array $file, bool $withUrl): array
    {
        $path = $file['path'] ?? null;

        return [
            'id' => isset($file['id']) ? (int) $file['id'] : null,
            'kind' => $file['kind'],
            'label' => $file['label'] ?? null,
            'language' => $file['language'] ?? null,
            'mime' => $file['mime'] ?? null,
            'size_kb' => isset($file['size_kb']) ? (int) $file['size_kb'] : null,
            'pages' => isset($file['pages']) ? (int) $file['pages'] : null,
            'duration_seconds' => isset($file['duration_seconds']) ? (int) $file['duration_seconds'] : null,
            'is_primary' => (bool) ($file['is_primary'] ?? false),
            'position' => (int) ($file['position'] ?? 0),
            'url' => $withUrl && is_string($path) && $path !== '' ? $this->storage->temporaryUrl($path) : null,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function filePayloads(Product $product, bool $canRead): array
    {
        return $this->files($product)
            ->map(fn (EBookFile $file): array => $this->filePayload($file, $canRead || $file->kind === EBookFile::KIND_SAMPLE))
            ->values()
            ->all();
    }

    /**
     * Every readable thing attached to a title: the new file table first, and the legacy
     * single-file column when a title was never migrated.
     *
     * @return Collection<int, EBookFile>
     */
    public function files(Product $product): Collection
    {
        $files = EBookFile::query()
            ->where('product_id', $product->id)
            ->orderBy('position')
            ->orderBy('id')
            ->get();

        if ($files->isNotEmpty()) {
            return $files;
        }

        if (! $product->hasDigitalFile()) {
            return collect();
        }

        return collect([$this->legacyFile($product)]);
    }

    /**
     * @return list<string>
     */
    public function formats(Product $product): array
    {
        return $this->files($product)
            ->reject(fn (EBookFile $file): bool => $file->kind === EBookFile::KIND_SAMPLE)
            ->pluck('kind')
            ->unique()
            ->values()
            ->all();
    }

    public function sampleUrl(Product $product): ?string
    {
        $sample = $this->files($product)->first(fn (EBookFile $file): bool => $file->kind === EBookFile::KIND_SAMPLE);

        if ($sample !== null) {
            return $this->storage->temporaryUrl($sample->path);
        }

        // A title with no dedicated preview file shows its opening pages from the paid file
        // only when the shop already exposes a preview path for it.
        return $product->preview_path === null ? null : $this->storage->temporaryUrl($product->preview_path);
    }

    public function fileUrl(EBookFile $file): ?string
    {
        return $this->storage->temporaryUrl($file->path);
    }

    /**
     * A `products` row dressed as an EBookFile so the rest of this class has one shape to
     * think about. It is not persisted: writing it would duplicate the file pointer, and two
     * columns pointing at one PDF is how a delete later misses a file.
     */
    private function legacyFile(Product $product): EBookFile
    {
        $mime = (string) ($product->digital_mime ?? '');
        $kind = match (true) {
            $product->digitalMimeIsEpub() => EBookFile::KIND_EPUB,
            str_starts_with($mime, 'audio/') => EBookFile::KIND_AUDIO,
            default => EBookFile::KIND_PDF,
        };

        $file = new EBookFile([
            'product_id' => (int) $product->id,
            'kind' => $kind,
            'path' => (string) $product->digital_path,
            'file_name' => $product->digital_file_name,
            'mime' => $mime === '' ? null : $mime,
            'size_kb' => (int) ceil(max(0, (int) $product->digital_size) / 1024),
            'pages' => $product->pages === null ? null : (int) $product->pages,
            'duration_seconds' => $product->duration_seconds === null ? null : (int) $product->duration_seconds,
            'language' => $product->language,
            'position' => 0,
            'is_primary' => true,
        ]);

        $file->setAttribute('id', null);
        $file->exists = false;

        return $file;
    }
}
