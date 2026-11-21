<?php

namespace App\Modules\Payments\Support;

use App\Modules\Shared\Uploads\ScansMedia;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PaymentReceiptStorage
{
    use ScansMedia;

    public function store(UploadedFile $file): string
    {
        $path = $file->store('payment-receipts/'.now()->format('Y/m'), $this->disk());

        $this->queueMediaScan($this->disk(), $path);

        return $path;
    }

    public function delete(?string $stored): void
    {
        if ($stored === null || trim($stored) === '') {
            return;
        }

        Storage::disk($this->disk())->delete($stored);
    }

    public function exists(?string $stored): bool
    {
        return $stored !== null
            && trim($stored) !== ''
            && Storage::disk($this->disk())->exists($stored);
    }

    public function response(?string $stored): ?StreamedResponse
    {
        if (! $this->exists($stored)) {
            return null;
        }

        return Storage::disk($this->disk())->response($stored);
    }

    private function disk(): string
    {
        return (string) config('atutu.payments.receipt_disk', 'local');
    }
}
