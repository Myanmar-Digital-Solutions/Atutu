<?php

namespace App\Modules\Delivery\Support;

use App\Modules\Delivery\Models\Delivery;
use App\Modules\Delivery\Models\DeliveryProof;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class DeliveryProofStorage
{
    public function disk(): string
    {
        return (string) config('delivery.pod.disk', 'local');
    }

    /**
     * @return array{kind: string, path: string, mime: string, size: int, width: ?int, height: ?int}
     */
    public function store(UploadedFile $file, Delivery $delivery, string $kind = 'photo'): array
    {
        $extension = strtolower($file->extension() ?: $file->guessExtension() ?: 'jpg');
        $extension = preg_replace('/[^a-z0-9]/', '', $extension) ?: 'jpg';

        $directory = trim((string) config('delivery.pod.prefix', 'delivery-proofs'), '/').'/'.$delivery->id;
        $path = $file->storeAs($directory, Str::uuid()->toString().'.'.$extension, $this->disk());

        if (! is_string($path) || $path === '') {
            throw new RuntimeException('The proof photo could not be stored.');
        }

        [$width, $height] = $this->dimensions($file);

        return [
            'kind' => $kind,
            'path' => $path,
            'mime' => (string) ($file->getMimeType() ?: 'application/octet-stream'),
            'size' => (int) $file->getSize(),
            'width' => $width,
            'height' => $height,
        ];
    }

    public function delete(?string $path): void
    {
        if ($path === null || $path === '') {
            return;
        }

        Storage::disk($this->disk())->delete($path);
    }

    public function url(DeliveryProof $proof): ?string
    {
        if (! Storage::disk($this->disk())->exists($proof->path)) {
            return null;
        }

        $ttl = max(60, (int) config('delivery.pod.url_ttl_seconds', 900));

        try {
            return Storage::disk($this->disk())->temporaryUrl($proof->path, now()->addSeconds($ttl));
        } catch (\Throwable) {
            // Local disks cannot sign URLs; the short-lived route signature is
            // the credential, so the object never needs a public URL.
        }

        return URL::temporarySignedRoute('delivery.proofs.show', now()->addSeconds($ttl), [
            'proof' => $proof->id,
        ]);
    }

    public function response(DeliveryProof $proof): StreamedResponse
    {
        $disk = Storage::disk($this->disk());

        if (! $disk->exists($proof->path)) {
            abort(404);
        }

        return $disk->response($proof->path, null, [
            'Content-Type' => $proof->mime ?: 'application/octet-stream',
            'Cache-Control' => 'private, max-age=60',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * @return array{0: ?int, 1: ?int}
     */
    private function dimensions(UploadedFile $file): array
    {
        $info = @getimagesize($file->getRealPath());

        if (! is_array($info)) {
            return [null, null];
        }

        return [(int) $info[0], (int) $info[1]];
    }
}
