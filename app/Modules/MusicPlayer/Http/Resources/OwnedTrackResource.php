<?php

namespace App\Modules\MusicPlayer\Http\Resources;

use App\Modules\Shop\Models\Product;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A music product this member owns, dressed as a track so the player can queue it.
 *
 * The Music Player's library screen shows one list — what is on the phone and what was bought —
 * and the only way to do that honestly is to hand the same key names back for both. So a
 * purchase is rendered through {@see \App\Modules\MusicPlayer\Models\MusicPlaylistTrack}::SOURCE_SHOP
 * with the fields the scanner would have filled where they genuinely exist, and null where they
 * do not: there is no local `path`, no `folder`, and no `duration_ms` unless the seller declared
 * a length on the product.
 *
 * `file_key` is `shop-<product id>`. It is derived here rather than stored, because a purchase
 * has no scanned tags to hash; what matters is that it is stable across devices and can never
 * collide with a handset's own key, so a bought track cannot be mistaken for a local file, or
 * the other way round when a list is restored.
 *
 * `stream_url` is a signed, expiring link, and `expires_at` is sent with it for exactly that
 * reason — a client that caches this shelf must know the address goes dead.
 */
class OwnedTrackResource extends JsonResource
{
    /**
     * @param  array{product: Product, access: array<string, mixed>}  $entry
     */
    public function __construct(private readonly array $entry)
    {
        parent::__construct($entry['product']);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var Product $product */
        $product = $this->entry['product'];
        $access = is_array($this->entry['access'] ?? null) ? $this->entry['access'] : [];
        $file = is_array($access['file'] ?? null) ? $access['file'] : [];
        $seconds = isset($file['duration_seconds']) && is_numeric($file['duration_seconds'])
            ? (int) $file['duration_seconds']
            : null;
        $album = isset($file['album_title']) && is_string($file['album_title']) && $file['album_title'] !== ''
            ? $file['album_title']
            : null;

        return [
            'file_key' => 'shop-'.$product->id,
            'title' => (string) $product->name,
            'artist' => $this->artist($product),
            'album' => $album,
            'album_artist' => $this->artist($product),
            'genre' => $this->genre($product),
            'display_name' => $product->digital_file_name,
            'uri' => $access['stream_url'] ?? null,
            'path' => null,
            'folder' => null,
            'folder_name' => null,
            'duration_ms' => $seconds === null ? null : $seconds * 1000,
            'bitrate' => null,
            'year' => empty($file['release_date']) ? null : (int) date('Y', strtotime((string) $file['release_date'])),
            'track_number' => isset($file['track_number']) && is_numeric($file['track_number']) ? (int) $file['track_number'] : null,
            'source' => 'shop',
            'last_played_at' => null,
            'play_count' => null,
            'product_id' => (int) $product->id,
            'slug' => $product->slug,
            'cover_url' => is_string($product->image_url) && $product->image_url !== '' ? $product->image_url : null,
            'format' => $file['format'] ?? null,
            'mime' => $file['mime'] ?? null,
            'size_bytes' => isset($file['size']) && is_numeric($file['size']) ? (int) $file['size'] : null,
            'owned' => (bool) ($access['owned'] ?? false),
            'granted' => (bool) ($access['granted'] ?? false),
            'can_stream' => (bool) ($access['can_stream'] ?? false),
            'can_download' => (bool) ($access['can_download'] ?? false),
            'stream_url' => $access['stream_url'] ?? null,
            'download_url' => $access['download_url'] ?? null,
            'expires_at' => $access['expires_at'] ?? null,
            'acquired_at' => null,
        ];
    }

    /**
     * A music seller is a vendor in this platform; a grant issued by hand may name nobody.
     * Falls back to the product's own byline, and to null rather than to a guess.
     */
    private function artist(Product $product): ?string
    {
        $vendor = $product->relationLoaded('vendor') ? $product->vendor : null;
        $name = is_string($vendor?->name ?? null) ? trim((string) $vendor->name) : '';

        if ($name !== '') {
            return $name;
        }

        return $product->authorLine();
    }

    /**
     * A track's genre is the artist's own, because a music product carries no genre field of
     * its own — and null when the seller never declared one, rather than the catalogue's.
     */
    private function genre(Product $product): ?string
    {
        $vendor = $product->relationLoaded('vendor') ? $product->vendor : null;
        $genre = is_string($vendor?->artist_genre ?? null) ? trim((string) $vendor->artist_genre) : '';

        return $genre === '' ? null : $genre;
    }
}
