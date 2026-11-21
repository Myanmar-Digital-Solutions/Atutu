<?php

namespace App\Modules\Shop\Services;

use App\Modules\Shop\Models\MusicPlayEvent;
use App\Modules\Shop\Models\Product;
use App\Modules\Shop\Support\DigitalProductStorage;
use App\Modules\Users\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class MusicPlayService
{
    public function __construct(
        private readonly ProductAccessService $access,
        private readonly MusicRoyaltyService $royalties,
        private readonly DigitalProductStorage $storage,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function record(Request $request, Product $product, string $kind): array
    {
        $user = $request->user();

        $this->assertPlayable($product, $kind, $user);

        $royaltyEligible = $kind === MusicPlayEvent::KIND_FULL
            && $user !== null
            && $this->access->owns($user, $product);

        $event = DB::transaction(function () use ($request, $product, $kind, $user, $royaltyEligible): MusicPlayEvent {
            $event = MusicPlayEvent::query()->create([
                'product_id' => $product->id,
                'vendor_id' => $product->vendor_id,
                'user_id' => $user?->id,
                'kind' => $kind,
                'royalty_eligible' => $royaltyEligible,
                'ip_hash' => $this->ipHash($request),
            ]);

            Product::query()->whereKey($product->id)->increment('play_count');

            if ($kind === MusicPlayEvent::KIND_FULL) {
                Product::query()->whereKey($product->id)->increment('full_play_count');
            }

            return $event;
        });

        if ($royaltyEligible) {
            try {
                $this->royalties->accrue($event, $product);
            } catch (\Throwable $exception) {
                Log::warning('Music royalty accrual failed.', [
                    'event_id' => $event->id,
                    'error' => $exception->getMessage(),
                ]);
            }
        }

        $product->refresh();

        return [
            'kind' => $kind,
            'play_count' => (int) $product->play_count,
            'full_play_count' => (int) $product->full_play_count,
            'preview_url' => $this->previewUrl($product),
            'royalty_eligible' => $royaltyEligible,
        ];
    }

    public function previewUrl(Product $product): ?string
    {
        return $product->hasPreview() ? $this->storage->previewUrl($product->preview_path) : null;
    }

    private function assertPlayable(Product $product, string $kind, ?User $user): void
    {
        if (! $product->isMusic() || ! $product->is_active || ! $product->hasDigitalFile()) {
            abort(404);
        }

        if ($product->vendor !== null && ! $product->vendor->isActive()) {
            abort(404);
        }

        if ($kind === MusicPlayEvent::KIND_PREVIEW) {
            if (! $product->hasPreview()) {
                throw ValidationException::withMessages([
                    'kind' => ['This track does not have a preview yet.'],
                ]);
            }

            return;
        }

        if ($kind !== MusicPlayEvent::KIND_FULL) {
            throw ValidationException::withMessages([
                'kind' => ['Choose preview or full.'],
            ]);
        }

        if ($user === null || ! $this->access->owns($user, $product)) {
            throw ValidationException::withMessages([
                'track' => ['Buy this track to stream the full song.'],
            ]);
        }
    }

    private function ipHash(Request $request): ?string
    {
        $ip = $request->ip();

        return $ip === null ? null : hash('sha256', $ip.'|'.(string) config('app.key'));
    }
}
