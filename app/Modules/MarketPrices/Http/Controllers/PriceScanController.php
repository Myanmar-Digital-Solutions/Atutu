<?php

namespace App\Modules\MarketPrices\Http\Controllers;

use App\Modules\MarketPrices\Services\MarketPriceService;
use App\Modules\MarketPrices\Services\PriceScannerService;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The camera price scanner: one photo, printed code or name in, the catalogue's own prices out.
 *
 * The upload is read and thrown away in the same request — nothing is stored, so
 * there is no scan gallery to moderate and no member photo to leak.
 */
class PriceScanController extends Controller
{
    public function __construct(
        private readonly PriceScannerService $scanner,
        private readonly MarketPriceService $prices,
    ) {}

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'image' => [
                'required_without_all:q,barcode',
                'image',
                'mimes:jpg,jpeg,png,webp',
                'max:'.max(256, (int) config('market_prices.scan_image_max_kb', 2048)),
            ],
            'q' => ['required_without_all:image,barcode', 'nullable', 'string', 'max:80'],
            // Deliberately not a digit pattern here: a code that fails the check digit
            // or turns out to be a QR payload is answered by the scanner with a reason
            // and the popular items, which is kinder than a 422 on the camera screen.
            'barcode' => ['nullable', 'string', 'max:64'],
            // The Camera's Product code mode sends this when the browser has no barcode
            // reader: the photo is the code's carrier, so the digits are read off it and
            // only trusted once the check digit agrees.
            'prefer' => ['nullable', Rule::in(['barcode'])],
            'region' => ['nullable', 'string', Rule::in($this->regionKeys())],
            'latitude' => ['nullable', 'numeric', 'between:-90,90', 'required_with:longitude'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180', 'required_with:latitude'],
        ], [
            'image.required_without_all' => 'Show us the item — take a photo, scan its barcode, or type its name.',
            'q.required_without_all' => 'Show us the item — take a photo, scan its barcode, or type its name.',
            'image.image' => 'That file is not a photo. Use a JPG, PNG or WebP picture.',
        ]);

        $file = $request->hasFile('image') ? $request->file('image') : null;

        return response()->json($this->scanner->scan([
            'image' => $file === null ? null : (string) $file->get(),
            // The sniffed type, not the one the browser claimed: the provider is
            // told what the bytes actually are.
            'mime' => $file === null ? null : (string) ($file->getMimeType() ?: 'image/jpeg'),
            'q' => $validated['q'] ?? null,
            'barcode' => $validated['barcode'] ?? null,
            'prefer' => $validated['prefer'] ?? null,
            'region' => $validated['region'] ?? null,
            'latitude' => $validated['latitude'] ?? null,
            'longitude' => $validated['longitude'] ?? null,
        ]));
    }

    /**
     * @return list<string>
     */
    private function regionKeys(): array
    {
        return array_map(fn (array $region) => $region['key'], $this->prices->regions());
    }
}
