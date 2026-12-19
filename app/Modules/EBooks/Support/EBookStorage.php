<?php

namespace App\Modules\EBooks\Support;

use App\Modules\EBooks\Models\EBookFile;
use App\Modules\Shared\Uploads\ScansMedia;
use App\Modules\Shop\Models\Product;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Where a book's bytes live. Titles are paid goods, so the file itself never sits at a URL
 * that outlives the reading right: PDFs, EPUBs and narration recordings go on the private
 * digital disk — the same disk Shop already uses for paid music — and are handed to a reader
 * as a signed link that expires. Covers stay public because a cover exists to be seen by
 * people who have not bought the book yet.
 */
class EBookStorage
{
    use ScansMedia;

    /**
     * @return array{path: string, name: string, mime: ?string, size_kb: int}
     */
    public function store(UploadedFile $file, Product $product, string $kind = EBookFile::KIND_PDF): array
    {
        $name = Str::limit(
            Str::slug(pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME)) ?: $kind,
            80,
            '',
        );
        $extension = strtolower($file->getClientOriginalExtension() ?: $file->extension() ?: 'bin');
        $fileName = $name.'-'.Str::lower(Str::random(10)).'.'.$extension;
        $directory = 'ebook-files/'.($product->vendor_id ?? 'platform').'/'.$product->id;

        $this->disk()->putFileAs($directory, $file, $fileName);

        $path = $directory.'/'.$fileName;
        $disk = $this->diskName();

        $this->queueMediaScan($disk, $path);

        return [
            'path' => $path,
            'name' => $file->getClientOriginalName(),
            'mime' => $file->getMimeType(),
            'size_kb' => (int) ceil(max(0, (int) $file->getSize()) / 1024),
        ];
    }

    /**
     * An episode ships a PDF of its own (a magazine issue, a cartoon page-set). It is a paid
     * file too, so it joins the title it belongs to rather than a folder of its own.
     *
     * @return array{path: string, mime: ?string, size_kb: int}
     */
    public function storeEpisodeFile(UploadedFile $file, Product $product, int $episodeId): array
    {
        $extension = strtolower($file->getClientOriginalExtension() ?: $file->extension() ?: 'pdf');
        $fileName = 'episode-'.$episodeId.'-'.Str::lower(Str::random(10)).'.'.$extension;
        $directory = 'ebook-files/'.($product->vendor_id ?? 'platform').'/'.$product->id.'/episodes';

        $this->disk()->putFileAs($directory, $file, $fileName);

        $path = $directory.'/'.$fileName;

        $this->queueMediaScan($this->diskName(), $path);

        return [
            'path' => $path,
            'mime' => $file->getMimeType(),
            'size_kb' => (int) ceil(max(0, (int) $file->getSize()) / 1024),
        ];
    }

    /**
     * Covers are public, so the stored path is returned as a URL the shelf rails can use
     * directly, matching how Shop stores product images.
     */
    public function storeCover(UploadedFile $file, int $productId): string
    {
        $disk = (string) config('atutu.shop.image_disk', 'public');
        $path = $file->store('ebook-covers/'.$productId, $disk);

        $this->queueMediaScan($disk, $path);

        return Storage::disk($disk)->url($path);
    }

    public function delete(?string $path): void
    {
        if ($path === null || $path === '') {
            return;
        }

        $this->disk()->delete($path);
    }

    /**
     * A link good for one reading session. The TTL is the shop's digital TTL, not a longer
     * one: a reader who keeps a book open past the window gets a fresh link on the next page,
     * and a leaked URL stops working while the bus is still moving.
     */
    public function temporaryUrl(?string $path): ?string
    {
        if ($path === null || $path === '') {
            return null;
        }

        try {
            if (! $this->disk()->exists($path)) {
                return null;
            }

            $ttl = max(60, (int) config('atutu.ebooks.file_ttl', config('atutu.shop.digital_url_ttl', 3600)));

            return $this->disk()->temporaryUrl($path, now()->addSeconds($ttl));
        } catch (\Throwable $exception) {
            Log::warning('eBook file URL failed.', [
                'path' => $path,
                'error' => $exception->getMessage(),
            ]);

            return null;
        }
    }

    public function exists(string $path): bool
    {
        return $this->disk()->exists($path);
    }

    public function sizeKb(string $path): int
    {
        return (int) ceil(max(0, (int) $this->disk()->size($path)) / 1024);
    }

    private function diskName(): string
    {
        return (string) config('atutu.shop.digital_disk', 'local');
    }

    private function disk()
    {
        return Storage::disk($this->diskName());
    }
}
